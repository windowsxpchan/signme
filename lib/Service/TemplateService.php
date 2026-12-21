<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Reusable templates: a PDF with its field layout, signer roles and envelope settings.
 * A template is private to its owner unless shared with groups; only the owner can change it.
 * Using a template creates a fresh draft envelope; envelopes already created are never affected.
 */
class TemplateService
{
    public const MAX_TEMPLATES = 200;

    public function __construct(
        private Store $store,
        private FileService $files,
        private AuditService $audit,
        private IUserManager $users,
        private IGroupManager $groups,
    ) {
    }

    /** Templates the user can use, newest name order, with what the page shows. */
    public function listFor(IUser $user): array
    {
        $groupIds = $this->groups->getUserGroupIds($user);
        $out = [];
        foreach ($this->store->templatesFor($user->getUID(), $groupIds) as $t) {
            $out[] = $this->describe($t, $user);
        }
        return $out;
    }

    public function describe(array $t, IUser $viewer): array
    {
        $owner = $this->users->get($t['owner_uid']);
        return [
            'uid' => $t['uid'],
            'name' => $t['name'],
            'pages' => (int) $t['page_count'],
            'roles' => array_map(fn($r) => (string) $r['role'], $this->roles($t)),
            'fieldCount' => count($this->fields($t)),
            'shareGroups' => $this->shareGroups($t),
            'shareGroupNames' => array_map(fn($g) => $this->groups->get($g)?->getDisplayName() ?? $g, $this->shareGroups($t)),
            'mine' => $t['owner_uid'] === $viewer->getUID(),
            'owner' => $owner ? $owner->getDisplayName() : $t['owner_uid'],
            'updated' => $t['updated_at'],
        ];
    }

    /** The template, if $user may use it. */
    public function usable(IUser $user, string $uid): ?array
    {
        $t = $this->store->templateByUid($uid);
        if (!$t) return null;
        if ($t['owner_uid'] === $user->getUID()) return $t;
        return array_intersect($this->shareGroups($t), $this->groups->getUserGroupIds($user)) ? $t : null;
    }

    /** The template, if $user owns it. */
    public function owned(IUser $user, string $uid): ?array
    {
        $t = $this->store->templateByUid($uid);
        return $t && $t['owner_uid'] === $user->getUID() ? $t : null;
    }

    public function byId(?int $id): ?array
    {
        return $id ? $this->store->template($id) : null;
    }

    /** Groups the owner may share with: their own groups (all groups for admins). */
    public function shareableGroups(IUser $user): array
    {
        $ids = $this->groups->isAdmin($user->getUID())
            ? array_map(fn($g) => $g->getGID(), $this->groups->search(''))
            : $this->groups->getUserGroupIds($user);
        $out = [];
        foreach ($ids as $id) {
            $g = $this->groups->get($id);
            if ($g) $out[] = ['id' => $id, 'name' => $g->getDisplayName()];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * Saves a draft's document, fields, roles and settings as a new template, or over $existing.
     * $roles is one entry per recipient, in the draft's order: {role, keep}.
     * @throws \DomainException
     */
    public function saveFromDraft(IUser $owner, array $env, string $name, array $roles, ?array $existing = null): array
    {
        if ($env['status'] !== 'draft') throw new \DomainException(L::t('Only drafts can be saved as templates.'));
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) throw new \DomainException(L::t('Enter a template name (up to 200 characters).'));
        if ($existing === null && count($this->store->templatesOwnedBy($owner->getUID())) >= self::MAX_TEMPLATES) {
            throw new \DomainException(L::t('You have reached the limit of %s templates.', [self::MAX_TEMPLATES]));
        }
        $recips = $this->store->recipients((int) $env['id']);
        if (!$recips) throw new \DomainException(L::t('Add at least one recipient before saving a template.'));
        $index = [];
        $out = [];
        foreach ($recips as $i => $r) {
            $in = is_array($roles[$i] ?? null) ? $roles[$i] : [];
            $role = trim((string) ($in['role'] ?? $r['role'] ?? ''));
            if ($role === '') $role = 'Signer ' . ($i + 1);
            if (mb_strlen($role) > 120) throw new \DomainException(L::t('Role names can be up to 120 characters.'));
            $entry = ['role' => $role, 'order' => (int) $r['routing_order']] + (!empty($r['in_person']) ? ['inPerson' => true] : []);
            if (!empty($in['keep'])) {
                if (!empty($r['user_id'])) {
                    $entry['userId'] = $r['user_id'];
                } elseif ($r['name'] !== '' && $r['email'] !== '') {
                    $entry['name'] = $r['name'];
                    $entry['email'] = $r['email'];
                }
            }
            $index[(int) $r['id']] = $i;
            $out[] = $entry;
        }
        $lower = array_map('mb_strtolower', array_column($out, 'role'));
        if (count(array_unique($lower)) !== count($lower)) throw new \DomainException(L::t('Give each role a different name.'));
        $fields = [];
        foreach ($this->store->fields((int) $env['id']) as $f) {
            $fields[] = ['r' => $index[(int) $f['recipient_id']] ?? 0, 'type' => $f['type'], 'page' => (int) $f['page'],
                'x' => (float) $f['x'], 'y' => (float) $f['y'], 'w' => (float) $f['w'], 'h' => (float) $f['h'], 'required' => (bool) $f['required'],
                'fkey' => $f['fkey'] ?? null, 'options' => EnvelopeService::options($f) ?: null];
        }
        $pdf = $this->files->get($env['uid'], 'original');
        if ($pdf === null) throw new \DomainException(L::t('The draft\'s PDF is missing.'));
        $data = [
            'name' => mb_substr($name, 0, 200),
            'title' => $env['title'],
            'message' => (string) $env['message'],
            'sequential' => (int) $env['sequential'],
            'allow_reassign' => (int) ($env['allow_reassign'] ?? 1),
            'remind_days' => (int) $env['remind_days'],
            'expire_days' => (int) $env['expire_days'],
            'protect' => !empty($env['output_password']) ? 1 : 0,
            'page_count' => (int) $env['page_count'],
            'original_name' => (string) $env['original_name'],
            'original_sha256' => hash('sha256', $pdf),
            'roles' => json_encode($out, JSON_UNESCAPED_UNICODE),
            'fields' => json_encode($fields),
            'updated_at' => Util::now(),
        ];
        if ($existing !== null) {
            $this->files->put(self::folder($existing), 'original', $pdf);
            $this->store->update(Store::T, (int) $existing['id'], $data);
            $id = (int) $existing['id'];
        } else {
            $uid = Util::randomId(10);
            $this->files->put('tpl-' . $uid, 'original', $pdf);
            $id = $this->store->insert(Store::T, $data + ['uid' => $uid, 'owner_uid' => $owner->getUID(), 'share_groups' => '[]', 'created_at' => Util::now()]);
        }
        $this->store->update(Store::E, (int) $env['id'], ['template_id' => $id]);
        return $this->store->template($id);
    }

    /**
     * Creates a draft envelope from a template. People saved with a role are filled in
     * when they are still valid; other roles wait for the sender to choose someone.
     * @throws \DomainException
     */
    public function createDraft(IUser $user, array $t, bool $allowExternal): array
    {
        $pdf = $this->files->get(self::folder($t), 'original');
        if ($pdf === null || hash('sha256', $pdf) !== $t['original_sha256']) {
            throw new \DomainException(L::t('This template\'s PDF is missing or damaged.'));
        }
        $uid = Util::randomId(10);
        $this->files->put($uid, 'original', $pdf);
        $db = $this->store->db();
        $db->beginTransaction();
        try {
            $envId = $this->store->insert(Store::E, [
                'uid' => $uid,
                'owner_uid' => $user->getUID(),
                'title' => $t['title'],
                'message' => (string) $t['message'],
                'status' => 'draft',
                'sequential' => (int) $t['sequential'],
                'allow_reassign' => (int) ($t['allow_reassign'] ?? 1),
                'remind_days' => (int) $t['remind_days'],
                'expire_days' => (int) $t['expire_days'],
                'original_name' => $t['original_name'],
                'original_sha256' => $t['original_sha256'],
                'page_count' => (int) $t['page_count'],
                'template_id' => (int) $t['id'],
                'created_at' => Util::now(),
            ]);
            $ids = [];
            foreach ($this->roles($t) as $i => $r) {
                $row = ['envelope_id' => $envId, 'status' => 'created', 'role' => mb_substr((string) $r['role'], 0, 120), 'in_person' => !empty($r['inPerson']) ? 1 : 0,
                    'routing_order' => max(1, min(99, (int) ($r['order'] ?? $i + 1))), 'user_id' => null, 'name' => '', 'email' => ''];
                if (!empty($r['userId'])) {
                    $u = $this->users->get((string) $r['userId']);
                    if ($u && $u->isEnabled()) {
                        $row = ['user_id' => $u->getUID(), 'name' => $u->getDisplayName(), 'email' => (string) ($u->getEMailAddress() ?? '')] + $row;
                    }
                } elseif ($allowExternal && !empty($r['email'])) {
                    $row = ['name' => (string) $r['name'], 'email' => (string) $r['email']] + $row;
                }
                $ids[$i] = $this->store->insert(Store::R, $row);
            }
            foreach ($this->fields($t) as $f) {
                if (!isset($ids[$f['r']])) continue;
                $this->store->insert(Store::F, [
                    'envelope_id' => $envId, 'recipient_id' => $ids[$f['r']], 'type' => (string) $f['type'], 'page' => (int) $f['page'],
                    'x' => (string) $f['x'], 'y' => (string) $f['y'], 'w' => (string) $f['w'], 'h' => (string) $f['h'], 'required' => !empty($f['required']) ? 1 : 0,
                    'fkey' => isset($f['fkey']) ? (string) $f['fkey'] : null, 'options' => !empty($f['options']) ? json_encode($f['options'], JSON_UNESCAPED_UNICODE) : null,
                ]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            $this->files->delete($uid);
            throw $e;
        }
        $this->audit->log($envId, null, 'created', sprintf('Envelope created by %s from the template "%s" (%d page%s). SHA-256: %s',
            $user->getDisplayName() . ' (Nextcloud user ' . $user->getUID() . ')', $t['name'], (int) $t['page_count'], (int) $t['page_count'] === 1 ? '' : 's', $t['original_sha256']));
        return $this->store->envelope($envId);
    }

    /** @throws \DomainException */
    public function update(IUser $owner, array $t, string $name, array $groupIds): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) throw new \DomainException(L::t('Enter a template name (up to 200 characters).'));
        $allowed = array_column($this->shareableGroups($owner), 'id');
        $groupIds = array_values(array_unique(array_map('strval', $groupIds)));
        foreach ($groupIds as $g) {
            if (!in_array($g, $allowed, true)) throw new \DomainException(L::t('You can only share with groups you belong to.'));
        }
        $this->store->update(Store::T, (int) $t['id'], ['name' => $name, 'share_groups' => json_encode($groupIds), 'updated_at' => Util::now()]);
    }

    public function delete(array $t): void
    {
        $this->files->delete(self::folder($t));
        $this->store->deleteTemplate((int) $t['id']);
    }

    public function roles(array $t): array
    {
        $r = json_decode((string) $t['roles'], true);
        return is_array($r) ? array_values($r) : [];
    }

    private function fields(array $t): array
    {
        $f = json_decode((string) $t['fields'], true);
        return is_array($f) ? $f : [];
    }

    private function shareGroups(array $t): array
    {
        $g = json_decode((string) ($t['share_groups'] ?? ''), true);
        return is_array($g) ? array_values(array_filter($g, 'is_string')) : [];
    }

    private static function folder(array $t): string
    {
        return 'tpl-' . $t['uid'];
    }
}

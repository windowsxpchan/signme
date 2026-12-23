<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\BackgroundJob\BulkSend;
use OCA\SignMe\Db\Store;
use OCP\BackgroundJob\IJobList;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ICrypto;

/**
 * Bulk sending: one template goes to many people, and each person gets an envelope of
 * their own. One template role (the "bulk role") is filled from a list; every other role
 * has the same person in every copy. Envelopes are created and sent a few at a time, the
 * first ones straight away and the rest by a background job.
 */
class BulkService
{
    public const MAX_ROWS = 500;

    public function __construct(
        private Store $store,
        private TemplateService $templates,
        private EnvelopeService $envelopes,
        private AccessService $access,
        private IUserManager $users,
        private IGroupManager $groups,
        private ICrypto $crypto,
        private IJobList $jobs,
    ) {
    }

    /**
     * Reads a pasted or uploaded list: one person per line, "name, email" with an optional
     * third column for an access code. A header line is skipped. Separators: comma,
     * semicolon or tab.
     * @return array{rows: array[], errors: string[]}
     */
    public static function parseList(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? '';
        $rows = [];
        $errors = [];
        $seen = [];
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $sep = str_contains($line, "\t") ? "\t" : (substr_count($line, ';') > substr_count($line, ',') ? ';' : ',');
            $cols = array_map(fn($c) => trim($c, " \t\"'"), str_getcsv($line, $sep, '"', '\\'));
            if ($i === array_key_first(array_filter($lines, fn($l) => trim($l) !== '')) && !array_filter($cols, fn($c) => str_contains($c, '@'))
                && preg_grep('/^(e-?mail|name|nom|correo|mail)$/i', $cols)) {
                continue; // header line
            }
            // Accept "email" alone, "name, email" or "email, name".
            [$name, $email] = count($cols) === 1 ? ['', $cols[0]] : (str_contains($cols[0], '@') && !str_contains($cols[1], '@') ? [$cols[1], $cols[0]] : [$cols[0], $cols[1]]);
            $code = $cols[2] ?? '';
            $n = $i + 1;
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = L::t('Line %1$s: "%2$s" is not an email address.', [$n, mb_substr($email, 0, 80)]);
                continue;
            }
            if ($name === '') {
                $name = explode('@', $email)[0];
            }
            if (mb_strlen($name) > 255) {
                $errors[] = L::t('Line %s: the name is too long.', [$n]);
                continue;
            }
            if ($code !== '' && (mb_strlen($code) < 4 || mb_strlen($code) > 64)) {
                $errors[] = L::t('Line %s: an access code must be 4 to 64 characters.', [$n]);
                continue;
            }
            $key = strtolower($email);
            if (isset($seen[$key])) {
                $errors[] = L::t('Line %1$s: %2$s is already on the list.', [$n, $email]);
                continue;
            }
            $seen[$key] = true;
            $rows[] = ['name' => $name, 'email' => $email, 'accessCode' => $code];
        }
        return ['rows' => $rows, 'errors' => $errors];
    }

    /** Enabled members of a group the sender may use, as list rows (the sender is left out). */
    public function groupRows(IUser $me, string $gid): array
    {
        if (!in_array($gid, array_column($this->templates->shareableGroups($me), 'id'), true)) {
            throw new \DomainException(L::t('You can only send to groups you belong to.'));
        }
        $rows = [];
        foreach ($this->groups->get($gid)?->getUsers() ?? [] as $u) {
            if ($u->isEnabled() && $u->getUID() !== $me->getUID()) {
                $rows[] = ['userId' => $u->getUID(), 'name' => $u->getDisplayName(), 'email' => (string) ($u->getEMailAddress() ?? ''), 'accessCode' => ''];
            }
        }
        usort($rows, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $rows;
    }

    /** The Nextcloud user with this email address, when exactly one enabled account has it. */
    private function userByEmail(string $email): ?IUser
    {
        $found = array_values(array_filter($this->users->getByEmail($email), fn(IUser $u) => $u->isEnabled()));
        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Who fills one role: a Nextcloud user (matched by email when possible) or an outside person.
     * @throws \DomainException
     */
    private function person(array $p, bool $allowExternal, string $label): array
    {
        if (!empty($p['userId'])) {
            $u = $this->users->get((string) $p['userId']);
            if (!$u || !$u->isEnabled()) {
                throw new \DomainException(L::t('%s: that Nextcloud account does not exist or is disabled.', [$label]));
            }
            return ['userId' => $u->getUID(), 'name' => $u->getDisplayName(), 'email' => (string) ($u->getEMailAddress() ?? '')];
        }
        $email = trim((string) ($p['email'] ?? ''));
        $name = trim((string) ($p['name'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException(L::t('%s: enter a valid email address.', [$label]));
        }
        $u = $this->userByEmail($email);
        if ($u) {
            return ['userId' => $u->getUID(), 'name' => $u->getDisplayName(), 'email' => $email];
        }
        if (!$allowExternal) {
            throw new \DomainException(L::t('%s: your administrator only allows sending to Nextcloud users, and no account has this email address.', [$label]));
        }
        return ['name' => $name !== '' ? $name : explode('@', $email)[0], 'email' => $email];
    }

    /**
     * Creates a batch and sends the first envelopes.
     * @param array $rows   people for the bulk role: {name, email, accessCode?} or {userId}
     * @param array $others role name => {userId} | {name, email}, for roles without a saved person
     * @param array $opts   name?, protectPassword?
     * @throws \DomainException
     */
    public function create(IUser $me, array $t, string $role, array $rows, array $others, array $opts): array
    {
        $roles = $this->templates->roles($t);
        $names = array_map(fn($r) => (string) $r['role'], $roles);
        if (count($roles) === 0 || !in_array($role, $names, true)) {
            throw new \DomainException(L::t('Choose which role each person on the list signs as.'));
        }
        if (!$rows) {
            throw new \DomainException(L::t('Add at least one person to the list.'));
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new \DomainException(L::t('A bulk send can go to up to %s people. Split the list into smaller batches.', [self::MAX_ROWS]));
        }
        $allowExternal = $this->access->allowExternal();

        // The people for every other role, the same in each copy.
        $fixed = [];
        foreach ($roles as $r) {
            $rn = (string) $r['role'];
            if ($rn === $role) {
                if (!empty($r['inPerson'])) {
                    throw new \DomainException(L::t('The %s role signs in person, so it cannot be filled from a list.', [$rn]));
                }
                continue;
            }
            $given = $others[$rn] ?? null;
            if (is_array($given) && (!empty($given['userId']) || trim((string) ($given['email'] ?? '')) !== '')) {
                $fixed[$rn] = $this->person($given, $allowExternal, $rn);
            } elseif (!empty($r['userId']) || (!empty($r['email']) && $allowExternal)) {
                $fixed[$rn] = null; // the template's saved person is used
            } elseif (!empty($r['inPerson'])) {
                throw new \DomainException(L::t('The %s role signs in person. Bulk sends only work when every other role has a set person.', [$rn]));
            } else {
                throw new \DomainException(L::t('Choose who signs as %s.', [$rn]));
            }
        }

        // Check every row before creating anything, so a bad list sends nothing.
        $items = [];
        $errors = [];
        foreach (array_values($rows) as $i => $row) {
            try {
                $p = $this->person(is_array($row) ? $row : [], $allowExternal, L::t('Person %s', [$i + 1]));
            } catch (\DomainException $e) {
                $errors[] = $e->getMessage();
                continue;
            }
            $code = trim((string) ($row['accessCode'] ?? ''));
            if ($code !== '' && !empty($p['userId'])) {
                $code = ''; // Nextcloud users sign while logged in; access codes are for outside signers.
            }
            $items[] = $p + ['accessCode' => $code];
        }
        if ($errors) {
            throw new \DomainException(implode("\n", array_slice($errors, 0, 10)) . (count($errors) > 10 ? "\n" . L::t('…and %s more.', [count($errors) - 10]) : ''));
        }

        $protect = (int) $t['protect'] === 1;
        $password = (string) ($opts['protectPassword'] ?? '');
        if ($protect && (strlen($password) < 6 || strlen($password) > 127)) {
            throw new \DomainException(L::t('Choose a password for the signed PDF of 6 to 127 characters.'));
        }
        $name = trim((string) ($opts['name'] ?? ''));
        if ($name === '') {
            $name = $t['name'] . ' · ' . L::date(Util::now());
        }
        $settings = ['fixed' => $fixed, 'protectPassword' => $protect ? $this->crypto->encrypt($password) : null];

        $db = $this->store->db();
        $db->beginTransaction();
        try {
            $id = $this->store->insert(Store::B, [
                'uid' => Util::randomId(10),
                'owner_uid' => $me->getUID(),
                'template_id' => (int) $t['id'],
                'name' => mb_substr($name, 0, 200),
                'role' => $role,
                'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE),
                'status' => 'running',
                'total' => count($items),
                'created_at' => Util::now(),
            ]);
            foreach ($items as $it) {
                $this->store->insert(Store::BI, [
                    'batch_id' => $id,
                    'user_id' => $it['userId'] ?? null,
                    'name' => mb_substr($it['name'], 0, 255),
                    'email' => $it['email'] !== '' ? $it['email'] : null,
                    'access_code' => $it['accessCode'] !== '' ? $this->crypto->encrypt($it['accessCode']) : null,
                    'status' => 'queued',
                ]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        // Queue the background job first, so the batch still finishes if this request is cut off.
        $this->jobs->add(BulkSend::class, ['batch' => $id]);
        $this->process($this->store->batch($id), 15.0);
        return $this->store->batch($id);
    }

    /** Sends queued copies until the time budget runs out, then leaves the rest to the background job. */
    public function process(array $batch, float $seconds): void
    {
        $start = microtime(true);
        $owner = $this->users->get($batch['owner_uid']);
        $t = $batch['template_id'] !== null ? $this->store->template((int) $batch['template_id']) : null;
        $settings = json_decode((string) $batch['settings'], true) ?: [];
        foreach ($this->store->batchItems((int) $batch['id'], 'queued') as $item) {
            if (microtime(true) - $start > $seconds) {
                $this->jobs->add(BulkSend::class, ['batch' => (int) $batch['id']]);
                return;
            }
            // Claim the item, so the page and the background job never send it twice.
            if ($this->store->update(Store::BI, (int) $item['id'], ['status' => 'working'], ['queued']) !== 1) {
                continue;
            }
            try {
                if (!$owner || !$owner->isEnabled()) {
                    throw new \DomainException(L::t('The sender\'s account is no longer available.'));
                }
                if (!$t) {
                    throw new \DomainException(L::t('The template was deleted.'));
                }
                $envId = $this->sendOne($owner, $t, $batch, $settings, $item);
                $this->store->update(Store::BI, (int) $item['id'], ['status' => 'sent', 'envelope_id' => $envId, 'access_code' => null, 'error' => null]);
            } catch (\Throwable $e) {
                $msg = $e instanceof \DomainException ? $e->getMessage() : L::t('Something went wrong while sending this copy.');
                $this->store->update(Store::BI, (int) $item['id'], ['status' => 'failed', 'error' => mb_substr($msg, 0, 1000)]);
            }
        }
        $this->finishIfDone((int) $batch['id']);
    }

    private function finishIfDone(int $id): void
    {
        $open = array_filter($this->store->batchItems($id), fn($i) => in_array($i['status'], ['queued', 'working'], true));
        if (!$open) {
            $this->store->update(Store::B, $id, ['status' => 'done', 'finished_at' => Util::now()], ['running']);
        }
    }

    /** Creates and sends one copy. Returns the envelope id. @throws \DomainException */
    private function sendOne(IUser $owner, array $t, array $batch, array $settings, array $item): int
    {
        $env = $this->templates->createDraft($owner, $t, $this->access->allowExternal());
        try {
            $in = $this->envelopes->draftInput($env);
            $fixed = is_array($settings['fixed'] ?? null) ? $settings['fixed'] : [];
            foreach ($in['recipients'] as &$r) {
                $base = ['key' => $r['key'], 'order' => $r['order'], 'role' => $r['role'], 'inPerson' => $r['inPerson']];
                if ($r['role'] === $batch['role']) {
                    $code = $item['access_code'] ? $this->crypto->decrypt((string) $item['access_code']) : '';
                    $r = $base + ($item['user_id'] ? ['userId' => (string) $item['user_id']] : ['name' => (string) $item['name'], 'email' => (string) $item['email']])
                        + ($code !== '' ? ['useCode' => true, 'accessCode' => $code] : []);
                } elseif (is_array($fixed[$r['role']] ?? null)) {
                    $p = $fixed[$r['role']];
                    $r = $base + (!empty($p['userId']) ? ['userId' => (string) $p['userId']] : ['name' => (string) $p['name'], 'email' => (string) $p['email']]);
                }
            }
            unset($r);
            if (!empty($settings['protectPassword'])) {
                $in['protect'] = true;
                $in['protectPassword'] = $this->crypto->decrypt((string) $settings['protectPassword']);
            }
            $this->envelopes->savePrepare($env, $in, $this->access->allowExternal());
            $this->store->update(Store::E, (int) $env['id'], ['batch_id' => (int) $batch['id']]);
            $this->envelopes->send($this->store->envelope((int) $env['id']));
        } catch (\Throwable $e) {
            $draft = $this->store->envelope((int) $env['id']);
            if ($draft && $draft['status'] === 'draft') {
                $this->envelopes->deleteDraft($draft);
            }
            throw $e;
        }
        return (int) $env['id'];
    }

    /** Puts failed copies back in the queue and sends them again. */
    public function retryFailed(array $batch): void
    {
        foreach ($this->store->batchItems((int) $batch['id'], 'failed') as $item) {
            $this->store->update(Store::BI, (int) $item['id'], ['status' => 'queued', 'error' => null], ['failed']);
        }
        $this->store->update(Store::B, (int) $batch['id'], ['status' => 'running', 'finished_at' => null]);
        $this->jobs->add(BulkSend::class, ['batch' => (int) $batch['id']]);
        $this->process($this->store->batch((int) $batch['id']), 15.0);
    }

    /** Reminds everyone whose turn it is in the batch's open envelopes. Returns how many were reminded. */
    public function remindAll(array $batch): int
    {
        $n = 0;
        foreach ($this->store->batchEnvelopes((int) $batch['id']) as $env) {
            if ($env['status'] !== 'sent') continue;
            foreach ($this->store->recipients((int) $env['id']) as $r) {
                // The sender is not reminded about their own bulk send.
                if ($this->envelopes->isActive($env, $r) && empty($r['in_person']) && ($r['user_id'] ?? null) !== $batch['owner_uid']) {
                    $this->envelopes->invite($env, $r, true);
                    $n++;
                }
            }
        }
        return $n;
    }

    /** Voids every envelope of the batch that is still waiting. Returns how many were voided. */
    public function voidAll(array $batch, string $reason, string $by): int
    {
        $n = 0;
        foreach ($this->store->batchEnvelopes((int) $batch['id']) as $env) {
            if ($env['status'] === 'sent') {
                try {
                    $this->envelopes->void($env, $reason, $by);
                    $n++;
                } catch (\DomainException) {
                }
            }
        }
        // Copies not sent yet will not be sent.
        foreach ($this->store->batchItems((int) $batch['id'], 'queued') as $item) {
            $this->store->update(Store::BI, (int) $item['id'], ['status' => 'failed', 'error' => L::t('Cancelled before it was sent.')], ['queued']);
        }
        $this->finishIfDone((int) $batch['id']);
        return $n;
    }

    /** Progress of a batch: copies by sending state and envelopes by status. */
    public function stats(array $batch): array
    {
        $items = $this->store->batchItems((int) $batch['id']);
        $envs = [];
        foreach ($this->store->batchEnvelopes((int) $batch['id']) as $e) {
            $envs[(int) $e['id']] = $e;
        }
        $out = ['total' => count($items), 'queued' => 0, 'failed' => 0, 'sent' => 0, 'completed' => 0, 'waiting' => 0, 'declined' => 0, 'voided' => 0, 'expired' => 0];
        foreach ($items as $i) {
            if (in_array($i['status'], ['queued', 'working'], true)) {
                $out['queued']++;
            } elseif ($i['status'] === 'failed') {
                $out['failed']++;
            } else {
                $out['sent']++;
                $st = $envs[(int) $i['envelope_id']]['status'] ?? 'voided';
                $out[$st === 'sent' ? 'waiting' : $st] = ($out[$st === 'sent' ? 'waiting' : $st] ?? 0) + 1;
            }
        }
        return $out;
    }

    /** One row per person with where their copy stands. */
    public function rows(array $batch): array
    {
        $envs = [];
        foreach ($this->store->batchEnvelopes((int) $batch['id']) as $e) {
            $envs[(int) $e['id']] = $e;
        }
        $recips = $this->store->recipientsOf(array_keys($envs));
        $out = [];
        foreach ($this->store->batchItems((int) $batch['id']) as $i) {
            $env = $i['envelope_id'] !== null ? ($envs[(int) $i['envelope_id']] ?? null) : null;
            $me = null;
            foreach ($recips[(int) ($i['envelope_id'] ?? 0)] ?? [] as $r) {
                if ($r['role'] === $batch['role']) {
                    $me = $r;
                }
            }
            $out[] = [
                'name' => (string) $i['name'],
                'email' => (string) $i['email'],
                'userId' => $i['user_id'],
                'state' => $i['status'] === 'working' ? 'queued' : $i['status'],
                'error' => $i['error'],
                'envelope' => $env,
                'signedAt' => $me['signed_at'] ?? null,
                'viewedAt' => $me['viewed_at'] ?? null,
            ];
        }
        return $out;
    }

    /** The batch, if $user owns it or oversees everyone's envelopes. */
    public function viewable(IUser $user, string $uid): ?array
    {
        $b = $this->store->batchByUid($uid);
        if (!$b) return null;
        return $b['owner_uid'] === $user->getUID() || $this->access->canOversee($user) ? $b : null;
    }

    public function owned(IUser $user, string $uid): ?array
    {
        $b = $this->store->batchByUid($uid);
        return $b && $b['owner_uid'] === $user->getUID() ? $b : null;
    }
}

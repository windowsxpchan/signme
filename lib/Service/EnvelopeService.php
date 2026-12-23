<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Pdf\PdfException;
use OCA\SignMe\Pdf\PdfPasswordException;
use OCA\SignMe\Pdf\PdfReader;
use OCA\SignMe\Pdf\PdfWriter;
use OCP\Security\ICrypto;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** Envelope lifecycle: create → prepare → send → route to recipients → complete → seal. */
class EnvelopeService
{
    public const FIELD_TYPES = ['signature', 'initials', 'date', 'name', 'text', 'checkbox', 'dropdown', 'radio', 'attachment'];
    /** Fields whose value another field can depend on. */
    public const TRIGGER_TYPES = ['checkbox', 'radio', 'dropdown'];
    public const MAX_ATTACHMENT = 10 * 1024 * 1024;
    public const MAX_ACCESS_FAILURES = 10;
    public const MAX_PAGES = 500;

    public function __construct(
        private Store $store,
        private AuditService $audit,
        private FileService $files,
        private NotifyService $notify,
        private Finalizer $finalizer,
        private IUserManager $users,
        private LoggerInterface $logger,
        private ICrypto $crypto,
        private AccessService $access,
        private WebhookService $webhooks,
        private Serializer $serializer,
    ) {
    }

    /** Parsed field options: label, choices (dropdown), group/value (radio), cond {field, equals}. */
    public static function options(array $f): array
    {
        $o = json_decode((string) ($f['options'] ?? ''), true);
        return is_array($o) ? $o : [];
    }

    /** Attachment metadata stored as a field's value, or null. */
    public static function attachment(array $f): ?array
    {
        if ($f['type'] !== 'attachment' || empty($f['value'])) {
            return null;
        }
        $a = json_decode((string) $f['value'], true);
        return is_array($a) && isset($a['name'], $a['sha256']) ? $a : null;
    }

    public static function attachmentBlob(int $fieldId): string
    {
        return 'att-' . $fieldId;
    }

    // ------------------------------------------------------------- lookups

    public function recipients(int $envId): array
    {
        return $this->store->recipients($envId);
    }

    /** @return array{uid:string,name:string,email:string} */
    public function owner(array $env): array
    {
        $uid = (string) $env['owner_uid'];
        return ['uid' => $uid, 'name' => $this->notify->displayName($uid), 'email' => $this->notify->emailOf($uid)];
    }

    /** "Name <email>" plus the Nextcloud account, for audit lines. */
    public static function who(array $r): string
    {
        $s = (string) $r['name'];
        if (!empty($r['email'])) {
            $s .= " <{$r['email']}>";
        }
        if (!empty($r['user_id'])) {
            $s .= " (Nextcloud user {$r['user_id']})";
        }
        return $s;
    }

    // ------------------------------------------------------------- create

    /**
     * @param string|null $password opens a password-protected PDF; it is used once and never stored
     * @throws \DomainException with a message for the user
     * @throws PasswordRequiredException when the PDF is protected and $password does not open it
     */
    public function create(IUser $owner, string $bytes, string $fileName, ?int $sourceFileId, ?string $password = null): array
    {
        if ($bytes === '' || strlen($bytes) > FileService::MAX_BYTES) {
            throw new \DomainException(L::t('Choose a PDF up to 25 MB.'));
        }
        if (!str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-') && !str_contains(substr($bytes, 0, 1024), '%PDF-')) {
            throw new \DomainException(L::t('That file is not a PDF.'));
        }
        $upload = $bytes;
        $unlocked = null;
        try {
            $reader = new PdfReader($bytes, $password);
            if ($reader->isEncrypted()) {
                // Work on an unlocked copy: signers' browsers and the stamper need plain PDF.
                $unlocked = $password !== null && $password !== '' && !$this->opensWithoutPassword($bytes) ? 'password' : 'restrictions';
                $bytes = PdfWriter::rewrite($reader);
                $reader = new PdfReader($bytes);
            }
            $pages = count($reader->pages());
        } catch (PdfPasswordException $e) {
            throw new PasswordRequiredException($e->passwordGiven);
        } catch (PdfException $e) {
            throw new \DomainException(L::t('This PDF could not be processed: %s', [$e->getMessage()]));
        }
        if ($pages < 1 || $pages > self::MAX_PAGES) {
            throw new \DomainException(L::t('That PDF has too many pages.'));
        }
        $title = trim(preg_replace('/\.pdf$/i', '', $fileName) ?? '') ?: 'Document';
        $uid = Util::randomId(10);
        $this->files->put($uid, 'original', $bytes);
        $id = $this->store->insert(Store::E, [
            'uid' => $uid,
            'owner_uid' => $owner->getUID(),
            'title' => mb_substr($title, 0, 200),
            'message' => '',
            'status' => 'draft',
            'sequential' => 0,
            'remind_days' => $this->access->defaultRemindDays(),
            'expire_days' => $this->access->defaultExpireDays(),
            'original_name' => mb_substr($fileName, 0, 250),
            'original_sha256' => hash('sha256', $bytes),
            'upload_sha256' => $unlocked !== null ? hash('sha256', $upload) : null,
            'page_count' => $pages,
            'source_file_id' => $sourceFileId,
            'created_at' => Util::now(),
        ]);
        $this->audit->log($id, null, 'created', sprintf('Envelope created by %s from "%s" (%d page%s). SHA-256: %s',
            $owner->getDisplayName() . ' (Nextcloud user ' . $owner->getUID() . ')', $fileName, $pages, $pages === 1 ? '' : 's', hash('sha256', $upload)));
        if ($unlocked !== null) {
            $this->audit->log($id, null, 'unlocked', ($unlocked === 'password'
                ? 'The uploaded PDF was password-protected. The sender entered its password (which is not stored) and SignMe made an unlocked working copy.'
                : 'The uploaded PDF had editing restrictions. SignMe made an unrestricted working copy so it can be signed.')
                . ' Working copy SHA-256: ' . hash('sha256', $bytes));
        }
        return $this->store->envelope($id);
    }

    private function opensWithoutPassword(string $bytes): bool
    {
        try {
            new PdfReader($bytes);
            return true;
        } catch (PdfException) {
            return false;
        }
    }

    /** The password that protects the finished PDF, or null when it is not protected. */
    public function outputPassword(array $env): ?string
    {
        if (empty($env['output_password'])) return null;
        return $this->crypto->decrypt((string) $env['output_password']);
    }

    /**
     * Replaces the draft's recipients and fields.
     * Recipients are either {userId} (a Nextcloud account) or {name, email} (an outside person).
     *
     * @throws \DomainException
     */
    public function savePrepare(array $env, array $in, bool $allowExternal): void
    {
        if ($env['status'] !== 'draft') {
            throw new \DomainException(L::t('This envelope was already sent.'));
        }
        $title = trim((string) ($in['title'] ?? $env['title']));
        $message = trim((string) ($in['message'] ?? ''));
        $recipients = is_array($in['recipients'] ?? null) ? $in['recipients'] : [];
        $fields = is_array($in['fields'] ?? null) ? $in['fields'] : [];

        if ($title === '' || mb_strlen($title) > 200) {
            throw new \DomainException(L::t('Enter a document title (up to 200 characters).'));
        }
        if (mb_strlen($message) > 2000) {
            throw new \DomainException(L::t('The message is too long.'));
        }
        // Password protection of the signed PDF: keep the stored password when none is retyped.
        $protect = !empty($in['protect']);
        $newPassword = (string) ($in['protectPassword'] ?? '');
        $outputPassword = $env['output_password'] ?? null;
        if (!$protect) {
            $outputPassword = null;
        } elseif ($newPassword !== '') {
            if (strlen($newPassword) < 6 || strlen($newPassword) > 127) {
                throw new \DomainException(L::t('Choose a password for the signed PDF of 6 to 127 characters.'));
            }
            $outputPassword = $this->crypto->encrypt($newPassword);
        } elseif (empty($outputPassword)) {
            throw new \DomainException(L::t('Enter a password for the signed PDF, or turn off password protection.'));
        }
        $remindDays = (int) ($in['remindDays'] ?? $env['remind_days'] ?? 0);
        $expireDays = (int) ($in['expireDays'] ?? $env['expire_days'] ?? 0);
        if (!in_array($remindDays, ReminderService::REMIND_CHOICES, true) || !in_array($expireDays, ReminderService::EXPIRE_CHOICES, true)) {
            throw new \DomainException(L::t('Choose a reminder schedule and expiry from the lists.'));
        }
        if (count($recipients) > 50) {
            throw new \DomainException(L::t('Up to 50 recipients are supported.'));
        }
        if (count($fields) > 2000) {
            throw new \DomainException(L::t('Too many fields.'));
        }

        $old = [];
        foreach ($this->recipients((int) $env['id']) as $o) {
            $old['r' . $o['id']] = $o;
        }
        $rows = [];
        $seen = [];
        foreach ($recipients as $i => $r) {
            $key = (string) ($r['key'] ?? '');
            $userId = trim((string) ($r['userId'] ?? ''));
            $role = trim((string) ($r['role'] ?? ''));
            $inPerson = $userId === '' && !empty($r['inPerson']);
            if (mb_strlen($role) > 120) {
                throw new \DomainException(L::t('Role names can be up to 120 characters.'));
            }
            if ($userId === '' && $role !== '' && trim((string) ($r['name'] ?? '')) === '' && trim((string) ($r['email'] ?? '')) === '') {
                // A role nobody has been chosen for yet (e.g. from a template): fine in a draft, not when sending.
                $rows[$key] = ['user_id' => null, 'name' => '', 'email' => '', 'role' => $role, 'in_person' => $inPerson ? 1 : 0, 'access_code' => null,
                    'routing_order' => max(1, min(99, (int) ($r['order'] ?? 1)))];
                continue;
            }
            if ($userId !== '') {
                $u = $this->users->get($userId);
                if (!$u || !$u->isEnabled()) {
                    throw new \DomainException(L::t('Recipient %s is not an active Nextcloud user.', [$i + 1]));
                }
                $name = $u->getDisplayName();
                $email = (string) ($u->getEMailAddress() ?? '');
                $dedupe = 'u:' . $u->getUID();
                $userId = $u->getUID();
            } else {
                if (!$allowExternal) {
                    throw new \DomainException(L::t('Your administrator only allows Nextcloud users as recipients.'));
                }
                $name = trim((string) ($r['name'] ?? ''));
                $email = trim((string) ($r['email'] ?? ''));
                if ($name === '' || mb_strlen($name) > 120) {
                    throw new \DomainException(L::t('Recipient %s needs a name.', [$i + 1]));
                }
                // In-person signers sign on the sender's device, so their email (for a copy) is optional.
                if (($email !== '' || !$inPerson) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new \DomainException(L::t('Enter a valid email for %s.', [$name]));
                }
                $dedupe = $email !== '' ? 'e:' . strtolower($email) : 'p:' . mb_strtolower($name);
                $userId = null;
            }
            $accessCode = null;
            if ($userId === null && !$inPerson && !empty($r['useCode'])) {
                $code = (string) ($r['accessCode'] ?? '');
                if ($code !== '') {
                    $accessCode = self::hashAccessCode($code);
                } elseif (!empty($old[$key]['access_code'])) {
                    $accessCode = $old[$key]['access_code'];
                } else {
                    throw new \DomainException(L::t('Enter an access code for %s, or turn the access code off.', [$name]));
                }
            }
            if (isset($seen[$dedupe])) {
                throw new \DomainException(L::t('%s is listed twice.', [$name]));
            }
            $seen[$dedupe] = true;
            $rows[$key] = [
                'user_id' => $userId,
                'name' => $name,
                'email' => $email,
                'role' => $role !== '' ? $role : null,
                'routing_order' => max(1, min(99, (int) ($r['order'] ?? 1))),
                'in_person' => $inPerson ? 1 : 0,
                'access_code' => $accessCode,
            ];
        }

        $clean = [];
        $fkeys = [];
        foreach ($fields as $f) {
            $type = (string) ($f['type'] ?? '');
            $page = (int) ($f['page'] ?? -1);
            $rk = (string) ($f['recipientKey'] ?? '');
            if (!in_array($type, self::FIELD_TYPES, true) || $page < 0 || $page >= (int) $env['page_count'] || !isset($rows[$rk])) {
                throw new \DomainException(L::t('A field is invalid. Reload the page and try again.'));
            }
            $w = max(0.005, min(1.0, (float) ($f['w'] ?? 0)));
            $h = max(0.005, min(1.0, (float) ($f['h'] ?? 0)));
            $fkey = (string) ($f['fkey'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $fkey) || isset($fkeys[$fkey])) {
                do {
                    $fkey = Util::randomId(6);
                } while (isset($fkeys[$fkey]));
            }
            $fkeys[$fkey] = true;
            $clean[] = [
                'rk' => $rk, 'type' => $type, 'page' => $page,
                'x' => max(0.0, min(1.0 - $w, (float) ($f['x'] ?? 0))),
                'y' => max(0.0, min(1.0 - $h, (float) ($f['y'] ?? 0))),
                'w' => $w, 'h' => $h,
                'required' => $type === 'date' ? 1 : (!empty($f['required']) ? 1 : 0),
                'fkey' => $fkey,
                'options' => self::cleanOptions($type, is_array($f['options'] ?? null) ? $f['options'] : []),
            ];
        }
        $clean = self::checkFieldRules($clean);

        $db = $this->store->db();
        $db->beginTransaction();
        try {
            $this->store->deleteRecipientsAndFields((int) $env['id']);
            $map = [];
            foreach ($rows as $key => $r) {
                $map[$key] = $this->store->insert(Store::R, $r + ['envelope_id' => (int) $env['id'], 'status' => 'created']);
            }
            foreach ($clean as $f) {
                $this->store->insert(Store::F, [
                    'envelope_id' => (int) $env['id'], 'recipient_id' => $map[$f['rk']], 'type' => $f['type'], 'page' => $f['page'],
                    'x' => (string) $f['x'], 'y' => (string) $f['y'], 'w' => (string) $f['w'], 'h' => (string) $f['h'], 'required' => $f['required'],
                    'fkey' => $f['fkey'], 'options' => $f['options'] ? json_encode($f['options'], JSON_UNESCAPED_UNICODE) : null,
                ]);
            }
            $this->store->update(Store::E, (int) $env['id'], [
                'title' => $title, 'message' => $message, 'sequential' => !empty($in['sequential']) ? 1 : 0,
                'allow_reassign' => array_key_exists('allowReassign', $in) ? (!empty($in['allowReassign']) ? 1 : 0) : (int) ($env['allow_reassign'] ?? 1),
                'output_password' => $outputPassword,
                'remind_days' => $remindDays, 'expire_days' => $expireDays,
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** @throws \DomainException */
    private static function cleanOptions(string $type, array $o): array
    {
        $out = [];
        $label = trim(preg_replace('/\s+/u', ' ', (string) ($o['label'] ?? '')) ?? '');
        if ($label !== '' && !in_array($type, ['signature', 'initials', 'date'], true)) {
            $out['label'] = mb_substr($label, 0, 100);
        }
        if ($type === 'dropdown') {
            $choices = [];
            foreach (is_array($o['choices'] ?? null) ? $o['choices'] : [] as $c) {
                $c = trim(preg_replace('/\s+/u', ' ', (string) $c) ?? '');
                if ($c !== '' && !in_array($c, $choices, true)) {
                    $choices[] = mb_substr($c, 0, 100);
                }
            }
            if (!$choices || count($choices) > 50) {
                throw new \DomainException(L::t('Give each dropdown 1 to 50 choices.'));
            }
            $out['choices'] = $choices;
        }
        if ($type === 'radio') {
            $group = trim((string) ($o['group'] ?? ''));
            $value = trim(preg_replace('/\s+/u', ' ', (string) ($o['value'] ?? '')) ?? '');
            if ($group === '' || mb_strlen($group) > 40 || $value === '' || mb_strlen($value) > 100) {
                throw new \DomainException(L::t('Give each option button a group and a value.'));
            }
            $out['group'] = $group;
            $out['value'] = $value;
        }
        $cond = $o['cond'] ?? null;
        if (is_array($cond) && (string) ($cond['field'] ?? '') !== '') {
            if (in_array($type, ['signature', 'date'], true)) {
                throw new \DomainException(L::t('Signature and date fields can\'t be conditional.'));
            }
            $out['cond'] = ['field' => (string) $cond['field'], 'equals' => mb_substr((string) ($cond['equals'] ?? ''), 0, 100)];
        }
        return $out;
    }

    /**
     * Option-button groups and conditions: each group has distinct values and one "required"
     * setting; a condition points at another field of the same recipient that can be
     * a trigger (checkbox, option group, dropdown) and is not conditional itself.
     * @throws \DomainException
     */
    private static function checkFieldRules(array $clean): array
    {
        $groups = [];
        foreach ($clean as $i => $f) {
            if ($f['type'] === 'radio') {
                $g = $f['rk'] . "\x1f" . $f['options']['group'];
                if (isset($groups[$g]['values'][$f['options']['value']])) {
                    throw new \DomainException(L::t('Each option in the group "%s" needs a different value.', [$f['options']['group']]));
                }
                $groups[$g]['values'][$f['options']['value']] = true;
                $groups[$g]['members'][] = $i;
                $groups[$g]['required'] = ($groups[$g]['required'] ?? 0) || $f['required'];
            }
        }
        foreach ($groups as $g) {
            if (count($g['members']) < 2) {
                throw new \DomainException(L::t('An option group needs at least two option buttons.'));
            }
            foreach ($g['members'] as $i) {
                $clean[$i]['required'] = $g['required'] ? 1 : 0;
            }
        }
        $byKey = [];
        foreach ($clean as $f) {
            $byKey[$f['fkey']] = $f;
        }
        foreach ($clean as $f) {
            $cond = $f['options']['cond'] ?? null;
            if (!$cond) {
                continue;
            }
            $t = $byKey[$cond['field']] ?? null;
            if (!$t || $t['fkey'] === $f['fkey'] || $t['rk'] !== $f['rk'] || !in_array($t['type'], self::TRIGGER_TYPES, true) || isset($t['options']['cond'])) {
                throw new \DomainException(L::t('A field\'s condition must use a checkbox, option group or dropdown of the same recipient that is not conditional itself.'));
            }
            $ok = match ($t['type']) {
                'checkbox' => in_array($cond['equals'], ['checked', 'unchecked'], true),
                'dropdown' => in_array($cond['equals'], $t['options']['choices'], true),
                'radio' => isset($groups[$t['rk'] . "\x1f" . $t['options']['group']]['values'][$cond['equals']]),
            };
            if (!$ok) {
                throw new \DomainException(L::t('A field\'s condition refers to a choice that does not exist.'));
            }
        }
        return $clean;
    }

    /**
     * What each trigger field currently says: "checked"/"unchecked" for checkboxes, the chosen
     * value for dropdowns and option groups (each member of a group reports the group's choice).
     */
    public static function triggerStates(array $fields, callable $valueOf): array
    {
        $state = [];
        $pick = [];
        foreach ($fields as $f) {
            $o = self::options($f);
            $v = $valueOf($f);
            if ($f['type'] === 'checkbox') {
                $state[$f['fkey']] = $v === '1' ? 'checked' : 'unchecked';
            } elseif ($f['type'] === 'dropdown') {
                $state[$f['fkey']] = is_string($v) && in_array($v, $o['choices'] ?? [], true) ? $v : '';
            } elseif ($f['type'] === 'radio' && $v === '1') {
                $pick[$o['group'] ?? ''] = $o['value'] ?? '';
            }
        }
        foreach ($fields as $f) {
            if ($f['type'] === 'radio') {
                $state[$f['fkey']] = $pick[self::options($f)['group'] ?? ''] ?? '';
            }
        }
        return $state;
    }

    public static function isVisible(array $f, array $state): bool
    {
        $cond = self::options($f)['cond'] ?? null;
        return !$cond || ($state[$cond['field']] ?? '') === $cond['equals'];
    }

    // --------------------------------------------------------------- send

    /** The current draft in the shape savePrepare() takes. */
    public function draftInput(array $env): array
    {
        $recips = $this->store->recipients((int) $env['id']);
        return [
            'title' => (string) $env['title'],
            'message' => (string) $env['message'],
            'sequential' => (bool) $env['sequential'],
            'allowReassign' => !empty($env['allow_reassign']),
            'remindDays' => (int) $env['remind_days'],
            'expireDays' => (int) $env['expire_days'],
            'protect' => !empty($env['output_password']),
            'protectPassword' => '',
            'recipients' => array_map(fn($r) => ['key' => 'r' . $r['id'], 'order' => (int) $r['routing_order'], 'role' => (string) $r['role'], 'inPerson' => !empty($r['in_person'])]
                + ($r['user_id'] ? ['userId' => $r['user_id']] : ['name' => (string) $r['name'], 'email' => (string) $r['email']]), $recips),
            'fields' => array_map(fn($f) => [
                'recipientKey' => 'r' . $f['recipient_id'], 'type' => $f['type'], 'page' => (int) $f['page'],
                'x' => (float) $f['x'], 'y' => (float) $f['y'], 'w' => (float) $f['w'], 'h' => (float) $f['h'], 'required' => (bool) $f['required'],
                'fkey' => $f['fkey'], 'options' => self::options($f),
            ], $this->store->fields((int) $env['id'])),
        ];
    }

    /** @throws \DomainException */
    public function send(array $env): void
    {
        $recips = $this->recipients((int) $env['id']);
        if (!$recips) {
            throw new \DomainException(L::t('Add at least one recipient before sending.'));
        }
        foreach ($recips as $r) {
            if (empty($r['user_id']) && ($r['name'] === '' || ($r['email'] === '' && empty($r['in_person'])))) {
                throw new \DomainException($r['role'] ? L::t('Choose who signs as %s.', [$r['role']]) : L::t('Choose who signs for each recipient.'));
            }
        }
        $fields = $this->store->fields((int) $env['id']);
        foreach ($recips as $r) {
            $has = array_filter($fields, fn($f) => (int) $f['recipient_id'] === (int) $r['id'] && $f['type'] === 'signature');
            if (!$has) {
                throw new \DomainException(L::t('Place at least one signature field for %s.', [$r['name']]));
            }
        }
        $expiresAt = (int) $env['expire_days'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', time() + (int) $env['expire_days'] * 86400) : null;
        if ($this->store->update(Store::E, (int) $env['id'], ['status' => 'sent', 'sent_at' => Util::now(), 'expires_at' => $expiresAt], ['draft']) !== 1) {
            throw new \DomainException(L::t('This envelope has already been sent.'));
        }
        $names = implode(', ', array_map([self::class, 'who'], $recips));
        $this->audit->log((int) $env['id'], null, 'sent', 'Sent for signature to ' . $names . ($env['sequential'] ? ' (in signing order)' : '')
            . (!empty($env['output_password']) ? '. The signed PDF will be password-protected.' : '')
            . ((int) $env['remind_days'] > 0 ? '. Automatic reminders: ' . strtolower(ReminderService::remindLabel((int) $env['remind_days'])) . '.' : '')
            . ($expiresAt !== null ? ' Expires ' . Util::fmtTime($expiresAt) . '.' : ''));
        $env = $this->store->envelope((int) $env['id']);
        $this->notify->activity($env['owner_uid'], $env['owner_uid'], 'envelope_sent', ['title' => $env['title'], 'count' => count($recips)], $env);
        $this->webhooks->dispatch($env, 'envelope.sent');
        $this->routeNext((int) $env['id']);
    }

    /** Invites whoever's turn it is now. */
    public function routeNext(int $envId): void
    {
        $env = $this->store->envelope($envId);
        if (!$env || $env['status'] !== 'sent') {
            return;
        }
        $open = array_filter($this->recipients($envId), fn($r) => $r['status'] !== 'signed');
        if (!$open) {
            return;
        }
        if ($env['sequential']) {
            $turn = min(array_map(fn($r) => (int) $r['routing_order'], $open));
            $open = array_filter($open, fn($r) => (int) $r['routing_order'] === $turn);
        }
        foreach ($open as $r) {
            if ($r['status'] === 'created') {
                !empty($r['in_person']) ? $this->readyInPerson($env, $r) : $this->invite($env, $r, false);
            }
        }
    }

    /** An in-person signer's turn: nothing is sent to them; the sender hosts the signing. */
    private function readyInPerson(array $env, array $r): void
    {
        if ($this->store->update(Store::R, (int) $r['id'], ['status' => 'sent', 'sent_at' => Util::now()], ['created']) !== 1) {
            return;
        }
        $owner = $this->owner($env);
        $this->audit->log((int) $env['id'], (int) $r['id'], 'in_person_ready', 'Ready for ' . self::who($r) . " to sign in person, hosted by {$owner['name']}.");
        $this->notify->notify($owner['uid'], 'host_turn', 'signme_request', (string) $r['id'], ['title' => $env['title'], 'uid' => $env['uid'], 'name' => $r['name'], 'rid' => (int) $r['id']]);
        $link = $this->notify->url('sign.hostPage', ['uid' => $env['uid'], 'rid' => (int) $r['id']]);
        L::in(L::langOf($owner['uid']), fn() => $this->notify->tryMail($owner['email'], $owner['name'], L::t('Ready to sign in person: %s', [$env['title']]),
            L::t('It is %1$s\'s turn to sign "%2$s". Open the signing page on your device and hand it to them.', [$r['name'], $env['title']]), $link, L::t('Start in-person signing')));
    }

    public static function hashAccessCode(string $code): string
    {
        $code = trim($code);
        if (mb_strlen($code) < 4 || mb_strlen($code) > 64) {
            throw new \DomainException(L::t('Access codes need 4 to 64 characters.'));
        }
        return password_hash($code, PASSWORD_DEFAULT);
    }

    /**
     * Checks an outside signer's access code. After too many wrong tries the link is locked
     * until the sender changes the recipient or their code.
     * @return bool|null true when right, false when wrong, null when locked
     */
    public function checkAccessCode(array $env, array $r, string $code): ?bool
    {
        if ((int) $r['access_failures'] >= self::MAX_ACCESS_FAILURES) {
            return null;
        }
        if (password_verify(trim($code), (string) $r['access_code'])) {
            if ((int) $r['access_failures'] > 0) {
                $this->store->update(Store::R, (int) $r['id'], ['access_failures' => 0]);
            }
            $this->audit->log((int) $env['id'], (int) $r['id'], 'access_code_ok', self::who($r) . ' entered the correct access code.');
            return true;
        }
        $fails = (int) $r['access_failures'] + 1;
        $this->store->update(Store::R, (int) $r['id'], ['access_failures' => $fails]);
        if ($fails >= self::MAX_ACCESS_FAILURES) {
            $this->audit->log((int) $env['id'], (int) $r['id'], 'access_locked', 'Signing link for ' . self::who($r) . " locked after $fails wrong access codes.");
            $owner = $this->owner($env);
            L::in(L::langOf($owner['uid']), fn() => $this->notify->tryMail($owner['email'], $owner['name'], L::t('Signing link locked: %s', [$env['title']]),
                L::t('Someone entered a wrong access code %1$s times on the signing link for %2$s, so the link is locked. If this was them, open the envelope, choose "Change" next to their name and set a new access code.', [$fails, $r['name']]),
                $this->notify->url('page.show', ['uid' => $env['uid']]), L::t('View envelope')));
            return null;
        }
        return false;
    }

    /**
     * Nextcloud users get a notification, an activity entry and an email that all lead to
     * their signing page (sign-in required). Outside people get a fresh private link by email,
     * which invalidates any previous link.
     */
    public function invite(array $env, array $r, bool $reminder, bool $auto = false): void
    {
        if (!empty($r['in_person'])) {
            return; // signed on the sender's device: nothing to send
        }
        if ((int) ($r['access_failures'] ?? 0) >= self::MAX_ACCESS_FAILURES) {
            return; // locked link: the sender sets a new access code with "Change", which invites again
        }
        $owner = $this->owner($env);
        $data = ['sent_at' => Util::now()];
        if ($reminder) {
            $data['reminders_sent'] = (int) ($r['reminders_sent'] ?? 0) + 1;
        }
        if ($r['status'] === 'created') {
            $data['status'] = 'sent';
        }
        $token = null;
        if (empty($r['user_id'])) {
            $token = Util::randomId(24);
            $data['token_hash'] = hash('sha256', $token);
        }
        $this->store->update(Store::R, (int) $r['id'], $data);

        $link = $token !== null
            ? $this->notify->url('sign.publicPage', ['token' => $token])
            : $this->notify->url('sign.userPage', ['rid' => (int) $r['id']]);
        // Nextcloud users get their own language; outside signers get the sender's.
        $compose = fn() => [
            $reminder ? L::t('Reminder: please sign "%s"', [$env['title']]) : L::t('Please sign "%s"', [$env['title']]),
            ($reminder ? L::t('Reminder:') . ' ' : '')
            . L::t('%1$s sent you a document to review and sign: "%2$s".', [$owner['name'] . ($owner['email'] ? " ({$owner['email']})" : ''), $env['title']])
            . ($env['message'] !== '' && $env['message'] !== null ? "\n\n" . L::t('Message from %s:', [$owner['name']]) . "\n{$env['message']}" : '')
            . (!empty($env['expires_at']) ? "\n\n" . L::t('This request expires on %s.', [L::time($env['expires_at'])]) : '')
            . "\n\n" . ($token !== null ? L::t('This link is personal to you. Do not forward it.') : L::t('You will be asked to sign in to Nextcloud.'))
            . (!empty($r['access_code']) ? ' ' . L::t('You will also need the access code that %s gave you.', [$owner['name']]) : ''),
            L::t('Review and sign'),
        ];
        $lang = L::langOf(!empty($r['user_id']) ? $r['user_id'] : $owner['uid']);
        [$subject, $text, $button] = L::in($lang, $compose);
        $remindWhat = $auto ? 'Automatic reminder sent to ' : 'Reminder sent to ';

        if (!empty($r['user_id'])) {
            $params = ['title' => $env['title'], 'sender' => $owner['uid'], 'rid' => (int) $r['id']];
            if ($reminder) {
                $this->notify->dismiss('signme_request', (string) $r['id'], $r['user_id']);
            }
            $this->notify->notify($r['user_id'], $reminder ? 'sign_reminder' : 'sign_request', 'signme_request', (string) $r['id'], $params);
            $this->notify->activity($r['user_id'], $owner['uid'], 'request_received', ['title' => $env['title'], 'sender' => $owner['uid']], $env);
            $this->audit->log((int) $env['id'], (int) $r['id'], $reminder ? 'reminder_sent' : 'notified',
                ($reminder ? $remindWhat : 'Signing request sent in Nextcloud to ') . self::who($r));
            if ($r['email'] !== '') {
                $this->notify->tryMail($r['email'], $r['name'], $subject, $text, $link, $button);
            }
            return;
        }

        try {
            $this->notify->mail($r['email'], $r['name'], $subject, $text, $link, $button);
            $this->audit->log((int) $env['id'], (int) $r['id'], $reminder ? 'reminder_sent' : 'email_sent', ($reminder ? ($auto ? 'Automatic reminder with a new signing link emailed to ' : 'Reminder with a new signing link emailed to ') : 'Signing link emailed to ') . self::who($r));
        } catch (\Throwable $e) {
            $this->audit->log((int) $env['id'], (int) $r['id'], 'email_failed', "Could not email {$r['email']}: " . $e->getMessage());
        }
    }

    // ------------------------------------------------------------- signing

    public function markViewed(array $env, array $r): void
    {
        if ($r['status'] === 'sent') {
            $this->store->update(Store::R, (int) $r['id'], ['status' => 'viewed', 'viewed_at' => Util::now()], ['sent']);
            $this->audit->log((int) $env['id'], (int) $r['id'], 'viewed', self::who($r) . ' opened the document.');
        }
    }

    public function consent(array $env, array $r): void
    {
        if (!$r['consent_at']) {
            $this->store->update(Store::R, (int) $r['id'], ['consent_at' => Util::now()]);
            $this->audit->log((int) $env['id'], (int) $r['id'], 'consent', self::who($r) . ' agreed to use electronic records and signatures.');
        }
    }

    /** Whether it is this recipient's turn and the envelope is open. */
    public function isActive(array $env, array $r): bool
    {
        if ($env['status'] !== 'sent' || !in_array($r['status'], ['sent', 'viewed'], true)) {
            return false;
        }
        if (!$env['sequential']) {
            return true;
        }
        $open = array_filter($this->recipients((int) $env['id']), fn($x) => $x['status'] !== 'signed');
        return (int) $r['routing_order'] === min(array_map(fn($x) => (int) $x['routing_order'], $open));
    }

    /**
     * Validates and stores a recipient's field values.
     *
     * @throws \DomainException
     */
    public function submit(array $env, array $r, array $values, ?string $hostedBy = null): void
    {
        if (!$this->isActive($env, $r)) {
            throw new \DomainException(L::t('This document can no longer be signed.'));
        }
        if (!$r['consent_at']) {
            throw new \DomainException(L::t('Please accept the electronic signature disclosure first.'));
        }
        $fields = $this->store->fieldsFor((int) $r['id']);
        $date = gmdate('M j, Y');
        $updates = [];
        $adopted = null;
        $truthy = fn($v) => $v === true || $v === '1' || $v === 1;
        // Option groups: at most one choice each.
        $picked = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'radio' && $truthy($values[$f['id']] ?? null)) {
                $g = self::options($f)['group'] ?? '';
                if (isset($picked[$g])) {
                    throw new \DomainException(L::t('Choose only one option in each group.'));
                }
                $picked[$g] = (int) $f['id'];
            }
        }
        $state = self::triggerStates($fields, function ($f) use ($values, $truthy) {
            $raw = $values[$f['id']] ?? null;
            return match ($f['type']) {
                'checkbox', 'radio' => $truthy($raw) ? '1' : '0',
                default => is_string($raw) ? $raw : null,
            };
        });
        $attached = [];
        $groupDone = [];
        foreach ($fields as $f) {
            $raw = $values[$f['id']] ?? null;
            $val = null;
            $o = self::options($f);
            if (!self::isVisible($f, $state)) {
                // Hidden by a condition: not required and left empty.
                if ($f['type'] === 'attachment') {
                    $this->files->deleteBlob($env['uid'], self::attachmentBlob((int) $f['id']));
                }
                $updates[(int) $f['id']] = null;
                continue;
            }
            switch ($f['type']) {
                case 'dropdown':
                    $val = $state[$f['fkey']] !== '' ? $state[$f['fkey']] : null;
                    break;
                case 'radio':
                    $g = $o['group'] ?? '';
                    $val = ($picked[$g] ?? null) === (int) $f['id'] ? '1' : '0';
                    if ($f['required'] && !isset($picked[$g]) && !isset($groupDone[$g])) {
                        throw new \DomainException(L::t('Please complete all required fields.'));
                    }
                    $groupDone[$g] = true;
                    $updates[(int) $f['id']] = $val;
                    continue 2;
                case 'attachment':
                    $a = self::attachment($f);
                    if ($a && $this->files->getBlob($env['uid'], self::attachmentBlob((int) $f['id'])) !== null) {
                        $val = (string) $f['value'];
                        $attached[] = $a;
                    }
                    break;
                case 'signature':
                case 'initials':
                    $sig = SignatureData::normalize($raw);
                    if ($sig) {
                        $val = json_encode($sig);
                        if ($f['type'] === 'signature') {
                            $adopted ??= $sig;
                        }
                    }
                    break;
                case 'date':
                    $val = $date; // always the server's signing date
                    break;
                case 'checkbox':
                    $val = ($raw === true || $raw === '1' || $raw === 1) ? '1' : '0';
                    if ($f['required'] && $val !== '1') {
                        $val = null;
                    }
                    break;
                default:
                    $s = trim(preg_replace('/\s+/u', ' ', (string) (is_scalar($raw) ? $raw : '')) ?? '');
                    if ($s !== '' && preg_match('//u', $s) && strlen($s) <= 500) {
                        $val = $s;
                    }
            }
            if ($val === null && $f['required']) {
                throw new \DomainException(L::t('Please complete all required fields.'));
            }
            $updates[(int) $f['id']] = $val;
        }
        if (!$adopted) {
            throw new \DomainException(L::t('Please add your signature.'));
        }

        $db = $this->store->db();
        $db->beginTransaction();
        try {
            foreach ($updates as $id => $val) {
                $this->store->setFieldValue($id, $val);
            }
            $n = $this->store->update(Store::R, (int) $r['id'], [
                'status' => 'signed', 'signed_at' => Util::now(), 'ip' => Util::clientIp(), 'user_agent' => Util::userAgent(),
            ], ['sent', 'viewed']);
            if ($n !== 1) {
                throw new \DomainException(L::t('This document was already signed.'));
            }
            $how = $adopted['kind'] === 'draw' ? 'a drawn signature' : 'a typed signature ("' . $adopted['text'] . '")';
            $where = $hostedBy !== null ? " signed in person on the sender's device (hosted by $hostedBy) using" : ' signed using';
            $files = $attached ? ' Attached: ' . implode('; ', array_map(fn($a) => "\"{$a['name']}\" ({$a['size']} bytes, SHA-256 {$a['sha256']})", $attached)) . '.' : '';
            $this->audit->log((int) $env['id'], (int) $r['id'], 'signed', self::who($r) . "$where $how, completing " . count(array_filter($updates, fn($v) => $v !== null)) . ' field(s).' . $files);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        if (!empty($r['user_id'])) {
            $this->notify->dismiss('signme_request', (string) $r['id'], $r['user_id']);
            $this->notify->activity($r['user_id'], $r['user_id'], 'you_signed', ['title' => $env['title']], $env);
        }
        $this->notify->activity($env['owner_uid'], $r['user_id'] ?: null, 'recipient_signed', ['title' => $env['title'], 'name' => $r['name']], $env);
        $this->webhooks->dispatch($env, 'recipient.signed', ['recipient' => $this->serial($r)]);
        $this->afterSigning((int) $env['id']);
    }

    private function serial(array $r): array
    {
        return $this->serializer->recipient($this->store->recipient((int) $r['id']) ?? $r);
    }

    /**
     * Stores a file a signer attaches to an attachment field (PDF, PNG or JPEG, up to 10 MB).
     * @throws \DomainException
     */
    public function attach(array $env, array $r, int $fieldId, string $name, string $bytes): array
    {
        if (!$this->isActive($env, $r)) {
            throw new \DomainException(L::t('This document can no longer be signed.'));
        }
        if (!$r['consent_at']) {
            throw new \DomainException(L::t('Please accept the electronic signature disclosure first.'));
        }
        $f = $this->store->field($fieldId);
        if (!$f || (int) $f['recipient_id'] !== (int) $r['id'] || $f['type'] !== 'attachment') {
            throw new \DomainException(L::t('Not found'));
        }
        $mime = match (true) {
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            default => null,
        };
        if ($mime === null || strlen($bytes) > self::MAX_ATTACHMENT || $bytes === '') {
            throw new \DomainException(L::t('Attach a PDF, PNG or JPEG file of up to 10 MB.'));
        }
        $name = trim(preg_replace('/[\x00-\x1f\/\\\\]+/u', ' ', basename(str_replace('\\', '/', $name))) ?? '');
        if ($name === '' || !preg_match('//u', $name)) {
            $name = 'attachment';
        }
        $meta = ['name' => mb_substr($name, 0, 120), 'size' => strlen($bytes), 'mime' => $mime, 'sha256' => hash('sha256', $bytes)];
        $this->files->putBlob($env['uid'], self::attachmentBlob($fieldId), $bytes);
        $this->store->setFieldValue($fieldId, json_encode($meta, JSON_UNESCAPED_UNICODE));
        return $meta;
    }

    public function removeAttachment(array $env, array $r, int $fieldId): void
    {
        $f = $this->store->field($fieldId);
        if ($f && (int) $f['recipient_id'] === (int) $r['id'] && $f['type'] === 'attachment' && $this->isActive($env, $r)) {
            $this->files->deleteBlob($env['uid'], self::attachmentBlob($fieldId));
            $this->store->setFieldValue($fieldId, null);
        }
    }

    /**
     * Gives a recipient's place to someone else. Signers may pass on their own request (when
     * the sender allows it and no access code protects it); the sender may change anyone who
     * hasn't signed. The new person starts afresh: earlier field values and links are dropped.
     * $to is {userId} or {name, email, inPerson?, useCode?, accessCode?}.
     * @throws \DomainException
     */
    /** The same signer kept on, for example with a new access code: they get a new invitation, not a "no longer needed" email. */
    private static function samePerson(array $a, array $b): bool
    {
        if (!empty($a['user_id']) || !empty($b['user_id'])) {
            return (string) $a['user_id'] === (string) $b['user_id'];
        }
        return (string) $a['email'] !== '' && strcasecmp((string) $a['email'], (string) $b['email']) === 0;
    }

    public function reassign(array $env, array $r, array $to, string $reason, string $by, bool $bySigner): void
    {
        if ($env['status'] !== 'sent' || !in_array($r['status'], ['created', 'sent', 'viewed'], true)) {
            throw new \DomainException(L::t('Only people who haven\'t signed yet can be changed.'));
        }
        $reason = mb_substr(trim($reason), 0, 1000);
        if ($bySigner) {
            if (empty($env['allow_reassign'])) {
                throw new \DomainException(L::t('The sender doesn\'t allow passing this request on.'));
            }
            if (!empty($r['access_code']) || !empty($r['in_person'])) {
                throw new \DomainException(L::t('Only the sender can change who signs this request.'));
            }
            if (!$this->isActive($env, $r)) {
                throw new \DomainException(L::t('This document can no longer be signed.'));
            }
            if ($reason === '') {
                throw new \DomainException(L::t('Say why you are passing it on.'));
            }
        }
        $userId = trim((string) ($to['userId'] ?? ''));
        $inPerson = false;
        $accessCode = null;
        if ($userId !== '') {
            $u = $this->users->get($userId);
            if (!$u || !$u->isEnabled()) {
                throw new \DomainException(L::t('Choose an active Nextcloud user.'));
            }
            $data = ['user_id' => $u->getUID(), 'name' => $u->getDisplayName(), 'email' => (string) ($u->getEMailAddress() ?? '')];
        } else {
            if (!$this->access->allowExternal()) {
                throw new \DomainException(L::t('Your administrator only allows Nextcloud users as recipients.'));
            }
            $name = trim((string) ($to['name'] ?? ''));
            $email = trim((string) ($to['email'] ?? ''));
            $inPerson = !$bySigner && !empty($to['inPerson']);
            if ($name === '' || mb_strlen($name) > 120) {
                throw new \DomainException(L::t('Enter the new signer\'s name.'));
            }
            if (($email !== '' || !$inPerson) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \DomainException(L::t('Enter a valid email for %s.', [$name]));
            }
            if (!$bySigner && !$inPerson && !empty($to['useCode'])) {
                $code = (string) ($to['accessCode'] ?? '');
                if ($code !== '') {
                    $accessCode = self::hashAccessCode($code);
                } elseif (!empty($r['access_code']) && empty($r['user_id'])) {
                    $accessCode = $r['access_code'];
                } else {
                    throw new \DomainException(L::t('Enter an access code for %s, or turn the access code off.', [$name]));
                }
            }
            $data = ['user_id' => null, 'name' => $name, 'email' => $email];
        }
        foreach ($this->recipients((int) $env['id']) as $o) {
            if ((int) $o['id'] === (int) $r['id']) {
                continue;
            }
            $same = $data['user_id'] !== null ? $o['user_id'] === $data['user_id']
                : ($data['email'] !== '' && empty($o['user_id']) && strtolower((string) $o['email']) === strtolower($data['email']));
            if ($same) {
                throw new \DomainException(L::t('%s is already a recipient of this envelope.', [$data['name']]));
            }
        }
        if ($bySigner && (($data['user_id'] !== null && $data['user_id'] === $r['user_id'])
            || ($data['user_id'] === null && empty($r['user_id']) && strtolower($data['email']) === strtolower((string) $r['email'])))) {
            throw new \DomainException(L::t('Choose someone other than yourself.'));
        }

        $previous = $r;
        foreach ($this->store->fieldsFor((int) $r['id']) as $f) {
            if ($f['type'] === 'attachment') {
                $this->files->deleteBlob($env['uid'], self::attachmentBlob((int) $f['id']));
            }
        }
        $this->store->clearFieldValues((int) $r['id']);
        $this->store->update(Store::R, (int) $r['id'], $data + [
            'status' => 'created', 'token_hash' => null, 'sent_at' => null, 'viewed_at' => null, 'consent_at' => null,
            'reminders_sent' => 0, 'access_failures' => 0, 'access_code' => $accessCode, 'in_person' => $inPerson ? 1 : 0,
            'ip' => null, 'user_agent' => null,
        ], ['created', 'sent', 'viewed']);
        $now = $this->store->recipient((int) $r['id']);
        $this->audit->log((int) $env['id'], (int) $r['id'], 'reassigned', ($bySigner ? self::who($previous) . ' passed the request on to ' : "$by changed the signer from " . self::who($previous) . ' to ')
            . self::who($now) . ($inPerson ? ' (signing in person)' : '') . ($accessCode ? ' (access code required)' : '') . '. Reason: ' . ($reason !== '' ? $reason : '(none given)'));

        if (!empty($previous['user_id'])) {
            $this->notify->dismiss('signme_request', (string) $r['id'], $previous['user_id']);
        }
        $owner = $this->owner($env);
        if ($bySigner) {
            $this->notify->notify($owner['uid'], 'reassigned', 'signme_envelope', $env['uid'], ['title' => $env['title'], 'uid' => $env['uid'], 'name' => $previous['name'], 'to' => $now['name']]);
            L::in(L::langOf($owner['uid']), fn() => $this->notify->tryMail($owner['email'], $owner['name'], L::t('Passed on: %s', [$env['title']]),
                L::t('%1$s passed "%2$s" on to %3$s.', [$previous['name'], $env['title'], $now['name'] . ($now['email'] ? " ({$now['email']})" : '')])
                . "\n\n" . L::t('Reason: %s', [$reason]), $this->notify->url('page.show', ['uid' => $env['uid']]), L::t('View envelope')));
        } elseif (in_array($previous['status'], ['sent', 'viewed'], true) && empty($previous['in_person'])
            && !self::samePerson($previous, $now)) {
            $email = (string) $previous['email'];
            L::in(L::langOf($previous['user_id'] ?: $owner['uid']), fn() => $this->notify->tryMail($email, $previous['name'], L::t('No longer needed: %s', [$env['title']]),
                L::t('%1$s asked someone else to sign "%2$s", so you don\'t need to sign it any more.', [$owner['name'], $env['title']])));
        }
        $this->webhooks->dispatch($env, 'recipient.reassigned', ['recipient' => $this->serial($now), 'previous' => (string) $previous['name'], 'reason' => $reason]);
        $this->routeNext((int) $env['id']);
    }

    public function afterSigning(int $envId): void
    {
        $left = array_filter($this->recipients($envId), fn($r) => $r['status'] !== 'signed');
        if (!$left) {
            $this->complete($envId);
        } else {
            $this->routeNext($envId);
        }
    }

    public function complete(int $envId): void
    {
        // Atomic state change so two simultaneous final signatures cannot both complete.
        if ($this->store->update(Store::E, $envId, ['status' => 'completed', 'completed_at' => Util::now()], ['sent']) !== 1) {
            return;
        }
        $this->audit->log($envId, null, 'completed', 'All recipients have signed.');
        $this->seal($envId);
        $this->webhooks->dispatch($this->store->envelope($envId), 'envelope.completed');
    }

    /** Builds the signed PDF, files copies and tells everyone. Safe to retry. */
    public function seal(int $envId): bool
    {
        $env = $this->store->envelope($envId);
        try {
            $pdf = $this->finalizer->build($env, $this->owner($env));
            $hash = hash('sha256', $pdf);
            $this->files->put($env['uid'], 'signed', $pdf);
            $this->store->update(Store::E, $envId, ['final_sha256' => $hash]);
            $this->audit->log($envId, null, 'sealed', "Signed PDF with certificate of completion generated"
                . (!empty($env['output_password']) ? ' and password-protected (AES-256)' : '') . ". SHA-256: $hash");
            if ($this->finalizer->lastSeal !== null) {
                $s = $this->finalizer->lastSeal;
                $this->audit->log($envId, null, 'digitally_sealed', "PDF digitally sealed by \"{$s['subject']}\". Certificate SHA-256 fingerprint: {$s['fingerprint']}");
                if ($s['timestamp'] !== null) {
                    $this->audit->log($envId, null, 'timestamped', 'Trusted timestamp (RFC 3161) added to the seal by ' . ($s['timestamp']['authority'] ?? $s['tsa'])
                        . ' (' . $s['tsa'] . '): ' . Util::fmtTime($s['timestamp']['time']) . '.');
                } elseif ($s['timestampError'] !== null) {
                    $this->audit->log($envId, null, 'timestamp_failed', 'The seal was applied without a trusted timestamp because the timestamp service failed: ' . $s['timestampError']);
                }
            } elseif ($this->finalizer->sealError !== null) {
                $this->audit->log($envId, null, 'digital_seal_failed', 'The digital seal could not be applied: ' . $this->finalizer->sealError);
            }
        } catch (\Throwable $e) {
            $this->logger->error('SignMe seal failed', ['exception' => $e, 'app' => 'signme']);
            $this->audit->log($envId, null, 'seal_failed', $e->getMessage());
            return false;
        }

        $env = $this->store->envelope($envId);
        $owner = $this->owner($env);
        $name = FileService::signedName((string) $env['title']);
        $recips = $this->recipients($envId);
        $pw = !empty($env['output_password']);
        $pwOwner = fn() => $pw ? ' ' . L::t('The PDF is password-protected: open it with the password you chose when you sent it.') : '';
        $pwOthers = fn() => $pw ? ' ' . L::t('The PDF is password-protected: ask %s for the password.', [$owner['name']]) : '';
        $ownerLang = L::langOf($owner['uid']);

        // Copies in Files: next to the original for the sender, "Signed documents" for signers.
        if (!$env['signed_file_id']) {
            $fid = $this->files->saveToUser($owner['uid'], $name, $pdf, $env['source_file_id'] ? (int) $env['source_file_id'] : null);
            if ($fid) {
                $this->store->update(Store::E, $envId, ['signed_file_id' => $fid]);
                $this->audit->log($envId, null, 'saved_to_files', "Signed copy saved to {$owner['name']}'s Files as \"$name\".");
            }
            foreach ($recips as $r) {
                if (!empty($r['user_id']) && $r['user_id'] !== $owner['uid']) {
                    if ($this->files->saveToUser($r['user_id'], $name, $pdf)) {
                        $this->audit->log($envId, (int) $r['id'], 'saved_to_files', "Signed copy saved to {$r['name']}'s Files in \"" . FileService::SIGNED_FOLDER . '".');
                    }
                }
            }
        }

        $view = $this->notify->url('page.show', ['uid' => $env['uid']]);
        $this->notify->notify($owner['uid'], 'completed', 'signme_envelope', $env['uid'], ['title' => $env['title'], 'uid' => $env['uid']]);
        $this->notify->activity($owner['uid'], null, 'envelope_completed', ['title' => $env['title']], $env);
        L::in($ownerLang, fn() => $this->notify->tryMail($owner['email'], $owner['name'], L::t('Completed: %s', [$env['title']]),
            L::t('All recipients have signed "%s". The signed document and its certificate of completion are saved in your Files.', [$env['title']]) . $pwOwner(), $view, L::t('View envelope')));

        foreach ($recips as $r) {
            if (!empty($r['user_id'])) {
                if ($r['user_id'] === $owner['uid']) {
                    continue;
                }
                $this->notify->notify($r['user_id'], 'completed', 'signme_envelope', $env['uid'], ['title' => $env['title'], 'uid' => $env['uid']]);
                $this->notify->activity($r['user_id'], null, 'envelope_completed', ['title' => $env['title']], $env);
                L::in(L::langOf($r['user_id']), fn() => $this->notify->tryMail($r['email'], $r['name'], L::t('Completed: %s', [$env['title']]),
                    L::t('Everyone has signed "%1$s". A copy is in your Files, in "%2$s".', [$env['title'], FileService::SIGNED_FOLDER]) . $pwOthers(), $view, L::t('View envelope')));
                continue;
            }
            $dl = Util::randomId(24);
            $this->store->update(Store::R, (int) $r['id'], ['download_token_hash' => hash('sha256', $dl)]);
            try {
                L::in($ownerLang, fn() => $this->notify->mail($r['email'], $r['name'], L::t('Completed: %s', [$env['title']]),
                    L::t('Everyone has signed "%s". You can download the completed document, including its certificate of completion, below.', [$env['title']]) . $pwOthers(),
                    $this->notify->url('sign.download', ['token' => $dl]), L::t('Download signed PDF')));
            } catch (\Throwable $e) {
                $this->audit->log($envId, (int) $r['id'], 'email_failed', "Could not email {$r['email']}: " . $e->getMessage());
            }
        }
        return true;
    }

    // ------------------------------------------------- decline / void / delete

    public function decline(array $env, array $r, string $reason): void
    {
        $reason = mb_substr(trim($reason), 0, 1000);
        $db = $this->store->db();
        $db->beginTransaction();
        try {
            if ($this->store->update(Store::R, (int) $r['id'], [
                'status' => 'declined', 'decline_reason' => $reason, 'ip' => Util::clientIp(), 'user_agent' => Util::userAgent(),
            ], ['sent', 'viewed']) !== 1) {
                throw new \DomainException(L::t('This document can no longer be declined.'));
            }
            $this->store->update(Store::E, (int) $env['id'], ['status' => 'declined'], ['sent']);
            $this->audit->log((int) $env['id'], (int) $r['id'], 'declined', self::who($r) . ' declined to sign. Reason: ' . ($reason !== '' ? $reason : '(none given)'));
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        $this->dismissOpenRequests((int) $env['id']);
        $this->webhooks->dispatch($this->store->envelope((int) $env['id']), 'envelope.declined', ['recipient' => $this->serial($r), 'reason' => $reason]);
        $owner = $this->owner($env);
        $this->notify->notify($owner['uid'], 'declined', 'signme_envelope', $env['uid'], ['title' => $env['title'], 'uid' => $env['uid'], 'name' => $r['name']]);
        $this->notify->activity($owner['uid'], $r['user_id'] ?: null, 'recipient_declined', ['title' => $env['title'], 'name' => $r['name']], $env);
        L::in(L::langOf($owner['uid']), fn() => $this->notify->tryMail($owner['email'], $owner['name'], L::t('Declined: %s', [$env['title']]),
            L::t('%1$s declined to sign "%2$s".', [$r['name'], $env['title']]) . "\n\n" . L::t('Reason: %s', [$reason !== '' ? $reason : L::t('(none given)')]),
            $this->notify->url('page.show', ['uid' => $env['uid']]), L::t('View envelope')));
    }

    public function void(array $env, string $reason, string $by): void
    {
        $reason = mb_substr(trim($reason), 0, 1000);
        if ($this->store->update(Store::E, (int) $env['id'], ['status' => 'voided'], ['sent']) !== 1) {
            throw new \DomainException(L::t('Only envelopes waiting for signatures can be voided.'));
        }
        $this->audit->log((int) $env['id'], null, 'voided', "Voided by $by. Reason: " . ($reason !== '' ? $reason : '(none given)'));
        $this->dismissOpenRequests((int) $env['id']);
        $this->webhooks->dispatch($this->store->envelope((int) $env['id']), 'envelope.voided', ['reason' => $reason]);
        foreach ($this->recipients((int) $env['id']) as $r) {
            if (!in_array($r['status'], ['sent', 'viewed', 'signed'], true)) {
                continue;
            }
            if (!empty($r['user_id'])) {
                $this->notify->notify($r['user_id'], 'voided', 'signme_envelope', $env['uid'], ['title' => $env['title'], 'uid' => $env['uid']]);
            }
            L::in(L::langOf($r['user_id'] ?: $env['owner_uid']), fn() => $this->notify->tryMail((string) $r['email'], $r['name'], L::t('Voided: %s', [$env['title']]),
                L::t('The sender has voided "%s". No further action is needed.', [$env['title']]) . ($reason !== '' ? "\n\n" . L::t('Reason: %s', [$reason]) : '')));
        }
    }

    /** Called by the background job once an envelope passes its expiry date. */
    public function expire(array $env): bool
    {
        if ($this->store->update(Store::E, (int) $env['id'], ['status' => 'expired'], ['sent']) !== 1) {
            return false;
        }
        $recips = $this->recipients((int) $env['id']);
        $missing = array_map([self::class, 'who'], array_filter($recips, fn($r) => $r['status'] !== 'signed'));
        $this->audit->log((int) $env['id'], null, 'expired', 'The envelope expired on ' . Util::fmtTime((string) $env['expires_at'])
            . ' before everyone had signed. Not signed: ' . implode(', ', $missing) . '.');
        $this->dismissOpenRequests((int) $env['id']);
        $this->webhooks->dispatch($this->store->envelope((int) $env['id']), 'envelope.expired');
        $owner = $this->owner($env);
        $this->notify->notify($owner['uid'], 'expired', 'signme_envelope', $env['uid'], ['title' => $env['title'], 'uid' => $env['uid']]);
        $this->notify->activity($owner['uid'], null, 'envelope_expired', ['title' => $env['title']], $env);
        L::in(L::langOf($owner['uid']), fn() => $this->notify->tryMail($owner['email'], $owner['name'], L::t('Expired: %s', [$env['title']]),
            L::t('"%s" expired before everyone had signed.', [$env['title']]) . "\n\n" . L::t('Not signed: %s', [implode(', ', $missing)]) . "\n\n" . L::t('To try again, send the document in a new envelope.'),
            $this->notify->url('page.show', ['uid' => $env['uid']]), L::t('View envelope')));
        foreach ($recips as $r) {
            if (!in_array($r['status'], ['sent', 'viewed', 'signed'], true)) {
                continue;
            }
            if (!empty($r['user_id'])) {
                $this->notify->notify($r['user_id'], 'expired', 'signme_envelope', $env['uid'], ['title' => $env['title'], 'uid' => $env['uid']]);
            }
            L::in(L::langOf($r['user_id'] ?: $owner['uid']), fn() => $this->notify->tryMail((string) $r['email'], $r['name'], L::t('Expired: %s', [$env['title']]),
                L::t('The signing request for "%1$s" from %2$s has expired. No further action is needed.', [$env['title'], $owner['name']])));
        }
        return true;
    }

    private function dismissOpenRequests(int $envId): void
    {
        foreach ($this->recipients($envId) as $r) {
            if (!empty($r['user_id'])) {
                $this->notify->dismiss('signme_request', (string) $r['id'], $r['user_id']);
            }
        }
    }

    public function deleteDraft(array $env): void
    {
        if ($env['status'] !== 'draft') {
            throw new \DomainException(L::t('Only drafts can be deleted.'));
        }
        $this->files->delete($env['uid']);
        $this->store->deleteEnvelope((int) $env['id']);
    }

    /** Hands an envelope to another user, e.g. when its owner's account is removed. */
    public function transfer(array $env, string $toUid, string $why): void
    {
        $this->store->update(Store::E, (int) $env['id'], ['owner_uid' => $toUid]);
        $this->audit->log((int) $env['id'], null, 'transferred', "Envelope reassigned to {$this->notify->displayName($toUid)} (Nextcloud user $toUid). $why");
    }
}

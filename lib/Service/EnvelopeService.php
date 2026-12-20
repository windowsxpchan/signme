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
    public const FIELD_TYPES = ['signature', 'initials', 'date', 'name', 'text', 'checkbox'];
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
    ) {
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

        $rows = [];
        $seen = [];
        foreach ($recipients as $i => $r) {
            $key = (string) ($r['key'] ?? '');
            $userId = trim((string) ($r['userId'] ?? ''));
            $role = trim((string) ($r['role'] ?? ''));
            if (mb_strlen($role) > 120) {
                throw new \DomainException(L::t('Role names can be up to 120 characters.'));
            }
            if ($userId === '' && $role !== '' && trim((string) ($r['name'] ?? '')) === '' && trim((string) ($r['email'] ?? '')) === '') {
                // A role nobody has been chosen for yet (e.g. from a template): fine in a draft, not when sending.
                $rows[$key] = ['user_id' => null, 'name' => '', 'email' => '', 'role' => $role,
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
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new \DomainException(L::t('Enter a valid email for %s.', [$name]));
                }
                $dedupe = 'e:' . strtolower($email);
                $userId = null;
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
            ];
        }

        $clean = [];
        foreach ($fields as $f) {
            $type = (string) ($f['type'] ?? '');
            $page = (int) ($f['page'] ?? -1);
            $rk = (string) ($f['recipientKey'] ?? '');
            if (!in_array($type, self::FIELD_TYPES, true) || $page < 0 || $page >= (int) $env['page_count'] || !isset($rows[$rk])) {
                throw new \DomainException(L::t('A field is invalid. Reload the page and try again.'));
            }
            $w = max(0.005, min(1.0, (float) ($f['w'] ?? 0)));
            $h = max(0.005, min(1.0, (float) ($f['h'] ?? 0)));
            $clean[] = [
                'rk' => $rk, 'type' => $type, 'page' => $page,
                'x' => max(0.0, min(1.0 - $w, (float) ($f['x'] ?? 0))),
                'y' => max(0.0, min(1.0 - $h, (float) ($f['y'] ?? 0))),
                'w' => $w, 'h' => $h,
                'required' => $type === 'date' ? 1 : (!empty($f['required']) ? 1 : 0),
            ];
        }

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
                ]);
            }
            $this->store->update(Store::E, (int) $env['id'], [
                'title' => $title, 'message' => $message, 'sequential' => !empty($in['sequential']) ? 1 : 0,
                'output_password' => $outputPassword,
                'remind_days' => $remindDays, 'expire_days' => $expireDays,
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // --------------------------------------------------------------- send

    /** @throws \DomainException */
    public function send(array $env): void
    {
        $recips = $this->recipients((int) $env['id']);
        if (!$recips) {
            throw new \DomainException(L::t('Add at least one recipient before sending.'));
        }
        foreach ($recips as $r) {
            if (empty($r['user_id']) && ($r['name'] === '' || $r['email'] === '')) {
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
                $this->invite($env, $r, false);
            }
        }
    }

    /**
     * Nextcloud users get a notification, an activity entry and an email that all lead to
     * their signing page (sign-in required). Outside people get a fresh private link by email,
     * which invalidates any previous link.
     */
    public function invite(array $env, array $r, bool $reminder, bool $auto = false): void
    {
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
            . "\n\n" . ($token !== null ? L::t('This link is personal to you. Do not forward it.') : L::t('You will be asked to sign in to Nextcloud.')),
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
    public function submit(array $env, array $r, array $values): void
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
        foreach ($fields as $f) {
            $raw = $values[$f['id']] ?? null;
            $val = null;
            switch ($f['type']) {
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
            $this->audit->log((int) $env['id'], (int) $r['id'], 'signed', self::who($r) . " signed using $how, completing " . count($fields) . ' field(s).');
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
        $this->afterSigning((int) $env['id']);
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

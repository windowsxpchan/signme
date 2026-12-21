<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Pdf\PdfCanvas;
use OCA\SignMe\Pdf\PdfCrypt;
use OCA\SignMe\Pdf\PdfReader;
use OCA\SignMe\Pdf\PdfStamper;
use OCA\SignMe\Pdf\PdfWriter;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;
use OCP\IURLGenerator;

/** Produces the signed PDF: field values stamped in place + certificate of completion pages. */
class Finalizer
{
    private const APP = "SignMe";

    public function __construct(private Store $store, private FileService $files, private AuditService $audit, private IURLGenerator $urls, private SealService $seal, private LoggerInterface $logger, private ICrypto $crypto, private BrandingService $branding)
    {
    }

    /** Certificate details of the digital seal applied by the last build(), or null if none was applied. */
    public ?array $lastSeal = null;
    /** Why the last build() could not apply a digital seal, if it tried and failed. */
    public ?string $sealError = null;

    private const INK = [0.05, 0.1, 0.45];
    private const GREY = [0.42, 0.45, 0.5];
    private const ACCENT = [0.06, 0.46, 0.43];

    /** Builds the signed PDF, digitally sealed if a seal certificate is configured. A failing seal never blocks completion. */
    public function build(array $env, array $owner): string
    {
        $this->lastSeal = $this->sealError = null;
        $seal = null;
        try {
            $seal = $this->seal->signer();
        } catch (\Throwable $e) {
            $this->sealError = $e->getMessage();
        }
        if ($seal !== null) {
            try {
                $pdf = $this->render($env, $owner, $seal);
                $this->lastSeal = $seal['info'] + ['timestamp' => $this->seal->lastTimestamp, 'timestampError' => $this->seal->timestampError];
                return $pdf;
            } catch (\Throwable $e) {
                $this->sealError = $e->getMessage();
            }
        }
        if ($this->sealError !== null) {
            $this->logger->warning('SignMe could not apply the digital seal: ' . $this->sealError, ['app' => 'signme']);
        }
        return $this->render($env, $owner, null);
    }

    private function render(array $env, array $owner, ?array $seal): string
    {
        $original = $this->files->get($env['uid'], 'original');
        if ($original === null || hash('sha256', $original) !== $env['original_sha256']) {
            throw new \RuntimeException('Original document is missing or was modified on disk.');
        }
        $st = new PdfStamper($original);
        $recips = [];
        foreach ($this->store->recipients((int) $env['id']) as $r) $recips[$r['id']] = $r;
        $fields = $this->store->fields((int) $env['id']);

        foreach ($fields as $f) {
            if ($f['value'] === null || $f['value'] === '') continue;
            $c = $st->page((int) $f['page']);
            $bx = $f['x'] * $c->width;
            $bw = $f['w'] * $c->width;
            $bh = $f['h'] * $c->height;
            $by = (1 - $f['y'] - $f['h']) * $c->height;
            self::drawField($c, $f, $recips[$f['recipient_id']] ?? null, $env, $bx, $by, $bw, $bh);
        }

        $this->certificate($st, $env, $owner, array_values($recips), $fields, $seal['info'] ?? null);
        if ($seal !== null) {
            $st->sign($seal['sign'], $seal['name'], 'Signed by all parties with ' . self::APP . '. Any later change to this PDF breaks this seal.', $seal['reserve']);
        }
        $pdf = $st->outputUnsigned();
        if (!empty($env['output_password'])) {
            // A fresh, AES-256 protected copy. Nobody holds the owner password, so the restrictions stay.
            [$crypt, $dict] = PdfCrypt::create($this->crypto->decrypt((string) $env['output_password']), random_bytes(32));
            $pdf = PdfWriter::rewrite(new PdfReader($pdf), $crypt, $dict);
        }
        return $seal !== null ? PdfStamper::fillSignature($pdf, $seal['sign'], $seal['reserve']) : $pdf;
    }

    private static function drawField(PdfCanvas $c, array $f, ?array $r, array $env, float $x, float $y, float $w, float $h): void
    {
        $c->clip($x, $y, $w, $h);
        switch ($f['type']) {
            case 'signature':
            case 'initials':
                $sig = json_decode((string) $f['value'], true);
                $capH = ($f['type'] === 'signature' && $h >= 26) ? 6.5 : 0;
                if ($capH) { // provenance caption, like a notary's stamp
                    $c->text('Helvetica', 5, $x + 1, $y + $h - 5.5, self::APP . ' ID ' . strtoupper(substr($env['uid'], 0, 12)), self::GREY);
                }
                if (($sig['kind'] ?? '') === 'draw') {
                    $c->strokes($sig['strokes'], $x, $y, $w, $h - $capH, self::INK);
                } elseif (($sig['kind'] ?? '') === 'type') {
                    $size = PdfCanvas::fitSize('Times-BoldItalic', $sig['text'], $w * 0.94, ($h - $capH) * 1.1, 40);
                    $tw = PdfCanvas::textWidth('Times-BoldItalic', $size, $sig['text']);
                    $c->text('Times-BoldItalic', $size, $x + max(1, ($w - $tw) / 2), $y + ($h - $capH - $size * 0.7) / 2, $sig['text'], self::INK);
                }
                break;
            case 'checkbox':
            case 'radio':
                if ($f['value'] === '1') $c->checkmark($x, $y, $w, $h);
                break;
            case 'attachment':
                $a = EnvelopeService::attachment($f);
                if ($a) {
                    $text = 'Attached: ' . $a['name'];
                    $size = PdfCanvas::fitSize('Helvetica', $text, $w - 2, $h, 9, 5);
                    $c->text('Helvetica', $size, $x + 1, $y + ($h - $size * 0.72) / 2, $text, self::GREY);
                }
                break;
            default: // date, name, text
                $text = (string) $f['value'];
                $size = PdfCanvas::fitSize('Helvetica', $text, $w - 2, $h, 11, 5);
                $c->text('Helvetica', $size, $x + 1, $y + ($h - $size * 0.72) / 2, $text, [0, 0, 0]);
        }
        $c->restore();
    }

    // ----------------------------------------------------------- certificate

    private function certificate(PdfStamper $st, array $env, array $owner, array $recips, array $fields, ?array $seal): void
    {
        $events = $this->audit->events((int) $env['id']);
        $L = 50.0;
        $R = 562.0;
        $W = $R - $L;
        $y = 0.0;
        $c = null;
        $pageNo = 0;

        $company = mb_substr($this->branding->company(), 0, 40);
        $newPage = function () use ($st, &$c, &$y, &$pageNo, $env, $L, $R, $company) {
            $c = $st->appendPage(612, 792);
            $pageNo++;
            $c->rect(0, 752, 612, 40, self::ACCENT);
            $c->text('Helvetica-Bold', 14, $L, 766, 'Certificate of Completion' . ($company !== '' ? '  ·  ' . $company : ''), [1, 1, 1]);
            $c->text('Helvetica', 9, $R - PdfCanvas::textWidth('Helvetica', 9, self::APP), 767, self::APP, [1, 1, 1]);
            $foot = 'Envelope ' . $env['uid'] . '  ·  Certificate page ' . $pageNo;
            $c->text('Helvetica', 7.5, $L, 28, $foot, self::GREY);
            $y = 728;
        };
        $need = function (float $h) use (&$y, $newPage) {
            if ($y - $h < 50) $newPage();
        };
        $heading = function (string $t) use (&$c, &$y, $need, $L, $R) {
            $need(40);
            $y -= 10;
            $c->text('Helvetica-Bold', 11, $L, $y, $t, self::ACCENT);
            $y -= 6;
            $c->line($L, $y, $R, $y, [0.8, 0.82, 0.85], 0.6);
            $y -= 14;
        };
        $kv = function (string $k, string $v, string $font = 'Helvetica') use (&$c, &$y, $need, $L, $W) {
            $lines = PdfCanvas::wrap($font, 9, $v, $W - 130);
            $need(12 * count($lines) + 2);
            $c->text('Helvetica-Bold', 9, $L, $y, $k, self::GREY);
            foreach ($lines as $line) {
                $c->text($font, 9, $L + 130, $y, $line);
                $y -= 12;
            }
            $y -= 1;
        };

        $newPage();
        $heading('Envelope');
        $kv('Document', $env['title']);
        $kv('Envelope ID', $env['uid']);
        $kv('Status', 'Completed');
        $kv('Pages', (string) $env['page_count']);
        $kv('Sender', $owner['name'] . ($owner['email'] !== '' ? " <{$owner['email']}>" : '') . " (Nextcloud user {$owner['uid']})");
        $kv('Sent', Util::fmtTime($env['sent_at']));
        $kv('Completed', Util::fmtTime($env['completed_at']));
        $kv('Signing order', $env['sequential'] ? 'Sequential' : 'Any order');
        $kv('Original SHA-256', $env['original_sha256'], 'Courier');

        $recipsById = [];
        foreach ($recips as $r) {
            $recipsById[(int) $r['id']] = $r['name'];
        }
        $heading('Signers');
        foreach ($recips as $i => $r) {
            $sig = null;
            foreach ($fields as $f) {
                if ($f['recipient_id'] == $r['id'] && $f['type'] === 'signature' && $f['value']) {
                    $sig = json_decode($f['value'], true);
                    break;
                }
            }
            $need(118);
            $top = $y + 10;
            $c->rect($L, $top - 108, $W, 108, [0.975, 0.98, 0.985], [0.86, 0.88, 0.9], 0.5);
            $c->text('Helvetica-Bold', 10, $L + 10, $y - 4, ($i + 1) . '. ' . $r['name']);
            $c->text('Helvetica', 9, $L + 10, $y - 17, trim(($r['email'] ?? '') . (!empty($r['user_id']) ? '  ·  Nextcloud user ' . $r['user_id'] : '')
                . (!empty($r['in_person']) ? '  ·  Signed in person' : '') . (!empty($r['access_code']) ? '  ·  Access code verified' : '')), self::GREY);
            $rows = [
                ['Viewed', Util::fmtTime($r['viewed_at'])],
                ['Consented', Util::fmtTime($r['consent_at'])],
                ['Signed', Util::fmtTime($r['signed_at'])],
                ['IP address', $r['ip'] ?: '—'],
            ];
            $yy = $y - 34;
            foreach ($rows as [$k, $v]) {
                $c->text('Helvetica-Bold', 8, $L + 10, $yy, $k, self::GREY);
                $c->text('Helvetica', 8, $L + 75, $yy, $v);
                $yy -= 11;
            }
            $ua = PdfCanvas::wrap('Helvetica', 6.5, 'Device: ' . ($r['user_agent'] ?: '—'), 250);
            foreach (array_slice($ua, 0, 2) as $line) {
                $c->text('Helvetica', 6.5, $L + 10, $yy, $line, self::GREY);
                $yy -= 8;
            }
            // signature panel
            $sx = $L + 300;
            $sw = $W - 310;
            $c->rect($sx, $top - 98, $sw, 74, [1, 1, 1], [0.86, 0.88, 0.9], 0.5);
            $c->text('Helvetica', 6.5, $sx + 4, $top - 32, 'Adopted signature', self::GREY);
            if (($sig['kind'] ?? '') === 'draw') {
                $c->strokes($sig['strokes'], $sx + 6, $top - 94, $sw - 12, 56, self::INK);
            } elseif (($sig['kind'] ?? '') === 'type') {
                $size = PdfCanvas::fitSize('Times-BoldItalic', $sig['text'], $sw - 16, 40, 26);
                $c->text('Times-BoldItalic', $size, $sx + 8, $top - 72, $sig['text'], self::INK);
                $c->text('Helvetica', 6, $sx + 4, $top - 94, 'Typed signature', self::GREY);
            }
            $y = $top - 120;
        }

        $files = [];
        foreach ($fields as $f) {
            $a = EnvelopeService::attachment($f);
            if ($a) {
                $files[] = [$recipsById[(int) $f['recipient_id']] ?? '', $a];
            }
        }
        if ($files) {
            $heading('Attachments');
            foreach ($files as [$who, $a]) {
                $kv($who, $a['name'] . ' (' . $a['size'] . ' bytes, ' . $a['mime'] . ')  SHA-256 ' . $a['sha256']);
            }
        }

        $heading('Audit trail');
        $cols = [$L, $L + 88, $L + 196, $R - 70];
        $need(20);
        foreach (['Time (UTC)', 'Event', 'Details', 'IP address'] as $i => $h) $c->text('Helvetica-Bold', 8, $cols[$i], $y, $h, self::GREY);
        $y -= 13;
        foreach ($events as $e) {
            $lines = PdfCanvas::wrap('Helvetica', 7.5, $e['detail'], $cols[3] - $cols[2] - 8);
            $evLines = PdfCanvas::wrap('Helvetica-Bold', 7.5, AuditService::label($e['event']), $cols[2] - $cols[1] - 6);
            $rowH = 10 * max(count($lines), count($evLines)) + 4;
            $need($rowH);
            $c->text('Helvetica', 7.5, $cols[0], $y, gmdate('Y-m-d H:i:s', (int) strtotime($e['created_at'])));
            foreach ($evLines as $k => $line) $c->text('Helvetica-Bold', 7.5, $cols[1], $y - 10 * $k, $line);
            foreach ($lines as $k => $line) $c->text('Helvetica', 7.5, $cols[2], $y - 10 * $k, $line);
            $c->text('Helvetica', 7.5, $cols[3], $y, $e['ip'] ?: '—');
            $y -= $rowH;
            $c->line($L, $y + 6, $R, $y + 6, [0.92, 0.93, 0.94], 0.4);
        }

        $heading('Integrity');
        $last = end($events);
        $notes = [
            empty($env['upload_sha256']) && empty($env['output_password'])
                ? 'The pages before this certificate are the original document, byte-for-byte, with signer input appended as an incremental PDF update.'
                : 'The pages before this certificate are the original document with signer input added.'
                  . (!empty($env['upload_sha256']) ? ' The upload was password-protected or restricted (SHA-256 ' . $env['upload_sha256'] . '); the sender unlocked it and the original SHA-256 above is of the unlocked copy.' : '')
                  . (!empty($env['output_password']) ? ' This copy is password-protected with AES-256 at the sender\'s request; changes to it are not permitted.' : ''),
            'The audit trail is hash-chained with SHA-256: each event commits to the previous one. Chain head: ' . ($last['hash'] ?? '—'),
            'To check that this file has not been altered since signing, upload it at ' . $this->urls->linkToRouteAbsolute('signme.verify.form') . ' or compare its SHA-256 with the value shown on the envelope page.',
            $seal === null
                ? 'This copy carries no digital seal.'
                : 'This PDF is digitally sealed by "' . $seal['subject'] . '" (certificate SHA-256 fingerprint ' . $seal['fingerprint'] . '). PDF readers such as Adobe Acrobat Reader show the seal in their Signatures panel and flag any change made after sealing.'
                  . (!empty($seal['tsa']) ? ' The seal carries an RFC 3161 trusted timestamp from ' . $seal['tsa'] . ', which proves when it was applied.' : '')
                  . ($seal['selfSigned'] ? ' The seal certificate is self-signed, so readers show its identity as "unknown" until it is trusted; the check that nothing changed still works.' : ''),
            'Electronic signatures captured by ' . self::APP . ' are intended to satisfy the requirements for simple electronic signatures (e.g. ESIGN / UETA in the US, eIDAS SES in the EU). Requirements vary by document type and jurisdiction.',
        ];
        foreach ($notes as $n) {
            $lines = PdfCanvas::wrap('Helvetica', 8, $n, $W);
            $need(10 * count($lines) + 6);
            foreach ($lines as $line) {
                $c->text('Helvetica', 8, $L, $y, $line);
                $y -= 10;
            }
            $y -= 6;
        }
    }
}

<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/**
 * The PDF "Standard" security handler: opening files protected with RC4 (40/128-bit),
 * AES-128 or AES-256 (revisions 2-6), and protecting files with AES-256 (revision 6).
 */
final class PdfCrypt
{
    private const PAD = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    /** Permissions for protected output: print (high quality), copy, accessibility; no changes. */
    public const PERMISSIONS_READ_ONLY = -3904;

    private function __construct(
        private readonly string $key,
        private readonly int $revision,
        private readonly string $stmMethod,
        private readonly string $strMethod,
        public readonly bool $encryptMetadata,
    ) {
    }

    // ------------------------------------------------------------ opening

    /**
     * Unlocks an encrypted document. Tries the password as the user password, then as the owner password.
     * @return self|null null when the password is wrong
     * @throws PdfException when the encryption scheme is not supported
     */
    public static function open(PdfDict $enc, string $id0, string $password): ?self
    {
        $filter = $enc->get('Filter');
        if (!$filter instanceof PdfName || $filter->name !== 'Standard') {
            throw new PdfException('This PDF uses certificate-based or custom encryption, which is not supported.');
        }
        $v = (int) ($enc->get('V') ?? 0);
        $r = (int) ($enc->get('R') ?? 0);
        $o = self::bytes($enc->get('O'));
        $u = self::bytes($enc->get('U'));
        $p = (int) ($enc->get('P') ?? 0);
        $encMeta = $enc->get('EncryptMetadata') !== false;
        [$stm, $str] = self::methods($enc, $v);

        if ($r === 5 || $r === 6) {
            $key = self::openAes256($enc, $r, $o, $u, $password);
            return $key === null ? null : new self($key, $r, $stm, $str, $encMeta);
        }
        if ($r < 2 || $r > 4) throw new PdfException("Unsupported PDF encryption revision $r.");
        $len = $r === 2 ? 5 : (int) (($enc->get('Length') ?? 40) / 8);
        if ($v === 4) $len = 16;
        if ($len < 5 || $len > 16) throw new PdfException('Unsupported PDF encryption key length.');

        $candidates = array_unique([$password, (string) @mb_convert_encoding($password, 'Windows-1252', 'UTF-8')]);
        foreach ($candidates as $pw) {
            // As the user password.
            $key = self::legacyKey($pw, $o, $p, $id0, $r, $len, $encMeta);
            if (self::userMatches($key, $u, $id0, $r)) return new self($key, $r, $stm, $str, $encMeta);
            // As the owner password: recovers the user password from /O.
            $okey = substr(md5(self::pad($pw), true), 0, $len);
            if ($r >= 3) for ($i = 0; $i < 50; $i++) $okey = substr(md5($okey, true), 0, $len);
            $userPw = $o;
            if ($r === 2) {
                $userPw = self::rc4($okey, $userPw);
            } else {
                for ($i = 19; $i >= 0; $i--) $userPw = self::rc4(self::xorKey($okey, $i), $userPw);
            }
            $key = self::legacyKey($userPw, $o, $p, $id0, $r, $len, $encMeta, padded: true);
            if (self::userMatches($key, $u, $id0, $r)) return new self($key, $r, $stm, $str, $encMeta);
        }
        return null;
    }

    /** @return array{0:string,1:string} stream and string methods: None | RC4 | AESV2 | AESV3 */
    private static function methods(PdfDict $enc, int $v): array
    {
        if ($v < 4) return ['RC4', 'RC4'];
        $cf = $enc->get('CF');
        $pick = function (string $which) use ($enc, $cf): string {
            $name = $enc->get($which);
            $name = $name instanceof PdfName ? $name->name : 'Identity';
            if ($name === 'Identity') return 'None';
            $f = $cf instanceof PdfDict ? $cf->get($name) : null;
            $m = $f instanceof PdfDict ? $f->get('CFM') : null;
            $m = $m instanceof PdfName ? $m->name : 'None';
            return match ($m) {
                'V2' => 'RC4',
                'AESV2', 'AESV3', 'None' => $m,
                default => throw new PdfException("Unsupported PDF crypt filter $m."),
            };
        };
        return [$pick('StmF'), $pick('StrF')];
    }

    private static function legacyKey(string $pw, string $o, int $p, string $id0, int $r, int $len, bool $encMeta, bool $padded = false): string
    {
        $in = ($padded ? substr($pw . self::PAD, 0, 32) : self::pad($pw)) . substr($o, 0, 32) . pack('V', $p & 0xFFFFFFFF) . $id0;
        if ($r >= 4 && !$encMeta) $in .= "\xFF\xFF\xFF\xFF";
        $key = substr(md5($in, true), 0, $len);
        if ($r >= 3) for ($i = 0; $i < 50; $i++) $key = substr(md5($key, true), 0, $len);
        return $key;
    }

    private static function userMatches(string $key, string $u, string $id0, int $r): bool
    {
        if ($r === 2) return hash_equals(substr($u, 0, 32), self::rc4($key, self::PAD));
        $x = self::rc4($key, md5(self::PAD . $id0, true));
        for ($i = 1; $i <= 19; $i++) $x = self::rc4(self::xorKey($key, $i), $x);
        return hash_equals(substr($u, 0, 16), $x);
    }

    private static function openAes256(PdfDict $enc, int $r, string $o, string $u, string $password): ?string
    {
        $pw = substr($password, 0, 127);
        $ue = self::bytes($enc->get('UE'));
        $oe = self::bytes($enc->get('OE'));
        if (strlen($u) < 48 || strlen($o) < 48) throw new PdfException('Damaged PDF encryption dictionary.');
        $u48 = substr($u, 0, 48);
        if (hash_equals(substr($u, 0, 32), self::hash6($pw, substr($u, 32, 8), '', $r))) {
            return self::aesNoPad(self::hash6($pw, substr($u, 40, 8), '', $r), $ue, false);
        }
        if (hash_equals(substr($o, 0, 32), self::hash6($pw, substr($o, 32, 8), $u48, $r))) {
            return self::aesNoPad(self::hash6($pw, substr($o, 40, 8), $u48, $r), $oe, false);
        }
        return null;
    }

    /** Algorithm 2.B (revision 6), or plain SHA-256 (revision 5). */
    private static function hash6(string $pw, string $salt, string $udata, int $r): string
    {
        $k = hash('sha256', $pw . $salt . $udata, true);
        if ($r === 5) return $k;
        for ($i = 0; ; $i++) {
            $k1 = str_repeat($pw . $k . $udata, 64);
            $e = (string) openssl_encrypt($k1, 'aes-128-cbc', substr($k, 0, 16), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($k, 16, 16));
            $mod = array_sum(array_map('ord', str_split(substr($e, 0, 16)))) % 3;
            $k = hash(['sha256', 'sha384', 'sha512'][$mod], $e, true);
            if ($i >= 63 && ord($e[strlen($e) - 1]) <= $i - 31) break;
        }
        return substr($k, 0, 32);
    }

    // ---------------------------------------------------------- protecting

    /**
     * New AES-256 (revision 6) protection. Returns the crypt object and the /Encrypt dictionary.
     * @return array{0: self, 1: PdfDict}
     */
    public static function create(string $userPassword, string $ownerPassword, int $permissions = self::PERMISSIONS_READ_ONLY): array
    {
        $key = random_bytes(32);
        $up = substr($userPassword, 0, 127);
        $op = substr($ownerPassword, 0, 127);
        $uvs = random_bytes(8);
        $uks = random_bytes(8);
        $u = self::hash6($up, $uvs, '', 6) . $uvs . $uks;
        $ue = self::aesNoPad(self::hash6($up, $uks, '', 6), $key, true);
        $ovs = random_bytes(8);
        $oks = random_bytes(8);
        $o = self::hash6($op, $ovs, $u, 6) . $ovs . $oks;
        $oe = self::aesNoPad(self::hash6($op, $oks, $u, 6), $key, true);
        $perms = (string) openssl_encrypt(pack('V', $permissions & 0xFFFFFFFF) . "\xFF\xFF\xFF\xFFTadb" . random_bytes(4),
            'aes-256-ecb', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        $std = new PdfDict(['AuthEvent' => new PdfName('DocOpen'), 'CFM' => new PdfName('AESV3'), 'Length' => 32]);
        $dict = new PdfDict([
            'Filter' => new PdfName('Standard'),
            'V' => 5,
            'R' => 6,
            'Length' => 256,
            'CF' => new PdfDict(['StdCF' => $std]),
            'StmF' => new PdfName('StdCF'),
            'StrF' => new PdfName('StdCF'),
            'O' => new PdfString($o, true),
            'U' => new PdfString($u, true),
            'OE' => new PdfString($oe, true),
            'UE' => new PdfString($ue, true),
            'P' => $permissions,
            'Perms' => new PdfString($perms, true),
            'EncryptMetadata' => true,
        ]);
        return [new self($key, 6, 'AESV3', 'AESV3', true), $dict];
    }

    // -------------------------------------------------- strings and streams

    public function decryptString(string $s, int $num, int $gen): string
    {
        return $this->apply($this->strMethod, $s, $num, $gen, false);
    }

    public function decryptStream(string $s, int $num, int $gen): string
    {
        return $this->apply($this->stmMethod, $s, $num, $gen, false);
    }

    public function encryptString(string $s, int $num, int $gen): string
    {
        return $this->apply($this->strMethod, $s, $num, $gen, true);
    }

    public function encryptStream(string $s, int $num, int $gen): string
    {
        return $this->apply($this->stmMethod, $s, $num, $gen, true);
    }

    private function apply(string $method, string $data, int $num, int $gen, bool $encrypt): string
    {
        if ($method === 'None') return $data;
        if ($method === 'AESV3') {
            $key = $this->key;
        } else {
            $k = $this->key . substr(pack('V', $num), 0, 3) . substr(pack('V', $gen), 0, 2) . ($method === 'AESV2' ? 'sAlT' : '');
            $key = substr(md5($k, true), 0, min(strlen($this->key) + 5, 16));
        }
        if ($method === 'RC4') return self::rc4($key, $data);
        $cipher = $method === 'AESV3' ? 'aes-256-cbc' : 'aes-128-cbc';
        if ($encrypt) {
            $iv = random_bytes(16);
            return $iv . (string) openssl_encrypt($data, $cipher, $key, OPENSSL_RAW_DATA, $iv);
        }
        if (strlen($data) < 32) {
            // An IV alone (or nothing) is an empty string.
            if (strlen($data) <= 16) return '';
        }
        $len = strlen($data) - 16;
        $body = substr($data, 16, $len - $len % 16);
        $out = openssl_decrypt($body, $cipher, $key, OPENSSL_RAW_DATA, substr($data, 0, 16));
        if ($out === false) {
            // Bad padding: keep the raw decrypted bytes.
            $out = (string) openssl_decrypt($body, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($data, 0, 16));
        }
        return $out;
    }

    // ------------------------------------------------------------- helpers

    private static function pad(string $pw): string
    {
        return substr(substr($pw, 0, 32) . self::PAD, 0, 32);
    }

    private static function xorKey(string $key, int $i): string
    {
        $out = '';
        for ($j = 0, $n = strlen($key); $j < $n; $j++) $out .= chr(ord($key[$j]) ^ $i);
        return $out;
    }

    private static function aesNoPad(string $key, string $data, bool $encrypt): string
    {
        $f = $encrypt ? 'openssl_encrypt' : 'openssl_decrypt';
        return (string) $f(substr($data, 0, 32), 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
    }

    private static function bytes(mixed $v): string
    {
        return $v instanceof PdfString ? $v->value : '';
    }

    private static ?bool $nativeRc4 = null;

    /** RC4, via OpenSSL when its legacy provider has it, otherwise in PHP. */
    public static function rc4(string $key, string $data): string
    {
        self::$nativeRc4 ??= in_array('rc4', openssl_get_cipher_methods(), true)
            && openssl_encrypt('x', 'rc4', 'k', OPENSSL_RAW_DATA) !== false;
        if (self::$nativeRc4) return (string) openssl_encrypt($data, 'rc4', $key, OPENSSL_RAW_DATA);
        $s = range(0, 255);
        $kl = strlen($key);
        for ($i = 0, $j = 0; $i < 256; $i++) {
            $j = ($j + $s[$i] + ord($key[$i % $kl])) & 255;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
        }
        $out = '';
        $n = strlen($data);
        for ($i = 0, $j = 0, $k = 0; $k < $n; $k++) {
            $i = ($i + 1) & 255;
            $j = ($j + $s[$i]) & 255;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
            $out .= chr(ord($data[$k]) ^ $s[($s[$i] + $s[$j]) & 255]);
        }
        return $out;
    }
}

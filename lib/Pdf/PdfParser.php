<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/** Tokenizer + object parser for PDF syntax (ISO 32000-1, section 7.2/7.3). */
final class PdfParser
{
    public const WS = "\x00\t\n\x0c\r ";
    public const DELIM = "()<>[]{}/%";

    public int $pos;
    private int $len;

    /** @param null|\Closure(PdfRef):mixed $resolver used to resolve indirect stream /Length values */
    public function __construct(public string $data, int $pos = 0, private ?\Closure $resolver = null)
    {
        $this->pos = $pos;
        $this->len = strlen($data);
    }

    public function skipWs(): void
    {
        while ($this->pos < $this->len) {
            $this->pos += strspn($this->data, self::WS, $this->pos);
            if ($this->pos < $this->len && $this->data[$this->pos] === '%') {
                $this->pos += strcspn($this->data, "\r\n", $this->pos);
                continue;
            }
            break;
        }
    }

    public function readToken(): string
    {
        $this->skipWs();
        if ($this->pos >= $this->len) return '';
        $l = strcspn($this->data, self::WS . self::DELIM, $this->pos);
        $t = substr($this->data, $this->pos, $l);
        $this->pos += $l;
        return $t;
    }

    public function parseValue(int $depth = 0): mixed
    {
        if ($depth > 256) throw new PdfException('PDF objects nested too deeply');
        $this->skipWs();
        if ($this->pos >= $this->len) throw new PdfException('Unexpected end of PDF data');
        $d = $this->data;
        $c = $d[$this->pos];

        if ($c === '/') return $this->parseName();
        if ($c === '(') return $this->parseLiteral();
        if ($c === '[') {
            $this->pos++;
            $arr = [];
            while (true) {
                $this->skipWs();
                if ($this->pos >= $this->len) throw new PdfException('Unterminated array');
                if ($d[$this->pos] === ']') {
                    $this->pos++;
                    return $arr;
                }
                $arr[] = $this->parseValue($depth + 1);
            }
        }
        if ($c === '<') {
            if (($d[$this->pos + 1] ?? '') !== '<') return $this->parseHex();
            $this->pos += 2;
            $entries = [];
            while (true) {
                $this->skipWs();
                if ($this->pos >= $this->len) throw new PdfException('Unterminated dictionary');
                if ($d[$this->pos] === '>' && ($d[$this->pos + 1] ?? '') === '>') {
                    $this->pos += 2;
                    return new PdfDict($entries);
                }
                $k = $this->parseValue($depth + 1);
                if (!$k instanceof PdfName) throw new PdfException('Dictionary key is not a name');
                $this->skipWs();
                if (substr($d, $this->pos, 2) === '>>') { // malformed: key without value
                    $entries[$k->name] = null;
                    continue;
                }
                $entries[$k->name] = $this->parseValue($depth + 1);
            }
        }
        if (strpos(')>]{}', $c) !== false) {
            $this->pos++;
            throw new PdfException("Unexpected '$c' in PDF data");
        }

        $tok = $this->readToken();
        if ($tok === '') throw new PdfException('Unexpected character in PDF data');

        if (preg_match('/^[+-]?\d+$/', $tok)) {
            $save = $this->pos;
            $this->skipWs();
            $l2 = strcspn($d, self::WS . self::DELIM, $this->pos);
            $t2 = substr($d, $this->pos, $l2);
            if ($l2 > 0 && ctype_digit($t2)) {
                $this->pos += $l2;
                $this->skipWs();
                $next = $d[$this->pos + 1] ?? ' ';
                if (($d[$this->pos] ?? '') === 'R' && (strpos(self::WS . self::DELIM, $next) !== false)) {
                    $this->pos++;
                    return new PdfRef((int) $tok, (int) $t2);
                }
            }
            $this->pos = $save;
            return (int) $tok;
        }
        if (preg_match('/^[+-]?(\d+\.\d*|\.\d+|\d+)$/', $tok)) return (float) $tok;
        if ($tok === 'true') return true;
        if ($tok === 'false') return false;
        if ($tok === 'null') return null;
        if (preg_match('/^[+-.\d]+$/', $tok)) return 0; // malformed number such as "--1"
        return new PdfKeyword($tok);
    }

    private function parseName(): PdfName
    {
        $this->pos++;
        $l = strcspn($this->data, self::WS . self::DELIM, $this->pos);
        $raw = substr($this->data, $this->pos, $l);
        $this->pos += $l;
        if (strpos($raw, '#') !== false) {
            $raw = preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn($m) => chr(hexdec($m[1])), $raw) ?? $raw;
        }
        return new PdfName($raw);
    }

    private function parseHex(): PdfString
    {
        $end = strpos($this->data, '>', $this->pos);
        if ($end === false) throw new PdfException('Unterminated hex string');
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($this->data, $this->pos + 1, $end - $this->pos - 1)) ?? '';
        if (strlen($hex) % 2) $hex .= '0';
        $this->pos = $end + 1;
        return new PdfString($hex === '' ? '' : (string) hex2bin($hex), true);
    }

    private function parseLiteral(): PdfString
    {
        $d = $this->data;
        $i = $this->pos + 1;
        $depth = 1;
        $out = '';
        while ($i < $this->len) {
            $run = strcspn($d, "\\()\r", $i);
            if ($run > 0) {
                $out .= substr($d, $i, $run);
                $i += $run;
                if ($i >= $this->len) break;
            }
            $c = $d[$i];
            if ($c === '\\') {
                $i++;
                if ($i >= $this->len) break;
                $c = $d[$i];
                $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c"];
                if (isset($map[$c])) {
                    $out .= $map[$c];
                    $i++;
                } elseif ($c === "\r") {
                    $i++;
                    if (($d[$i] ?? '') === "\n") $i++;
                } elseif ($c === "\n") {
                    $i++;
                } elseif ($c >= '0' && $c <= '7') {
                    $oct = '';
                    while (strlen($oct) < 3 && $i < $this->len && $d[$i] >= '0' && $d[$i] <= '7') {
                        $oct .= $d[$i++];
                    }
                    $out .= chr(octdec($oct) & 0xFF);
                } else {
                    $out .= $c;
                    $i++;
                }
                continue;
            }
            if ($c === "\r") {
                $out .= "\n";
                $i++;
                if (($d[$i] ?? '') === "\n") $i++;
                continue;
            }
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth === 0) {
                    $this->pos = $i + 1;
                    return new PdfString($out);
                }
            }
            $out .= $c;
            $i++;
        }
        throw new PdfException('Unterminated string');
    }

    /** Parses "N G obj <value> [stream...]" at the current position. @return array{0:int,1:int,2:mixed} */
    public function parseIndirect(): array
    {
        $num = $this->readToken();
        $gen = $this->readToken();
        $kw = $this->readToken();
        if (!ctype_digit($num) || !ctype_digit($gen) || $kw !== 'obj') {
            throw new PdfException('Expected an indirect object near offset ' . $this->pos);
        }
        $value = $this->parseValue();
        if ($value instanceof PdfDict) {
            $save = $this->pos;
            $this->skipWs();
            if (substr($this->data, $this->pos, 6) === 'stream') {
                $this->pos += 6;
                if (($this->data[$this->pos] ?? '') === "\r") $this->pos++;
                if (($this->data[$this->pos] ?? '') === "\n") $this->pos++;
                $value = new PdfStream($value, $this->readStreamData($value));
            } else {
                $this->pos = $save;
            }
        }
        return [(int) $num, (int) $gen, $value];
    }

    private function readStreamData(PdfDict $dict): string
    {
        $start = $this->pos;
        $length = $dict->get('Length');
        if ($length instanceof PdfRef && $this->resolver !== null) {
            try {
                $length = ($this->resolver)($length);
            } catch (PdfException) {
                $length = null;
            }
        }
        if (is_int($length) && $length >= 0 && $start + $length <= $this->len) {
            $p = $start + $length;
            $p += strspn($this->data, self::WS, $p);
            if (substr($this->data, $p, 9) === 'endstream') {
                $this->pos = $p + 9;
                return substr($this->data, $start, $length);
            }
        }
        $end = strpos($this->data, 'endstream', $start);
        if ($end === false) throw new PdfException('Unterminated stream');
        $this->pos = $end + 9;
        $raw = substr($this->data, $start, $end - $start);
        if (str_ends_with($raw, "\r\n")) return substr($raw, 0, -2);
        if (str_ends_with($raw, "\n") || str_ends_with($raw, "\r")) return substr($raw, 0, -1);
        return $raw;
    }
}

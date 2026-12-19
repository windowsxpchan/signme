<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;


final class PdfDict
{
    /** @var array<string|int, mixed> */
    public array $e;

    public function __construct(array $entries = [])
    {
        $this->e = $entries;
    }

    public function get(string $k): mixed
    {
        return $this->e[$k] ?? null;
    }

    public function has(string $k): bool
    {
        return array_key_exists($k, $this->e);
    }

    public function set(string $k, mixed $v): void
    {
        $this->e[$k] = $v;
    }

    public function name(string $k): ?string
    {
        $v = $this->e[$k] ?? null;
        return $v instanceof PdfName ? $v->name : null;
    }
}

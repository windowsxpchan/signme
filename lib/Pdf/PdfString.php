<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;


final class PdfString
{
    public function __construct(public readonly string $value, public readonly bool $hex = false) {}
}

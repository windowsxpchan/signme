<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;


final class PdfKeyword
{
    public function __construct(public readonly string $word) {}
}

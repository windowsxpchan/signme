<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;


final class PdfRef
{
    public function __construct(public readonly int $num, public readonly int $gen = 0) {}
}

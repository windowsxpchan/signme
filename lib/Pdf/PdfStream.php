<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;


final class PdfStream
{
    public function __construct(public PdfDict $dict, public string $data) {}
}

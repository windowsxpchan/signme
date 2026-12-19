<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/** The PDF is password-protected and the password given (if any) does not open it. */
final class PdfPasswordException extends PdfException
{
    public function __construct(public readonly bool $passwordGiven)
    {
        parent::__construct($passwordGiven ? 'That password does not open this PDF.' : 'This PDF is password-protected.');
    }
}

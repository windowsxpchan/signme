<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

/** The uploaded PDF is password-protected: ask the sender for its password. */
final class PasswordRequiredException extends \DomainException
{
    public function __construct(public readonly bool $passwordGiven)
    {
        parent::__construct($passwordGiven ? 'That password does not open this PDF. Try again.' : 'This PDF is password-protected. Enter its password to continue.');
    }
}

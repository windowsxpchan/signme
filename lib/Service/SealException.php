<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

/** A problem with the document-seal certificate or with applying the seal; the message is shown to admins. */
class SealException extends \RuntimeException
{
}

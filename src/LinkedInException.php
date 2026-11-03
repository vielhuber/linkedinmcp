<?php
declare(strict_types=1);

namespace vielhuber\linkedinmcp;

final class LinkedInException extends \RuntimeException
{
    /**
     * Report failures without disclosing credentials or remote response bodies.
     */
    public static function failed(string $message, int $code = 0): self
    {
        return new self($message, $code);
    }
}

<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * An error that is safe to show to the client, with its HTTP status.
 * Anything that is not an HttpException is reported as a generic 500.
 */
class HttpException extends RuntimeException
{
    /** @param array<string, string[]> $errors field-level validation messages */
    public function __construct(
        int $status,
        string $message,
        private readonly array $errors = []
    ) {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->getCode();
    }

    /** @return array<string, string[]> */
    public function errors(): array
    {
        return $this->errors;
    }

    public static function notFound(string $message = 'The requested resource was not found.'): self
    {
        return new self(404, $message);
    }

    public static function unauthorized(string $message = 'Authentication is required.'): self
    {
        return new self(401, $message);
    }

    public static function forbidden(string $message = 'You do not have permission to perform this action.'): self
    {
        return new self(403, $message);
    }

    /** @param array<string, string[]> $errors */
    public static function validation(array $errors, string $message = 'Some fields need your attention.'): self
    {
        return new self(422, $message, $errors);
    }
}

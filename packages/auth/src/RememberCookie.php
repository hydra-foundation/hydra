<?php

declare(strict_types=1);

namespace Hydra\Auth;

use DateTimeImmutable;

/**
 * What the remember-me cookie should become on this response: a value to set
 * until $expires, or, with a null value, removed.
 */
final readonly class RememberCookie
{
    public function __construct(
        #[\SensitiveParameter]
        public ?string $value,
        public ?DateTimeImmutable $expires = null,
    ) {}

    public static function forget(): self
    {
        return new self(null);
    }
}

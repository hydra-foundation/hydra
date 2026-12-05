<?php

declare(strict_types=1);

namespace Hydra\Auth\Events;

use Hydra\Auth\Contracts\AuthenticatableInterface;

/**
 * A browser came back after its session ended and was signed in again by its
 * remember-me cookie, on the sign-in it was remembered under.
 */
final class Remembered
{
    public function __construct(
        public readonly AuthenticatableInterface $user,
        public readonly string $signInId,
    ) {}
}

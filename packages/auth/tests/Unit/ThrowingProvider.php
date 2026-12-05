<?php

declare(strict_types=1);

namespace Hydra\Auth\Tests\Unit;

use Hydra\Auth\Contracts\AuthenticatableInterface;
use Hydra\Auth\Contracts\UserProviderInterface;
use RuntimeException;

/** A user provider whose database is down. */
class ThrowingProvider implements UserProviderInterface
{
    public function byIdentifier(int|string $id): ?AuthenticatableInterface
    {
        throw new RuntimeException('the database is down');
    }

    public function byUsername(string $username): ?AuthenticatableInterface
    {
        throw new RuntimeException('the database is down');
    }
}

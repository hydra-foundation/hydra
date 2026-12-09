<?php

declare(strict_types=1);

namespace Hydra\Auth\Tests\Unit;

use Hydra\Auth\Events\Attempting;
use Hydra\Auth\Events\EmailVerified;
use Hydra\Auth\Events\LoggedIn;
use Hydra\Auth\Events\LoggedOut;
use Hydra\Auth\Events\LoginFailed;
use Hydra\Auth\Events\PasswordReset;
use Hydra\Auth\Events\PasswordResetLinkSent;
use Hydra\Auth\Events\RecoveryCodeUsed;
use Hydra\Auth\Events\Remembered;
use Hydra\Auth\Events\TwoFactorChallenged;
use Hydra\Auth\Events\TwoFactorFailed;
use Hydra\Auth\LogAuthEventsListener;
use Hydra\Auth\Testing\FakeUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * The listener is driven with hand-built events and a fake logger, asserting
 * only the audit-trail contract: the right level, message, and context, and that
 * no password is present (the events never carry one).
 */
#[CoversClass(LogAuthEventsListener::class)]
#[CoversClass(Attempting::class)]
#[CoversClass(LoginFailed::class)]
#[CoversClass(LoggedIn::class)]
#[CoversClass(LoggedOut::class)]
#[CoversClass(PasswordResetLinkSent::class)]
#[CoversClass(PasswordReset::class)]
#[CoversClass(EmailVerified::class)]
#[CoversClass(TwoFactorChallenged::class)]
#[CoversClass(TwoFactorFailed::class)]
#[CoversClass(RecoveryCodeUsed::class)]
final class LogAuthEventsListenerTest extends TestCase
{
    private RecordingLogger $logger;
    private LogAuthEventsListener $listener;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger;
        $this->listener = new LogAuthEventsListener($this->logger);
    }

    public function test_attempting_logs_at_debug_with_the_username(): void
    {
        $this->listener->onAttempting(new Attempting('ada'));

        $this->assertSame(['debug', 'auth.attempting', ['username' => 'ada']], $this->logger->records[0]);
    }

    public function test_failed_logs_at_warning_with_the_username(): void
    {
        $this->listener->onFailed(new LoginFailed('ada'));

        $this->assertSame(['warning', 'auth.login_failed', ['username' => 'ada']], $this->logger->records[0]);
    }

    public function test_logged_in_logs_at_info_with_the_identifier(): void
    {
        $this->listener->onLoggedIn(new LoggedIn(new FakeUser(42)));

        $this->assertSame(['info', 'auth.login', ['user' => 42]], $this->logger->records[0]);
    }

    public function test_remembered_logs_at_info_with_the_identifier_and_the_sign_in(): void
    {
        $this->listener->onRemembered(new Remembered(new FakeUser(42), str_repeat('a', 32)));

        $this->assertSame(['info', 'auth.remembered', ['user' => 42, 'sign_in' => str_repeat('a', 32)]], $this->logger->records[0]);
    }

    public function test_logged_out_logs_at_info_with_the_prior_identifier(): void
    {
        $this->listener->onLoggedOut(new LoggedOut(42));

        $this->assertSame(['info', 'auth.logout', ['user' => 42]], $this->logger->records[0]);
    }

    public function test_reset_link_sent_logs_at_info_with_the_identifier(): void
    {
        $this->listener->onPasswordResetLinkSent(new PasswordResetLinkSent(new FakeUser(42)));

        $this->assertSame(['info', 'auth.reset_link_sent', ['user' => 42]], $this->logger->records[0]);
    }

    public function test_password_reset_logs_at_notice_with_the_identifier(): void
    {
        $this->listener->onPasswordReset(new PasswordReset(new FakeUser(42)));

        $this->assertSame(['notice', 'auth.password_reset', ['user' => 42]], $this->logger->records[0]);
    }

    public function test_email_verified_logs_at_info_with_the_identifier(): void
    {
        $this->listener->onEmailVerified(new EmailVerified(new FakeUser(42)));

        $this->assertSame(['info', 'auth.email_verified', ['user' => 42]], $this->logger->records[0]);
    }

    public function test_a_challenge_logs_at_info_with_the_identifier(): void
    {
        $this->listener->onTwoFactorChallenged(new TwoFactorChallenged(new FakeUser(42)));

        $this->assertSame(['info', 'auth.two_factor_challenged', ['user' => 42]], $this->logger->records[0]);
    }

    public function test_a_failed_code_logs_at_warning_with_the_identifier(): void
    {
        $this->listener->onTwoFactorFailed(new TwoFactorFailed(new FakeUser(42)));

        $this->assertSame(['warning', 'auth.two_factor_failed', ['user' => 42]], $this->logger->records[0]);
    }

    public function test_a_recovery_code_logs_at_notice_with_how_many_are_left(): void
    {
        $this->listener->onRecoveryCodeUsed(new RecoveryCodeUsed(new FakeUser(42), 3));

        $this->assertSame(['notice', 'auth.recovery_code_used', ['user' => 42, 'remaining' => 3]], $this->logger->records[0]);
    }
}

/** Captures every log call as [level, message, context] without writing anywhere. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{0: mixed, 1: string, 2: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}

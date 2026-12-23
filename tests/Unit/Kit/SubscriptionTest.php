<?php

declare(strict_types=1);

namespace Nene\Tests\Unit\Kit;

use Nene\Kit\Subscription;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Subscription.
 */
final class SubscriptionTest extends TestCase
{
    private PDO $db;
    private Subscription $sub;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('
            CREATE TABLE subscriptions (
                id                     INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id                VARCHAR(255) NOT NULL,
                plan                   VARCHAR(100) NOT NULL,
                status                 VARCHAR(20)  NOT NULL DEFAULT \'active\',
                trial_ends_at          DATETIME     DEFAULT NULL,
                current_period_ends_at DATETIME     NOT NULL,
                cancelled_at           DATETIME     DEFAULT NULL,
                created_at             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (user_id, plan)
            )
        ');
        $this->sub = new Subscription($this->db);
    }

    private function future(string $modify = '+1 month'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($modify);
    }

    private function past(string $modify = '-1 day'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($modify);
    }

    // ── subscribe ─────────────────────────────────────────────────────────────

    public function testSubscribeReturnsId(): void
    {
        $id = $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertGreaterThan(0, $id);
    }

    public function testSubscribeStatusIsActive(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertSame('active', $this->sub->status('user-1', 'pro'));
    }

    public function testSubscribeWithTrialStatusIsTrialing(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future(), $this->future('+14 days'));
        $this->assertSame('trialing', $this->sub->status('user-1', 'pro'));
    }

    public function testSubscribeIsUpsert(): void
    {
        $id1 = $this->sub->subscribe('user-1', 'pro', $this->future());
        $id2 = $this->sub->subscribe('user-1', 'pro', $this->future('+2 months'));
        $this->assertSame($id1, $id2);
    }

    public function testSubscribeThrowsOnEmptyUserId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sub->subscribe('', 'pro', $this->future());
    }

    public function testSubscribeThrowsOnEmptyPlan(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sub->subscribe('user-1', '', $this->future());
    }

    // ── cancel ────────────────────────────────────────────────────────────────

    public function testCancelSetsStatusToCancelled(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertTrue($this->sub->cancel('user-1', 'pro'));
        $this->assertSame('cancelled', $this->sub->status('user-1', 'pro'));
    }

    public function testCancelReturnsFalseIfAlreadyCancelled(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->sub->cancel('user-1', 'pro');
        $this->assertFalse($this->sub->cancel('user-1', 'pro'));
    }

    // ── renew ─────────────────────────────────────────────────────────────────

    public function testRenewExtendsSubscription(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertTrue($this->sub->renew('user-1', 'pro', $this->future('+2 months')));
        $this->assertSame('active', $this->sub->status('user-1', 'pro'));
    }

    // ── markPastDue ───────────────────────────────────────────────────────────

    public function testMarkPastDueSetsStatus(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertTrue($this->sub->markPastDue('user-1', 'pro'));
        $row = $this->sub->find('user-1', 'pro');
        // @phan-suppress-next-line PhanTypeArraySuspiciousNullable
        $this->assertSame('past_due', $row['status']);
    }

    // ── status ────────────────────────────────────────────────────────────────

    public function testStatusReturnsNullForUnknown(): void
    {
        $this->assertNull($this->sub->status('nobody', 'pro'));
    }

    public function testStatusReturnsExpiredWhenPeriodPassed(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->past());
        $this->assertSame('expired', $this->sub->status('user-1', 'pro'));
    }

    // ── isActive ──────────────────────────────────────────────────────────────

    public function testIsActiveReturnsTrueForActiveSubscription(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertTrue($this->sub->isActive('user-1'));
    }

    public function testIsActiveReturnsFalseWhenNoSubscription(): void
    {
        $this->assertFalse($this->sub->isActive('nobody'));
    }

    public function testIsActiveReturnsFalseWhenExpired(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->past());
        $this->assertFalse($this->sub->isActive('user-1'));
    }

    public function testIsActiveReturnsFalseWhenCancelled(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->sub->cancel('user-1', 'pro');
        $this->assertFalse($this->sub->isActive('user-1'));
    }

    // ── isSubscribed ──────────────────────────────────────────────────────────

    public function testIsSubscribedReturnsTrueForActivePlan(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertTrue($this->sub->isSubscribed('user-1', 'pro'));
    }

    public function testIsSubscribedReturnsFalseForDifferentPlan(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->assertFalse($this->sub->isSubscribed('user-1', 'enterprise'));
    }

    // ── listForUser ───────────────────────────────────────────────────────────

    public function testPeriodEndIsStoredInUtcWhateverZoneIsPassed(): void
    {
        $this->sub->subscribe(
            'u1',
            'pro',
            new \DateTimeImmutable('2030-02-01 00:00:00', new \DateTimeZone('Asia/Tokyo')),
            new \DateTimeImmutable('2030-01-20 09:00:00', new \DateTimeZone('Asia/Tokyo'))
        );
        $row = $this->sub->find('u1', 'pro');
        $this->assertSame('2030-01-31 15:00:00', $row['current_period_ends_at'] ?? null);
        $this->assertSame('2030-01-20 00:00:00', $row['trial_ends_at'] ?? null);

        $this->sub->renew('u1', 'pro', new \DateTimeImmutable('2030-03-01 00:00:00', new \DateTimeZone('America/New_York')));
        $row = $this->sub->find('u1', 'pro');
        $this->assertSame('2030-03-01 05:00:00', $row['current_period_ends_at'] ?? null);
    }

    public function testUtcPeriodEndInOneHourIsActiveUnderTokyoDefaultZone(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
        try {
            $utc = new \DateTimeZone('UTC');
            $this->sub->subscribe('u1', 'pro', new \DateTimeImmutable('+1 hour', $utc));
            $this->assertTrue($this->sub->isActive('u1'));
            $this->assertSame('active', $this->sub->status('u1', 'pro'));

            $this->sub->subscribe('u2', 'pro', new \DateTimeImmutable('-1 hour', $utc));
            $this->assertFalse($this->sub->isActive('u2'));
            $this->assertSame('expired', $this->sub->status('u2', 'pro'));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testTokyoPeriodEndIsJudgedTheSameUnderUtcDefaultZone(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $tokyo = new \DateTimeZone('Asia/Tokyo');
            $this->sub->subscribe('u1', 'pro', new \DateTimeImmutable('+1 hour', $tokyo));
            $this->assertTrue($this->sub->isActive('u1'));

            $this->sub->subscribe('u2', 'pro', new \DateTimeImmutable('-1 hour', $tokyo));
            $this->assertFalse($this->sub->isActive('u2'));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testCancelledAtIsUtc(): void
    {
        $this->sub->subscribe('u1', 'pro', new \DateTimeImmutable('+1 month'));
        $before = gmdate('Y-m-d H:i:s');
        $this->sub->cancel('u1', 'pro');
        $after = gmdate('Y-m-d H:i:s');
        $at    = (string)($this->sub->find('u1', 'pro')['cancelled_at'] ?? '');
        $this->assertGreaterThanOrEqual($before, $at);
        $this->assertLessThanOrEqual($after, $at);
    }

    public function testListForUserReturnsAllPlans(): void
    {
        $this->sub->subscribe('user-1', 'pro', $this->future());
        $this->sub->subscribe('user-1', 'addon', $this->future());
        $list = $this->sub->listForUser('user-1');
        $this->assertCount(2, $list);
    }

    public function testListForUserReturnsEmptyForUnknown(): void
    {
        $this->assertSame([], $this->sub->listForUser('nobody'));
    }
}

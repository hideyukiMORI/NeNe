# Subscription

`Nene\Kit\Subscription` — subscription tracking per user and plan, with a paid period, trials, renewal, cancellation, and past-due marking.

The class only records subscriptions. It does not take payments.

## Schema

```sql
CREATE TABLE subscriptions (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      VARCHAR(255) NOT NULL,
    plan         VARCHAR(100) NOT NULL,
    status       VARCHAR(20)  NOT NULL DEFAULT 'active',
    trial_ends_at  DATETIME   DEFAULT NULL,
    current_period_ends_at DATETIME NOT NULL,
    cancelled_at DATETIME     DEFAULT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, plan)
);
```

There is one row per user and plan. A user can hold several plans at the same time.

`AUTOINCREMENT` is SQLite syntax. On MySQL, write `AUTO_INCREMENT`.

## API

| Method | Description |
| --- | --- |
| `subscribe(string $userId, string $plan, \DateTimeImmutable $currentPeriodEndsAt, ?\DateTimeImmutable $trialEndsAt = null): int` | Create the subscription, or replace the existing one for the same user and plan. Returns the row ID. |
| `cancel(string $userId, string $plan): bool` | Set the status to `cancelled` and record `cancelled_at`. Returns `false` unless the stored status is `active` or `trialing`. |
| `renew(string $userId, string $plan, \DateTimeImmutable $newPeriodEndsAt): bool` | Set a new period end, set the status to `active`, and clear `cancelled_at`. Works from any status. Returns `false` if there is no row. |
| `markPastDue(string $userId, string $plan): bool` | Set the status to `past_due`. Returns `false` unless the stored status is `active`. |
| `find(string $userId, string $plan): ?array` | Get the stored row, or `null`. |
| `status(string $userId, string $plan): ?string` | Get the current status, or `null` if there is no row. Reports `expired` once the period has ended. |
| `isActive(string $userId): bool` | True if the user has an `active` or `trialing` subscription to any plan and its period has not ended. |
| `isSubscribed(string $userId, string $plan): bool` | The same check for one plan. |
| `listForUser(string $userId): array` | Get all stored rows for a user, newest `created_at` first. |

Methods that take a `$plan` trim both arguments. They throw `\InvalidArgumentException` if the user ID or the plan is empty.

## Usage

```php
use Nene\Kit\Subscription;

$sub = new Subscription($pdo);

// Subscribe
$sub->subscribe('user-1', 'pro', new \DateTimeImmutable('+1 month'));
$sub->status('user-1', 'pro');        // 'active'
$sub->isActive('user-1');             // true
$sub->isSubscribed('user-1', 'pro');  // true

// Renew
$sub->renew('user-1', 'pro', new \DateTimeImmutable('+2 months'));  // true

// A payment failed
$sub->markPastDue('user-1', 'pro');  // true
$sub->isActive('user-1');            // false

// The payment went through
$sub->renew('user-1', 'pro', new \DateTimeImmutable('+2 months'));  // true
$sub->isActive('user-1');                                           // true

// Cancel
$sub->cancel('user-1', 'pro');  // true
$sub->cancel('user-1', 'pro');  // false (already cancelled)
$sub->isActive('user-1');       // false
```

To move a user to another plan, cancel the old plan and subscribe to the new one:

```php
$sub->subscribe('user-2', 'pro', new \DateTimeImmutable('+1 month'));

$sub->cancel('user-2', 'pro');
$sub->subscribe('user-2', 'enterprise', new \DateTimeImmutable('+1 month'));

$sub->isSubscribed('user-2', 'pro');         // false
$sub->isSubscribed('user-2', 'enterprise');  // true
count($sub->listForUser('user-2'));          // 2
```

## Status values

| Status | Set by | `isActive()` / `isSubscribed()` |
| --- | --- | --- |
| `active` | `subscribe()` without a trial, `renew()` | `true` until the period ends |
| `trialing` | `subscribe()` with a trial | `true` until the period ends |
| `past_due` | `markPastDue()` | `false` |
| `cancelled` | `cancel()` | `false` |
| `expired` | Not stored. `status()` returns it for an `active` or `trialing` row whose period has ended. | `false` |

`find()` and `listForUser()` return the stored status. For a subscription whose period has ended, they still show `active` or `trialing`. Use `status()` when you need to see `expired`.

## Cancellation takes effect at once

`cancel()` does not wait for the end of the paid period. `isActive()` and `isSubscribed()` return `false` right after the call. `current_period_ends_at` keeps its value.

If users should keep access until the period ends, check the stored date as well:

```php
$sub->subscribe('user-3', 'pro', new \DateTimeImmutable('+1 month'));
$sub->cancel('user-3', 'pro');

$row = $sub->find('user-3', 'pro');

$hasAccess = $sub->isSubscribed('user-3', 'pro')
    || ($row !== null
        && $row['status'] === 'cancelled'
        && $row['current_period_ends_at'] >= gmdate('Y-m-d H:i:s'));  // true
```

## Trials

Pass a fourth argument to start a trial:

```php
$trialEnd = new \DateTimeImmutable('+14 days');

$sub->subscribe('user-4', 'pro', $trialEnd, $trialEnd);
$sub->status('user-4', 'pro');  // 'trialing'

// The user paid
$sub->renew('user-4', 'pro', new \DateTimeImmutable('+1 month'));
$sub->status('user-4', 'pro');  // 'active'
```

`trial_ends_at` is stored but never checked. Only `current_period_ends_at` ends access. If the period ends later than the trial, the subscription stays `trialing` and active after the trial date. The example uses the same date for both, so access stops when the trial ends.

## Time zones

The class stores every date in UTC. `subscribe()` and `renew()` convert the date you pass to UTC, so you can pass a date in any time zone. The checks compare the stored date with the current time in UTC. PHP's default time zone does not affect the result.

```php
$periodEnd = new \DateTimeImmutable('2030-02-01 00:00:00', new \DateTimeZone('Asia/Tokyo'));

$sub->subscribe('user-5', 'pro', $periodEnd);

$row = $sub->find('user-5', 'pro');
$row['current_period_ends_at'];  // '2030-01-31 15:00:00'
```

The dates that `find()` and `listForUser()` return are in UTC. Convert them before you show them to a user. See [Timezone handling](./timezone-handling.md).

`cancelled_at` is also written in UTC. `created_at` is set by the database with `CURRENT_TIMESTAMP`. On SQLite that is UTC.

## Key design points

- **One row per user and plan**: `UNIQUE (user_id, plan)`. `subscribe()` updates the existing row and keeps its `id` and `created_at`.
- **No history**: each change overwrites the row. Record changes elsewhere if you need them, for example in an audit log (`docs/development/audit-log.md`).
- **Expiry needs no scheduled job**: it is worked out when `status()`, `isActive()`, or `isSubscribed()` is called.
- **PDO injection**: `__construct(private readonly ?PDO $db = null)`. Without an argument, the class uses `PdoConnection::getInstance()`.

## Test patterns

```php
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id VARCHAR(255) NOT NULL,
    plan VARCHAR(100) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT \'active\',
    trial_ends_at DATETIME DEFAULT NULL,
    current_period_ends_at DATETIME NOT NULL,
    cancelled_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, plan)
)');
$sub = new Subscription($db);

// Pass a past date to test expiry
$sub->subscribe('user-1', 'pro', new \DateTimeImmutable('-1 day'));
$sub->status('user-1', 'pro');            // 'expired'
$sub->find('user-1', 'pro')['status'];    // 'active'
```

# Job Queue

`Nene\Kit\JobQueue` — a DB-backed queue for background jobs. A job has a type and a JSON payload. A worker claims one job at a time, runs it, and marks it as done or failed. Failed jobs are retried up to a limit.

## Schema

```sql
CREATE TABLE job_queue (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    type         VARCHAR(100) NOT NULL,
    payload      TEXT         NOT NULL DEFAULT '{}',
    status       VARCHAR(20)  NOT NULL DEFAULT 'pending',
    attempts     INT          NOT NULL DEFAULT 0,
    max_attempts INT          NOT NULL DEFAULT 3,
    error        TEXT         NOT NULL DEFAULT '',
    run_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    claimed_at   DATETIME     DEFAULT NULL,
    done_at      DATETIME     DEFAULT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
);
```

This is the SQLite form. MySQL needs two changes: write `AUTO_INCREMENT` instead of `AUTOINCREMENT`, and write the `TEXT` defaults as expressions (`DEFAULT ('{}')` and `DEFAULT ('')`). Keep the default on `error`, because `enqueue()` does not set that column.

## API

| Method | Description |
| --- | --- |
| `__construct(?PDO $db = null, int $maxAttempts = 3)` | Without `$db`, the class uses `PdoConnection::getInstance()`. `$maxAttempts` applies to jobs enqueued by this instance. |
| `enqueue(string $type, array $payload = [], int $delaySeconds = 0): int` | Add a job. Returns the new ID. Throws `InvalidArgumentException` if `$type` is empty or only whitespace. |
| `claim(): ?array` | Take the next due job and mark it `running`. Returns `null` if it did not get a job. |
| `complete(int $jobId): bool` | `running` → `done`. |
| `fail(int $jobId, string $error = ''): bool` | `running` → `pending` if attempts remain, otherwise `running` → `failed`. |
| `release(int $jobId): bool` | `running` → `pending`, with no delay. |
| `find(int $jobId): ?array` | Get one job by ID, or `null`. |
| `listPending(int $limit = 20, ?string $type = null): array` | List pending jobs that are due, optionally of one type. |
| `count(?string $status = null): int` | Count all jobs, or the jobs with one status. |
| `purgeCompleted(int $days): int` | Delete `done` and `failed` jobs that ended more than `$days` days ago. Returns the number of deleted rows. |

`complete()`, `fail()` and `release()` return `false` and change nothing if the job is not `running`.

`claim()` and `find()` return every column of the row. `listPending()` returns `id`, `type`, `payload`, `status`, `attempts`, `run_at` and `created_at`. In all three, `payload` is already decoded to an array.

## Status values

| Status | Meaning |
| --- | --- |
| `pending` | Waiting to be claimed. This includes delayed jobs and jobs waiting for a retry. |
| `running` | Claimed by a worker. |
| `done` | Finished successfully. |
| `failed` | The last allowed attempt failed. The job is not retried. |

## Usage

```php
use Nene\Kit\JobQueue;

$jq = new JobQueue($pdo);

// Enqueue
$id = $jq->enqueue('send_email', ['to' => 'user@example.com']);
$jq->enqueue('send_reminder', ['user_id' => 42], delaySeconds: 3600); // due in 1 hour

// Claim and finish one job
$job = $jq->claim();
// ['id' => 1, 'type' => 'send_email', 'payload' => ['to' => 'user@example.com'],
//  'status' => 'running', 'attempts' => 1, 'max_attempts' => 3, ...]

if ($job !== null) {
    // ... do the work ...
    $jq->complete((int)$job['id']); // true
}

// Inspect
$jq->find($id)['status'];  // 'done'
$jq->count('pending');     // 1 — the delayed reminder
$jq->listPending(10);      // [] — the reminder is not due yet
$jq->count();              // 2
```

## Worker script

NeNe does not ship a worker. The script below runs every due job and then exits, so it can be started from cron. Save it as, for example, `cli/jobWorker.php`.

```php
<?php

declare(strict_types=1);

use Nene\Kit\JobQueue;
use Nene\Xion\EnvLoader;
use Nene\Xion\Initialize;

require_once dirname(__DIR__) . '/vendor/autoload.php';

EnvLoader::loadIfExists(dirname(__DIR__) . '/.env');
Initialize::init();
date_default_timezone_set('Asia/Tokyo'); // must match htdocs/index.php

// One handler per job type. A handler throws an exception to report a failure.
$handlers = [
    'send_email' => static function (array $payload): void {
        // ... send the email to $payload['to'] ...
    },
];

$jq = new JobQueue();

while (true) {
    $job = $jq->claim();

    if ($job === null) {
        if ($jq->listPending(1) === []) {
            break; // no job is due
        }
        continue; // another worker took the job first; try again
    }

    $jobId = (int)$job['id'];

    try {
        $handler = $handlers[$job['type']]
            ?? throw new \RuntimeException('Unknown job type: ' . $job['type']);
        $handler($job['payload']);
    } catch (\Throwable $e) {
        $jq->fail($jobId, $e->getMessage());
        continue;
    }

    $jq->complete($jobId);
}
```

To keep the worker running instead, replace `break;` with `sleep(1); continue;`.

`claim()` cannot filter by type. Every worker needs a handler for every type in the table.

## Several workers

`claim()` runs two statements, without a transaction:

1. `SELECT` the ID of the due `pending` job with the earliest `run_at`, then the lowest `id`.
2. `UPDATE` that row to `running`, only if its status is still `pending`.

If two workers select the same job at the same moment, only the first `UPDATE` changes the row. The other worker gets `null`. This has two effects:

- While a job is `running`, no other worker can claim it.
- `null` does not always mean that the queue is empty. The worker script calls `listPending(1)` to tell the two cases apart.

The class does not guarantee the following:

- **A job runs only once.** A job can run again after `fail()` or `release()`. Write handlers so that running them twice is safe.
- **Only the current owner can finish a job.** The table does not record which worker claimed a job. If you release a job while its first worker is still running, that worker can still call `complete()` or `fail()` on it, even after another worker has claimed it.
- **The retry delay is always kept.** The `UPDATE` checks `status` but not `run_at`. Suppose worker B selects a job, and worker A then claims it and fails it before B's `UPDATE`. The job is `pending` again, so B claims it at once, without the delay.
- **Jobs finish in order.** Jobs are claimed in order, but several workers run them at the same time.

## Retries

`claim()` adds 1 to `attempts`. `fail()` then compares `attempts` with `max_attempts`:

- `attempts < max_attempts`: the job goes back to `pending`. The next run is delayed by `attempts` × 60 seconds.
- `attempts >= max_attempts`: the job becomes `failed`.

With the default of 3 attempts:

| Failed attempt | Result |
| --- | --- |
| 1st | `pending`, due in 60 seconds |
| 2nd | `pending`, due in 120 seconds |
| 3rd | `failed` |

`fail()` stores its message in `error`. The message stays there if a later attempt succeeds.

`max_attempts` is saved with the job when it is enqueued. The `$maxAttempts` value of the worker's own instance does not change it:

```php
$jq = new JobQueue($pdo, maxAttempts: 5);
$jq->enqueue('sync_stock'); // up to 5 attempts, whichever worker runs it
```

## Jobs left in `running`

If a worker process dies, its job stays `running`. Nothing resets it automatically, and `claim()` does not return it. Find old rows by `claimed_at` and release them:

```php
// Choose a limit longer than your slowest job.
$limit = (new \DateTimeImmutable())->modify('-30 minutes')->format('Y-m-d H:i:s');

$stmt = $pdo->prepare(
    "SELECT id FROM job_queue WHERE status = 'running' AND claimed_at < :limit"
);
$stmt->execute([':limit' => $limit]);

foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $jobId) {
    $jq->release((int)$jobId);
}
```

`release()` keeps `attempts` as it is and does not check `max_attempts`. A job that kills its worker every time is therefore released and claimed again without a limit. To count the crash as a failed attempt, call `fail()` instead of `release()`.

## Time zone

`run_at` and `claimed_at` are written in PHP's default time zone, not in UTC. `claim()` and `listPending()` compare `run_at` with the current time in that same zone. Use one time zone in every process that uses the queue. `htdocs/index.php` sets `Asia/Tokyo`. If a worker runs in UTC, it sees jobs enqueued from the web 9 hours late.

`done_at` and `created_at` are written by the database with `CURRENT_TIMESTAMP`, which is UTC in SQLite. `purgeCompleted()` compares `done_at` with a time in PHP's zone, so its cutoff can be off by the difference between the two zones. With `Asia/Tokyo` and SQLite, rows are deleted up to 9 hours early.

## Cleanup

```php
$jq->purgeCompleted(30); // delete done and failed jobs that ended more than 30 days ago
```

`pending` and `running` jobs are never deleted.

## Test patterns

```php
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Create the job_queue table (see schema above)
$jq = new JobQueue($db, 3);
```

A retried job is not due for at least 60 seconds. To test the next attempt without waiting, move `run_at` into the past:

```php
$id = $jq->enqueue('ping');
$jq->claim();
$jq->fail($id, 'timeout');
$jq->claim(); // null — due in 60 seconds

$db->exec("UPDATE job_queue SET run_at = '2000-01-01 00:00:00' WHERE id = {$id}");
$jq->claim()['attempts']; // 2
```

## Related

- `class/kit/JobQueue.php` — implementation.
- `tests/Unit/Kit/JobQueueTest.php` — unit tests (SQLite `:memory:`).
- `docs/development/distributed-lock.md` — run only one copy of a scheduled script at a time.
- `docs/development/timezone-handling.md` — storing and converting datetimes.

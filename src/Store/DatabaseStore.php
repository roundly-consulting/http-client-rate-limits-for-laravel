<?php

declare(strict_types=1);

namespace RoundlyConsulting\HttpClientRateLimits\Store;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use RoundlyConsulting\Crypto\Hash\Digest;
use RoundlyConsulting\Crypto\Hash\HashAlgorithm;
use RoundlyConsulting\HttpClientRateLimits\DataTransferObjects\AttemptResult;
use RoundlyConsulting\HttpClientRateLimits\Models\RateLimitHit;
use RoundlyConsulting\HttpClientRateLimits\Models\RateLimitOwner;
use RoundlyConsulting\HttpClientRateLimits\Support\Windows;
use Throwable;

/**
 * Shares rate-limit state through two database tables, for apps that run only a
 * file/database cache and have no Redis. Backed by Eloquent (never the DB facade)
 * on the host's default connection, or the one named in `database_connection`.
 *
 * `attempt()` runs in a transaction that first writes the owner row of every limit key it
 * touches (sorted, one at a time): that write takes the row lock on MySQL/MariaDB and
 * Postgres and the database write lock on SQLite, so a second worker's attempt on the same
 * key waits until the first has checked AND recorded. Owner rows are created race-free
 * through their unique `owner` column.
 *
 * On MySQL/MariaDB the attempt reads penalties and hits with locking reads. Their default
 * REPEATABLE READ answers a plain read from the snapshot the transaction's first read took —
 * before a later owner lock was won, or while a host transaction it runs in was open — and
 * would miss hits other workers committed since. A locking read sees the latest commit.
 *
 * Keys are stored as given while they fit the 255-character `owner` columns. A longer one (or
 * one that starts like the hashed form) is stored as `sha256:` + its SHA-256 (crypto-for-laravel's
 * `Digest`), the same way for hits and owner rows, so it neither overflows the column nor shares
 * a row with another key.
 */
final class DatabaseStore implements Store
{
    /** One day (the largest supported window) plus a generous margin, in milliseconds. */
    protected const RETENTION_MS = (86_400 + 3_600) * 1_000;

    /** How often a penalty write re-creates an owner row a concurrent sweep deleted. */
    protected const PENALTY_ATTEMPTS = 3;

    /** Retries when the engine picks this transaction as a deadlock victim. */
    protected const TRANSACTION_ATTEMPTS = 3;

    /** The length of both `owner` columns (`string()`: varchar(255)). */
    protected const OWNER_MAX_LENGTH = 255;

    /** Marks a key stored as its hash. */
    protected const HASHED_OWNER_PREFIX = 'sha256:';

    public function __construct(protected ?string $connection = null) {}

    public function attempt(array $limits, int $timestamp): AttemptResult
    {
        $result = $this->connection()->transaction(function () use ($limits, $timestamp): AttemptResult {
            $penalties = $this->lockOwners(Windows::ownerKeys($limits), $timestamp);

            $locking = $this->readsNeedLocks();

            $result = Windows::evaluate(
                $limits,
                $timestamp,
                fn (string $owner, int $since): array => $this->readHits($owner, $since, $locking),
                static fn (string $owner): ?int => $penalties[$owner] ?? null,
            );

            if (! $result->allowed) {
                return $result;
            }

            foreach (Windows::storeKeys($limits) as $storeKey) {
                $this->hitRows()->create(['owner' => $this->column($storeKey), 'hit_at' => $timestamp]);
            }

            foreach ($limits as $limit) {
                if ($limit->shouldTrim()) {
                    $this->clear($limit->storeKey(), $timestamp - $limit->timespanLengthInMs());
                }
            }

            return $result;
        }, self::TRANSACTION_ATTEMPTS);

        if ($result->allowed) {
            // Outside the transaction: the sweep touches other keys' rows and must never
            // wait on a lock while holding ours.
            $this->sweepQuietly($timestamp);
        }

        return $result;
    }

    public function hit(string $owner, int $timestamp): void
    {
        $this->hitRows()->create([
            'owner' => $this->column($owner),
            'hit_at' => $timestamp,
        ]);

        $this->sweepQuietly($timestamp);
    }

    /**
     * @return list<int>
     */
    public function hits(string $owner): array
    {
        return $this->hitsSince($owner, 0);
    }

    /**
     * @return list<int>
     */
    public function hitsSince(string $owner, int $timestamp): array
    {
        return $this->readHits($owner, $timestamp, locking: false);
    }

    /**
     * @return list<int>
     */
    protected function readHits(string $owner, int $timestamp, bool $locking): array
    {
        $hits = $this->hitRows()
            ->where('owner', $this->column($owner))
            ->where('hit_at', '>=', $timestamp)
            ->when($locking, static fn (Builder $query): Builder => $query->sharedLock())
            ->orderBy('hit_at')
            ->pluck('hit_at')
            ->all();

        $list = [];

        foreach ($hits as $hit) {
            $list[] = (int) $hit;
        }

        return $list;
    }

    public function clear(string $owner, int $timestamp): void
    {
        $this->hitRows()
            ->withTrashed()
            ->where('owner', $this->column($owner))
            ->where('hit_at', '<=', $timestamp)
            ->forceDelete();
    }

    /**
     * Records the penalty so a concurrent sweep can't drop it: a new row is created holding it
     * (a penalised row is never swept), and an existing row gets one conditional UPDATE, which
     * keeps the later penalty without a read-modify-write race. When a sweep deletes the row
     * between the two statements, the UPDATE matches nothing and the insert runs again.
     */
    public function penalizeUntil(string $owner, int $timestamp): void
    {
        $column = $this->column($owner);
        $model = $this->ownerRows()->getModel();

        for ($attempt = 0; $attempt < self::PENALTY_ATTEMPTS; $attempt++) {
            $now = $model->fromDateTime($model->freshTimestamp());

            $inserted = $this->ownerRows()->insertOrIgnore([
                'owner' => $column,
                'penalized_until' => $timestamp,
                'touched_at' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted > 0) {
                return;
            }

            $updated = $this->ownerRows()
                ->where('owner', $column)
                ->where(static function (Builder $query) use ($timestamp): void {
                    $query->whereNull('penalized_until')->orWhere('penalized_until', '<', $timestamp);
                })
                ->update(['penalized_until' => $timestamp]);

            if ($updated > 0 || $this->ownerRows()->where('owner', $column)->where('penalized_until', '>=', $timestamp)->exists()) {
                return;
            }
        }

        // Swept again and again: only a penalty already in the past can be, so nothing is lost.
    }

    public function penalizedUntil(string $owner): ?int
    {
        $value = $this->ownerRows()->where('owner', $this->column($owner))->value('penalized_until');

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Take the lock on each owner row, in the given (sorted) order so overlapping attempts
     * can never deadlock, and return the penalties read under it.
     *
     * @param  list<string>  $owners
     * @return array<string, int|null>
     */
    protected function lockOwners(array $owners, int $timestamp): array
    {
        $penalties = [];
        $locking = $this->readsNeedLocks();

        foreach ($owners as $owner) {
            if ($this->touch($owner, $timestamp) === 0) {
                // First use of this key: create its row (a concurrent creator loses on the
                // unique index and reads ours), then write it to hold the lock.
                $this->ensureOwner($owner, $timestamp);
                $this->touch($owner, $timestamp);
            }

            $value = $this->ownerRows()
                ->where('owner', $this->column($owner))
                ->when($locking, static fn (Builder $query): Builder => $query->sharedLock())
                ->value('penalized_until');
            $penalties[$owner] = is_numeric($value) ? (int) $value : null;
        }

        return $penalties;
    }

    /**
     * Whether reads inside an attempt must lock to see the latest commit: on MySQL/MariaDB,
     * whose REPEATABLE READ default otherwise reads an older snapshot. Postgres reads committed
     * data per statement, and SQLite holds the whole database while the attempt runs.
     */
    protected function readsNeedLocks(): bool
    {
        return in_array($this->connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    protected function touch(string $owner, int $timestamp): int
    {
        return $this->ownerRows()->where('owner', $this->column($owner))->update(['touched_at' => $timestamp]);
    }

    protected function ensureOwner(string $owner, int $touchedAt): void
    {
        $this->ownerRows()->createOrFirst(['owner' => $this->column($owner)], ['touched_at' => $touchedAt]);
    }

    /**
     * The value a key is stored under in an `owner` column: the key while it fits and cannot be
     * mistaken for a hash, else `sha256:` + its SHA-256 (71 characters).
     */
    protected function column(string $owner): string
    {
        if (strlen($owner) <= self::OWNER_MAX_LENGTH && ! str_starts_with($owner, self::HASHED_OWNER_PREFIX)) {
            return $owner;
        }

        return self::HASHED_OWNER_PREFIX.new Digest(HashAlgorithm::Sha256)->hex($owner);
    }

    /**
     * Sweep, reporting a failure instead of throwing it: the hit is already committed, so the
     * slot is taken and the caller must be told it was allowed.
     */
    protected function sweepQuietly(int $timestamp): void
    {
        try {
            $this->sweep($timestamp);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Drop hits (of any owner) older than the largest window, and owner rows nothing has
     * used for as long and whose penalty has passed, so both tables stay bounded.
     */
    protected function sweep(int $timestamp): void
    {
        $this->hitRows()
            ->withTrashed()
            ->where('hit_at', '<', $timestamp - self::RETENTION_MS)
            ->forceDelete();

        $this->ownerRows()
            ->where('touched_at', '<', $timestamp - self::RETENTION_MS)
            ->where(static function (Builder $query) use ($timestamp): void {
                $query->whereNull('penalized_until')->orWhere('penalized_until', '<', $timestamp);
            })
            ->forceDelete();
    }

    /**
     * @return Builder<RateLimitHit>
     */
    protected function hitRows(): Builder
    {
        return RateLimitHit::on($this->connection);
    }

    /**
     * Owner rows count whatever their soft-delete state: the lock must hold regardless.
     *
     * @return Builder<RateLimitOwner>
     */
    protected function ownerRows(): Builder
    {
        return RateLimitOwner::on($this->connection)->withTrashed();
    }

    protected function connection(): Connection
    {
        return (new RateLimitHit)->setConnection($this->connection)->getConnection();
    }
}

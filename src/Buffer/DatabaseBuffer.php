<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Buffer;

use Yii;
use yii\db\Connection;
use yii\db\Query;
use yii\di\Instance;

/**
 * One row per trace. Every step is a single statement: no transaction and no
 * lock is held while a trace is sent.
 *
 * Reads go to the master: a replica may not have the claim yet.
 */
class DatabaseBuffer extends TraceBuffer
{
    public const TABLE = '{{%perfbase_traces}}';

    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    private const SAVEPOINT = 'perfbase_trace';

    public function location(): string
    {
        return $this->db()->getSchema()->getRawTableName($this->table());
    }

    public function db(): Connection
    {
        /** @var Connection $db */
        $db = Instance::ensure($this->settings['connection'] ?? 'db', Connection::class);

        return $db;
    }

    public function table(): string
    {
        $table = $this->settings['table'] ?? '';

        return is_string($table) && $table !== '' ? $table : self::TABLE;
    }

    protected function isolated(\Closure $store): void
    {
        $db = $this->db();

        // Query logs and profiles would hold a copy of the trace.
        $logging = $db->enableLogging;
        $profiling = $db->enableProfiling;
        $db->enableLogging = $db->enableProfiling = false;

        try {
            if ($db->getTransaction() === null) {
                $store();
                return;
            }

            // A savepoint: on PostgreSQL a failed statement would otherwise spoil the app's transaction.
            $db->getSchema()->createSavepoint(self::SAVEPOINT);
            try {
                $store();
            } catch (\Throwable $e) {
                $db->getSchema()->rollBackSavepoint(self::SAVEPOINT);
                throw $e;
            }
            $db->getSchema()->releaseSavepoint(self::SAVEPOINT);
        } finally {
            $db->enableLogging = $logging;
            $db->enableProfiling = $profiling;
        }
    }

    protected function write(array $header, string $payload): void
    {
        $db = $this->db();

        // Written out, as insert() would first read the table's schema.
        $db->createCommand(
            'INSERT INTO ' . $db->quoteTableName($this->table())
            . ' ([[uuid]], [[payload]], [[extension_version]], [[wire_version]], [[created_at]], [[size]])'
            . ' VALUES (:uuid, :payload, :extension_version, :wire_version, :created_at, :size)',
            [
                ':uuid' => $header['id'],
                // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns streams.
                ':payload' => base64_encode($payload),
                ':extension_version' => $header['v'],
                ':wire_version' => $header['w'],
                ':created_at' => $header['t'],
                ':size' => strlen($payload),
            ]
        )->execute();
    }

    public function count(): int
    {
        return (int) $this->master(function (Connection $db) {
            return (new Query())->from($this->table())->count('*', $db);
        });
    }

    public function bytes(): int
    {
        return (int) $this->master(function (Connection $db) {
            return (new Query())->from($this->table())->sum('[[size]]', $db);
        });
    }

    public function newest(): ?string
    {
        $row = $this->master(function (Connection $db) {
            return (new Query())->from($this->table())->select('payload')
                ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])->limit(1)->one($db);
        });
        $payload = is_array($row) ? base64_decode((string) $row['payload'], true) : false;

        return $payload === false ? null : $payload;
    }

    public function claim(string $token): ?array
    {
        $now = time();
        /** @var array<int, array<string, mixed>> $candidates */
        $candidates = $this->master(function (Connection $db) use ($now) {
            return (new Query())->select(['id', 'size'])->from($this->table())->where($this->free($now))
                ->orderBy(['created_at' => SORT_ASC, 'id' => SORT_ASC])->limit(self::BATCH_TRACES)->all($db);
        });

        if ($candidates === []) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row['size'];
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $ids[] = $groups[$group][] = (int) $row['id'];
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $this->db()->createCommand()->update(
            $this->table(),
            ['claim' => $token, 'claimed_until' => $now + self::CLAIM_SECONDS],
            ['and', ['id' => $ids], $this->free($now)]
        )->execute();

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $this->master(function (Connection $db) use ($group, $token) {
                return (new Query())->from($this->table())->where(['id' => $group, 'claim' => $token])
                    ->orderBy(['created_at' => SORT_ASC, 'id' => SORT_ASC])->all($db);
            });

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string) $row['payload'], true);

                $trace = [
                    'key' => (int) $row['id'],
                    'id' => (string) $row['uuid'],
                    'w' => (int) $row['wire_version'],
                    'v' => (string) $row['extension_version'],
                    't' => (string) $row['created_at'],
                    'payload' => $payload,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row['size']
                    || $trace['id'] === ''
                    || $trace['v'] === ''
                    || $trace['w'] <= 0
                    || self::header($trace) === null
                ) {
                    $damaged[] = (int) $row['id'];
                    continue;
                }

                $traces[] = $trace;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        $this->db()->createCommand()->update(
            $this->table(),
            ['claim' => null, 'claimed_until' => null],
            ['claim' => $token]
        )->execute();
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->db()->createCommand()->delete($this->table(), ['id' => $keys])->execute();
        }
    }

    public function expire(int $before): int
    {
        return $this->db()->createCommand()->delete(
            $this->table(),
            ['and', ['<', 'created_at', gmdate('Y-m-d\TH:i:s\Z', $before)], $this->free(time())]
        )->execute();
    }

    public function clear(): int
    {
        return $this->db()->createCommand()->delete($this->table())->execute();
    }

    /**
     * @param callable(Connection): mixed $read
     * @return mixed
     */
    private function master(callable $read)
    {
        return $this->db()->useMaster($read);
    }

    /**
     * The condition for a row that no run holds.
     *
     * @return array<int, mixed>
     */
    private function free(int $now): array
    {
        return ['or', ['claim' => null], ['<=', 'claimed_until', $now]];
    }
}

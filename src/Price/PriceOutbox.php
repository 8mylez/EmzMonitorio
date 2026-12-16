<?php declare(strict_types=1);

namespace Emz\Monitorio\Price;

use Doctrine\DBAL\Connection;
use Emz\Monitorio\Stock\Ulid;

/**
 * Outbox des Preis-Pushs (`emz_monitorio_price_outbox`), Zugriff per DBAL.
 *
 * Anders als die Stock-Outbox sendet sie streng in Entstehungsreihenfolge:
 * Ein Batch im Backoff, in der Lease oder in der Pause haelt alle neueren
 * zurueck. So ueberholt keine Meldung eine aeltere, und eine Pause betrifft
 * nur den Preis-Push.
 *
 * Je Schreibvorgang entsteht eine Zeile. Noch nie gesendete Zeilen fasst
 * claimNext() zu Batches bis 500 Events zusammen. Eine einmal gesendete Zeile
 * behaelt batchId und Events, damit Wiederholungen idempotent bleiben.
 */
final class PriceOutbox
{
    public const MAX_EVENTS_PER_BATCH = 500;

    /**
     * Grenze der Event-JSONs eines Batches. Haelt den Request-Body auch bei
     * langen Integrationsnamen unter den 256 KiB der Annahme.
     */
    public const MAX_BATCH_BYTES = 200 * 1024;

    /**
     * Zeiten stehen in UTC: Ortszeit waere beim Zurueckstellen der Uhr eine
     * Stunde lang mehrdeutig.
     */
    private const TIME_FORMAT = 'Y-m-d H:i:s.v';
    private const CLAIM_LEASE_SECONDS = 120;
    private const ORDER = 'COALESCE(sort_key, id), split_path, id';
    private const JSON_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Legt Events als neue, noch nie gesendete Zeilen ab, je Zeile hoechstens
     * 500 Events und MAX_BATCH_BYTES.
     *
     * @param list<array<string, mixed>> $events
     */
    public function insert(array $events, ?\DateTimeImmutable $now = null): void
    {
        $chunk = [];
        $bytes = 0;

        foreach ($events as $event) {
            $size = \strlen(json_encode($event, self::JSON_FLAGS)) + 1;

            if ($chunk !== [] && (\count($chunk) >= self::MAX_EVENTS_PER_BATCH || $bytes + $size > self::MAX_BATCH_BYTES)) {
                $this->insertRow($chunk, null, '', null, $now);
                $chunk = [];
                $bytes = 0;
            }

            $chunk[] = $event;
            $bytes += $size;
        }

        if ($chunk !== []) {
            $this->insertRow($chunk, null, '', null, $now);
        }
    }

    /**
     * Leerer Batch, der Monitorio einen neuen coverageSince-Wert ankuendigt.
     */
    public function insertAnnouncement(?\DateTimeImmutable $now = null): void
    {
        $this->insertRow([], null, '', null, $now);
    }

    /**
     * Beansprucht den aeltesten Batch, wenn er faellig ist. Ist er es nicht,
     * liefert die Methode null - neuere Batches warten.
     *
     * Ist der aelteste Batch noch nie gesendet worden, haengt sie die direkt
     * folgenden, ebenfalls nie gesendeten Zeilen an, bis die Grenzen erreicht
     * sind.
     *
     * @return array{id: int, batch_id: string, events: string, event_count: int, attempts: int}|null
     */
    public function claimNext(?\DateTimeImmutable $now = null): ?array
    {
        $nowFormatted = self::after($now, 0);
        $lease = self::after($now, self::CLAIM_LEASE_SECONDS);

        $head = $this->connection->fetchAssociative(
            'SELECT id, batch_id, events, event_count, attempts, next_retry_at,
                    (next_retry_at IS NULL OR next_retry_at <= :now) AS due
             FROM emz_monitorio_price_outbox ORDER BY ' . self::ORDER . ' LIMIT 1',
            ['now' => $nowFormatted]
        );

        if ($head === false || !(bool) $head['due']) {
            return null;
        }

        if (!self::isUnsent($head)) {
            return $this->claimSent($head, $lease, $nowFormatted);
        }

        return $this->claimMerged($head, $lease);
    }

    public function delete(int $id): void
    {
        $this->connection->executeStatement('DELETE FROM emz_monitorio_price_outbox WHERE id = :id', ['id' => $id]);
    }

    public function scheduleRetry(int $id, int $delaySeconds, ?\DateTimeImmutable $now = null): void
    {
        $this->connection->executeStatement(
            'UPDATE emz_monitorio_price_outbox SET attempts = attempts + 1, next_retry_at = :nextRetryAt WHERE id = :id',
            ['id' => $id, 'nextRetryAt' => self::after($now, $delaySeconds)]
        );
    }

    /**
     * Pausiert den Versand (401/403). Es genuegt, den aeltesten Batch
     * zurueckzustellen: Wegen der strengen Reihenfolge warten alle anderen
     * hinter ihm.
     */
    public function pause(int $id, int $delaySeconds, ?\DateTimeImmutable $now = null): void
    {
        $this->connection->executeStatement(
            'UPDATE emz_monitorio_price_outbox SET next_retry_at = :nextRetryAt WHERE id = :id',
            ['id' => $id, 'nextRetryAt' => self::after($now, $delaySeconds)]
        );
    }

    /**
     * 413: teilt den Batch in zwei Batches mit neuen batchIds. Die Haelften
     * erben seinen Platz in der Reihenfolge, sind sofort faellig und werden
     * nicht wieder zusammengefasst. Einen Batch mit hoechstens einem Event
     * verwirft die Methode.
     *
     * @param array{id: int, events: string} $batch
     *
     * @return bool false, wenn der Batch verworfen wurde
     */
    public function split(array $batch, ?\DateTimeImmutable $now = null): bool
    {
        $events = json_decode($batch['events'], true, 512, \JSON_THROW_ON_ERROR);

        if (!\is_array($events) || \count($events) <= 1) {
            $this->delete($batch['id']);

            return false;
        }

        $half = (int) ceil(\count($events) / 2);
        $dueAt = $now ?? new \DateTimeImmutable();

        $this->connection->transactional(function () use ($batch, $events, $half, $dueAt): void {
            $row = $this->connection->fetchAssociative(
                'SELECT COALESCE(sort_key, id) AS position, split_path, created_at
                 FROM emz_monitorio_price_outbox WHERE id = :id',
                ['id' => $batch['id']]
            );

            if ($row === false) {
                return;
            }

            $createdAt = new \DateTimeImmutable((string) $row['created_at'], new \DateTimeZone('UTC'));
            $path = (string) $row['split_path'];
            $this->insertRow(\array_slice($events, 0, $half), (int) $row['position'], $path . '0', $dueAt, $createdAt);
            $this->insertRow(\array_slice($events, $half), (int) $row['position'], $path . '1', $dueAt, $createdAt);
            $this->delete($batch['id']);
        });

        return true;
    }

    public function countOpen(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM emz_monitorio_price_outbox');
    }

    /**
     * Retention: verwirft Batches, die aelter als $maxAgeSeconds sind, und
     * danach die aeltesten, solange mehr als $maxEvents Events offen sind.
     *
     * @return array{batches: int, events: int} verworfene Batches und Events
     */
    public function purgeExpired(int $maxAgeSeconds, int $maxEvents, ?\DateTimeImmutable $now = null): array
    {
        $threshold = self::after($now, -$maxAgeSeconds);

        $expired = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS batches, COALESCE(SUM(event_count), 0) AS events
             FROM emz_monitorio_price_outbox WHERE created_at < :threshold',
            ['threshold' => $threshold]
        );
        $this->connection->executeStatement(
            'DELETE FROM emz_monitorio_price_outbox WHERE created_at < :threshold',
            ['threshold' => $threshold]
        );

        $overflow = $this->purgeOverflow($maxEvents);

        return [
            'batches' => (int) ($expired['batches'] ?? 0) + $overflow['batches'],
            'events' => (int) ($expired['events'] ?? 0) + $overflow['events'],
        ];
    }

    /**
     * Verwirft die aeltesten Batches, bis hoechstens $maxEvents Events offen sind.
     *
     * @return array{batches: int, events: int}
     */
    private function purgeOverflow(int $maxEvents): array
    {
        $excess = (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(event_count), 0) FROM emz_monitorio_price_outbox'
        ) - $maxEvents;

        $purged = ['batches' => 0, 'events' => 0];
        while ($excess > 0) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, event_count FROM emz_monitorio_price_outbox ORDER BY ' . self::ORDER . ' LIMIT 500'
            );

            $doomed = [];
            foreach ($rows as $row) {
                if ($excess <= 0) {
                    break;
                }

                $doomed[] = $row;
                $excess -= (int) $row['event_count'];
                $purged['events'] += (int) $row['event_count'];
            }

            if ($doomed === []) {
                break;
            }

            $this->deleteRows($doomed);
            $purged['batches'] += \count($doomed);
        }

        return $purged;
    }

    /**
     * @param array<string, mixed> $head
     *
     * @return array{id: int, batch_id: string, events: string, event_count: int, attempts: int}|null
     */
    private function claimSent(array $head, string $lease, string $nowFormatted): ?array
    {
        $claimed = $this->connection->executeStatement(
            'UPDATE emz_monitorio_price_outbox SET next_retry_at = :lease
             WHERE id = :id AND (next_retry_at IS NULL OR next_retry_at <= :now)',
            ['lease' => $lease, 'id' => $head['id'], 'now' => $nowFormatted]
        );

        return $claimed === 1 ? self::batch($head) : null;
    }

    /**
     * @param array<string, mixed> $head
     *
     * @return array{id: int, batch_id: string, events: string, event_count: int, attempts: int}|null
     */
    private function claimMerged(array $head, string $lease): ?array
    {
        $followers = $this->mergeableFollowers($head);

        $events = json_decode((string) $head['events'], true, 512, \JSON_THROW_ON_ERROR);
        foreach ($followers as $follower) {
            array_push($events, ...json_decode((string) $follower['events'], true, 512, \JSON_THROW_ON_ERROR));
        }

        $merged = ['events' => json_encode($events, self::JSON_FLAGS), 'event_count' => \count($events)] + $head;

        $claimed = $this->connection->transactional(function () use ($merged, $followers, $lease): bool {
            // Nur wenn die Zeile noch nie gesendet wurde: Ein paralleler
            // Worker, der schneller war, hat next_retry_at bereits gesetzt.
            $updated = $this->connection->executeStatement(
                'UPDATE emz_monitorio_price_outbox SET events = :events, event_count = :eventCount, next_retry_at = :lease
                 WHERE id = :id AND attempts = 0 AND next_retry_at IS NULL',
                ['events' => $merged['events'], 'eventCount' => $merged['event_count'], 'lease' => $lease, 'id' => $merged['id']]
            );

            if ($updated !== 1) {
                return false;
            }

            $this->deleteRows($followers);

            return true;
        });

        return $claimed ? self::batch($merged) : null;
    }

    /**
     * Zeilen, die sich an $head anhaengen lassen: direkt folgend, noch nie
     * gesendet und zusammen innerhalb der Grenzen.
     *
     * @param array<string, mixed> $head
     *
     * @return list<array<string, mixed>>
     */
    private function mergeableFollowers(array $head): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, events, event_count, attempts, next_retry_at FROM emz_monitorio_price_outbox
             WHERE id <> :id ORDER BY ' . self::ORDER . ' LIMIT ' . self::MAX_EVENTS_PER_BATCH,
            ['id' => $head['id']]
        );

        $eventCount = (int) $head['event_count'];
        $bytes = \strlen((string) $head['events']);
        $followers = [];
        foreach ($rows as $row) {
            $eventCount += (int) $row['event_count'];
            $bytes += \strlen((string) $row['events']);

            if (!self::isUnsent($row) || $eventCount > self::MAX_EVENTS_PER_BATCH || $bytes > self::MAX_BATCH_BYTES) {
                break;
            }

            $followers[] = $row;
        }

        return $followers;
    }

    /**
     * IDs als Integer direkt in die Abfrage: Array-Parameter heissen in
     * DBAL 3 (Shopware 6.5) und DBAL 4 (Shopware 6.7) verschieden.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function deleteRows(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        $this->connection->executeStatement(
            'DELETE FROM emz_monitorio_price_outbox WHERE id IN (' . implode(',', $ids) . ')'
        );
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function insertRow(
        array $events,
        ?int $sortKey,
        string $splitPath,
        ?\DateTimeImmutable $nextRetryAt,
        ?\DateTimeImmutable $createdAt,
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO emz_monitorio_price_outbox
                (sort_key, split_path, batch_id, events, event_count, attempts, next_retry_at, created_at)
             VALUES (:sortKey, :splitPath, :batchId, :events, :eventCount, 0, :nextRetryAt, :createdAt)',
            [
                'sortKey' => $sortKey,
                'splitPath' => $splitPath,
                'batchId' => Ulid::generate(),
                'events' => json_encode($events, self::JSON_FLAGS),
                'eventCount' => \count($events),
                'nextRetryAt' => $nextRetryAt !== null ? self::after($nextRetryAt, 0) : null,
                'createdAt' => self::after($createdAt, 0),
            ]
        );
    }

    /**
     * Noch nie gesendet: weder wiederholt noch beansprucht noch pausiert.
     *
     * @param array<string, mixed> $row
     */
    private static function isUnsent(array $row): bool
    {
        return (int) $row['attempts'] === 0 && $row['next_retry_at'] === null;
    }

    /**
     * $now plus $seconds im Speicherformat, in UTC.
     */
    private static function after(?\DateTimeImmutable $now, int $seconds): string
    {
        return ($now ?? new \DateTimeImmutable())
            ->setTimezone(new \DateTimeZone('UTC'))
            ->modify(\sprintf('%+d seconds', $seconds))
            ->format(self::TIME_FORMAT);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: int, batch_id: string, events: string, event_count: int, attempts: int}
     */
    private static function batch(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'batch_id' => (string) $row['batch_id'],
            'events' => (string) $row['events'],
            'event_count' => (int) $row['event_count'],
            'attempts' => (int) $row['attempts'],
        ];
    }
}

<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Emz\Monitorio\Price\PriceOutbox;

final class PriceOutboxTest extends PriceDbTestCase
{
    public function testInsertCreatesRowsOfAtMost500Events(): void
    {
        $this->outbox()->insert(self::events(1201));

        self::assertSame([500, 500, 201], array_map(
            static fn (array $row): int => (int) $row['event_count'],
            self::fetchPriceOutboxRows()
        ));
    }

    public function testInsertKeepsRowsWithinTheByteLimit(): void
    {
        $events = self::events(400);
        foreach ($events as &$event) {
            $event['writerKind'] = 'integration';
            $event['writerLabel'] = str_repeat('Ä', 255);
        }
        unset($event);

        $this->outbox()->insert($events);

        $rows = self::fetchPriceOutboxRows();
        self::assertGreaterThan(1, \count($rows));
        self::assertSame(400, array_sum(array_map(static fn (array $row): int => (int) $row['event_count'], $rows)));
        foreach ($rows as $row) {
            self::assertLessThanOrEqual(PriceOutbox::MAX_BATCH_BYTES, \strlen((string) $row['events']));
        }
    }

    public function testClaimMergesUnsentRowsInOrder(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(2, offset: 0));
        $outbox->insert(self::events(3, offset: 2));
        $outbox->insert(self::events(1, offset: 5));
        $headBatchId = self::fetchPriceOutboxRows()[0]['batch_id'];

        $batch = $outbox->claimNext();

        self::assertNotNull($batch);
        self::assertSame($headBatchId, $batch['batch_id']);
        self::assertSame(6, $batch['event_count']);
        self::assertSame(
            array_map(static fn (int $n): string => self::productId($n), range(0, 5)),
            array_column(json_decode($batch['events'], true), 'productId')
        );
        self::assertSame(1, $outbox->countOpen(), 'Die angehaengten Zeilen gehen im ersten Batch auf.');
        self::assertSame($batch['events'], self::fetchPriceOutboxRows()[0]['events'], 'Gespeichert wird, was gesendet wird.');
    }

    public function testMergeStopsAtTheEventLimit(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(300));
        $outbox->insert(self::events(300, offset: 300));

        $batch = $outbox->claimNext();

        self::assertSame(300, $batch['event_count'] ?? null);
        self::assertSame(2, $outbox->countOpen());
    }

    public function testSentBatchKeepsBatchIdAndEvents(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(2));
        $first = $outbox->claimNext();
        self::assertNotNull($first);
        $outbox->scheduleRetry($first['id'], 30);

        $outbox->insert(self::events(1, offset: 2));
        self::makePriceOutboxDue();
        $retry = $outbox->claimNext();

        self::assertNotNull($retry);
        self::assertSame($first['batch_id'], $retry['batch_id']);
        self::assertSame($first['events'], $retry['events']);
        self::assertSame(1, $retry['attempts']);
        self::assertSame(2, $outbox->countOpen(), 'Der neue Batch wird nicht an einen gesendeten angehaengt.');
    }

    public function testOlderBatchInBackoffHoldsBackNewerBatches(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(1));
        $first = $outbox->claimNext();
        self::assertNotNull($first);
        $outbox->scheduleRetry($first['id'], 60);
        $outbox->insert(self::events(1, offset: 1));

        self::assertNull($outbox->claimNext(), 'Ein neuerer Batch darf einen aelteren im Backoff nicht ueberholen.');
        self::assertSame($first['batch_id'], $outbox->claimNext(new \DateTimeImmutable('+61 seconds'))['batch_id'] ?? null);
    }

    public function testLeaseBlocksASecondClaim(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(1));

        self::assertNotNull($outbox->claimNext());
        self::assertNull($outbox->claimNext());
        self::assertNotNull($outbox->claimNext(new \DateTimeImmutable('+121 seconds')), 'Nach Ablauf der Lease geht der Batch erneut raus.');
    }

    public function testPauseHoldsBackAllBatches(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(1));
        $outbox->insert(self::events(1, offset: 1));
        $first = $outbox->claimNext();
        self::assertNotNull($first);
        $outbox->insert(self::events(1, offset: 2));

        $outbox->pause($first['id'], 3600);

        self::assertNull($outbox->claimNext());
        self::assertNull($outbox->claimNext(new \DateTimeImmutable('+3599 seconds')));
        self::assertSame($first['batch_id'], $outbox->claimNext(new \DateTimeImmutable('+3601 seconds'))['batch_id'] ?? null);
    }

    public function testSplitHalvesKeepTheirPlaceInTheOrder(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(4));
        $first = $outbox->claimNext();
        self::assertNotNull($first);
        $outbox->insert(self::events(1, offset: 4));

        self::assertTrue($outbox->split($first));
        $firstHalf = $outbox->claimNext(new \DateTimeImmutable('+1 second'));
        self::assertNotNull($firstHalf);
        self::assertTrue($outbox->split($firstHalf));

        $order = [];
        while (($batch = $outbox->claimNext(new \DateTimeImmutable('+1 second'))) !== null) {
            $order[] = array_column(json_decode($batch['events'], true), 'productId');
            $outbox->delete($batch['id']);
        }

        self::assertSame([
            [self::productId(0)],
            [self::productId(1)],
            [self::productId(2), self::productId(3)],
            [self::productId(4)],
        ], $order);
    }

    public function testSplitGivesNewBatchIds(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(3));
        $batch = $outbox->claimNext();
        self::assertNotNull($batch);

        $outbox->split($batch);

        $rows = self::fetchPriceOutboxRows();
        self::assertCount(2, $rows);
        self::assertNotContains($batch['batch_id'], array_column($rows, 'batch_id'));
        self::assertSame([2, 1], array_map(static fn (array $row): int => (int) $row['event_count'], $rows));
    }

    public function testSplitDiscardsASingleEventBatch(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(1));
        $batch = $outbox->claimNext();
        self::assertNotNull($batch);

        self::assertFalse($outbox->split($batch));
        self::assertSame(0, $outbox->countOpen());
    }

    public function testRetentionDropsExpiredBatches(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(3), new \DateTimeImmutable('-4 days'));
        $outbox->insert(self::events(2, offset: 3));

        self::assertSame(['batches' => 1, 'events' => 3], $outbox->purgeExpired(259200, 100000));
        self::assertSame(1, $outbox->countOpen());
    }

    public function testOverflowDropsOldestBatchesUntilWithinLimit(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(3));
        $outbox->insert(self::events(2, offset: 3));
        $outbox->insert(self::events(4, offset: 5));

        self::assertSame(['batches' => 2, 'events' => 5], $outbox->purgeExpired(259200, 5));

        $rows = self::fetchPriceOutboxRows();
        self::assertCount(1, $rows);
        self::assertSame(4, (int) $rows[0]['event_count']);
    }

    public function testTimesAreStoredInUtc(): void
    {
        $outbox = $this->outbox();
        $outbox->insert(self::events(1), new \DateTimeImmutable('2026-12-16 10:15:00.500', new \DateTimeZone('Europe/Berlin')));

        self::assertSame('2026-12-16 09:15:00.500', self::fetchPriceOutboxRows()[0]['created_at']);

        $batch = $outbox->claimNext(new \DateTimeImmutable('2026-12-16 10:20:00.000', new \DateTimeZone('Europe/Berlin')));
        self::assertNotNull($batch);
        self::assertSame('2026-12-16 09:22:00.000', self::fetchPriceOutboxRows()[0]['next_retry_at'], 'Lease von 120 s in UTC');
    }

    private function outbox(): PriceOutbox
    {
        $connection = self::connection();
        \assert($connection !== null);

        return new PriceOutbox($connection);
    }
}

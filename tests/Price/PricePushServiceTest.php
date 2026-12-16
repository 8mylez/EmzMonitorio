<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Emz\Monitorio\Price\MonitorioPriceClient;
use Emz\Monitorio\Price\PriceCoverage;
use Emz\Monitorio\Price\PriceOutbox;
use Emz\Monitorio\Price\PricePushConfig;
use Emz\Monitorio\Price\PricePushService;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PricePushServiceTest extends PriceDbTestCase
{
    use PriceConfigFactory;

    private const OCCURRED_AT = '2026-12-16T09:15:00.123+00:00';
    private const INTEGRATION_ID = '0189f2f3a4b5c6d7e8f9a0b1c2d3e4aa';

    public function testSendsOneEventPerProduct(): void
    {
        $sent = [];
        $service = $this->service([new MockResponse('', ['http_code' => 204])], $sent);

        $service->enqueueChanges([self::productId(1), self::productId(2)], self::OCCURRED_AT, 'admin', null);
        self::assertTrue($service->flushOutbox());

        self::assertCount(1, $sent);
        self::assertSame('https://app.monitorio.de/ingest/price/7', $sent[0]['url']);
        self::assertSame(['Authorization: Bearer token'], $sent[0]['authorization']);

        $body = json_decode($sent[0]['body'], true);
        self::assertSame(['batchId', 'coverageSince', 'events'], array_keys($body));
        self::assertSame(26, \strlen($body['batchId']));
        self::assertSame([self::productId(1), self::productId(2)], array_column($body['events'], 'productId'));
        self::assertSame(['eventId', 'occurredAt', 'productId', 'writerKind', 'writerLabel'], array_keys($body['events'][0]));
        self::assertSame(self::OCCURRED_AT, $body['events'][0]['occurredAt']);
        self::assertSame('admin', $body['events'][0]['writerKind']);
        self::assertSame('', $body['events'][0]['writerLabel']);
        self::assertNotSame($body['events'][0]['eventId'], $body['events'][1]['eventId']);
        self::assertSame([], self::fetchPriceOutboxRows());
    }

    public function testIntegrationNameBecomesTheWriterLabel(): void
    {
        self::insertIntegration(self::INTEGRATION_ID, 'ERP-Connector');
        $sent = [];
        $service = $this->service([], $sent);

        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'integration', self::INTEGRATION_ID);
        $service->enqueueChanges([self::productId(2)], self::OCCURRED_AT, 'integration', 'ffffffffffffffffffffffffffffffff');
        $service->flushOutbox();

        $events = json_decode($sent[0]['body'], true)['events'];
        self::assertSame(['ERP-Connector', ''], array_column($events, 'writerLabel'));
        self::assertSame(['integration', 'integration'], array_column($events, 'writerKind'));
    }

    public function testBatchesHoldAtMost500Events(): void
    {
        $sent = [];
        $service = $this->service([], $sent);

        $service->enqueueChanges(array_map(self::productId(...), range(1, 1200)), self::OCCURRED_AT, 'system', null);
        $service->flushOutbox();

        self::assertSame([500, 500, 200], array_map(
            static fn (array $request): int => \count(json_decode($request['body'], true)['events']),
            $sent
        ));
    }

    public function testTransientErrorRetriesWithTheSameBatchIdAndBlocksNewerBatches(): void
    {
        $sent = [];
        $service = $this->service([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('', ['http_code' => 204]),
        ], $sent);

        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'system', null);
        self::assertFalse($service->flushOutbox());
        $service->enqueueChanges([self::productId(2)], self::OCCURRED_AT, 'system', null);
        $service->flushOutbox();

        self::assertCount(1, $sent, 'Der neuere Batch wartet, solange der aeltere im Backoff ist.');
        $rows = self::fetchPriceOutboxRows();
        self::assertSame(1, (int) $rows[0]['attempts']);

        self::makePriceOutboxDue();
        self::assertTrue($service->flushOutbox());

        self::assertCount(3, $sent);
        self::assertSame($sent[0]['body'], $sent[1]['body'], 'Die Wiederholung sendet denselben Batch.');
        self::assertSame([self::productId(2)], array_column(json_decode($sent[2]['body'], true)['events'], 'productId'));
    }

    public function testRetryAfterIsHonoured(): void
    {
        $sent = [];
        $service = $this->service([new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '120']])], $sent);

        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'system', null);
        $service->flushOutbox();

        $nextRetryAt = new \DateTimeImmutable((string) self::fetchPriceOutboxRows()[0]['next_retry_at'], new \DateTimeZone('UTC'));
        self::assertEqualsWithDelta(time() + 120, $nextRetryAt->getTimestamp(), 5);
    }

    public function testTransportErrorSchedulesARetry(): void
    {
        $sent = [];
        $service = $this->service([new MockResponse('', ['error' => 'connection refused'])], $sent);

        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'system', null);
        self::assertFalse($service->flushOutbox());

        self::assertSame(1, (int) self::fetchPriceOutboxRows()[0]['attempts']);
    }

    public function testBadRequestDiscardsTheBatchAndContinues(): void
    {
        $logger = $this->spyLogger();
        $sent = [];
        $service = $this->service([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['http_code' => 400]),
            new MockResponse('', ['http_code' => 204]),
        ], $sent, $logger);

        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'system', null);
        $service->flushOutbox();
        $service->enqueueChanges([self::productId(2)], self::OCCURRED_AT, 'system', null);
        self::makePriceOutboxDue();
        self::assertTrue($service->flushOutbox());

        self::assertCount(3, $sent);
        self::assertSame([], self::fetchPriceOutboxRows());
        self::assertContains('error', array_column($logger->records, 'level'));
    }

    public function testPayloadTooLargeSplitsIntoNewBatches(): void
    {
        $sent = [];
        $service = $this->service([
            new MockResponse('', ['http_code' => 413]),
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('', ['http_code' => 204]),
        ], $sent);

        $service->enqueueChanges(array_map(self::productId(...), range(1, 3)), self::OCCURRED_AT, 'system', null);
        self::assertTrue($service->flushOutbox());

        self::assertCount(3, $sent);
        $original = json_decode($sent[0]['body'], true);
        $partA = json_decode($sent[1]['body'], true);
        $partB = json_decode($sent[2]['body'], true);
        self::assertSame($original['events'], array_merge($partA['events'], $partB['events']));
        self::assertNotSame($original['batchId'], $partA['batchId']);
        self::assertNotSame($partA['batchId'], $partB['batchId']);
    }

    public function testUnauthorizedPausesOnlyThePricePush(): void
    {
        $connection = self::connection();
        \assert($connection !== null);
        $connection->executeStatement(
            "INSERT INTO emz_monitorio_stock_outbox (batch_id, payload, event_count, attempts, next_retry_at, created_at)
             VALUES ('01STOCKBATCH0000000000000A', '{}', 1, 0, NULL, '2026-12-16 09:00:00.000')"
        );

        $notifications = $this->createMock(EntityRepository::class);
        $notifications->expects(self::once())->method('create');

        $sent = [];
        $service = $this->service([new MockResponse('', ['http_code' => 401])], $sent, null, null, $notifications);

        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'system', null);
        $service->enqueueChanges([self::productId(2)], self::OCCURRED_AT, 'system', null);
        self::assertFalse($service->flushOutbox());
        $service->flushOutbox();

        self::assertCount(1, $sent);
        $nextRetryAt = new \DateTimeImmutable((string) self::fetchPriceOutboxRows()[0]['next_retry_at'], new \DateTimeZone('UTC'));
        self::assertEqualsWithDelta(time() + 3600, $nextRetryAt->getTimestamp(), 5);
        self::assertNull(
            $connection->fetchOne('SELECT next_retry_at FROM emz_monitorio_stock_outbox'),
            'Die Pause des Preis-Pushs haelt den Bestands-Push nicht an.'
        );
    }

    public function testInactivePushSendsNothing(): void
    {
        $sent = [];
        $service = $this->service([], $sent, null, $this->priceConfig(enabled: false));

        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'system', null);
        $service->runMaintenance();

        self::assertSame([], $sent);
        self::assertCount(1, self::fetchPriceOutboxRows(), 'Abgelegtes bleibt fuer das Wiedereinschalten liegen.');
    }

    public function testMaintenanceDropsExpiredBatchesAndSendsTheRest(): void
    {
        $logger = $this->spyLogger();
        $sent = [];
        $service = $this->service([], $sent, $logger);
        $this->outbox()->insert(self::events(2), new \DateTimeImmutable('-4 days'));
        $service->enqueueChanges([self::productId(9)], self::OCCURRED_AT, 'system', null);

        $service->runMaintenance();

        self::assertCount(1, $sent);
        self::assertSame([self::productId(9)], array_column(json_decode($sent[0]['body'], true)['events'], 'productId'));
        self::assertStringContainsString('discarded 1 undeliverable outbox batches with 2 events', $logger->records[0]['message']);
    }

    public function testFirstSendAnnouncesCoverageWithAnEmptyBatch(): void
    {
        $sent = [];
        $service = $this->service([], $sent);

        self::assertTrue($service->flushOutbox());
        $service->flushOutbox();

        self::assertCount(1, $sent, 'Die Ankuendigung geht einmal raus.');
        $body = json_decode($sent[0]['body'], true);
        self::assertSame([], $body['events']);
        self::assertSame(PriceCoverage::toRfc3339((string) self::fetchCoverage()['coverage_since']), $body['coverageSince']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $body['coverageSince']);
    }

    public function testNewCoverageIsAnnouncedImmediately(): void
    {
        $sent = [];
        $service = $this->service([], $sent);
        $service->flushOutbox();

        $this->coverage()->markGap(new \DateTimeImmutable('+1 minute'));
        $service->flushOutbox();

        self::assertCount(2, $sent);
        self::assertNotSame(
            json_decode($sent[0]['body'], true)['coverageSince'],
            json_decode($sent[1]['body'], true)['coverageSince']
        );
        self::assertSame([], json_decode($sent[1]['body'], true)['events']);
    }

    public function testPendingBatchCarriesTheNewValueInsteadOfAnAnnouncement(): void
    {
        $sent = [];
        $service = $this->service([new MockResponse('', ['http_code' => 503])], $sent);
        $service->enqueueChanges([self::productId(1)], self::OCCURRED_AT, 'system', null);
        $service->flushOutbox();

        $this->coverage()->markGap(new \DateTimeImmutable('+1 minute'));
        self::makePriceOutboxDue();
        $service->flushOutbox();

        self::assertCount(2, $sent, 'Keine leere Ankuendigung, der wiederholte Batch traegt den Wert.');
        $first = json_decode($sent[0]['body'], true);
        $retry = json_decode($sent[1]['body'], true);
        self::assertSame($first['batchId'], $retry['batchId']);
        self::assertSame($first['events'], $retry['events']);
        self::assertGreaterThan($first['coverageSince'], $retry['coverageSince'], 'coverageSince wird beim Senden gelesen.');
    }

    /**
     * @return iterable<string, array{list<MockResponse>, int}>
     */
    public static function lostBatches(): iterable
    {
        yield '400' => [[new MockResponse('', ['http_code' => 400])], 1];
        yield '413 mit einem Event' => [[new MockResponse('', ['http_code' => 413])], 1];
    }

    /**
     * @dataProvider lostBatches
     *
     * @param list<MockResponse> $responses
     */
    public function testLostEventsRestartCoverage(array $responses, int $products): void
    {
        $sent = [];
        $service = $this->service($responses, $sent);
        $service->enqueueChanges(array_map(self::productId(...), range(1, $products)), self::OCCURRED_AT, 'system', null);

        $service->flushOutbox();

        self::assertCount(2, $sent, 'Nach dem Verlust kuendigt ein leerer Batch den neuen Wert an.');
        $lost = json_decode($sent[0]['body'], true);
        $announcement = json_decode($sent[1]['body'], true);
        self::assertSame([], $announcement['events']);
        self::assertGreaterThan($lost['coverageSince'], $announcement['coverageSince']);
    }

    public function testRejectedAnnouncementIsNotRepeated(): void
    {
        $sent = [];
        $service = $this->service([new MockResponse('', ['http_code' => 400])], $sent);

        $service->flushOutbox();
        $coverage = self::fetchCoverage();
        $service->flushOutbox();

        self::assertCount(1, $sent);
        self::assertSame($coverage, self::fetchCoverage(), 'Eine abgelehnte leere Ankuendigung ist kein Verlust.');
        self::assertSame([], self::fetchPriceOutboxRows());
    }

    public function testRetentionRestartsCoverage(): void
    {
        $sent = [];
        $service = $this->service([], $sent);
        $service->flushOutbox();
        $before = self::fetchCoverage();
        $this->outbox()->insert(self::events(2), new \DateTimeImmutable('-4 days'));

        $service->runMaintenance();

        self::assertNotSame($before['coverage_since'] ?? null, self::fetchCoverage()['coverage_since'] ?? null);
        self::assertCount(2, $sent);
        self::assertSame([], json_decode($sent[1]['body'], true)['events']);
    }

    /**
     * @param list<MockResponse> $responses
     * @param list<array{url: string, body: string, authorization: list<string>}> $sent
     */
    private function service(
        array $responses,
        array &$sent,
        ?LoggerInterface $logger = null,
        ?PricePushConfig $config = null,
        ?EntityRepository $notifications = null,
    ): PricePushService {
        $connection = self::connection();
        \assert($connection !== null);
        $config ??= $this->priceConfig();

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent, &$responses): MockResponse {
            $sent[] = [
                'url' => $url,
                'body' => (string) $options['body'],
                'authorization' => $options['normalized_headers']['authorization'] ?? [],
            ];

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 204]);
        });

        return new PricePushService(
            $config,
            new PriceOutbox($connection),
            new PriceCoverage($connection),
            new MonitorioPriceClient($httpClient, $config),
            $connection,
            $logger ?? new NullLogger(),
            $notifications
        );
    }

    private function coverage(): PriceCoverage
    {
        $connection = self::connection();
        \assert($connection !== null);

        return new PriceCoverage($connection);
    }

    private function outbox(): PriceOutbox
    {
        $connection = self::connection();
        \assert($connection !== null);

        return new PriceOutbox($connection);
    }

    private function spyLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: string, message: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };
    }
}

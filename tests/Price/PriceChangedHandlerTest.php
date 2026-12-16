<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Emz\Monitorio\Price\Message\PriceChangedHandler;
use Emz\Monitorio\Price\Message\PriceChangedMessage;
use Emz\Monitorio\Price\MonitorioPriceClient;
use Emz\Monitorio\Price\PriceCoverage;
use Emz\Monitorio\Price\PriceOutbox;
use Emz\Monitorio\Price\PricePushConfig;
use Emz\Monitorio\Price\PricePushService;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PriceChangedHandlerTest extends PriceDbTestCase
{
    use PriceConfigFactory;

    public function testStoresTheChangeAndSendsIt(): void
    {
        $sent = [];
        $handler = $this->handler($this->priceConfig(), $sent);

        $handler(new PriceChangedMessage([self::productId(1), self::productId(2)], '2026-12-16T09:15:00.123+00:00', 'system'));

        self::assertCount(1, $sent);
        $events = json_decode($sent[0], true)['events'];
        self::assertSame([self::productId(1), self::productId(2)], array_column($events, 'productId'));
        self::assertSame(['2026-12-16T09:15:00.123+00:00', '2026-12-16T09:15:00.123+00:00'], array_column($events, 'occurredAt'));
        self::assertSame([], self::fetchPriceOutboxRows());
    }

    public function testDoesNothingWhileThePushIsInactive(): void
    {
        $sent = [];
        $handler = $this->handler($this->priceConfig(enabled: false), $sent);

        $handler(new PriceChangedMessage([self::productId(1)], '2026-12-16T09:15:00.123+00:00', 'system'));

        self::assertSame([], $sent);
        self::assertSame([], self::fetchPriceOutboxRows());
    }

    public function testSendingErrorsDoNotRetryTheMessage(): void
    {
        $sent = [];
        $handler = $this->handler($this->priceConfig(), $sent, new \RuntimeException('unexpected'));

        $handler(new PriceChangedMessage([self::productId(1)], '2026-12-16T09:15:00.123+00:00', 'system'));

        self::assertCount(1, self::fetchPriceOutboxRows(), 'Die Outbox behaelt den Batch.');
    }

    /**
     * @param list<string> $sent
     */
    private function handler(PricePushConfig $config, array &$sent, ?\Throwable $failure = null): PriceChangedHandler
    {
        $connection = self::connection();
        \assert($connection !== null);

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent, $failure): MockResponse {
            if ($failure !== null) {
                throw $failure;
            }

            $sent[] = (string) $options['body'];

            return new MockResponse('', ['http_code' => 204]);
        });

        $service = new PricePushService(
            $config,
            new PriceOutbox($connection),
            new PriceCoverage($connection),
            new MonitorioPriceClient($httpClient, $config),
            $connection,
            new NullLogger()
        );

        return new PriceChangedHandler($config, $service, new NullLogger());
    }
}

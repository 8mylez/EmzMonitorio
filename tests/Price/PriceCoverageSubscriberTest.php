<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Emz\Monitorio\Price\Message\PriceChangedMessage;
use Emz\Monitorio\Price\Message\PricePushFlushMessage;
use Emz\Monitorio\Price\PriceCoverage;
use Emz\Monitorio\Price\Subscriber\PriceCoverageSubscriber;
use Psr\Log\NullLogger;
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigChangedEvent;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;

final class PriceCoverageSubscriberTest extends PriceDbTestCase
{
    use PriceConfigFactory;

    private const SALES_CHANNEL_ID = '0189f2f3a4b5c6d7e8f9a0b1c2d3e4aa';

    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function changes(): iterable
    {
        yield 'Preis-Push eingeschaltet' => ['EmzMonitorio.config.pricePushEnabled', false, true];
        yield 'Preis-Push ausgeschaltet' => ['EmzMonitorio.config.pricePushEnabled', true, false];
        yield 'Preis-Push erstmals eingeschaltet' => ['EmzMonitorio.config.pricePushEnabled', null, true];
        yield 'Projekt gewechselt' => ['EmzMonitorio.config.projectId', 7, 8];
        yield 'Projekt erstmals gesetzt' => ['EmzMonitorio.config.projectId', null, 7];
        yield 'Token gesetzt' => ['EmzMonitorio.config.ingestToken', '', 'secret'];
        yield 'Token geaendert' => ['EmzMonitorio.config.ingestToken', 'old', 'new'];
        yield 'Monitorio-URL geaendert' => ['EmzMonitorio.config.monitorioBaseUrl', '', 'https://staging.monitorio.test'];
        yield 'Transport gewechselt' => ['EmzMonitorio.config.useDedicatedTransport', true, false];
    }

    /**
     * @dataProvider changes
     */
    public function testChangedConfigurationRestartsCoverage(string $key, mixed $old, mixed $new): void
    {
        if ($old !== null) {
            self::insertSystemConfig($key, $old);
        }
        $bus = $this->busSpy();

        $this->subscriber($bus)->onBeforeConfigChanged(new BeforeSystemConfigChangedEvent($key, $new, null));

        self::assertNotNull(self::fetchCoverage());
        self::assertCount(1, $bus->messages);
        self::assertInstanceOf(PricePushFlushMessage::class, $bus->messages[0]);
    }

    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function nonChanges(): iterable
    {
        yield 'Schalter unveraendert' => ['EmzMonitorio.config.pricePushEnabled', true, true];
        yield 'Schalter als String' => ['EmzMonitorio.config.pricePushEnabled', false, 'false'];
        yield 'Schalter-Default beim Plugin-Update' => ['EmzMonitorio.config.pricePushEnabled', null, false];
        yield 'Token unveraendert' => ['EmzMonitorio.config.ingestToken', 'secret', 'secret'];
        yield 'Token mit Leerzeichen' => ['EmzMonitorio.config.ingestToken', 'secret', ' secret '];
        yield 'Projekt als String' => ['EmzMonitorio.config.projectId', 7, '7'];
        yield 'anderer Schluessel' => ['EmzMonitorio.config.jsErrorTrackingEnabled', false, true];
    }

    /**
     * @dataProvider nonChanges
     */
    public function testUnchangedOrForeignConfigurationKeepsCoverage(string $key, mixed $old, mixed $new): void
    {
        if ($old !== null) {
            self::insertSystemConfig($key, $old);
        }
        $bus = $this->busSpy();

        $this->subscriber($bus)->onBeforeConfigChanged(new BeforeSystemConfigChangedEvent($key, $new, null));

        self::assertNull(self::fetchCoverage());
        self::assertSame([], $bus->messages);
    }

    public function testSalesChannelValuesAreIgnored(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onBeforeConfigChanged(
            new BeforeSystemConfigChangedEvent('EmzMonitorio.config.pricePushEnabled', true, self::SALES_CHANNEL_ID)
        );

        self::assertNull(self::fetchCoverage());
    }

    public function testPermanentlyFailedPriceMessageRestartsCoverage(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onMessageFailed($this->failedEvent(new PriceChangedMessage(['a'], '2026-12-16T09:15:00.000+00:00', 'system')));

        self::assertNotNull(self::fetchCoverage());
        self::assertCount(1, $bus->messages);
    }

    public function testRetriedOrForeignMessagesKeepCoverage(): void
    {
        $bus = $this->busSpy();
        $retried = $this->failedEvent(new PriceChangedMessage(['a'], '2026-12-16T09:15:00.000+00:00', 'system'));
        $retried->setForRetry();

        $this->subscriber($bus)->onMessageFailed($retried);
        $this->subscriber($bus)->onMessageFailed($this->failedEvent(new PricePushFlushMessage()));

        self::assertNull(self::fetchCoverage());
        self::assertSame([], $bus->messages);
    }

    public function testFailuresDoNotBreakTheConfigurationSave(): void
    {
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('transport down');
            }
        };

        $this->subscriber($bus)->onBeforeConfigChanged(
            new BeforeSystemConfigChangedEvent('EmzMonitorio.config.pricePushEnabled', true, null)
        );

        self::assertNotNull(self::fetchCoverage(), 'Die Luecke ist vermerkt, auch wenn die Ankuendigung nicht rausging.');
    }

    private function subscriber(MessageBusInterface $bus): PriceCoverageSubscriber
    {
        $connection = self::connection();
        \assert($connection !== null);

        return new PriceCoverageSubscriber(new PriceCoverage($connection), $connection, $bus, $this->priceConfig(), new NullLogger());
    }

    private function failedEvent(object $message): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent(new Envelope($message), 'low_priority', new \RuntimeException('failed'));
    }

    /**
     * @return MessageBusInterface&object{messages: list<object>}
     */
    private function busSpy(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            /** @var list<object> */
            public array $messages = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;

                return new Envelope($message);
            }
        };
    }
}

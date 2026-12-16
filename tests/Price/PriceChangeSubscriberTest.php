<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Doctrine\DBAL\Connection;
use Emz\Monitorio\Price\Message\PriceChangedMessage;
use Emz\Monitorio\Price\PriceCoverage;
use Emz\Monitorio\Price\Subscriber\PriceChangeSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Api\Context\ContextSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;
use Shopware\Core\Framework\MessageQueue\LowPriorityMessageInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final class PriceChangeSubscriberTest extends TestCase
{
    use PriceConfigFactory;

    private const PRODUCT_A = '0189f2f3a4b5c6d7e8f9a0b1c2d3e4f5';
    private const PRODUCT_B = '0189f2f3a4b5c6d7e8f9a0b1c2d3e4f6';
    private const PRICE_ID = '0189f2f3a4b5c6d7e8f9a0b1c2d3e4aa';

    public function testPriceInProductPayloadDispatchesMessage(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product', [$this->writeResult(self::PRODUCT_A, ['price' => []])]),
        ]));

        self::assertCount(1, $bus->messages);
        $message = $bus->messages[0];
        self::assertSame([self::PRODUCT_A], $message->productIds);
        self::assertSame('system', $message->writerKind);
        self::assertNull($message->integrationId);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/',
            $message->occurredAt,
            'occurredAt: RFC 3339 in UTC mit Millisekunden'
        );
    }

    public function testPurchasePricesAndInsertCount(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product', [
                $this->writeResult(self::PRODUCT_A, ['purchasePrices' => null]),
                $this->writeResult(self::PRODUCT_B, ['price' => [], 'name' => 'Neu'], EntityWriteResult::OPERATION_INSERT),
            ]),
        ]));

        self::assertSame([self::PRODUCT_A, self::PRODUCT_B], $bus->messages[0]->productIds);
    }

    public function testProductWithoutPriceFieldsIsIgnored(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product', [$this->writeResult(self::PRODUCT_A, ['stock' => 5, 'name' => 'Neu'])]),
        ]));

        self::assertSame([], $bus->messages);
    }

    public function testUnrelatedEntitiesAreIgnored(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('order', [$this->writeResult(self::PRODUCT_A, ['price' => []])]),
        ]));

        self::assertSame([], $bus->messages);
    }

    public function testAdvancedPriceUsesProductIdFromPayload(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product_price', [$this->writeResult(self::PRICE_ID, ['productId' => self::PRODUCT_A, 'price' => []])]),
            // Bestandsaenderung eines anderen Artikels im selben Vorgang
            $this->written('product', [$this->writeResult(self::PRODUCT_B, ['stock' => 3])]),
        ]));

        self::assertSame([self::PRODUCT_A], $bus->messages[0]->productIds);
    }

    public function testAdvancedPriceWithoutProductIdFallsBackToProductResults(): void
    {
        $bus = $this->busSpy();

        // Aendern nur ueber die ID: Shopware ergaenzt das Artikel-Ergebnis
        // mit leerem Payload (EntityWriteResultFactory::resolveParents).
        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product_price', [$this->writeResult(self::PRICE_ID, ['quantityStart' => 5])]),
            $this->written('product', [$this->writeResult(self::PRODUCT_A, [])]),
        ]));

        self::assertSame([self::PRODUCT_A], $bus->messages[0]->productIds);
    }

    public function testDeletedAdvancedPriceReportsItsProduct(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            new EntityDeletedEvent('product_price', [
                $this->writeResult(['id' => self::PRICE_ID, 'versionId' => Defaults::LIVE_VERSION], [], EntityWriteResult::OPERATION_DELETE),
            ], $this->context()),
            $this->written('product', [$this->writeResult(['id' => self::PRODUCT_A, 'versionId' => Defaults::LIVE_VERSION], [])]),
        ]));

        self::assertSame([self::PRODUCT_A], $bus->messages[0]->productIds);
    }

    public function testDeletedProductIsNotReported(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            new EntityDeletedEvent('product', [$this->writeResult(self::PRODUCT_A, [], EntityWriteResult::OPERATION_DELETE)], $this->context()),
            new EntityDeletedEvent('product_price', [
                $this->writeResult(self::PRICE_ID, ['productId' => self::PRODUCT_A], EntityWriteResult::OPERATION_DELETE),
            ], $this->context()),
        ]));

        self::assertSame([], $bus->messages);
    }

    public function testProductIsReportedOnce(): void
    {
        $bus = $this->busSpy();

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product', [$this->writeResult(self::PRODUCT_A, ['price' => []])]),
            $this->written('product_price', [$this->writeResult(self::PRICE_ID, ['productId' => self::PRODUCT_A])]),
        ]));

        self::assertSame([self::PRODUCT_A], $bus->messages[0]->productIds);
    }

    public function testNonLiveVersionIsIgnored(): void
    {
        $bus = $this->busSpy();
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM], Uuid::randomHex());

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product', [$this->writeResult(self::PRODUCT_A, ['price' => []])], $context),
        ], $context));

        self::assertSame([], $bus->messages);
    }

    public function testInactivePushIsIgnored(): void
    {
        $event = $this->container([$this->written('product', [$this->writeResult(self::PRODUCT_A, ['price' => []])])]);

        foreach ([['enabled' => null], ['enabled' => 'false'], ['ingestToken' => ''], ['projectId' => 0]] as $arguments) {
            $bus = $this->busSpy();
            (new PriceChangeSubscriber($bus, $this->priceConfig(...$arguments), $this->coverage(), new NullLogger()))->onWritten($event);

            self::assertSame([], $bus->messages, json_encode($arguments, \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @return iterable<string, array{ContextSource, string, string|null}>
     */
    public static function sources(): iterable
    {
        yield 'Integration' => [new AdminApiSource(null, self::PRICE_ID), 'integration', self::PRICE_ID];
        yield 'Integration mit Benutzer' => [new AdminApiSource(self::PRODUCT_B, self::PRICE_ID), 'integration', self::PRICE_ID];
        yield 'Admin-Benutzer' => [new AdminApiSource(self::PRODUCT_B), 'admin', null];
        yield 'Admin API ohne Benutzer und Integration' => [new AdminApiSource(null), 'other', null];
        yield 'System' => [new SystemSource(), 'system', null];
        yield 'Store API' => [new SalesChannelApiSource(self::PRODUCT_B), 'other', null];
    }

    /**
     * @dataProvider sources
     */
    public function testWriterFromContextSource(ContextSource $source, string $writerKind, ?string $integrationId): void
    {
        $bus = $this->busSpy();
        $context = new Context($source);

        $this->subscriber($bus)->onWritten($this->container([
            $this->written('product', [$this->writeResult(self::PRODUCT_A, ['price' => []])], $context),
        ], $context));

        self::assertSame($writerKind, $bus->messages[0]->writerKind);
        self::assertSame($integrationId, $bus->messages[0]->integrationId);
    }

    public function testDispatchFailureIsLoggedNotThrown(): void
    {
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('transport down');
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = $level . ': ' . $message;
            }
        };

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('INSERT INTO emz_monitorio_price_coverage'));

        (new PriceChangeSubscriber($bus, $this->priceConfig(), new PriceCoverage($connection), $logger))->onWritten($this->container([
            $this->written('product', [$this->writeResult(self::PRODUCT_A, ['price' => []])]),
        ]));

        self::assertCount(1, $logger->messages);
        self::assertStringContainsString('error: Monitorio price push: could not queue', $logger->messages[0]);
    }

    public function testMessageUsesLowPriorityAndTheConfiguredTransport(): void
    {
        $implemented = class_implements(PriceChangedMessage::class);
        self::assertContains(LowPriorityMessageInterface::class, $implemented);
        self::assertNotContains(AsyncMessageInterface::class, $implemented);

        $bus = $this->busSpy();
        (new PriceChangeSubscriber($bus, $this->priceConfig(useDedicatedTransport: true), $this->coverage(), new NullLogger()))
            ->onWritten($this->container([$this->written('product', [$this->writeResult(self::PRODUCT_A, ['price' => []])])]));

        self::assertInstanceOf(TransportNamesStamp::class, $bus->stampLists[0][0]);
        self::assertSame(['emz_monitorio'], $bus->stampLists[0][0]->getTransportNames());
    }

    private function subscriber(MessageBusInterface $bus): PriceChangeSubscriber
    {
        return new PriceChangeSubscriber($bus, $this->priceConfig(), $this->coverage(), new NullLogger());
    }

    /**
     * Abdeckung ohne Datenbank: Im Erfolgsfall fragt der Subscriber keine ab.
     */
    private function coverage(): PriceCoverage
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method(self::anything());

        return new PriceCoverage($connection);
    }

    /**
     * @param list<EntityWrittenEvent> $events
     */
    private function container(array $events, ?Context $context = null): EntityWrittenContainerEvent
    {
        return new EntityWrittenContainerEvent($context ?? $this->context(), new NestedEventCollection($events), []);
    }

    /**
     * @param list<EntityWriteResult> $results
     */
    private function written(string $entityName, array $results, ?Context $context = null): EntityWrittenEvent
    {
        return new EntityWrittenEvent($entityName, $results, $context ?? $this->context());
    }

    /**
     * @param string|array<string, string> $primaryKey
     * @param array<string, mixed> $payload
     */
    private function writeResult(string|array $primaryKey, array $payload, string $operation = EntityWriteResult::OPERATION_UPDATE): EntityWriteResult
    {
        return new EntityWriteResult($primaryKey, $payload, 'product', $operation);
    }

    private function context(): Context
    {
        return new Context(new SystemSource());
    }

    /**
     * @return MessageBusInterface&object{messages: list<PriceChangedMessage>, stampLists: list<array<int, object>>}
     */
    private function busSpy(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            /** @var list<PriceChangedMessage> */
            public array $messages = [];

            /** @var list<array<int, object>> */
            public array $stampLists = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                \assert($message instanceof PriceChangedMessage);
                $this->messages[] = $message;
                $this->stampLists[] = $stamps;

                return new Envelope($message);
            }
        };
    }
}

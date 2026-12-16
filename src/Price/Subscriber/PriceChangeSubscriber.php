<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\Subscriber;

use Emz\Monitorio\Price\Message\PriceChangedMessage;
use Emz\Monitorio\Price\PriceCoverage;
use Emz\Monitorio\Price\PricePushConfig;
use Emz\Monitorio\Price\PricePushService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Erfasst Preis-Schreibvorgaenge ueber die DAL: Admin, Admin API, Sync API und
 * DAL-Schreibvorgaenge von Plugins. Er nimmt Uhrzeit und Schreiber sofort und
 * stellt nur eine Message in die Queue - ohne Datenbankabfrage und ohne HTTP,
 * damit kein Schreibvorgang des Shops auf Monitorio wartet.
 *
 * Er hoert auf den Container, weil erweiterte Preise (`product_price`) ihren
 * Artikel nicht immer im Payload tragen. Shopware ergaenzt dann fuer den
 * Artikel ein eigenes Ergebnis im selben Container
 * (EntityWriteResultFactory::resolveParents), Loeschungen eingeschlossen.
 *
 * Gemeldet wird der Artikel, an dem geschrieben wurde. Die Vererbung auf
 * Varianten loest Monitorio auf.
 */
final class PriceChangeSubscriber implements EventSubscriberInterface
{
    /**
     * `price` enthaelt Streichpreis und Omnibus-Preis.
     */
    private const PRICE_FIELDS = ['price', 'purchasePrices'];

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly PricePushConfig $config,
        private readonly PriceCoverage $coverage,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [EntityWrittenContainerEvent::class => 'onWritten'];
    }

    public function onWritten(EntityWrittenContainerEvent $event): void
    {
        // Laeuft bei jedem DAL-Schreibvorgang des Shops: erst die billige
        // Pruefung, ob Artikel oder Preise betroffen sind.
        $results = self::collectResults($event);
        if ($results[ProductDefinition::ENTITY_NAME] === [] && $results[ProductPriceDefinition::ENTITY_NAME] === []) {
            return;
        }

        $context = $event->getContext();
        if ($context->getVersionId() !== Defaults::LIVE_VERSION || !$this->config->isActive()) {
            return;
        }

        $productIds = self::changedProductIds($results[ProductDefinition::ENTITY_NAME], $results[ProductPriceDefinition::ENTITY_NAME]);
        if ($productIds === []) {
            return;
        }

        [$writerKind, $integrationId] = self::writer($context);
        $occurredAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DATE_RFC3339_EXTENDED);

        try {
            $this->messageBus->dispatch(
                new PriceChangedMessage($productIds, $occurredAt, $writerKind, $integrationId),
                $this->config->transportStamps()
            );
        } catch (\Throwable $e) {
            // Der Schreibvorgang des Shops ist schon durch und darf an Monitorio
            // nicht scheitern. Die Meldung ist verloren, also beginnt die
            // Abdeckung neu.
            $this->logger->error('Monitorio price push: could not queue price change message: ' . $e->getMessage());
            $this->markGap();
        }
    }

    private function markGap(): void
    {
        try {
            $this->coverage->markGap();
        } catch (\Throwable $e) {
            $this->logger->error('Monitorio price push: could not restart coverage after a lost message: ' . $e->getMessage());
        }
    }

    /**
     * Ergebnisse von `product` und `product_price`, geschrieben und geloescht
     * (EntityDeletedEvent erbt von EntityWrittenEvent).
     *
     * @return array<string, list<EntityWriteResult>>
     */
    private static function collectResults(EntityWrittenContainerEvent $event): array
    {
        $results = [ProductDefinition::ENTITY_NAME => [], ProductPriceDefinition::ENTITY_NAME => []];

        foreach ($event->getEvents() ?? [] as $nested) {
            if (!$nested instanceof EntityWrittenEvent || !isset($results[$nested->getEntityName()])) {
                continue;
            }

            foreach ($nested->getWriteResults() as $result) {
                $results[$nested->getEntityName()][] = $result;
            }
        }

        return $results;
    }

    /**
     * Artikel mit geschriebenem Preis, ohne die im selben Vorgang geloeschten:
     * - `product` mit `price` oder `purchasePrices` im Payload, Anlegen eingeschlossen.
     * - `product_price`, geschrieben oder geloescht: der Artikel aus dem Payload.
     *   Fehlt er dort (Loeschen, Aendern nur ueber die ID), zaehlen alle
     *   geschriebenen Artikel des Containers.
     *
     * @param list<EntityWriteResult> $productResults
     * @param list<EntityWriteResult> $priceResults
     *
     * @return list<string>
     */
    private static function changedProductIds(array $productResults, array $priceResults): array
    {
        $deleted = [];
        $written = [];
        $changed = [];

        foreach ($productResults as $result) {
            $id = self::primaryKey($result);
            if ($id === null) {
                continue;
            }

            if ($result->getOperation() === EntityWriteResult::OPERATION_DELETE) {
                $deleted[$id] = true;

                continue;
            }

            $written[$id] = true;
            if (array_intersect_key(array_flip(self::PRICE_FIELDS), $result->getPayload()) !== []) {
                $changed[$id] = true;
            }
        }

        $withoutProduct = false;
        foreach ($priceResults as $result) {
            $productId = $result->getPayload()['productId'] ?? null;

            if (\is_string($productId) && $productId !== '') {
                $changed[$productId] = true;
            } else {
                $withoutProduct = true;
            }
        }

        if ($withoutProduct) {
            $changed += $written;
        }

        return array_map('strval', array_keys(array_diff_key($changed, $deleted)));
    }

    private static function primaryKey(EntityWriteResult $result): ?string
    {
        $primaryKey = $result->getPrimaryKey();
        if (\is_array($primaryKey)) {
            $primaryKey = $primaryKey['id'] ?? null;
        }

        return \is_string($primaryKey) && $primaryKey !== '' ? $primaryKey : null;
    }

    /**
     * Schreiber ohne Personennamen: Integrationen mit ID (der Handler loest
     * den Namen auf), Admin-Benutzer nur als "admin".
     *
     * @return array{0: string, 1: string|null}
     */
    private static function writer(Context $context): array
    {
        $source = $context->getSource();

        if ($source instanceof AdminApiSource) {
            $integrationId = $source->getIntegrationId();
            if ($integrationId !== null && $integrationId !== '') {
                return [PricePushService::WRITER_INTEGRATION, $integrationId];
            }

            if ($source->getUserId() !== null) {
                return [PricePushService::WRITER_ADMIN, null];
            }
        }

        if ($source instanceof SystemSource) {
            return [PricePushService::WRITER_SYSTEM, null];
        }

        return [PricePushService::WRITER_OTHER, null];
    }
}

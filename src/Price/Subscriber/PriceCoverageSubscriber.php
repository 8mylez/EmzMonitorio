<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\Subscriber;

use Doctrine\DBAL\Connection;
use Emz\Monitorio\Config\MonitorioBaseUrl;
use Emz\Monitorio\Price\Message\PriceChangedMessage;
use Emz\Monitorio\Price\Message\PricePushFlushMessage;
use Emz\Monitorio\Price\PriceCoverage;
use Emz\Monitorio\Price\PricePushConfig;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Setzt coverageSince neu, wenn der Companion nicht mehr fuer jeden
 * Schreibvorgang einstehen kann, und kuendigt den Wert sofort an:
 *
 * - Die Konfiguration aendert sich so, dass der Preis-Push ein- oder
 *   ausgeht, sein Ziel wechselt oder Messages im alten Transport liegen
 *   bleiben koennen. Shopware meldet beim Speichern jeden Schluessel, auch
 *   unveraenderte - deshalb vergleicht der Subscriber mit dem gespeicherten
 *   Wert, bevor er geschrieben wird.
 * - Eine PriceChangedMessage scheitert endgueltig.
 *
 * Das Aktivieren des Plugins faengt EmzMonitorio::activate() ab, Verluste
 * beim Versand der PricePushService.
 */
final class PriceCoverageSubscriber implements EventSubscriberInterface
{
    private const BOOL_KEYS = [
        PricePushConfig::CONFIG_ENABLED,
        'EmzMonitorio.config.useDedicatedTransport',
    ];

    private const TEXT_KEYS = [
        'EmzMonitorio.config.projectId',
        'EmzMonitorio.config.ingestToken',
        MonitorioBaseUrl::CONFIG_KEY,
    ];

    public function __construct(
        private readonly PriceCoverage $coverage,
        private readonly Connection $connection,
        private readonly MessageBusInterface $messageBus,
        private readonly PricePushConfig $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Spaet, damit Listener, die den Wert noch aendern, schon gelaufen sind.
            BeforeSystemConfigChangedEvent::class => ['onBeforeConfigChanged', -1000],
            WorkerMessageFailedEvent::class => 'onMessageFailed',
        ];
    }

    public function onBeforeConfigChanged(BeforeSystemConfigChangedEvent $event): void
    {
        $key = $event->getKey();
        if ($event->getSalesChannelId() !== null || !\in_array($key, [...self::BOOL_KEYS, ...self::TEXT_KEYS], true)) {
            return;
        }

        $stored = $this->connection->fetchOne(
            'SELECT configuration_value FROM system_config WHERE configuration_key = :key AND sales_channel_id IS NULL',
            ['key' => $key]
        );
        $old = \is_string($stored) ? (json_decode($stored, true)['_value'] ?? null) : null;

        if (self::normalize($key, $old) !== self::normalize($key, $event->getValue())) {
            $this->restartCoverage('configuration ' . $key . ' changed');
        }
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry() || !$event->getEnvelope()->getMessage() instanceof PriceChangedMessage) {
            return;
        }

        $this->restartCoverage('a price change message failed permanently');
    }

    /**
     * Scheitert das, bleiben Konfiguration und Worker des Shops unberuehrt.
     */
    private function restartCoverage(string $reason): void
    {
        try {
            $this->coverage->markGap();
            $this->logger->info('Monitorio price push: coverage restarts, ' . $reason . '.');

            // Die Ankuendigung sendet der Flush; ist der Preis-Push aus, tut er nichts.
            $this->messageBus->dispatch(new PricePushFlushMessage(), $this->config->transportStamps());
        } catch (\Throwable $e) {
            $this->logger->error('Monitorio price push: could not restart coverage (' . $reason . '): ' . $e->getMessage());
        }
    }

    private static function normalize(string $key, mixed $value): string
    {
        if (\in_array($key, self::BOOL_KEYS, true)) {
            return filter_var($value, \FILTER_VALIDATE_BOOL) ? '1' : '0';
        }

        return \is_scalar($value) ? trim((string) $value) : '';
    }
}

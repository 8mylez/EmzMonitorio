<?php declare(strict_types=1);

namespace Emz\Monitorio\Price;

use Doctrine\DBAL\Connection;
use Emz\Monitorio\Stock\Ulid;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Preis-Push: meldet je Schreibvorgang die betroffenen Artikel mit Uhrzeit
 * und Schreiber an Monitorio. Preise liest, vergleicht und speichert nur
 * Monitorio - der Companion bleibt duenn und kennt keinen eigenen Stand.
 *
 * Antworten wie beim Bestands-Push: 204 bestaetigt (auch fuer Duplikate),
 * 400 verwirft, 413 teilt, 429/5xx/Netzwerkfehler wiederholen dieselbe
 * batchId, 401/403 und alles Unerwartete pausieren - nur die Preis-Outbox.
 */
final class PricePushService
{
    public const WRITER_INTEGRATION = 'integration';
    public const WRITER_ADMIN = 'admin';
    public const WRITER_SYSTEM = 'system';
    public const WRITER_OTHER = 'other';

    private const MAX_BATCHES_PER_FLUSH = 100;

    /**
     * Aufbewahrung: 72 h wie beim Bestands-Push. Die Obergrenze zaehlt Events
     * statt Batches, weil hier je Schreib-Request eine Zeile entsteht.
     */
    private const RETENTION_SECONDS = 259200;
    private const MAX_OPEN_EVENTS = 100000;

    private const AUTH_PAUSE_SECONDS = 3600;
    private const BACKOFF_BASE_SECONDS = 30;
    private const BACKOFF_MAX_SECONDS = 1800;
    private const MAX_LABEL_LENGTH = 255;

    public function __construct(
        private readonly PricePushConfig $config,
        private readonly PriceOutbox $outbox,
        private readonly MonitorioPriceClient $client,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly ?EntityRepository $notificationRepository = null,
    ) {
    }

    /**
     * Legt je Artikel ein Event in die Outbox. Versendet nichts.
     *
     * @param list<string> $productIds
     */
    public function enqueueChanges(array $productIds, string $occurredAt, string $writerKind, ?string $integrationId): void
    {
        $label = $writerKind === self::WRITER_INTEGRATION ? $this->integrationLabel($integrationId) : '';

        $events = [];
        foreach ($productIds as $productId) {
            $events[] = [
                'eventId' => Ulid::generate(),
                'occurredAt' => $occurredAt,
                'productId' => $productId,
                'writerKind' => $writerKind,
                'writerLabel' => $label,
            ];
        }

        $this->outbox->insert($events);
    }

    /**
     * Lauf des geplanten Tasks: Retention, dann Versand.
     */
    public function runMaintenance(): void
    {
        if (!$this->config->isActive()) {
            return;
        }

        $purged = $this->outbox->purgeExpired(self::RETENTION_SECONDS, self::MAX_OPEN_EVENTS);
        if ($purged['batches'] > 0) {
            $this->logger->warning(
                'Monitorio price push: discarded ' . $purged['batches'] . ' undeliverable outbox batches with '
                . $purged['events'] . ' events (retention).'
            );
            $this->onEventsLost($purged['events']);
        }

        $this->flushOutbox();
    }

    /**
     * Sendet faellige Batches streng in Entstehungsreihenfolge.
     *
     * @return bool true, wenn danach nichts mehr offen ist
     */
    public function flushOutbox(): bool
    {
        if (!$this->config->isActive()) {
            return false;
        }

        for ($i = 0; $i < self::MAX_BATCHES_PER_FLUSH; ++$i) {
            $batch = $this->outbox->claimNext();
            if ($batch === null) {
                break;
            }

            $result = $this->client->sendBatch($this->buildBody($batch));

            if ($result->isTransportError()) {
                $this->scheduleTransientRetry($batch, null, 'transport error: ' . ($result->errorMessage ?? 'unknown'));

                return false;
            }

            switch (true) {
                case $result->statusCode === 204:
                    $this->outbox->delete($batch['id']);
                    break;

                case $result->statusCode === 400:
                    $this->outbox->delete($batch['id']);
                    $this->logger->error(
                        'Monitorio price push: batch rejected with 400 and discarded (contract violation, plugin bug?).',
                        ['batchId' => $batch['batch_id'], 'eventsExcerpt' => mb_substr($batch['events'], 0, 2048)]
                    );
                    $this->onEventsLost($batch['event_count']);
                    break;

                case $result->statusCode === 413:
                    $this->splitOversizedBatch($batch);
                    break;

                case $result->statusCode === 429 || $result->statusCode >= 500:
                    $this->scheduleTransientRetry($batch, $result->retryAfterSeconds, 'HTTP ' . $result->statusCode);

                    return false;

                default:
                    // 401/403 laut Vertrag; alles Unerwartete ebenso
                    // vorsichtig: nichts verwerfen, nicht haemmern.
                    $this->pauseSending($batch, (int) $result->statusCode);

                    return false;
            }
        }

        return $this->outbox->countOpen() === 0;
    }

    /**
     * @param array{id: int, batch_id: string, events: string, event_count: int, attempts: int} $batch
     */
    private function buildBody(array $batch): string
    {
        // Die Events liegen als fertiges JSON-Array in der Outbox.
        return '{"batchId":' . json_encode($batch['batch_id'], \JSON_THROW_ON_ERROR)
            . ',"events":' . $batch['events'] . '}';
    }

    /**
     * Verlorene Events (verworfen oder per Retention geloescht).
     */
    private function onEventsLost(int $events): void
    {
        if ($events === 0) {
            return;
        }

        $this->logger->warning('Monitorio price push: ' . $events . ' price change events were lost.');
    }

    private function integrationLabel(?string $integrationId): string
    {
        if ($integrationId === null || !Uuid::isValid($integrationId)) {
            return '';
        }

        $label = $this->connection->fetchOne(
            'SELECT label FROM integration WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($integrationId)]
        );

        return \is_string($label) ? mb_substr($label, 0, self::MAX_LABEL_LENGTH) : '';
    }

    /**
     * 429/5xx/Netzwerkfehler: Wiederholung mit derselben batchId. Der Batch
     * bleibt vorn, neuere warten.
     *
     * @param array{id: int, batch_id: string, events: string, event_count: int, attempts: int} $batch
     */
    private function scheduleTransientRetry(array $batch, ?int $retryAfterSeconds, string $reason): void
    {
        $delay = $retryAfterSeconds ?? $this->backoffDelay($batch['attempts']);

        $this->outbox->scheduleRetry($batch['id'], $delay);
        $this->logger->warning(
            'Monitorio price push: ' . $reason . ', retrying batch with identical batchId in ' . $delay . 's.',
            ['batchId' => $batch['batch_id'], 'attempts' => $batch['attempts'] + 1]
        );
    }

    /**
     * @param array{id: int, batch_id: string, events: string, event_count: int, attempts: int} $batch
     */
    private function splitOversizedBatch(array $batch): void
    {
        if ($this->outbox->split($batch)) {
            $this->logger->warning(
                'Monitorio price push: 413, split batch into two new batches with new batchIds.',
                ['batchId' => $batch['batch_id']]
            );

            return;
        }

        $this->logger->error('Monitorio price push: 413 for a single-event batch, discarded.', ['batchId' => $batch['batch_id']]);
        $this->onEventsLost($batch['event_count']);
    }

    /**
     * @param array{id: int, batch_id: string, events: string, event_count: int, attempts: int} $batch
     */
    private function pauseSending(array $batch, int $statusCode): void
    {
        $this->outbox->pause($batch['id'], self::AUTH_PAUSE_SECONDS);

        $this->logger->error(
            'Monitorio price push paused for ' . (self::AUTH_PAUSE_SECONDS / 60) . ' min: ingest responded with HTTP '
            . $statusCode . '. Check ingest token, project ID and base URL in the plugin configuration, '
            . 'and that the price history is enabled for the project in Monitorio.'
        );

        $this->notifyAdmin($statusCode);
    }

    private function notifyAdmin(int $statusCode): void
    {
        if ($this->notificationRepository === null) {
            return;
        }

        try {
            $this->notificationRepository->create([[
                'id' => Uuid::randomHex(),
                'status' => 'error',
                'message' => \sprintf(
                    'Monitorio-Preis-Push pausiert: Der Ingest-Endpunkt antwortet mit HTTP %d. '
                    . 'Bitte Ingest-Token und Projekt-ID in der EmzMonitorio-Konfiguration pruefen und in Monitorio, '
                    . 'ob der Preisverlauf fuer das Projekt eingeschaltet ist. Der Lagerbestand-Push laeuft davon unabhaengig weiter.',
                    $statusCode
                ),
                'adminOnly' => false,
                'requiredPrivileges' => [],
            ]], Context::createCLIContext());
        } catch (\Throwable $e) {
            $this->logger->warning('Monitorio price push: could not create admin notification: ' . $e->getMessage());
        }
    }

    private function backoffDelay(int $previousAttempts): int
    {
        return min(self::BACKOFF_BASE_SECONDS * (2 ** min($previousAttempts, 10)), self::BACKOFF_MAX_SECONDS);
    }
}

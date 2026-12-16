<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Emz\Monitorio\Migration\Migration1797433695PricePushOutbox;
use Emz\Monitorio\Tests\Stock\StockDbTestCase;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Basis fuer DB-nahe Preis-Tests. Nutzt die Test-Datenbank der Stock-Tests
 * und ergaenzt die Preis-Tabellen ueber die echte Migration sowie ein
 * Minimal-Schema von `integration`.
 */
abstract class PriceDbTestCase extends StockDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = self::connection();
        \assert($connection !== null);

        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `integration` (
                `id` BINARY(16) NOT NULL,
                `label` VARCHAR(255) NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        SQL);
        (new Migration1797433695PricePushOutbox())->update($connection);

        foreach (['integration', 'emz_monitorio_price_outbox'] as $table) {
            $connection->executeStatement('DELETE FROM ' . $table);
        }
    }

    protected static function insertIntegration(string $idHex, string $label): void
    {
        $connection = self::connection();
        \assert($connection !== null);

        $connection->executeStatement(
            'INSERT INTO integration (id, label) VALUES (:id, :label)',
            ['id' => Uuid::fromHexToBytes($idHex), 'label' => $label]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function fetchPriceOutboxRows(): array
    {
        $connection = self::connection();
        \assert($connection !== null);

        return $connection->fetchAllAssociative(
            'SELECT id, sort_key, split_path, batch_id, events, event_count, attempts, next_retry_at, created_at
             FROM emz_monitorio_price_outbox ORDER BY COALESCE(sort_key, id), split_path, id'
        );
    }

    protected static function makePriceOutboxDue(): void
    {
        $connection = self::connection();
        \assert($connection !== null);

        // Fester Zeitpunkt in der Vergangenheit statt NOW(): PHP und MySQL
        // koennen in verschiedenen Zeitzonen laufen.
        $connection->executeStatement(
            "UPDATE emz_monitorio_price_outbox SET next_retry_at = '2000-01-01 00:00:00.000' WHERE next_retry_at IS NOT NULL"
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function events(int $count, string $writerKind = 'system', int $offset = 0): array
    {
        $events = [];
        for ($i = 0; $i < $count; ++$i) {
            $events[] = [
                'eventId' => 'E' . str_pad((string) ($offset + $i), 25, '0', \STR_PAD_LEFT),
                'occurredAt' => '2026-12-16T10:00:00.000+00:00',
                'productId' => self::productId($offset + $i),
                'writerKind' => $writerKind,
                'writerLabel' => '',
            ];
        }

        return $events;
    }
}

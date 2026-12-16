<?php declare(strict_types=1);

namespace Emz\Monitorio\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Stand "lueckenlos seit" (coverageSince) des Preis-Pushs: eine einzige Zeile.
 * Bewusst nicht in system_config - jeder Schreibvorgang dort loest Events und
 * Cache-Invalidierung aus.
 */
class Migration1797434879PricePushCoverage extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797434879;
    }

    public function update(Connection $connection): void
    {
        // coverage_since: seit wann jeder Schreibvorgang gemeldet ist (UTC).
        // announced_since: der Wert, den der zuletzt angenommene Batch trug -
        // weicht er ab, kuendigt ein leerer Batch den neuen Wert an.
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `emz_monitorio_price_coverage` (
                `id` TINYINT UNSIGNED NOT NULL,
                `coverage_since` DATETIME(3) NOT NULL,
                `announced_since` DATETIME(3) NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}

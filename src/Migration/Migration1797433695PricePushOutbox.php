<?php declare(strict_types=1);

namespace Emz\Monitorio\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Outbox fuer den Preis-Push. Bewusst getrennt von der Stock-Outbox: eine
 * Pause des einen Pushs (401/403) darf den anderen nicht anhalten.
 *
 * Reine Infrastruktur-Tabelle ohne DAL-Entity, Zugriff ausschliesslich per DBAL.
 */
class Migration1797433695PricePushOutbox extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797433695;
    }

    public function update(Connection $connection): void
    {
        // Eine Zeile ist ein Batch. Die Reihenfolge des Versands bestimmt
        // (COALESCE(sort_key, id), split_path): Neue Zeilen stehen ueber ihre
        // id in Entstehungsreihenfolge. Die Haelften eines 413-Splits erben
        // ueber sort_key den Platz des geteilten Batches und haengen an dessen
        // split_path eine 0 bzw. 1 an - so bleiben auch Haelften von Haelften
        // vor der zweiten Haelfte des urspruenglichen Batches.
        //
        // Noch nie gesendete Zeilen (attempts = 0, next_retry_at IS NULL)
        // fasst der Versand zu Batches bis 500 Events zusammen. Eine einmal
        // gesendete Zeile behaelt batch_id und Events, Wiederholungen senden
        // dieselben Events unter derselben batchId.
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `emz_monitorio_price_outbox` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sort_key` BIGINT UNSIGNED NULL,
                `split_path` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `batch_id` VARCHAR(26) NOT NULL,
                `events` LONGTEXT NOT NULL,
                `event_count` INT NOT NULL,
                `attempts` INT NOT NULL DEFAULT 0,
                `next_retry_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.emz_monitorio_price_outbox.batch_id` (`batch_id`),
                KEY `idx.emz_monitorio_price_outbox.created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}

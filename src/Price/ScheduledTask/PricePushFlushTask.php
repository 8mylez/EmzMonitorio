<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Leert die Preis-Outbox ohne neuen Schreibvorgang: Wiederholungen nach
 * Backoff oder Pause und Retention. Einen Abgleich gegen einen eigenen Stand
 * gibt es nicht. Das Intervall ist ueber `scheduled_task.run_interval`
 * einstellbar.
 */
final class PricePushFlushTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'emz_monitorio.price_push_flush';
    }

    public static function getDefaultInterval(): int
    {
        return 120;
    }
}

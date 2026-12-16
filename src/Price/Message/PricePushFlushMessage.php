<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\Message;

use Shopware\Core\Framework\MessageQueue\LowPriorityMessageInterface;

/**
 * Traegermessage fuer Retention und Versand der Preis-Outbox. Der geplante
 * Task dispatcht nur sie, damit die HTTP-Arbeit im selben Transport laeuft
 * wie der Subscriber-Pfad und nicht den Worker des Schedulers blockiert.
 */
final class PricePushFlushMessage implements LowPriorityMessageInterface
{
}

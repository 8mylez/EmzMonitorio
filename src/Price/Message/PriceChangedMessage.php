<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\Message;

use Shopware\Core\Framework\MessageQueue\LowPriorityMessageInterface;

/**
 * Leichte Queue-Message des Preis-Subscribers: Artikel, Uhrzeit und Schreiber
 * eines Schreibvorgangs. Nur Skalare, weil der dedizierte Transport den
 * Symfony-Serializer nutzt. Den Namen der Integration loest erst der Handler
 * auf - der ausloesende Request fragt keine Datenbank.
 *
 * low_priority wie beim Bestands-Push: Shop-Messages gehen vor.
 */
final class PriceChangedMessage implements LowPriorityMessageInterface
{
    /**
     * @param list<string> $productIds hex-UUIDs der Artikel, an denen geschrieben wurde
     * @param string $occurredAt Zeitpunkt des Schreibvorgangs, RFC 3339 in UTC mit Millisekunden
     * @param string $writerKind integration, admin, system oder other
     */
    public function __construct(
        public readonly array $productIds,
        public readonly string $occurredAt,
        public readonly string $writerKind,
        public readonly ?string $integrationId = null,
    ) {
    }
}

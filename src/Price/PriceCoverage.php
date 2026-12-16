<?php declare(strict_types=1);

namespace Emz\Monitorio\Price;

use Doctrine\DBAL\Connection;

/**
 * "Lueckenlos seit" (coverageSince) des Preis-Pushs: seit wann der Companion
 * jeden Schreibvorgang an Preisen gemeldet hat. Jeder Batch traegt den Wert,
 * gelesen beim Senden. Ein neuer Wert sagt Monitorio: Davor koennen Meldungen
 * fehlen, genaue Uhrzeiten gelten erst nach dem naechsten Abendabgleich.
 *
 * Monitorio vergleicht nur, ob sich der Wert aendert. Deshalb steigt er bei
 * jeder Luecke um mindestens eine Millisekunde, auch bei zurueckgestellter Uhr.
 */
final class PriceCoverage
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.v';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Der aktuelle Wert im Speicherformat (UTC). Fehlt er - nach dem
     * Aktivieren des Plugins oder beim ersten Senden -, beginnt die Abdeckung
     * jetzt.
     */
    public function since(): string
    {
        $since = $this->fetchSince();
        if ($since !== null) {
            return $since;
        }

        $this->markGap();

        return (string) $this->fetchSince();
    }

    /**
     * Der Companion kann nicht mehr fuer jeden Schreibvorgang einstehen.
     */
    public function markGap(?\DateTimeImmutable $now = null): void
    {
        $now = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));

        $this->connection->executeStatement(
            'INSERT INTO emz_monitorio_price_coverage (id, coverage_since, announced_since) VALUES (1, :now, NULL)
             ON DUPLICATE KEY UPDATE coverage_since = GREATEST(CAST(:now AS DATETIME(3)), coverage_since + INTERVAL 1000 MICROSECOND)',
            ['now' => $now->format(self::TIME_FORMAT)]
        );
    }

    /**
     * Monitorio hat einen Batch mit diesem Wert angenommen - oder die leere
     * Ankuendigung abgelehnt, dann wiederholt der Companion sie nicht.
     */
    public function markAnnounced(string $since): void
    {
        $this->connection->executeStatement(
            'UPDATE emz_monitorio_price_coverage SET announced_since = :since WHERE id = 1',
            ['since' => $since]
        );
    }

    public function needsAnnouncement(): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT announced_since IS NULL OR announced_since < coverage_since FROM emz_monitorio_price_coverage WHERE id = 1'
        );
    }

    /**
     * Speicherformat zu RFC 3339 mit Millisekunden in UTC, wie occurredAt.
     */
    public static function toRfc3339(string $since): string
    {
        return (new \DateTimeImmutable($since, new \DateTimeZone('UTC')))->format(\DATE_RFC3339_EXTENDED);
    }

    private function fetchSince(): ?string
    {
        $since = $this->connection->fetchOne('SELECT coverage_since FROM emz_monitorio_price_coverage WHERE id = 1');

        return \is_string($since) ? $since : null;
    }
}

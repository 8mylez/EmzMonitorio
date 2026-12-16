<?php declare(strict_types=1);

namespace Emz\Monitorio\Price;

use Emz\Monitorio\Stock\StockPushConfig;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Konfiguration des Preis-Pushs. Projekt-ID, Ingest-Token, Monitorio-URL und
 * Transport teilt er mit dem Bestands-Push - der Kunde richtet nichts
 * zusaetzlich ein. Anders als der Bestands-Push hat er einen eigenen
 * Schalter, der ausgeschaltet startet: Sonst sendeten auch Shops ohne
 * Preisverlauf, und Monitorio lehnte ab.
 */
final class PricePushConfig
{
    public const CONFIG_ENABLED = 'EmzMonitorio.config.pricePushEnabled';

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly StockPushConfig $connectionConfig,
    ) {
    }

    /**
     * Wie beim dedizierten Transport bewusst nicht ueber getBool(): Ein per
     * `system:config:set` gespeichertes "false" waere sonst an.
     */
    public function isEnabled(): bool
    {
        return filter_var($this->systemConfigService->get(self::CONFIG_ENABLED), \FILTER_VALIDATE_BOOL);
    }

    /**
     * Gesendet wird nur mit eingeschaltetem Schalter und vollstaendiger
     * Verbindung (Projekt-ID und Token; die URL faellt auf den Default zurueck).
     */
    public function isActive(): bool
    {
        return $this->isEnabled() && $this->connectionConfig->isConfigured();
    }

    public function getProjectId(): int
    {
        return $this->connectionConfig->getProjectId();
    }

    public function getIngestToken(): string
    {
        return $this->connectionConfig->getIngestToken();
    }

    public function getBaseUrl(): string
    {
        return $this->connectionConfig->getBaseUrl();
    }

    /**
     * Derselbe Transport wie beim Bestands-Push (low_priority bzw. der
     * dedizierte Transport `emz_monitorio`).
     *
     * @return list<TransportNamesStamp>
     */
    public function transportStamps(): array
    {
        return $this->connectionConfig->transportStamps();
    }
}

<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Emz\Monitorio\Price\PricePushConfig;
use Emz\Monitorio\Stock\StockPushConfig;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * PricePushConfig ueber einen SystemConfigService-Mock, wie bei den Stock-Tests.
 */
trait PriceConfigFactory
{
    private function priceConfig(
        mixed $enabled = true,
        int $projectId = 7,
        string $ingestToken = 'token',
        mixed $useDedicatedTransport = null,
    ): PricePushConfig {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getInt')->willReturn($projectId);
        $systemConfig->method('getString')->willReturnCallback(static fn (string $key): string => match ($key) {
            'EmzMonitorio.config.ingestToken' => $ingestToken,
            default => '',
        });
        $systemConfig->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            PricePushConfig::CONFIG_ENABLED => $enabled,
            'EmzMonitorio.config.useDedicatedTransport' => $useDedicatedTransport,
            default => null,
        });

        return new PricePushConfig($systemConfig, new StockPushConfig($systemConfig));
    }
}

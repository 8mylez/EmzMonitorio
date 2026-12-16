<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use PHPUnit\Framework\TestCase;

final class PricePushConfigTest extends TestCase
{
    use PriceConfigFactory;

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function switchValues(): iterable
    {
        yield 'nicht gesetzt' => [null, false];
        yield 'false' => [false, false];
        yield 'String false aus system:config:set' => ['false', false];
        yield 'true' => [true, true];
        yield 'String true' => ['true', true];
    }

    /**
     * @dataProvider switchValues
     */
    public function testSwitchIsReadAsBool(mixed $value, bool $expected): void
    {
        self::assertSame($expected, $this->priceConfig(enabled: $value)->isEnabled());
    }

    public function testActiveNeedsSwitchProjectAndToken(): void
    {
        self::assertTrue($this->priceConfig()->isActive());
        self::assertFalse($this->priceConfig(enabled: null)->isActive(), 'Der Schalter startet ausgeschaltet.');
        self::assertFalse($this->priceConfig(projectId: 0)->isActive());
        self::assertFalse($this->priceConfig(ingestToken: '')->isActive());
    }

    public function testSharesConnectionOfStockPush(): void
    {
        $config = $this->priceConfig(projectId: 42, ingestToken: ' secret ');

        self::assertSame(42, $config->getProjectId());
        self::assertSame('secret', $config->getIngestToken());
        self::assertSame('https://app.monitorio.de', $config->getBaseUrl());
        self::assertSame([], $config->transportStamps());
        self::assertCount(1, $this->priceConfig(useDedicatedTransport: true)->transportStamps());
    }
}

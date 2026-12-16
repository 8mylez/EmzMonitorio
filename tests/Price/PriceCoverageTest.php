<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Price;

use Emz\Monitorio\Price\PriceCoverage;

final class PriceCoverageTest extends PriceDbTestCase
{
    public function testCoverageStartsNowWhenNoValueExists(): void
    {
        $coverage = $this->coverage();

        $since = $coverage->since();

        $utcNow = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::assertEqualsWithDelta(
            $utcNow->getTimestamp(),
            (new \DateTimeImmutable($since, new \DateTimeZone('UTC')))->getTimestamp(),
            5
        );
        self::assertSame($since, $coverage->since(), 'Der Wert bleibt, bis eine Luecke ihn neu setzt.');
        self::assertTrue($coverage->needsAnnouncement());
    }

    public function testGapIsStoredInUtc(): void
    {
        $coverage = $this->coverage();

        $coverage->markGap(new \DateTimeImmutable('2026-12-16 10:15:00.500', new \DateTimeZone('Europe/Berlin')));

        self::assertSame('2026-12-16 09:15:00.500', $coverage->since());
        self::assertSame('2026-12-16T09:15:00.500+00:00', PriceCoverage::toRfc3339($coverage->since()));
    }

    public function testEveryGapChangesTheValue(): void
    {
        $coverage = $this->coverage();
        $now = new \DateTimeImmutable('2026-12-16 09:15:00.500', new \DateTimeZone('UTC'));

        $coverage->markGap($now);
        $coverage->markGap($now);
        self::assertSame('2026-12-16 09:15:00.501', $coverage->since(), 'Zwei Luecken in derselben Millisekunde');

        $coverage->markGap($now->modify('-1 hour'));
        self::assertSame('2026-12-16 09:15:00.502', $coverage->since(), 'Zurueckgestellte Uhr');

        $coverage->markGap($now->modify('+1 hour'));
        self::assertSame('2026-12-16 10:15:00.500', $coverage->since());
    }

    public function testAnnouncementIsNeededUntilMonitorioHasTheCurrentValue(): void
    {
        $coverage = $this->coverage();
        $first = $coverage->since();

        $coverage->markAnnounced($first);
        self::assertFalse($coverage->needsAnnouncement());

        $coverage->markGap();
        self::assertTrue($coverage->needsAnnouncement());

        $coverage->markAnnounced($first);
        self::assertTrue($coverage->needsAnnouncement(), 'Ein Batch mit dem alten Wert kuendigt den neuen nicht an.');

        $coverage->markAnnounced($coverage->since());
        self::assertFalse($coverage->needsAnnouncement());
    }

    private function coverage(): PriceCoverage
    {
        $connection = self::connection();
        \assert($connection !== null);

        return new PriceCoverage($connection);
    }
}

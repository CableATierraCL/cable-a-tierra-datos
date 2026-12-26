<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Summary;

use CableATierra\Datos\Data\DatasetResult;
use CableATierra\Datos\Format\LocalTime;
use CableATierra\Datos\Summary\RegionSummarizer;
use CableATierra\Datos\Summary\RegionSummary;
use CableATierra\Datos\Summary\Today;
use CableATierra\Datos\Tests\Support\SummaryFixtures;
use PHPUnit\Framework\TestCase;

/** RG-1 today's sentence and RG-2 "hoy". "Now" is 2026-12-26 15:00Z, 12:00 in Chile. */
final class TodayTest extends TestCase
{
    use SummaryFixtures;

    private static function at(string $utc): int
    {
        return LocalTime::parseUtc($utc) ?? throw new \InvalidArgumentException($utc);
    }

    /** One ALTO comuna computed at `$computedAt`; null means the region has no data. */
    private function summary(string $region, ?string $computedAt, string $level = 'ALTO', ?string $driver = null, string $name = ''): RegionSummary
    {
        $risk = $computedAt === null
            ? DatasetResult::none()
            : self::risk([self::row($region . '1', $level, 1, $driver, $computedAt, $name)]);

        return (new RegionSummarizer())->summarize($region, $risk, DatasetResult::none(), self::at('2026-12-26T15:00:00Z'));
    }

    /** @return ?array{headline: string, updated: ?string, outdated: ?string} */
    private function view(?string $nuble, ?string $biobio, ?string $araucania): ?array
    {
        return Today::view(
            [$this->summary('nuble', $nuble), $this->summary('biobio', $biobio), $this->summary('araucania', $araucania)],
            self::at('2026-12-26T15:00:00Z'),
        );
    }

    /**
     * @param array<string, mixed> ...$rows
     * @return ?array{headline: string, updated: ?string, outdated: ?string}
     */
    private function viewOfOneRegion(array ...$rows): ?array
    {
        $now = self::at('2026-12-26T15:00:00Z');

        return Today::view([(new RegionSummarizer())->summarize('biobio', self::risk($rows), DatasetResult::none(), $now)], $now);
    }

    public function testFreshDataIsDatedByTheOldestRegion(): void
    {
        $view = $this->view('2026-12-26T13:41:00Z', '2026-12-26T13:30:00Z', '2026-12-26T13:48:00Z');

        $this->assertSame([
            'headline' => 'Ninguna comuna en nivel crítico. 3 de 3 están en nivel alto.',
            'updated' => 'Actualizado el 26 de diciembre de 2026, 10:30 (hora de Chile)',
            'outdated' => null,
        ], $view);
    }

    public function testDataExactlyOneDayOldIsStillUpdated(): void
    {
        $view = $this->view('2026-12-25T15:00:00Z', '2026-12-25T15:00:00Z', '2026-12-25T15:00:00Z');

        $this->assertSame('Actualizado el 25 de diciembre de 2026, 12:00 (hora de Chile)', $view['updated'] ?? null);
        $this->assertNull($view['outdated']);
    }

    public function testDataOneSecondOverADayOldIsOutdatedAndNamesTheRegion(): void
    {
        $view = $this->view('2026-12-25T15:00:00Z', '2026-12-25T14:59:59Z', '2026-12-25T15:00:00Z');

        $this->assertSame('Datos desactualizados · Último dato: 25 de diciembre de 2026, 11:59 (hora de Chile)', $view['outdated'] ?? null);
        $this->assertNull($view['updated']);
        $this->assertStringContainsString('Datos desactualizados de Biobío.', $view['headline']);
    }

    public function testDataOverTwoDaysOldNeverReadsAsCurrent(): void
    {
        $old = '2026-12-24T13:30:00Z';
        $view = Today::view([
            $this->summary('nuble', $old, 'CRITICO', 'FIRMS_TODAY', 'Alfa'),
            $this->summary('biobio', $old, 'CRITICO', 'FIRMS_CLUSTER', 'Beta'),
            $this->summary('araucania', '2026-12-26T13:30:00Z'),
        ], self::at('2026-12-26T15:00:00Z'));

        $this->assertSame('El dato más antiguo es del 24 de diciembre de 2026, 10:30 (hora de Chile)', $view['outdated'] ?? null);
        $this->assertStringContainsString('detectado el 24 dic', $view['headline']);
        $this->assertStringContainsString('en las 48 h previas al 24 dic', $view['headline']);
        $this->assertStringNotContainsString('hoy', $view['headline']);
        $this->assertStringNotContainsString('en las últimas 48 h', $view['headline']);
    }

    /** NoFires calculates one comuna at a time, so every morning part of the data is still last night's. */
    public function testTheDateLineNeverContradictsHoyWhileARegionIsHalfCalculated(): void
    {
        $view = $this->viewOfOneRegion(
            self::row('1', 'CRITICO', 1, 'FIRMS_TODAY', '2026-12-26T13:41:00Z', 'Alfa'),
            self::row('2', computedAt: '2026-12-26T01:45:00Z'),
        );

        $this->assertStringContainsString('detectado hoy', $view['headline'] ?? '');
        $this->assertSame('El dato más antiguo es del 25 de diciembre de 2026, 22:45 (hora de Chile)', $view['updated']);
        $this->assertNull($view['outdated']);
    }

    public function testOneOldComunaIsNotCalledTheLastData(): void
    {
        $view = $this->viewOfOneRegion(
            self::row('1', computedAt: '2026-12-22T13:40:00Z'),
            self::row('2', computedAt: '2026-12-26T13:41:00Z'),
        );

        $this->assertSame('El dato más antiguo es del 22 de diciembre de 2026, 10:40 (hora de Chile)', $view['outdated'] ?? null);
        $this->assertStringContainsString('Datos desactualizados de Biobío.', $view['headline']);
    }

    public function testRegionsFromDifferentDaysAreDatedByTheOldest(): void
    {
        $view = $this->view('2026-12-26T13:41:00Z', '2026-12-26T01:45:00Z', '2026-12-26T01:50:00Z');

        $this->assertSame('El dato más antiguo es del 25 de diciembre de 2026, 22:45 (hora de Chile)', $view['updated'] ?? null);
    }

    public function testAMissingRegionIsNamedAndTheDateComesFromTheOthers(): void
    {
        $view = $this->view(null, '2026-12-26T13:41:00Z', '2026-12-26T13:30:00Z');

        $this->assertStringEndsWith('Sin datos de Ñuble.', $view['headline'] ?? '');
        $this->assertSame('Actualizado el 26 de diciembre de 2026, 10:30 (hora de Chile)', $view['updated']);
    }

    public function testNoDataAtAllIsUnavailable(): void
    {
        $this->assertNull($this->view(null, null, null));
        $this->assertNull(Today::view([], self::at('2026-12-26T15:00:00Z')));
    }

    /** 01:30Z on the 26th is still the 25th in Chile (RG-2). */
    public function testYesterdaysDetectionUnderADayOldIsNotToday(): void
    {
        $view = Today::view(
            [$this->summary('biobio', '2026-12-26T01:30:00Z', 'CRITICO', 'FIRMS_TODAY', 'Alfa')],
            self::at('2026-12-26T15:00:00Z'),
        );

        $this->assertStringContainsString('detectado el 25 dic', $view['headline'] ?? '');
        $this->assertStringNotContainsString('hoy', $view['headline']);
        $this->assertNull($view['outdated']);
    }
}

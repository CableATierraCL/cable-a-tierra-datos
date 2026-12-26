<?php

declare(strict_types=1);

namespace CableATierra\Datos\Summary;

use CableATierra\Datos\Domain\Freshness;
use CableATierra\Datos\Domain\Region;
use CableATierra\Datos\Format\LocalTime;
use CableATierra\Datos\Format\SpanishDate;

/**
 * One plain-language sentence for the whole macrozone. Text is raw (comuna names unescaped).
 * Regions are always looked up in Region order; a region with no summary counts as missing.
 */
final class MacrozonaHeadline
{
    private const MAX_NAMES = 3;

    /**
     * @param list<RegionSummary> $summaries
     * @return ?string null when no region has data
     */
    public static function compose(array $summaries, int $now): ?string
    {
        try {
            return self::build($summaries, $now);
        } catch (\Throwable) {
            return null; // a headline is decoration: never break the page for it
        }
    }

    /** @param list<RegionSummary> $summaries */
    private static function build(array $summaries, int $now): ?string
    {
        $byRegion = [];
        foreach ($summaries as $summary) {
            $byRegion[$summary->region] = $summary;
        }

        $included = [];
        $missing = [];
        foreach (Region::cases() as $region) {
            $summary = $byRegion[$region->value] ?? null;
            if ($summary === null || $summary->state === Freshness::Unavailable) {
                $missing[] = $region->label();
            } else {
                $included[] = $summary;
            }
        }
        if ($included === []) {
            return null;
        }

        $critical = [];
        $stale = [];
        $high = 0;
        $total = 0;
        $unclassified = 0;
        foreach ($included as $summary) {
            $high += $summary->levelCounts['ALTO'] ?? 0;
            $total += $summary->comunaCount;
            $unclassified += $summary->unclassifiedCount;
            if ($summary->state === Freshness::Stale || $summary->state === Freshness::VeryStale) {
                $stale[] = $summary->label;
            }
            foreach ($summary->criticalComunas as $comuna) {
                $critical[] = [$summary->label, $comuna, $summary->state === Freshness::VeryStale];
            }
        }

        $sentences = [];
        if ($critical !== []) {
            $sentences[] = self::criticalSentence($critical, $now);
        } elseif ($unclassified < $total) {
            $sentences[] = sprintf('Ninguna comuna en nivel crítico. %d de %d %s en nivel alto.', $high, $total, $high === 1 ? 'está' : 'están');
        }
        if ($stale !== []) {
            $sentences[] = 'Datos desactualizados de ' . self::join($stale) . '.';
        }
        if ($unclassified > 0) {
            $sentences[] = $unclassified . ($unclassified === 1 ? ' comuna sin clasificar.' : ' comunas sin clasificar.');
        }
        if ($missing !== []) {
            $sentences[] = 'Sin datos de ' . self::join($missing) . '.';
        }

        return implode(' ', $sentences);
    }

    /** @param non-empty-list<array{string, array{comunaId: string, nombre: string, driverKey: ?string, computedAt: string}, bool}> $critical */
    private static function criticalSentence(array $critical, int $now): string
    {
        $count = count($critical);
        $groups = [];
        foreach (array_slice($critical, 0, self::MAX_NAMES) as [$label, $comuna, $veryStale]) {
            $ts = LocalTime::parseUtc($comuna['computedAt']);
            $day = $ts === null ? null : SpanishDate::day(LocalTime::at($ts));
            // A region over 48 h old is dated throughout, like its table header: no "hoy".
            $cuando = match (true) {
                $ts === null => null, // unknown date: say nothing rather than "hoy"
                !$veryStale && LocalTime::dateKey($ts) === LocalTime::dateKey($now) => 'hoy',
                default => 'el ' . $day,
            };
            // Without a date the window still ends at the calculation, never at the present.
            $previasAl = $veryStale ? $day ?? 'cálculo' : null;
            $groups[$label . '|' . $comuna['driverKey'] . '|' . $cuando][] = [$label, $comuna, $cuando, $previasAl];
        }

        $segments = [];
        foreach ($groups as $members) {
            [$label, $first, $cuando, $previasAl] = $members[0];
            $clause = DriverCopy::clause($first['driverKey'], count($members) > 1, $cuando, $previasAl);
            $names = self::join(array_map(static fn (array $m): string => $m[1]['nombre'], $members));
            $segments[] = $names . ' (' . $label . ')' . ($clause !== null ? ', ' . $clause : '');
        }
        $overflow = $count > self::MAX_NAMES ? ', y ' . ($count - self::MAX_NAMES) . ' más' : '';

        return $count . ($count === 1 ? ' comuna' : ' comunas') . ' en nivel crítico: ' . implode('; ', $segments) . $overflow . '.';
    }

    /** @param list<string> $items "A", "A y B", "A, B y C" */
    private static function join(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items) . ' y ' . $last;
    }
}

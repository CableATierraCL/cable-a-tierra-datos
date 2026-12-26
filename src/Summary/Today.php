<?php

declare(strict_types=1);

namespace CableATierra\Datos\Summary;

use CableATierra\Datos\Format\LocalTime;
use CableATierra\Datos\Format\SpanishDate;

/**
 * Today's sentence and its date line. The date is the OLDEST among the regions with data, so it
 * never makes any of them look newer than it is. Text is raw (comuna names unescaped).
 */
final class Today
{
    /**
     * Exactly one of `updated` and `outdated` is a string; the other is null.
     *
     * @param list<RegionSummary> $summaries
     * @return ?array{headline: string, updated: ?string, outdated: ?string} null when no region has data
     */
    public static function view(array $summaries, int $now): ?array
    {
        $headline = MacrozonaHeadline::compose($summaries, $now);
        $times = array_filter(
            array_map(static fn (RegionSummary $s): ?int => $s->freshnessTs, $summaries),
            static fn (?int $ts): bool => $ts !== null,
        );
        if ($headline === null || $times === []) {
            return null;
        }

        $oldest = min($times);
        $when = LocalTime::at($oldest);
        $old = $now - $oldest > RegionSummarizer::OK_MAX_AGE;

        return [
            'headline' => $headline,
            'updated' => $old ? null : SpanishDate::updated($when),
            'outdated' => $old ? SpanishDate::outdated($when) : null,
        ];
    }
}

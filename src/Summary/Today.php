<?php

declare(strict_types=1);

namespace CableATierra\Datos\Summary;

use CableATierra\Datos\Format\LocalTime;
use CableATierra\Datos\Format\SpanishDate;

/**
 * Today's sentence and its date line. The date is the OLDEST among the regions with data, so it
 * never makes any of them look newer than it is. When the rest is from a later day the line says
 * it is the oldest: "Actualizado el 25" would contradict "detectado hoy". Text is raw (comuna
 * names unescaped).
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
        if ($headline === null) {
            return null;
        }

        $times = array_filter(
            [...array_column($summaries, 'freshnessTs'), ...array_column($summaries, 'newestTs')],
            static fn (?int $ts): bool => $ts !== null,
        );
        $oldest = min($times);
        $when = LocalTime::at($oldest);
        $old = $now - $oldest > RegionSummarizer::OK_MAX_AGE;
        $line = match (true) {
            LocalTime::dateKey(max($times)) !== LocalTime::dateKey($oldest) => SpanishDate::oldest($when),
            $old => SpanishDate::outdated($when),
            default => SpanishDate::updated($when),
        };

        return ['headline' => $headline, 'updated' => $old ? null : $line, 'outdated' => $old ? $line : null];
    }
}

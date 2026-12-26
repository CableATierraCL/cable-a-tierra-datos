<?php

declare(strict_types=1);

namespace CableATierra\Datos\Wp;

use CableATierra\Datos\Domain\Dataset;
use CableATierra\Datos\Format\LocalTime;

/**
 * Limits how long the page cache may keep a page that shows live data: as long as the risk data
 * is cached, and not past Chile's midnight, so a stored "hoy" does not become yesterday. A page
 * built across midnight is the exception: it may keep its "hoy" for those 15 minutes.
 */
final class PageCache
{
    /** Never sends 0 (LiteSpeed reads it as "not set": 7 days) and never throws. */
    public static function limit(int $now): void
    {
        try {
            $seconds = max(1, min(Dataset::Risk->ttl(), LocalTime::secondsToMidnight($now)));
            // Without LiteSpeed nothing listens; on an uncacheable response it changes nothing.
            do_action('litespeed_control_set_ttl', $seconds, 'cat-datos: live data');
        } catch (\Throwable) {
            // A cache hint is never worth breaking the page.
        }
    }
}

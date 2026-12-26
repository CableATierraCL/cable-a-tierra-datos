<?php

declare(strict_types=1);

namespace CableATierra\Datos\Render;

use CableATierra\Datos\Detail\RegionDetail;
use CableATierra\Datos\Domain\Attribution;
use CableATierra\Datos\Domain\Freshness;
use CableATierra\Datos\Domain\Region;
use CableATierra\Datos\Format\LocalTime;
use CableATierra\Datos\Format\NumberFormat;
use CableATierra\Datos\Format\SpanishDate;
use CableATierra\Datos\Methodology\Facts;
use CableATierra\Datos\Summary\DriverCopy;

/**
 * Turns region details into the stacked, no-JS detail tables. Takes details only (never fetches)
 * and never throws: a panel that fails degrades to its own "unavailable" panel, anything worse to
 * three of them. Builds plain-text view models; the templates escape every value at output.
 */
final class DetailRenderer
{
    public const UNAVAILABLE = 'Datos no disponibles por el momento';

    /** Renders started in this request; the first uses the bare region ids, later ones suffix them. */
    private static int $renders = 0;

    private Templates $templates;

    /** @internal Test hook: restarts the per-request render count. */
    public static function resetInstances(): void
    {
        self::$renders = 0;
    }

    public function __construct(string $templates = '')
    {
        $this->templates = new Templates($templates);
    }

    /**
     * @param list<RegionDetail> $details In any order; missing regions count as unavailable.
     * @param ?string $guideId Id of the reading guide on the same page; each table links to it. Null: no link.
     */
    public function render(array $details, ?string $guideId = null): string
    {
        $instance = ++self::$renders;
        try {
            return $this->templates->render('detail', $this->view($details, $instance, $guideId));
        } catch (\Throwable) {
            return '<section class="cat-detail alignwide" data-cat-tabs="" data-default="biobio">'
                . implode('', array_map(fn (Region $r): string => $this->emptyPanel($r, $instance), Region::cases())) . '</section>';
        }
    }

    /** All three panels with the unavailable message. */
    public function unavailable(): string
    {
        return $this->render([]);
    }

    private function panelId(Region $region, int $instance): string
    {
        return $instance === 1 ? $region->value : $region->value . '-' . $instance;
    }

    /** Literal markup for a panel whose template failed; same id and heading, no hook. */
    private function emptyPanel(Region $region, int $instance): string
    {
        return '<section class="cat-detail__panel" id="' . esc_attr($this->panelId($region, $instance)) . '" data-region="' . esc_attr($region->value) . '"><h2 class="cat-detail__title">'
            . esc_html($region->label()) . '</h2><p class="cat-detail__empty">' . self::UNAVAILABLE . '</p></section>';
    }

    /**
     * @param list<RegionDetail> $details
     * @return array<string, mixed>
     */
    private function view(array $details, int $instance, ?string $guideId): array
    {
        $byRegion = [];
        foreach ($details as $detail) {
            if (!$detail instanceof RegionDetail) {
                throw new \InvalidArgumentException('DetailRenderer expects RegionDetail instances.');
            }
            $byRegion[$detail->region] = $detail;
        }

        $nav = [];
        $panels = [];
        $tables = 0;
        $citations = [];
        foreach (Region::cases() as $region) {
            $id = $this->panelId($region, $instance);
            $nav[] = ['href' => '#' . $id, 'name' => $region->label()];
            $detail = $byRegion[$region->value] ?? RegionDetail::unavailable($region->value);
            try {
                $panel = $this->panel($detail, $region, $id, $instance);
                $panel['guide'] = $guideId === null ? null : ['href' => '#' . $guideId, 'text' => Facts::GUIDE_TITLE];
                $panels[] = $this->templates->render('region-panel', $panel);
            } catch (\Throwable) {
                $panels[] = $this->emptyPanel($region, $instance);
                continue;
            }
            if (!$panel['unavailable']) {
                $tables++;
                // The citation backs the burned column, so it is only cited when a burned value is displayed.
                if ($detail->withData > 0) {
                    $citations[] = trim((string) $detail->citation);
                }
            }
        }

        $cited = array_values(array_unique(array_filter($citations, static fn (string $c): bool => $c !== '')));

        return [
            'nav' => $nav,
            'panels' => $panels,
            'footer' => $tables === 0 ? null : [
                'sourceUrl' => Attribution::NOFIRES_URL,
                'citations' => $citations !== [] && $cited === [] ? [Attribution::MAPBIOMAS_CITATION] : $cited,
            ],
        ];
    }

    /**
     * Sandboxed stage-2 hook: a listener can lose only its own output. Its echo is captured, the buffer
     * stack is unwound to where it started on any failure, and the result is balanced and filtered
     * with wp_kses_post() so it cannot break or escape the panel. Empty unless a listener printed.
     */
    private function extra(RegionDetail $d, Region $region): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            do_action('cat_datos_detail_region_after_summary', $region->value, $d);
            while (ob_get_level() > $level + 1) {
                ob_end_flush();
            }
            $out = (string) ob_get_clean();
        } catch (\Throwable) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            return '';
        }
        if (trim($out) === '') {
            return '';
        }
        if (function_exists('force_balance_tags')) {
            $out = force_balance_tags($out);
        }

        return wp_kses_post($out);
    }

    /**
     * The date lines go by the oldest row. When the rows fall on more than one Chile day, the line says
     * it is the oldest, and it is the flagged one if the oldest is over 24 h old and the newest is not.
     * Once the newest is over 24 h old too, the whole table is outdated: the newest time is flagged, and
     * past 48 h its day heads the focos column.
     *
     * @return array<string, mixed>
     */
    private function panel(RegionDetail $d, Region $region, string $id, int $instance): array
    {
        $panel = ['detail' => $d, 'region' => $region->value, 'id' => $id, 'name' => $region->label(), 'unavailable' => true, 'extra' => $this->extra($d, $region)];
        if ($d->state === Freshness::Unavailable || $d->freshnessTs === null) {
            return $panel;
        }

        $when = LocalTime::at($d->freshnessTs);
        $mixed = $d->newestTs !== null && LocalTime::dateKey($d->newestTs) !== LocalTime::dateKey($d->freshnessTs);
        $old = $d->state !== Freshness::Ok;
        // The newest row: the only day there is, unless the rows are mixed.
        $newest = $mixed ? LocalTime::at($d->newestTs) : $when;
        $newestState = $mixed ? $d->newestState ?? Freshness::Ok : $d->state;
        [$asof, $banner] = match (true) {
            !$mixed => [SpanishDate::updated($when), $old ? SpanishDate::outdated($when) : null],
            $newestState !== Freshness::Ok => [SpanishDate::oldest($when), SpanishDate::outdated($newest)],
            $old => [null, SpanishDate::oldest($when)],
            default => [SpanishDate::oldest($when), null],
        };
        $rows = array_map(static fn (array $r): array => [
            'name' => $r['name'],
            'swatch' => $r['level']->slug(),
            'level' => $r['level']->label(),
            'cause' => DriverCopy::label($r['driver'], $r['level'], $r['today']) ?? '—',
            'firms' => NumberFormat::integer($r['firms']) ?? '—',
            // Intentional: hectares() reads 0 < x < 1 as "<1 ha" rather than rounding to a false "0 ha"; only a real 0 reads "0 ha".
            'burned' => $r['burnedHa'] === null ? 'Sin dato' : (string) NumberFormat::hectares($r['burnedHa']),
        ], $d->rows);

        return [
            'unavailable' => false,
            'captionId' => 'cat-detail-cap-' . $region->value . '-' . $instance,
            'caption' => sprintf('Comunas de %s: nivel de alerta, focos y superficie quemada', $region->label()),
            'asof' => $asof,
            'banner' => $banner,
            'coverage' => sprintf('%d de %d comunas con dato de superficie quemada', $d->withData, $d->total()),
            'firmsHeader' => $newestState === Freshness::VeryStale ? 'Focos: 48 h previas al ' . SpanishDate::day($newest) : 'Focos (48 h)',
            'burnedHeader' => $d->year !== null ? 'Superficie quemada ' . $d->year : 'Superficie quemada',
            'rows' => $rows,
        ] + $panel;
    }
}

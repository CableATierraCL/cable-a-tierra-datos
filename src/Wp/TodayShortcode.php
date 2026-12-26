<?php

declare(strict_types=1);

namespace CableATierra\Datos\Wp;

use CableATierra\Datos\Data\DatasetResult;
use CableATierra\Datos\Data\Repository;
use CableATierra\Datos\Domain\Dataset;
use CableATierra\Datos\Domain\Region;
use CableATierra\Datos\Port\Clock;
use CableATierra\Datos\Port\Logger;
use CableATierra\Datos\Render\DetailRenderer;
use CableATierra\Datos\Render\Templates;
use CableATierra\Datos\Summary\RegionSummarizer;
use CableATierra\Datos\Summary\Today;

/**
 * [cat_datos_hoy]: one plain sentence about today's risk in the three regions, and its date. It
 * reads only the risk data, so the single inline request is not spent on a figure it never shows.
 * Takes no attributes and never throws or prints nothing.
 */
final class TodayShortcode
{
    public const TAG = 'cat_datos_hoy';

    public function __construct(
        private readonly Repository $repository,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly Assets $assets,
        private readonly Templates $templates = new Templates(),
    ) {
    }

    public function register(): void
    {
        add_shortcode(self::TAG, [$this, 'render']);
    }

    /** @param array<string, mixed>|string $attributes Ignored on purpose. */
    public function render(array|string $attributes = [], ?string $content = null, string $tag = ''): string
    {
        try {
            $this->assets->enqueue();
        } catch (\Throwable $e) {
            $this->warn('today shortcode: stylesheet failed: ' . $e::class . ': ' . $e->getMessage());
        }

        try {
            $now = $this->clock->now();
            // Before reading data, so an "unavailable" page is short-lived too.
            PageCache::limit($now);
            $summaries = [];
            foreach (Region::cases() as $region) {
                try {
                    $risk = $this->repository->read($region->value, Dataset::Risk);
                    $summaries[] = (new RegionSummarizer())->summarize($region->value, $risk, DatasetResult::none(), $now);
                } catch (\Throwable $e) {
                    // The sentence names a region without a summary as missing.
                    $this->warn('today shortcode: ' . $region->value . ' failed: ' . $e::class . ': ' . $e->getMessage());
                }
            }

            $view = Today::view($summaries, $now);
            if ($view !== null) {
                return $this->templates->render('today', $view);
            }
        } catch (\Throwable $e) {
            $this->warn('today shortcode: unexpected ' . $e::class . ': ' . $e->getMessage());
        }

        return '<div class="cat-detail cat-detail--today"><p class="cat-detail__empty">' . DetailRenderer::UNAVAILABLE . '</p></div>';
    }

    private function warn(string $message): void
    {
        try {
            $this->logger->warning($message);
        } catch (\Throwable) {
            // Logging is best effort.
        }
    }
}

<?php

declare(strict_types=1);

namespace CableATierra\Datos\Wp;

use CableATierra\Datos\Port\Logger;
use CableATierra\Datos\Render\SafeUrl;
use CableATierra\Datos\Render\Templates;

/**
 * The row of tabs under the site header, on the pages of the data projects: one tab per project,
 * each a plain link to that project's own page. NoFires goes first and the others come from the
 * `cat_datos_projects` filter. While there are no others, nothing is printed or looked up. Never
 * throws: a page without tabs beats a broken one.
 */
final class ProjectTabs
{
    public const FILTER = 'cat_datos_projects';
    private const NAME = 'NoFires';
    private const TOPIC = 'Riesgo de incendios';

    public function __construct(
        private readonly DatosPage $page,
        private readonly Assets $assets,
        private readonly Logger $logger,
        private readonly Templates $templates = new Templates(),
    ) {
    }

    /**
     * `render_block_core/template-part` callback: the header of a block theme is the part with slug `header`.
     *
     * @param mixed $html Untyped, like the block: other code may have broken either.
     */
    public function afterHeader(mixed $html, mixed $block): mixed
    {
        if (!is_string($html) || !is_array($block) || ($block['attrs']['slug'] ?? '') !== 'header') {
            return $html;
        }
        try {
            $projects = $this->projects();
            if (count($projects) < 2 || !in_array(true, array_column($projects, 'current'), true)) {
                return $html;
            }
            $tabs = $this->templates->render('project-tabs', ['projects' => $projects]);
            $this->assets->enqueue();

            return $html . $tabs;
        } catch (\Throwable $e) {
            $this->warn('project tabs: ' . $e::class . ': ' . $e->getMessage());

            return $html;
        }
    }

    /** @return list<array{name: string, topic: string, url: string, current: bool, note: string}> */
    private function projects(): array
    {
        $given = apply_filters(self::FILTER, []);
        $others = array_values(array_filter(array_map([self::class, 'project'], is_array($given) ? $given : [])));
        $url = $others === [] ? '' : $this->page->url();
        if ($url === '') {
            return $others;
        }
        $topic = $this->page->tabText();
        $nofires = [
            'name' => self::NAME,
            'topic' => $topic !== '' ? $topic : self::TOPIC,
            'url' => $url,
            'current' => is_page() && get_permalink(get_queried_object_id()) === $url,
            'note' => '',
        ];

        return [$nofires, ...$others];
    }

    /**
     * What another plugin handed over, or null when it has no name or no usable address.
     *
     * @return ?array{name: string, topic: string, url: string, current: bool, note: string}
     */
    private static function project(mixed $given): ?array
    {
        $given = is_array($given) ? $given : [];
        $text = static fn (string $key): string => is_string($given[$key] ?? null) ? trim($given[$key]) : '';
        $project = [
            'name' => $text('name'),
            'topic' => $text('topic'),
            'url' => SafeUrl::from($given['url'] ?? ''),
            'current' => ($given['current'] ?? false) === true,
            'note' => $text('note'),
        ];

        return $project['name'] === '' || $project['url'] === '' ? null : $project;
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

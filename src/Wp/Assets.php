<?php

declare(strict_types=1);

namespace CableATierra\Datos\Wp;

/**
 * A plugin stylesheet. Registered on wp_enqueue_scripts; the shortcode enqueues it. A block theme
 * renders the template before wp_head, so a style enqueued while the shortcode runs still prints
 * in <head>; in a classic theme it lands in the footer, which is why the detail stylesheet is also
 * enqueued up front on a page whose content has one of its shortcodes. The band stylesheet is not:
 * no page needs it unless the shortcode actually renders.
 */
final class Assets
{
    public const HANDLE = 'cat-datos-band';
    public const DETAIL_HANDLE = 'cat-datos-detail';
    public const PROJECTS_HANDLE = 'cat-datos-projects';
    private const PATH = 'assets/css/band.css';
    private const DETAIL_PATH = 'assets/css/detail.css';
    private const PROJECTS_PATH = 'assets/css/projects.css';

    /** @param ?\Closure $upFront Whether to enqueue on this request before anything renders; never when null. */
    public function __construct(
        private readonly string $dir = CAT_DATOS_DIR,
        private readonly string $handle = self::HANDLE,
        private readonly string $path = self::PATH,
        private readonly ?\Closure $upFront = null,
    ) {
    }

    /** The detail stylesheet (tables, methodology, today's sentence, reading guide), enqueued up front on a singular page whose content has one of them. */
    public static function detail(string $dir = CAT_DATOS_DIR): self
    {
        return new self($dir, self::DETAIL_HANDLE, self::DETAIL_PATH, static fn (): bool => PageContent::has(
            DetailShortcode::TAG,
            MethodologyShortcode::TAG,
            TodayShortcode::TAG,
            GuideShortcode::TAG,
        ));
    }

    /** The stylesheet of the project tabs, which enqueue it themselves when they render. */
    public static function projects(string $dir = CAT_DATOS_DIR): self
    {
        return new self($dir, self::PROJECTS_HANDLE, self::PROJECTS_PATH);
    }

    public function register(): void
    {
        $mtime = @filemtime($this->dir . $this->path);

        wp_register_style($this->handle, plugins_url($this->path, CAT_DATOS_FILE), [], $mtime === false ? CAT_DATOS_VERSION : (string) $mtime);
    }

    public function enqueue(): void
    {
        if (!wp_style_is($this->handle, 'registered')) {
            $this->register();
        }
        wp_enqueue_style($this->handle);
    }

    /** wp_enqueue_scripts callback. Never throws into WordPress. */
    public function onEnqueueScripts(): void
    {
        try {
            $this->register();
            if ($this->upFront !== null && ($this->upFront)()) {
                wp_enqueue_style($this->handle);
            }
        } catch (\Throwable) {
            // The shortcode enqueues the stylesheet itself; an unstyled page beats a broken one.
        }
    }
}

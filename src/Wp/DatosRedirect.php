<?php

declare(strict_types=1);

namespace CableATierra\Datos\Wp;

/**
 * Sends readers of /datos/ to the NoFires page while that page qualifies (see DatosPage). The
 * redirect is temporary and never cached, so setting the page to draft brings /datos/ back at
 * once. It reads no NoFires data and treats signed-in users like visitors.
 */
final class DatosRedirect
{
    /** Arguments that would pull the target URL back to another page. */
    private const ROUTING_ARGS = ['page_id', 'p', 'page', 'pagename', 'name'];

    private readonly \Closure $exit;

    public function __construct(private readonly DatosPage $page, ?\Closure $exit = null)
    {
        $this->exit = $exit ?? static function (): void {
            exit;
        };
    }

    /**
     * template_redirect callback. Never throws. If something fails, or another plugin cancels the
     * redirect, the page renders, perhaps with the no-cache headers already sent.
     */
    public function maybeRedirect(): void
    {
        try {
            if (!$this->asksForDatos()) {
                return;
            }
            $target = $this->page->childUrl();
            if ($target === '') {
                return;
            }
            $url = self::location($target, wp_unslash($_GET));
            nocache_headers();
            do_action('litespeed_control_set_nocache', 'cat-datos: temporary redirect');
            // Not wp_safe_redirect(): it falls back to wp-admin, and the target is our own permalink.
            if (!wp_redirect($url, 302, 'Cable a Tierra Datos')) {
                return;
            }
        } catch (\Throwable) {
            return;
        }

        ($this->exit)();
    }

    /**
     * The target plus the request's own arguments. Built with http_build_query() because
     * add_query_arg() leaves keys unencoded, and a "#" there would swallow the reader's anchor.
     *
     * @param array<mixed> $args
     */
    public static function location(string $target, array $args): string
    {
        $query = http_build_query(array_diff_key($args, array_flip(self::ROUTING_ARGS)), '', '&', PHP_QUERY_RFC3986);

        return $query === '' ? $target : $target . (str_contains($target, '?') ? '&' : '?') . $query;
    }

    /** A GET or HEAD for the top-level page "datos" itself. */
    private function asksForDatos(): bool
    {
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            return false;
        }
        if (!is_page() || is_preview() || is_feed() || is_embed() || is_trackback()) {
            return false;
        }
        // A search is never redirected, and is_search() stays false when the address already names a page.
        if (isset($_GET['s'])) {
            return false;
        }
        // Not is_page('datos'): that also matches titles and nested slugs.
        $page = get_queried_object();

        return is_object($page)
            && ($page->post_type ?? '') === 'page'
            && ($page->post_status ?? '') === 'publish'
            && ($page->post_name ?? '') === DatosPage::PATH
            && (int) ($page->post_parent ?? 0) === 0;
    }
}

<?php

declare(strict_types=1);

namespace CableATierra\Datos\Wp;

/**
 * Detects the public page with the tables: the NoFires page (datos/nofires) or, without it,
 * /datos/. A page counts only when it is published, has no password and its own content holds
 * [cat_datos_detalle] (attributes allowed), so nothing ever points to an empty or missing page.
 * The answer is the same for every visitor. One lookup per path and instance; the plugin shares
 * a single instance per request.
 */
final class DatosPage
{
    public const PATH = 'datos';
    public const CHILD_PATH = 'datos/nofires';

    /** @var array<string, string> Answer per path; '' is an answer too. */
    private array $urls = [];

    /** Content of the last page that qualified: the one that url() names. */
    private string $content = '';

    /** Permalink of the NoFires page, or '' when it does not qualify. */
    public function childUrl(): string
    {
        return $this->urls[self::CHILD_PATH] ??= $this->lookup(self::CHILD_PATH);
    }

    /** Permalink of the page with the tables, or '' when the gate is closed. */
    public function url(): string
    {
        $child = $this->childUrl();

        return $child !== '' ? $child : ($this->urls[self::PATH] ??= $this->lookup(self::PATH));
    }

    /** Short text for the tab of this project, which the page says in [cat_datos_detalle pestana="…"]; '' when it does not. */
    public function tabText(): string
    {
        if ($this->url() === '' || preg_match('/' . get_shortcode_regex([DetailShortcode::TAG]) . '/', $this->content, $shortcode) !== 1) {
            return '';
        }
        $attributes = shortcode_parse_atts($shortcode[3]);

        return is_array($attributes) ? trim((string) ($attributes['pestana'] ?? '')) : '';
    }

    private function lookup(string $path): string
    {
        $page = get_page_by_path($path, 'OBJECT', 'page');
        // The lookup can also return an attachment.
        if (!is_object($page) || ($page->post_type ?? '') !== 'page') {
            return '';
        }
        if (($page->post_status ?? '') !== 'publish' || ($page->post_password ?? '') !== '' || !has_shortcode((string) ($page->post_content ?? ''), DetailShortcode::TAG)) {
            return '';
        }
        $link = get_permalink((int) $page->ID);
        if (!is_string($link)) {
            return '';
        }
        $this->content = (string) $page->post_content;

        return $link;
    }
}

<?php

declare(strict_types=1);

namespace CableATierra\Datos\Render;

/** Addresses that other code hands over, such as the value of a filter. */
final class SafeUrl
{
    /**
     * The address, or '' when it is not an http(s) URL or a site-relative path.
     * esc_url_raw() with an http/https allow-list strips other schemes ("javascript:x" becomes "x") and keeps
     * paths that start with "/", so the result is re-checked instead of trusted.
     */
    public static function from(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }
        $clean = esc_url_raw(trim($value), ['http', 'https']);

        return preg_match('#^(?:https?://\S|/(?!/))#i', $clean) === 1 ? $clean : '';
    }
}

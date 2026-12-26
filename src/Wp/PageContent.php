<?php

declare(strict_types=1);

namespace CableATierra\Datos\Wp;

/** What the page being viewed holds in its own content (shortcodes in templates are not seen). */
final class PageContent
{
    /** True only on a singular page whose content has any of the tags. Never throws: a failure reads as "not there". */
    public static function has(string ...$tags): bool
    {
        try {
            if (!is_singular()) {
                return false;
            }
            $content = (string) get_post_field('post_content', get_queried_object_id());
            foreach ($tags as $tag) {
                if (has_shortcode($content, $tag)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }
}

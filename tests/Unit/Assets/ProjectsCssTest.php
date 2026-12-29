<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Assets;

use PHPUnit\Framework\TestCase;

/** Guards the stylesheet of the project tabs: budget, scope, contrast, small screens, print. */
final class ProjectsCssTest extends TestCase
{
    private string $css = '';

    protected function setUp(): void
    {
        parent::setUp();
        $path = CAT_DATOS_DIR . 'assets/css/projects.css';
        $this->assertFileExists($path);
        $this->css = (string) file_get_contents($path);
    }

    /** Declarations of the first rule whose selector is exactly this one. */
    private function rule(string $selector): string
    {
        $this->assertSame(1, preg_match('/(?:^|[}\n])\s*' . preg_quote($selector, '/') . '\{([^}]*)\}/', $this->css, $m), "missing $selector");

        return $m[1];
    }

    /** The colour a rule falls back to when the theme does not define its own. */
    private function colour(string $selector, string $property): string
    {
        $this->assertSame(1, preg_match('/(?:^|;)' . $property . ':[^;]*var\(--wp--preset--color--[a-z]+,(#[0-9A-F]{6})\)/', $this->rule($selector), $m), "$selector has no $property");

        return $m[1];
    }

    private static function contrast(string $a, string $b): float
    {
        $luminance = static function (string $hex): float {
            [$r, $g, $b] = array_map(static function (string $c): float {
                $v = hexdec($c) / 255;

                return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };
        $values = [$luminance($a), $luminance($b)];

        return (max($values) + 0.05) / (min($values) + 0.05);
    }

    public function test_it_is_small_static_and_scoped(): void
    {
        $this->assertLessThanOrEqual(2048, strlen($this->css), 'raw budget is 2 KB');
        $this->assertDoesNotMatchRegularExpression('/!important|\b(transition|animation|@keyframes|scroll-behavior)\b/', $this->css);
        $this->assertDoesNotMatchRegularExpression('/var\(--(wp|cat)-[^,)]+\)/', $this->css, 'a theme variable without fallback');
        preg_match_all('/([^{}@]+)\{[^{}]*\}/', (string) preg_replace('~/\*.*?\*/~s', '', $this->css), $m);
        $this->assertNotSame([], $m[1]);
        foreach (explode(',', implode(',', $m[1])) as $selector) {
            $this->assertMatchesRegularExpression('/^\.cat-projects/', trim($selector));
        }
    }

    public function test_every_text_and_the_focus_ring_reach_aa_on_the_bar_and_on_the_open_tab(): void
    {
        $backgrounds = [$this->colour('.cat-projects', 'background'), $this->colour('.cat-projects__tab[aria-current]', 'background')];
        foreach ($backgrounds as $background) {
            foreach ([['.cat-projects__tab', 'color'], ['.cat-projects__name', 'color'], ['.cat-projects__tab:focus-visible', 'outline']] as [$selector, $property]) {
                $this->assertGreaterThanOrEqual(4.5, self::contrast($this->colour($selector, $property), $background), $selector);
            }
        }
    }

    /** The ochre edge alone is too faint to say which tab is open. */
    public function test_the_open_tab_is_marked_by_more_than_colour(): void
    {
        $this->assertStringContainsString('font-weight:500', $this->rule('.cat-projects__name'));
        $this->assertStringContainsString('font-weight:700', $this->rule('.cat-projects__tab[aria-current] .cat-projects__name'));
    }

    /**
     * With more tabs than room, the row scrolls instead of growing, and the ring is drawn inside so it is not cut.
     * It starts at the open tab only in browsers that support `scroll-initial-target`.
     */
    public function test_the_row_scrolls_sideways_and_starts_at_the_open_tab(): void
    {
        $this->assertStringContainsString('overflow-x:auto;scroll-padding-inline:var(--cat-gutter,1rem)', $this->rule('.cat-projects__list'));
        $this->assertStringContainsString('white-space:nowrap', $this->rule('.cat-projects__tab'));
        $this->assertStringContainsString('scroll-initial-target:nearest', $this->rule('.cat-projects__tab[aria-current]'));
        $this->assertMatchesRegularExpression('/outline-offset:-\d/', $this->rule('.cat-projects__tab:focus-visible'));
    }

    public function test_it_is_not_printed(): void
    {
        $this->assertMatchesRegularExpression('/@media print\{\s*\.cat-projects\{display:none\}\s*\}/', $this->css);
    }
}

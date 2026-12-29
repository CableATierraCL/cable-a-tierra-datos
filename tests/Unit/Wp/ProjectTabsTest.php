<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use CableATierra\Datos\Port\Logger;
use CableATierra\Datos\Render\Templates;
use CableATierra\Datos\Tests\Support\RecordingLogger;
use CableATierra\Datos\Wp\Assets;
use CableATierra\Datos\Wp\DatosPage;
use CableATierra\Datos\Wp\ProjectTabs;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The row of tabs under the header. Every other project here is invented. */
final class ProjectTabsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const HEADER = '<div class="wp-block-template-part"><header>Site</header></div>';
    private const BLOCK = ['blockName' => 'core/template-part', 'attrs' => ['slug' => 'header', 'tagName' => 'div']];
    private const NOFIRES_URL = 'https://site.test/datos/nofires/';
    private const RIVERS = ['name' => 'Ríos', 'topic' => 'Caudales por cuenca', 'url' => 'https://site.test/rios/'];

    private RecordingLogger $logger;

    /** Id of the page being viewed; 0 when it is not a page. */
    private int $viewing = 2000;

    /** Content of the published NoFires page; null when there is none. */
    private ?string $nofires = '[cat_datos_detalle]';

    /** @var list<string> Every lookup and style, in order. */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->logger = new RecordingLogger();
        foreach (['esc_url', 'esc_html', 'esc_attr'] as $escaper) {
            Functions\when($escaper)->alias(static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES));
        }
        Functions\when('esc_url_raw')->alias(static fn (string $url): string => preg_match('#^(https?://|/)#i', $url) === 1 ? $url : (string) preg_replace('#^[a-z]+:#i', '', $url));
        Functions\when('is_page')->alias(fn (): bool => $this->viewing !== 0);
        Functions\when('get_queried_object_id')->alias(fn (): int => $this->viewing);
        Functions\when('get_permalink')->alias(static fn (int $id): string => $id === 2000 ? self::NOFIRES_URL : "https://site.test/page-$id/");
        Functions\when('get_page_by_path')->alias(function (string $path): ?object {
            $this->calls[] = "lookup $path";

            return $path === 'datos/nofires' && $this->nofires !== null
                ? (object) ['ID' => 2000, 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $this->nofires]
                : null;
        });
        Functions\when('has_shortcode')->alias(static fn (string $content, string $tag): bool => str_contains($content, "[$tag"));
        Functions\when('get_shortcode_regex')->alias(static fn (array $tags): string => '\[()(' . implode('|', $tags) . ')([^\]]*)\]');
        Functions\when('shortcode_parse_atts')->alias(static function (string $text): array|string {
            preg_match_all('/(\w+)="([^"]*)"/', $text, $m);

            return $m[1] === [] ? '' : array_combine($m[1], $m[2]);
        });
        Functions\when('plugins_url')->alias(static fn (string $path): string => "https://site.test/$path");
        Functions\when('wp_style_is')->justReturn(false);
        Functions\when('wp_register_style')->justReturn(true);
        Functions\when('wp_enqueue_style')->alias(function (string $handle): void {
            $this->calls[] = "style $handle";
        });
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function given(mixed $projects): void
    {
        Filters\expectApplied('cat_datos_projects')->once()->with([])->andReturn($projects);
    }

    private function header(mixed $html = self::HEADER, mixed $block = self::BLOCK, Templates $templates = new Templates()): mixed
    {
        return (new ProjectTabs(new DatosPage(), Assets::projects(), $this->logger, $templates))->afterHeader($html, $block);
    }

    /** @return list<array{string, string, string, string, string}> Name, note, short text, address and `aria-current` of each tab. */
    private static function tabs(string $html): array
    {
        self::assertStringStartsWith(self::HEADER . '<nav', $html, 'the tabs go right after the header');
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8"?><body>' . substr($html, strlen(self::HEADER)) . '</body>', LIBXML_NOERROR));
        $page = new \DOMXPath($document);
        $text = static fn (string $class, \DOMNode $in): string => trim((string) $page->query(".//*[@class='$class']", $in)->item(0)?->textContent);
        $tabs = [];
        foreach ($page->query('//nav[@aria-label="Proyectos de datos"]/ul/li/a') as $link) {
            $tabs[] = [$text('cat-projects__name', $link), $text('cat-projects__note', $link), $text('cat-projects__topic', $link), $link->getAttribute('href'), $link->getAttribute('aria-current')];
        }

        return $tabs;
    }

    public function test_the_page_of_a_project_shows_one_tab_per_project_and_marks_its_own(): void
    {
        $this->given([self::RIVERS + ['note' => 'Beta']]);

        self::assertSame([
            ['NoFires', '', 'Riesgo de incendios', self::NOFIRES_URL, 'true'],
            ['Ríos', 'Beta', 'Caudales por cuenca', 'https://site.test/rios/', ''],
        ], self::tabs($this->header()));
        self::assertSame(['lookup datos/nofires', 'style cat-datos-projects'], $this->calls);
    }

    /** The page of another project is whatever its own plugin says: it need not be a WordPress page. */
    public function test_another_project_marks_its_own_pages(): void
    {
        $this->viewing = 0;
        $this->given([self::RIVERS + ['current' => true]]);

        self::assertSame(['', 'true'], array_column(self::tabs($this->header()), 4));
    }

    /** With one project, the site stays as it was and pays nothing for it. */
    public function test_without_other_projects_nothing_changes_and_nothing_is_looked_up(): void
    {
        $this->given([]);

        self::assertSame(self::HEADER, $this->header());
        self::assertSame([], $this->calls);
    }

    public function test_a_page_of_no_project_has_no_tabs(): void
    {
        $this->viewing = 8;
        $this->given([self::RIVERS]);

        self::assertSame(self::HEADER, $this->header());
        self::assertNotContains('style cat-datos-projects', $this->calls);
    }

    /** In an archive or a search, WordPress may answer with the id of something that is not a page. */
    public function test_only_a_page_can_be_the_nofires_page(): void
    {
        Functions\when('is_page')->justReturn(false);
        $this->given([self::RIVERS]);

        self::assertSame(self::HEADER, $this->header());
    }

    /** Only while its page qualifies, as everywhere else in the plugin (see DatosPage). */
    public function test_without_its_page_nofires_has_no_tab(): void
    {
        $this->nofires = null;
        $lakes = ['name' => 'Lagos', 'topic' => '', 'url' => '/lagos/'];
        $this->given([self::RIVERS + ['current' => true], $lakes]);

        self::assertSame(['Ríos', 'Lagos'], array_column(self::tabs($this->header()), 0));
    }

    public function test_a_single_tab_is_never_shown(): void
    {
        $this->nofires = null;
        $this->given([self::RIVERS + ['current' => true]]);

        self::assertSame(self::HEADER, $this->header());
    }

    public function test_the_team_can_change_the_short_text_in_the_page_itself(): void
    {
        $this->nofires = 'Intro [cat_datos_detalle pestana=" Incendios "] [cat_datos_metodologia]';
        $this->given([self::RIVERS]);

        self::assertSame(['Incendios', 'Caudales por cuenca'], array_column(self::tabs($this->header()), 2));
    }

    /** @return array<string, array{mixed}> What is not a project. */
    public static function unusable(): array
    {
        return [
            'not a list' => ['Ríos'],
            'nothing' => [null],
            'a text in the list' => [['Ríos']],
            'no name' => [[['name' => ' '] + self::RIVERS]],
            'a name that is not text' => [[['name' => ['Ríos']] + self::RIVERS]],
            'no address' => [[['url' => ''] + self::RIVERS]],
            'a script as address' => [[['url' => 'javascript:alert(1)'] + self::RIVERS]],
            'another site without saying so' => [[['url' => '//other.test/'] + self::RIVERS]],
        ];
    }

    #[DataProvider('unusable')]
    public function test_what_is_not_a_project_is_left_out(mixed $given): void
    {
        $this->given($given);

        self::assertSame(self::HEADER, $this->header());
    }

    public function test_only_name_and_address_are_required(): void
    {
        $this->given(['rios' => ['name' => 'Ríos', 'url' => '/rios/', 'topic' => 5, 'note' => [], 'current' => 'no']]);

        self::assertSame(['Ríos', '', '', '/rios/', ''], self::tabs($this->header())[1]);
    }

    public function test_texts_are_escaped(): void
    {
        $this->given([['name' => '<b>Ríos</b>', 'topic' => '"><i>', 'note' => '<u>', 'url' => 'https://site.test/?a="><script>']]);

        $html = (string) $this->header();

        self::assertSame(['<b>Ríos</b>', '<u>', '"><i>'], array_slice(self::tabs($html)[1], 0, 3));
        self::assertDoesNotMatchRegularExpression('/<(b|i|u|script)>/', $html);
    }

    /** @return array<string, array{mixed, mixed}> Another part of the page, or a value broken by other code. */
    public static function otherParts(): array
    {
        return [
            'the footer' => [self::HEADER, ['attrs' => ['slug' => 'footer']]],
            'a part without slug' => [self::HEADER, ['attrs' => []]],
            'no block' => [self::HEADER, null],
            'no markup' => [null, self::BLOCK],
        ];
    }

    #[DataProvider('otherParts')]
    public function test_only_the_header_is_touched(mixed $html, mixed $block): void
    {
        Filters\expectApplied('cat_datos_projects')->never();

        self::assertSame($html, $this->header($html, $block));
    }

    public function test_a_failure_leaves_the_header_alone_and_is_logged(): void
    {
        $this->given([self::RIVERS]);

        self::assertSame(self::HEADER, $this->header(templates: new Templates(sys_get_temp_dir() . '/definitely-missing')));
        self::assertCount(1, $this->logger->messages);
        self::assertStringContainsString('project tabs', $this->logger->messages[0]);
        self::assertNotContains('style cat-datos-projects', $this->calls);
    }

    public function test_a_logger_that_fails_too_does_not_reach_the_page(): void
    {
        $this->given([self::RIVERS]);
        $logger = new class implements Logger {
            public function warning(string $message): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        $tabs = new ProjectTabs(new DatosPage(), Assets::projects(), $logger, new Templates(sys_get_temp_dir() . '/definitely-missing'));

        self::assertSame(self::HEADER, $tabs->afterHeader(self::HEADER, self::BLOCK));
    }
}

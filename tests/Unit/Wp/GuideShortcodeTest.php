<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use CableATierra\Datos\Methodology\Facts;
use CableATierra\Datos\Port\Logger;
use CableATierra\Datos\Render\DetailRenderer;
use CableATierra\Datos\Render\Templates;
use CableATierra\Datos\Summary\DriverCopy;
use CableATierra\Datos\Tests\Support\DetailHtml;
use CableATierra\Datos\Tests\Support\RecordingLogger;
use CableATierra\Datos\Tests\Support\SummaryFixtures;
use CableATierra\Datos\Wp\Assets;
use CableATierra\Datos\Wp\GuideShortcode;
use CableATierra\Datos\Wp\Plugin;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class GuideShortcodeTest extends TestCase
{
    use DetailHtml;
    use MockeryPHPUnitIntegration;
    use SummaryFixtures;

    private const FAILED = 'La guía no está disponible por el momento.';

    /** @var list<string> */
    private array $enqueued = [];

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->stubEscapers();
        Functions\when('plugins_url')->justReturn('https://site.test/detail.css');
        Functions\when('wp_style_is')->justReturn(true);
        GuideShortcode::resetInstances();
        $this->enqueued = [];
        Functions\when('wp_enqueue_style')->alias(function (string $handle): void {
            $this->enqueued[] = $handle;
        });
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function shortcode(?Templates $templates = null): GuideShortcode
    {
        return new GuideShortcode($this->logger, Assets::detail(), $templates ?? new Templates());
    }

    public function test_it_registers_the_tag(): void
    {
        Functions\expect('add_shortcode')->once()->with('cat_datos_guia', \Mockery::type('array'));

        $this->shortcode()->register();
    }

    /** RG-4: a labelled section with one list of terms and no other heading. */
    public function test_it_renders_a_labelled_section_with_one_list_of_terms(): void
    {
        $x = $this->xpath($this->shortcode()->render());

        $this->assertSame(1, $x->query('/section[@class="cat-detail cat-detail--guide"][@id="como-leer"][@aria-labelledby="como-leer-title"]')->length);
        $this->assertSame(1, $x->query('//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]')->length);
        $this->assertSame('Cómo leer la tabla', $this->text($x, '//h2[@class="cat-detail__title"][@id="como-leer-title"]'));
        $this->assertSame(1, $x->query('//dl')->length);
        $pairs = [];
        foreach ($x->query('//dl[@class="cat-detail__terms"]/*') as $node) {
            $pairs[] = [$node->nodeName, $node->textContent];
        }
        $expected = [];
        foreach (Facts::guide()['terms'] as $term) {
            array_push($expected, ['dt', $term['term']], ['dd', $term['text']]);
        }
        $this->assertSame($expected, $pairs);
    }

    public function test_it_escapes_everything_it_prints(): void
    {
        $html = (new Templates())->render('guide', [
            'id' => 'a"b',
            'titleId' => 'c"d',
            'title' => '<i>t</i>',
            'terms' => [['term' => '<b>x</b>', 'text' => '<script>alert(1)</script>']],
        ]);

        $x = $this->xpath($html);
        $this->assertSame(0, $x->query('//i | //b | //script')->length);
        $this->assertSame(1, $x->query('/section[@id=\'a"b\'][@aria-labelledby=\'c"d\']/h2[@id=\'c"d\']')->length);
        $this->assertSame('<i>t</i>', $this->text($x, '//h2'));
        $this->assertSame('<b>x</b>', $this->text($x, '//dt'));
        $this->assertSame('<script>alert(1)</script>', $this->text($x, '//dd'));
    }

    public function test_it_enqueues_the_detail_stylesheet_and_never_a_script(): void
    {
        Functions\expect('wp_enqueue_script')->never();
        Functions\expect('wp_register_script')->never();

        $this->shortcode()->render();

        $this->assertSame(['cat-datos-detail'], $this->enqueued);
    }

    /** RG-4 "Structure without data access": no repository, HTTP client, cache or clock to reach. */
    public function test_it_has_no_way_to_reach_data_and_touches_no_storage_or_network(): void
    {
        foreach (['get_option', 'update_option', 'get_transient', 'set_transient', 'wp_remote_get', 'wp_remote_request', 'wp_cache_get', 'wp_schedule_single_event'] as $function) {
            Functions\expect($function)->never();
        }
        $types = array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            (new \ReflectionMethod(GuideShortcode::class, '__construct'))->getParameters(),
        );
        sort($types);

        $this->assertSame([Logger::class, Templates::class, Assets::class], $types);
        $this->assertNotSame('', $this->shortcode()->render(['ignored' => '1'], 'content', 'cat_datos_guia'));
    }

    /** PR-5 "Static page". */
    public function test_it_sends_no_page_cache_lifetime(): void
    {
        Actions\expectDone('litespeed_control_set_ttl')->never();

        $this->assertStringContainsString('id="como-leer"', $this->shortcode()->render());
    }

    public function test_later_instances_get_their_own_ids_and_heading(): void
    {
        $sc = $this->shortcode();

        $x = $this->xpath('<div>' . $sc->render() . $sc->render() . $sc->render() . '</div>');

        foreach (['', '-2', '-3'] as $suffix) {
            $this->assertSame(1, $x->query('//section[@id="como-leer' . $suffix . '"][@aria-labelledby="como-leer-title' . $suffix . '"]/h2[@id="como-leer-title' . $suffix . '"]')->length, 'instance ' . $suffix);
        }
    }

    public function test_a_template_failure_logs_and_still_returns_the_labelled_section(): void
    {
        $sc = $this->shortcode(new Templates(__DIR__));
        $sc->render();

        $html = $sc->render();

        $x = $this->xpath($html);
        $this->assertSame(1, $x->query('/section[@class="cat-detail cat-detail--guide"][@id="como-leer-2"][@aria-labelledby="como-leer-title-2"]')->length);
        $this->assertSame(Facts::guide()['title'], $this->text($x, '//h2[@class="cat-detail__title"][@id="como-leer-title-2"]'));
        $this->assertSame(self::FAILED, $this->text($x, '//section/p'));
        $this->assertSame('guide shortcode: render failed: RuntimeException: Missing template guide', $this->logger->messages[0]);
    }

    public function test_a_failing_stylesheet_never_blocks_the_guide(): void
    {
        Functions\when('wp_enqueue_style')->alias(static function (): void {
            throw new \RuntimeException('boom');
        });

        $html = $this->shortcode()->render();

        $this->assertSame(1, $this->xpath($html)->query('//section/dl')->length);
        $this->assertSame(['guide shortcode: stylesheet failed: RuntimeException: boom'], $this->logger->messages);
    }

    public function test_a_throwing_logger_never_escapes(): void
    {
        $logger = new class implements Logger {
            public function warning(string $message): void
            {
                throw new \RuntimeException('log');
            }
        };
        Functions\when('wp_enqueue_style')->alias(static function (): void {
            throw new \RuntimeException('boom');
        });

        $html = (new GuideShortcode($logger, Assets::detail(), new Templates(__DIR__)))->render();

        $this->assertStringContainsString(self::FAILED, $html);
    }

    /** Drift guard: every word the guide explains is one the table itself prints. */
    public function test_the_guide_explains_the_words_the_table_prints(): void
    {
        DetailRenderer::resetInstances();
        $rows = [self::row('1', 'CRITICO', 2, 'FIRMS_TODAY', self::FRESH, 'Alfa')];
        $tables = (new DetailRenderer())->render([$this->detail('nuble', $rows, self::burned([]))]);
        $table = $this->xpath($tables);
        $headers = [];
        foreach ($table->query('//table/thead//th') as $th) {
            $headers[] = trim($th->textContent);
        }
        $guide = $this->text($this->xpath($this->shortcode()->render()), '//section');

        foreach (['Nivel', 'Causa', 'Focos', 'Superficie quemada'] as $word) {
            $this->assertNotSame([], preg_grep('/^' . $word . '\b/u', $headers), $word . ' heads a column');
            $this->assertStringContainsString($word, $guide);
        }
        $this->assertSame('Sin dato', $this->text($table, '//table/tbody//td[last()]'));
        $this->assertStringContainsString('Sin dato', $guide);
        $cause = (string) DriverCopy::label('FIRMS_TODAY', \CableATierra\Datos\Domain\AlertLevel::Critico, false);
        $this->assertSame($cause, preg_replace('/ hoy$/', '', $this->text($table, '//table/tbody//td[2]')));
        $this->assertStringContainsString($cause, $guide);
    }

    public function test_the_plugin_registers_it_on_init(): void
    {
        Actions\expectAdded('init')->once()->with([Plugin::class, 'registerGuideShortcode']);
        Functions\expect('add_shortcode')->never();

        Plugin::boot();
    }

    /** RG-5: the instance WordPress calls loads the detail stylesheet, not the band one. */
    public function test_the_plugin_wires_it_to_the_detail_stylesheet(): void
    {
        $shortcodes = [];
        Functions\when('add_shortcode')->alias(static function (string $tag, array $callback) use (&$shortcodes): void {
            $shortcodes[$tag] = $callback[0];
        });
        $property = static fn (object $o, string $name): mixed => (new \ReflectionProperty($o, $name))->getValue($o);

        Plugin::registerGuideShortcode();

        $this->assertSame(Assets::DETAIL_HANDLE, $property($property($shortcodes['cat_datos_guia'], 'assets'), 'handle'));
    }
}

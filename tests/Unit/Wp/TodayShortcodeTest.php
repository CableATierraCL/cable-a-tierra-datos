<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use CableATierra\Datos\Data\Repository;
use CableATierra\Datos\Port\Clock;
use CableATierra\Datos\Port\Logger;
use CableATierra\Datos\Render\DetailRenderer;
use CableATierra\Datos\Render\Templates;
use CableATierra\Datos\Tests\Support\DetailHtml;
use CableATierra\Datos\Tests\Support\FakeCache;
use CableATierra\Datos\Tests\Support\FakeClock;
use CableATierra\Datos\Tests\Support\FakeHttpClient;
use CableATierra\Datos\Tests\Support\FakeScheduler;
use CableATierra\Datos\Tests\Support\RecordingLogger;
use CableATierra\Datos\Tests\Support\SummaryFixtures;
use CableATierra\Datos\Wp\Assets;
use CableATierra\Datos\Wp\DetailShortcode;
use CableATierra\Datos\Wp\Plugin;
use CableATierra\Datos\Wp\TodayShortcode;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class TodayShortcodeTest extends TestCase
{
    use DetailHtml;
    use MockeryPHPUnitIntegration;
    use SummaryFixtures;

    private const UNAVAILABLE = '<div class="cat-detail cat-detail--today"><p class="cat-detail__empty">Datos no disponibles por el momento</p></div>';

    private FakeClock $clock;
    private FakeCache $cache;
    private FakeHttpClient $http;
    private RecordingLogger $logger;
    private Repository $repository;

    /** @var list<string> */
    private array $enqueued = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        DetailRenderer::resetInstances();
        $this->stubEscapers();
        Functions\when('plugins_url')->justReturn('https://site.test/detail.css');
        Functions\when('wp_style_is')->justReturn(true);
        $this->enqueued = [];
        Functions\when('wp_enqueue_style')->alias(function (string $handle): void {
            $this->enqueued[] = $handle;
        });

        $this->clock = new FakeClock(self::now());
        $this->cache = new FakeCache($this->clock);
        $this->http = new FakeHttpClient();
        $this->logger = new RecordingLogger();
        $this->repository = new Repository($this->http, $this->clock, $this->cache, new FakeScheduler(), logger: $this->logger);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function shortcode(?Clock $clock = null, Templates $templates = new Templates()): TodayShortcode
    {
        return new TodayShortcode($this->repository, $clock ?? $this->clock, $this->logger, Assets::detail(), $templates);
    }

    /** Puts fresh risk data in the cache; burned area is never stored, so reading it would make a request. */
    private function store(string $region, array ...$rows): void
    {
        $this->cache->set('cat_datos_v1_risk_' . $region, ['v' => 1, 'fetchedAt' => $this->clock->now(), 'payload' => $rows], 900);
    }

    private function storeAll(string $computedAt = self::FRESH): void
    {
        foreach (['nuble', 'biobio', 'araucania'] as $region) {
            $this->store($region, self::row($region . '1', computedAt: $computedAt));
        }
    }

    public function test_it_registers_the_shortcode_tag(): void
    {
        Functions\expect('add_shortcode')->once()->with('cat_datos_hoy', \Mockery::type('callable'));

        $this->shortcode()->register();
    }

    public function test_it_prints_the_sentence_and_its_date_without_reading_burned_area(): void
    {
        $this->storeAll();

        $html = $this->shortcode()->render();

        $this->assertSame(
            '<div class="cat-detail cat-detail--today">' . "\n"
            . '<p>Ninguna comuna en nivel crítico. 3 de 3 están en nivel alto.</p>' . "\n"
            . '<p class="cat-detail__asof">Actualizado el 25 de octubre de 2026, 07:00 (hora de Chile)</p>' . "\n"
            . '</div>',
            str_replace("\r", '', $html),
        );
        $this->assertSame([], $this->http->calls);
        $this->assertSame([], $this->logger->messages);
        $this->assertSame(['cat-datos-detail'], $this->enqueued);
    }

    public function test_an_outdated_date_line_is_announced_as_a_status(): void
    {
        $this->storeAll('2026-10-23T10:00:00Z');

        $x = $this->xpath($this->shortcode()->render());

        $this->assertSame(
            'Datos desactualizados · Último dato: 23 de octubre de 2026, 07:00 (hora de Chile)',
            $this->text($x, '//p[@class="cat-detail__flag"][@role="status"]'),
        );
        $this->assertSame(0, $x->query('//p[@class="cat-detail__asof"]')->length);
        $this->assertSame(0, $x->query('//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]')->length);
    }

    public function test_comuna_names_from_the_api_are_escaped(): void
    {
        $this->store('nuble', self::row('1', 'CRITICO', computedAt: self::FRESH, name: '<script>alert(1)</script>'));

        $html = $this->shortcode()->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('<script>alert(1)</script> (Ñuble)', $this->text($this->xpath($html), '//p'));
    }

    public function test_a_failing_region_is_named_as_missing_and_keeps_the_others(): void
    {
        $this->storeAll();
        // Two counts that add up past the integer range make this one region's summary throw.
        $this->store('biobio', self::row('1', firms: PHP_INT_MAX), self::row('2', firms: PHP_INT_MAX));

        $html = $this->shortcode()->render();

        $this->assertStringContainsString('2 de 2 están en nivel alto. Sin datos de Biobío.', $html);
        $this->assertCount(1, $this->logger->messages);
        $this->assertStringStartsWith('today shortcode: biobio failed: TypeError', $this->logger->messages[0]);
    }

    public function test_without_any_data_it_says_so_and_is_still_short_lived(): void
    {
        Actions\expectDone('litespeed_control_set_ttl')->once()->with(900, \Mockery::type('string'));

        $this->assertSame(self::UNAVAILABLE, $this->shortcode()->render());
    }

    public function test_a_broken_cache_backend_reads_as_unavailable(): void
    {
        $this->cache->broken = true;

        $this->assertSame(self::UNAVAILABLE, $this->shortcode()->render());
    }

    public function test_a_throwing_clock_reads_as_unavailable_and_is_logged(): void
    {
        $clock = new class implements Clock {
            public function now(): int
            {
                throw new \RuntimeException('clock exploded');
            }
        };

        $this->assertSame(self::UNAVAILABLE, $this->shortcode($clock)->render());
        $this->assertSame(['today shortcode: unexpected RuntimeException: clock exploded'], $this->logger->messages);
    }

    public function test_a_failing_template_reads_as_unavailable_and_is_logged(): void
    {
        $this->storeAll();

        $html = $this->shortcode(templates: new Templates(__DIR__))->render();

        $this->assertSame(self::UNAVAILABLE, $html);
        $this->assertSame(['today shortcode: unexpected RuntimeException: Missing template today'], $this->logger->messages);
    }

    public function test_a_failing_stylesheet_never_blocks_the_sentence(): void
    {
        $this->storeAll();
        Functions\when('wp_enqueue_style')->alias(static function (): void {
            throw new \RuntimeException('no assets today');
        });

        $this->assertStringContainsString('nivel alto', $this->shortcode()->render());
        $this->assertSame(['today shortcode: stylesheet failed: RuntimeException: no assets today'], $this->logger->messages);
    }

    public function test_a_throwing_logger_never_escapes(): void
    {
        $logger = new class implements Logger {
            public function warning(string $message): void
            {
                throw new \RuntimeException('log');
            }
        };
        $this->storeAll();

        $html = (new TodayShortcode($this->repository, $this->clock, $logger, Assets::detail(), new Templates(__DIR__)))->render();

        $this->assertSame(self::UNAVAILABLE, $html);
    }

    /** PR-5: a failing read must not leave the page without a lifetime. */
    public function test_the_lifetime_is_sent_before_any_data_is_read(): void
    {
        $requestsBefore = null;
        Actions\expectDone('litespeed_control_set_ttl')->once()->whenHappen(function () use (&$requestsBefore): void {
            $requestsBefore = count($this->http->calls);
        });

        $this->shortcode()->render();

        $this->assertSame(0, $requestsBefore);
        $this->assertNotSame([], $this->http->calls);
    }

    /** RG-3. */
    public function test_with_the_tables_on_a_cold_cache_it_makes_at_most_one_request(): void
    {
        $this->shortcode()->render();
        (new DetailShortcode($this->repository, $this->clock, new DetailRenderer(), $this->logger, Assets::detail()))->render();

        $this->assertCount(1, $this->http->calls);
    }

    public function test_the_plugin_registers_the_shortcode_on_init(): void
    {
        Actions\expectAdded('init')->once()->with([Plugin::class, 'registerTodayShortcode']);
        Functions\expect('add_shortcode')->never();

        Plugin::boot();
    }

    /** RG-3 needs the plugin itself to share the repository; RG-5, the detail stylesheet. */
    public function test_the_plugin_wires_it_to_the_repository_of_the_tables_and_to_the_detail_stylesheet(): void
    {
        $shortcodes = [];
        Functions\when('add_shortcode')->alias(static function (string $tag, array $callback) use (&$shortcodes): void {
            $shortcodes[$tag] = $callback[0];
        });
        $property = static fn (object $o, string $name): mixed => (new \ReflectionProperty($o, $name))->getValue($o);

        Plugin::registerTodayShortcode();
        Plugin::registerDetailShortcode();

        $today = $shortcodes['cat_datos_hoy'];
        $this->assertSame($property($shortcodes['cat_datos_detalle'], 'repository'), $property($today, 'repository'));
        $this->assertSame(Assets::DETAIL_HANDLE, $property($property($today, 'assets'), 'handle'));
    }
}

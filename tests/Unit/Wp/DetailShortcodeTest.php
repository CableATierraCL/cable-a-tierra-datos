<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use CableATierra\Datos\Data\Repository;
use CableATierra\Datos\Domain\Dataset;
use CableATierra\Datos\Format\LocalTime;
use CableATierra\Datos\Port\Clock;
use CableATierra\Datos\Port\HttpResponse;
use CableATierra\Datos\Render\DetailRenderer;
use CableATierra\Datos\Summary\Api;
use CableATierra\Datos\Tests\Support\DetailHtml;
use CableATierra\Datos\Tests\Support\FakeCache;
use CableATierra\Datos\Tests\Support\FakeClock;
use CableATierra\Datos\Tests\Support\FakeHttpClient;
use CableATierra\Datos\Tests\Support\FakeScheduler;
use CableATierra\Datos\Tests\Support\FixtureLoader;
use CableATierra\Datos\Tests\Support\RecordingLogger;
use CableATierra\Datos\Tests\Support\SummaryFixtures;
use CableATierra\Datos\Wp\Assets;
use CableATierra\Datos\Wp\DetailShortcode;
use CableATierra\Datos\Wp\GuideShortcode;
use CableATierra\Datos\Wp\Plugin;
use CableATierra\Datos\Wp\TabsScript;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class DetailShortcodeTest extends TestCase
{
    use DetailHtml;
    use FixtureLoader;
    use MockeryPHPUnitIntegration;
    use SummaryFixtures;

    private FakeClock $clock;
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

        $this->clock = new FakeClock(gmmktime(15, 0, 0, 10, 26, 2026));
        $this->http = new FakeHttpClient();
        $this->logger = new RecordingLogger();
        $this->repository = new Repository($this->http, $this->clock, new FakeCache($this->clock), new FakeScheduler(), logger: $this->logger);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function shortcode(?Clock $clock = null): DetailShortcode
    {
        return new DetailShortcode($this->repository, $clock ?? $this->clock, new DetailRenderer(), $this->logger, Assets::detail());
    }

    /** @param list<string> $regions */
    private function warmCache(array $regions = ['nuble', 'biobio', 'araucania']): void
    {
        foreach ($regions as $region) {
            foreach (Dataset::cases() as $dataset) {
                $this->http->queue(new HttpResponse(200, self::fixture("nofires/{$dataset->value}-$region.json")));
                $this->repository->refresh($region, $dataset);
            }
        }
        $this->logger->messages = [];
        $this->http->calls = [];
    }

    public function test_it_registers_the_shortcode_tag(): void
    {
        Functions\expect('add_shortcode')->once()->with('cat_datos_detalle', \Mockery::type('callable'));

        $this->shortcode()->register();
    }

    public function test_with_warm_data_it_renders_three_tables_without_any_request(): void
    {
        $this->warmCache();

        $x = $this->xpath($this->shortcode()->render());

        $this->assertSame(3, $x->query('//table')->length);
        $this->assertSame(33, $x->query('(//section[contains(@class,"cat-detail__panel")])[2]//tbody/tr')->length);
        $this->assertSame([], $this->http->calls);
        $this->assertSame([], $this->logger->messages);
    }

    public function test_it_enqueues_only_the_detail_stylesheet(): void
    {
        $this->warmCache();

        $this->shortcode()->render();

        $this->assertSame(['cat-datos-detail'], $this->enqueued);
    }

    public function test_with_a_tabs_script_it_enqueues_it_after_the_stylesheet(): void
    {
        $this->warmCache();
        Functions\when('wp_script_is')->justReturn(true);
        $scripts = [];
        Functions\when('wp_enqueue_script')->alias(static function (string $handle) use (&$scripts): void {
            $scripts[] = $handle;
        });
        $shortcode = new DetailShortcode($this->repository, $this->clock, new DetailRenderer(), $this->logger, Assets::detail(), new TabsScript());

        $shortcode->render();

        $this->assertSame(['cat-datos-detail'], $this->enqueued);
        $this->assertSame(['cat-datos-tabs'], $scripts);
    }

    public function test_a_failing_tabs_script_never_blocks_the_markup(): void
    {
        $this->warmCache();
        Functions\when('wp_script_is')->justReturn(true);
        Functions\when('wp_enqueue_script')->alias(static function (): void {
            throw new \RuntimeException('no scripts today');
        });
        $shortcode = new DetailShortcode($this->repository, $this->clock, new DetailRenderer(), $this->logger, Assets::detail(), new TabsScript());

        $html = $shortcode->render();

        $this->assertStringContainsString('<table', $html);
        $this->assertSame(['detail shortcode: tabs script failed: RuntimeException: no scripts today'], $this->logger->messages);
    }

    public function test_a_cold_cache_makes_at_most_one_request_and_still_renders_three_panels(): void
    {
        $html = $this->shortcode()->render();

        $this->assertLessThanOrEqual(1, count($this->http->calls));
        $x = $this->xpath($html);
        $this->assertSame(3, $x->query('//section[contains(@class,"cat-detail__panel")]')->length);
        $this->assertSame(0, $x->query('//table')->length);
        $this->assertStringContainsString('Datos no disponibles por el momento', $html);
    }

    public function test_a_region_without_data_does_not_change_the_others(): void
    {
        $this->warmCache(['nuble', 'araucania']);

        $x = $this->xpath($this->shortcode()->render());

        $this->assertSame(2, $x->query('//table')->length);
        $this->assertSame(1, $x->query('//p[contains(@class,"cat-detail__empty")]')->length);
        $this->assertSame(1, $x->query('(//section[contains(@class,"cat-detail__panel")])[2]//p[contains(@class,"cat-detail__empty")]')->length);
    }

    public function test_attributes_content_and_tag_are_ignored(): void
    {
        $this->warmCache();
        $plain = $this->shortcode()->render();
        DetailRenderer::resetInstances();

        $this->assertSame($plain, $this->shortcode()->render(['region' => '<script>alert(1)</script>'], 'inner', 'cat_datos_detalle'));
        DetailRenderer::resetInstances();
        $this->assertSame($plain, $this->shortcode()->render(''));
    }

    public function test_a_throwing_dependency_degrades_to_three_unavailable_panels_and_is_logged(): void
    {
        $clock = new class implements Clock {
            public function now(): int
            {
                throw new \RuntimeException('clock exploded');
            }
        };

        $x = $this->xpath($this->shortcode($clock)->render());

        $this->assertSame(3, $x->query('//p[contains(@class,"cat-detail__empty")]')->length);
        $this->assertSame(['detail shortcode: unexpected RuntimeException: clock exploded'], $this->logger->messages);
    }

    public function test_a_failing_stylesheet_never_blocks_the_markup(): void
    {
        $this->warmCache();
        Functions\when('wp_enqueue_style')->alias(static function (): void {
            throw new \RuntimeException('no assets today');
        });

        $html = $this->shortcode()->render();

        $this->assertStringContainsString('<table', $html);
        $this->assertSame(['detail shortcode: stylesheet failed: RuntimeException: no assets today'], $this->logger->messages);
    }

    public function test_two_instances_in_one_request_do_not_duplicate_ids(): void
    {
        $this->warmCache();

        $first = $this->shortcode()->render();
        $second = $this->shortcode()->render();

        $ids = array_map(static fn ($n) => $n->nodeValue, iterator_to_array($this->xpath('<div>' . $first . $second . '</div>')->query('//@id')));
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    // ---- link to the reading guide -----------------------------------------------------------

    private function onAPageWith(string $content): void
    {
        Functions\when('is_singular')->justReturn(true);
        Functions\when('get_queried_object_id')->justReturn(1734);
        Functions\when('get_post_field')->justReturn($content);
        Functions\when('has_shortcode')->alias(static fn (string $haystack, string $tag): bool => str_contains($haystack, '[' . $tag . ']'));
    }

    /** "Guide on the page". */
    public function test_with_the_guide_on_the_page_every_table_links_to_it(): void
    {
        $this->warmCache(['biobio', 'araucania']);
        $this->onAPageWith('[cat_datos_guia] [cat_datos_detalle]');

        $x = $this->xpath($this->shortcode()->render());

        $this->assertSame(1, $x->query('//section[@id="biobio"]//a[@href="#como-leer"]')->length);
        $this->assertSame(1, $x->query('//section[@id="araucania"]//a[@href="#como-leer"]')->length);
        $this->assertSame(0, $x->query('//section[@id="nuble"]//a')->length);
    }

    /** "No guide". */
    public function test_without_the_guide_on_the_page_there_is_no_link(): void
    {
        $this->warmCache();
        $this->onAPageWith('[cat_datos_detalle] [cat_datos_metodologia]');

        $html = $this->shortcode()->render();

        $this->assertStringContainsString('<table', $html);
        $this->assertStringNotContainsString('como-leer', $html);
    }

    public function test_the_link_resolves_when_guide_and_tables_render_together(): void
    {
        $this->warmCache();
        $this->onAPageWith('[cat_datos_guia] [cat_datos_detalle]');
        GuideShortcode::resetInstances();

        $page = (new GuideShortcode($this->logger, Assets::detail()))->render() . $this->shortcode()->render();

        $x = $this->xpath('<div>' . $page . '</div>');
        $this->assertSame(3, $x->query('//a[@href="#como-leer"]')->length);
        $this->assertSame(1, $x->query('//*[@id="como-leer"]')->length);
    }

    public function test_a_failing_page_check_never_loses_the_tables(): void
    {
        $this->warmCache();
        Functions\when('is_singular')->alias(static function (): never {
            throw new \RuntimeException('no query');
        });

        $html = $this->shortcode()->render();

        $this->assertSame(3, $this->xpath($html)->query('//table')->length);
        $this->assertStringNotContainsString('como-leer', $html);
    }

    // ---- page cache lifetime (PR-5) ----------------------------------------------------------

    public function test_it_limits_the_page_cache_lifetime_of_a_live_page(): void
    {
        $this->warmCache();
        Actions\expectDone('litespeed_control_set_ttl')->once()->with(900, \Mockery::type('string'));

        $this->shortcode()->render();
    }

    public function test_near_midnight_the_lifetime_ends_with_the_day(): void
    {
        $this->warmCache();
        $this->clock->now = LocalTime::parseUtc('2026-12-27T02:50:00Z') ?? 0;
        Actions\expectDone('litespeed_control_set_ttl')->once()->with(600, \Mockery::type('string'));

        $this->shortcode()->render();
    }

    public function test_the_unavailable_page_is_short_lived_too(): void
    {
        Actions\expectDone('litespeed_control_set_ttl')->once()->with(900, \Mockery::type('string'));

        $this->assertStringContainsString('Datos no disponibles por el momento', $this->shortcode()->render());
    }

    public function test_the_lifetime_is_sent_before_any_data_is_read(): void
    {
        $requestsBefore = null;
        Actions\expectDone('litespeed_control_set_ttl')->once()->whenHappen(function () use (&$requestsBefore): void {
            $requestsBefore = count($this->http->calls);
        });

        $this->shortcode()->render();

        $this->assertSame(0, $requestsBefore, 'a failing read must not leave the page without a lifetime');
        $this->assertNotSame([], $this->http->calls);
    }

    // ---- wiring ------------------------------------------------------------------------------

    public function test_the_plugin_registers_the_detail_shortcode_on_init(): void
    {
        Actions\expectAdded('init')->once()->with([Plugin::class, 'registerDetailShortcode']);
        Functions\expect('add_shortcode')->never();

        Plugin::boot();
    }

    public function test_register_detail_shortcode_binds_the_tag(): void
    {
        Functions\expect('add_shortcode')->once()->with('cat_datos_detalle', \Mockery::type('callable'));

        Plugin::registerDetailShortcode();
    }

    // ---- public API v1 stays as it was --------------------------------------------------------

    public function test_the_public_api_v1_shapes_are_unchanged(): void
    {
        $this->warmCache(['biobio']);

        $summary = Api::summary($this->repository, $this->clock, 'biobio');
        $comunas = Api::comunas($this->repository, 'biobio');

        $this->assertSame(
            ['region', 'label', 'state', 'firmsTotal', 'firmsMissing', 'levelCounts', 'unclassifiedCount', 'comunaCount', 'criticalComunas', 'burned', 'freshnessAt', 'freshnessAtLocal', 'ageSeconds', 'sources'],
            array_keys($summary),
        );
        $this->assertSame(['comunaId', 'nombre', 'alertLevel', 'alertDriver', 'score', 'firmsCount', 'computedAtLocal'], array_keys($comunas[0]));
        $this->assertArrayNotHasKey('burned', $comunas[0]);
    }
}

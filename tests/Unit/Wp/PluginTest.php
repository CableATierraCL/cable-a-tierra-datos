<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use CableATierra\Datos\Wp\Cron;
use CableATierra\Datos\Data\DatasetResult;
use CableATierra\Datos\Data\Repository;
use CableATierra\Datos\Port\HttpResponse;
use CableATierra\Datos\Summary\RegionSummarizer;
use CableATierra\Datos\Tests\Support\FakeCache;
use CableATierra\Datos\Tests\Support\FakeClock;
use CableATierra\Datos\Tests\Support\FakeHttpClient;
use CableATierra\Datos\Tests\Support\FakeScheduler;
use CableATierra\Datos\Tests\Support\SummaryFixtures;
use CableATierra\Datos\Wp\Plugin;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class PluginTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use SummaryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Plugin::resetDatosPage();
    }

    protected function tearDown(): void
    {
        Plugin::resetDatosPage();
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_boot_hooks_the_refresh_action_without_doing_any_work(): void
    {
        Actions\expectAdded('cat_datos_refresh')->once();

        Plugin::boot();
    }

    public function test_boot_registers_the_cron_schedule_filter(): void
    {
        Filters\expectAdded('cron_schedules')->once()->with([Cron::class, 'addSchedule']);

        Plugin::boot();
    }

    public function test_boot_defers_shortcode_registration_to_init(): void
    {
        Actions\expectAdded('init')->once()->with([Plugin::class, 'registerShortcode']);
        Functions\expect('add_shortcode')->never();

        Plugin::boot();
    }

    public function test_boot_registers_a_schedule_self_heal_on_init(): void
    {
        $registered = [];
        Functions\when('add_action')->alias(static function (string $hook, $callback) use (&$registered): void {
            $registered[$hook][] = $callback;
        });

        Plugin::boot();

        $this->assertContains([Plugin::class, 'ensureSchedule'], $registered['init']);
    }

    /** @param list<array{hook: string, schedule: ?string}> $events In-memory stand-in for the cron table. */
    private function fakeCronTable(array $events, bool $installing = false): void
    {
        $this->cron = ['events' => $events, 'scheduleCalls' => 0];
        Functions\when('wp_installing')->justReturn($installing);
        Functions\when('wp_get_schedule')->alias(function (string $hook) {
            foreach ($this->cron['events'] as $e) {
                if ($e['hook'] === $hook && $e['schedule'] !== null) {
                    return $e['schedule'];
                }
            }

            return false;
        });
        Functions\when('wp_clear_scheduled_hook')->alias(function (string $hook): int {
            $this->cron['events'] = array_values(array_filter($this->cron['events'], static fn (array $e): bool => $e['hook'] !== $hook));

            return 0;
        });
        Functions\when('wp_schedule_event')->alias(function (int $ts, string $schedule, string $hook): bool {
            $this->cron['scheduleCalls']++;
            $this->cron['events'][] = ['hook' => $hook, 'schedule' => $schedule];

            return true;
        });
    }

    /** @var array{events: list<array{hook: string, schedule: ?string}>, scheduleCalls: int} */
    private array $cron = ['events' => [], 'scheduleCalls' => 0];

    public function test_self_heal_schedules_the_recurring_event_when_it_is_missing(): void
    {
        $this->fakeCronTable([]);

        Plugin::ensureSchedule();

        $this->assertSame([['hook' => 'cat_datos_refresh', 'schedule' => 'cat_datos_15min']], $this->cron['events']);
    }

    public function test_self_heal_replaces_a_lone_single_swr_event_with_the_recurring_one(): void
    {
        $this->fakeCronTable([['hook' => 'cat_datos_refresh', 'schedule' => null]]);

        Plugin::ensureSchedule();

        $this->assertSame([['hook' => 'cat_datos_refresh', 'schedule' => 'cat_datos_15min']], $this->cron['events']);
    }

    public function test_self_heal_does_nothing_when_the_recurring_event_exists(): void
    {
        $this->fakeCronTable([['hook' => 'cat_datos_refresh', 'schedule' => 'cat_datos_15min']]);

        Plugin::ensureSchedule();

        $this->assertSame(0, $this->cron['scheduleCalls']);
    }

    public function test_self_heal_is_idempotent_across_repeated_init(): void
    {
        $this->fakeCronTable([]);

        Plugin::ensureSchedule();
        Plugin::ensureSchedule();
        Plugin::ensureSchedule();

        $this->assertSame(1, $this->cron['scheduleCalls']);
        $this->assertCount(1, $this->cron['events']);
    }

    public function test_self_heal_is_skipped_while_wordpress_is_installing(): void
    {
        $this->fakeCronTable([], true);

        Plugin::ensureSchedule();

        $this->assertSame(0, $this->cron['scheduleCalls']);
    }

    public function test_boot_prepares_the_stylesheet_on_wp_enqueue_scripts(): void
    {
        Actions\expectAdded('wp_enqueue_scripts')->once();

        Plugin::boot();
    }

    public function test_register_shortcode_binds_the_tag(): void
    {
        Functions\expect('add_shortcode')->once()->with('cat_datos_home_band', \Mockery::type('callable'));

        Plugin::registerShortcode();
    }

    private const CHILD_URL = 'https://site.test/datos/nofires/';

    /** @var list<string> Paths looked up, in order. */
    private array $lookups = [];

    /** The /datos/ page always qualifies; the NoFires page under it only when asked. */
    private function fakePages(bool $child = false): void
    {
        $this->lookups = [];
        Functions\when('get_page_by_path')->alias(function (string $path) use ($child): ?object {
            $this->lookups[] = $path;
            if ($path === 'datos/nofires' && !$child) {
                return null;
            }

            return (object) ['ID' => $path === 'datos' ? 1734 : 2000, 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '[cat_datos_detalle]'];
        });
        Functions\when('has_shortcode')->justReturn(true);
        Functions\when('get_permalink')->alias(static fn (int $id): string => $id === 2000 ? self::CHILD_URL : 'https://site.test/datos/');
        foreach (['esc_url_raw', 'esc_url', 'esc_html', 'esc_attr'] as $escaper) {
            Functions\when($escaper)->returnArg();
        }
    }

    public function test_the_band_renderer_is_wired_to_the_datos_page_gate(): void
    {
        $this->fakePages();

        $html = Plugin::bandRenderer()->unavailable();

        $this->assertStringContainsString('href="https://site.test/datos/"', $html);
        $this->assertSame(['datos/nofires', 'datos'], $this->lookups);
    }

    /** "Child qualifies": the button and the region links move, at one resolution per request. */
    public function test_the_band_links_to_the_nofires_page_when_it_qualifies(): void
    {
        $this->fakePages(child: true);
        Filters\expectApplied('cat_datos_explore_url')->twice()->with(self::CHILD_URL)->andReturnFirstArg();
        // One region with data is enough for the cards; the other two render as unavailable, links included.
        $summary = (new RegionSummarizer())->summarize('nuble', self::risk([self::row('1')]), DatasetResult::none(), self::now());

        $html = Plugin::bandRenderer()->render([$summary], self::now());
        Plugin::bandRenderer()->unavailable();

        preg_match_all('~href="(https://site\.test/[^"]*)"~', $html, $m);
        $this->assertEqualsCanonicalizing([self::CHILD_URL, self::CHILD_URL . '#nuble', self::CHILD_URL . '#biobio', self::CHILD_URL . '#araucania'], $m[1]);
        $this->assertSame(['datos/nofires'], $this->lookups);
    }

    public function test_reset_datos_page_forgets_the_memoized_lookup(): void
    {
        $this->fakePages();

        Plugin::bandRenderer()->unavailable();
        Plugin::resetDatosPage();
        Plugin::bandRenderer()->unavailable();

        $this->assertSame(['datos/nofires', 'datos', 'datos/nofires', 'datos'], $this->lookups);
    }

    public function test_boot_hooks_the_redirect_before_the_canonical_redirect(): void
    {
        Actions\expectAdded('template_redirect')->once()->with([Plugin::class, 'redirectDatos'], 5);

        Plugin::boot();
    }

    /** In its own process: were the real exit ever reached, PHPUnit would report it instead of dying green. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_redirect_and_the_band_share_one_lookup_per_path(): void
    {
        $this->fakePages(child: true);
        foreach (['is_preview', 'is_feed', 'is_embed', 'is_trackback'] as $conditional) {
            Functions\when($conditional)->justReturn(false);
        }
        Functions\when('is_page')->justReturn(true);
        Functions\when('get_queried_object')->justReturn((object) ['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'datos', 'post_parent' => 0]);
        Functions\when('wp_unslash')->returnArg();
        Functions\when('nocache_headers')->justReturn(null);
        // false keeps the real exit, which would end PHPUnit, from running.
        Functions\expect('wp_redirect')->once()->with(self::CHILD_URL, 302, 'Cable a Tierra Datos')->andReturn(false);
        [$server, $query] = [$_SERVER, $_GET];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];

        try {
            Plugin::redirectDatos();
            Plugin::bandRenderer()->unavailable();
        } finally {
            [$_SERVER, $_GET] = [$server, $query];
        }

        $this->assertSame(['datos/nofires'], $this->lookups);
    }

    public function test_boot_hooks_the_project_tabs_to_the_parts_of_the_theme(): void
    {
        Filters\expectAdded('render_block_core/template-part')->once()->with([Plugin::class, 'projectTabs'], 10, 2);

        Plugin::boot();
    }

    /** The tabs and the band ask for the same page: one lookup. */
    public function test_the_project_tabs_go_after_the_header_and_share_the_page_lookup(): void
    {
        $this->fakePages(child: true);
        Functions\when('is_page')->justReturn(true);
        Functions\when('get_queried_object_id')->justReturn(2000);
        Functions\when('get_shortcode_regex')->justReturn('(a)(b)(c)');
        Functions\when('shortcode_parse_atts')->justReturn('');
        Functions\when('plugins_url')->returnArg();
        Functions\when('wp_style_is')->justReturn(true);
        Functions\expect('wp_enqueue_style')->once()->with('cat-datos-projects');
        Filters\expectApplied('cat_datos_projects')->once()->with([])->andReturn([['name' => 'Ríos', 'url' => 'https://site.test/rios/']]);

        $html = Plugin::projectTabs('<header></header>', ['attrs' => ['slug' => 'header']]);
        Plugin::bandRenderer()->unavailable();

        $this->assertStringStartsWith('<header></header><nav', $html);
        $this->assertStringContainsString('href="' . self::CHILD_URL . '" aria-current="true"', $html);
        $this->assertSame(['datos/nofires'], $this->lookups);
    }

    public function test_lifecycle_hooks_use_the_given_plugin_file(): void
    {
        Functions\expect('register_activation_hook')->once()->with('/plugin/main.php', [Cron::class, 'activate']);
        Functions\expect('register_deactivation_hook')->once()->with('/plugin/main.php', [Cron::class, 'deactivate']);

        Plugin::registerLifecycleHooks('/plugin/main.php');
    }

    public function test_the_plugin_header_version_matches_the_constant(): void
    {
        $header = (string) file_get_contents(CAT_DATOS_FILE);

        $this->assertSame(1, preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $header, $m));
        $this->assertSame(CAT_DATOS_VERSION, $m[1]);
        $this->assertMatchesRegularExpression('/^0\.\d+\.\d+$/', CAT_DATOS_VERSION, 'stays 0.x until stage 1 is verified in production');
    }

    public function test_refresh_all_covers_three_regions_and_both_datasets_in_display_order(): void
    {
        $http = (new FakeHttpClient())->queue(
            new HttpResponse(200, '{"success":false}'),
            new HttpResponse(200, '{"success":false}'),
            new HttpResponse(200, '{"success":false}'),
            new HttpResponse(200, '{"success":false}'),
            new HttpResponse(200, '{"success":false}'),
            new HttpResponse(200, '{"success":false}'),
        );
        $clock = new FakeClock();
        $repo = new Repository($http, $clock, new FakeCache($clock), new FakeScheduler());

        Plugin::refreshAll($repo);

        $this->assertCount(6, $http->calls);
        $this->assertStringEndsWith('/risk-score/comunas/nuble', $http->calls[0]);
        $this->assertStringEndsWith('regionId=nuble&indicators=BURNED', $http->calls[1]);
        $this->assertStringEndsWith('/risk-score/comunas/araucania', $http->calls[4]);
    }

    public function test_refresh_all_only_fetches_what_is_due(): void
    {
        $http = (new FakeHttpClient())->queue(...array_fill(0, 6, new HttpResponse(200, '{"success":false}')));
        $clock = new FakeClock();
        $repo = new Repository($http, $clock, new FakeCache($clock), new FakeScheduler());
        Plugin::refreshAll($repo);

        Plugin::refreshAll($repo);

        $this->assertCount(6, $http->calls, 'backoff must suppress an immediate second round');
    }
}

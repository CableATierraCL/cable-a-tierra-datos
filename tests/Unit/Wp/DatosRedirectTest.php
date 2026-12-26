<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use CableATierra\Datos\Wp\DatosPage;
use CableATierra\Datos\Wp\DatosRedirect;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatosRedirectTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const CHILD_URL = 'https://site.test/datos/nofires/';

    /** @var list<list<mixed>> Everything the response does, in order. */
    private array $calls = [];

    /** @var array<mixed> */
    private array $server = [];

    /** @var array<mixed> */
    private array $query = [];

    /** The WordPress call or hook that throws; '' for none. */
    private string $failing = '';

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->server = $_SERVER;
        $this->query = $_GET;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];
        $this->calls = [];
        $this->failing = '';

        foreach (['is_preview', 'is_feed', 'is_embed', 'is_trackback'] as $conditional) {
            Functions\when($conditional)->justReturn(false);
        }
        Functions\when('is_page')->justReturn(true);
        Functions\when('get_queried_object')->alias(function (): object {
            $this->failIf('get_queried_object');

            return $this->datos();
        });
        $this->nofiresPage($this->child());
        Functions\when('has_shortcode')->justReturn(true);
        Functions\when('get_permalink')->alias(static fn (int $id): string => $id === 2000 ? self::CHILD_URL : 'https://site.test/datos/');
        Functions\when('wp_unslash')->alias(static fn (array $value): array => array_map('stripslashes', $value));
        Functions\when('nocache_headers')->alias(function (): void {
            $this->step('nocache_headers');
        });
        Actions\expectDone('litespeed_control_set_nocache')->zeroOrMoreTimes()->whenHappen(function (string $reason): void {
            $this->step('litespeed_control_set_nocache', $reason);
        });
        Functions\when('wp_redirect')->alias(function (mixed ...$args): bool {
            $this->step('wp_redirect', ...$args);

            return true;
        });
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->query;
        Monkey\tearDown();
        parent::tearDown();
    }

    private function failIf(string $name): void
    {
        if ($this->failing === $name) {
            throw new \Error('boom');
        }
    }

    private function step(string $name, mixed ...$args): void
    {
        $this->failIf($name);
        $this->calls[] = [$name, ...$args];
    }

    /** /datos/ always qualifies, as in production, so only the NoFires page decides. */
    private function nofiresPage(?object $child): void
    {
        Functions\when('get_page_by_path')->alias(function (string $path) use ($child): ?object {
            $this->failIf('get_page_by_path');

            return $path === 'datos/nofires' ? $child : $this->datos();
        });
    }

    /** @param array<string, mixed> $overrides */
    private function datos(array $overrides = []): object
    {
        return (object) ($overrides + ['ID' => 1734, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'datos', 'post_parent' => 0, 'post_content' => '[cat_datos_detalle]']);
    }

    private function child(string $status = 'publish'): object
    {
        return (object) ['ID' => 2000, 'post_type' => 'page', 'post_status' => $status, 'post_content' => '[cat_datos_detalle]'];
    }

    private function redirect(): void
    {
        (new DatosRedirect(new DatosPage(), function (): void {
            $this->calls[] = ['exit'];
        }))->maybeRedirect();
    }

    /** @return list<list<mixed>> */
    private static function redirectTo(string $url): array
    {
        return [
            ['nocache_headers'],
            ['litespeed_control_set_nocache', 'cat-datos: temporary redirect'],
            ['wp_redirect', $url, 302, 'Cable a Tierra Datos'],
            ['exit'],
        ];
    }

    /** @return array<string, array{string, array<mixed>, string}> */
    public static function locations(): array
    {
        $to = self::CHILD_URL;

        return [
            'no arguments' => [$to, [], $to],
            'routing arguments are dropped' => [$to, ['page_id' => '1', 'p' => '2', 'page' => '3', 'pagename' => 'datos', 'name' => 'datos', 'v' => '1'], $to . '?v=1'],
            'only routing arguments' => [$to, ['page_id' => '1734'], $to],
            'plain permalinks' => ['https://site.test/?page_id=99', ['page_id' => '1734', 'v' => '1'], 'https://site.test/?page_id=99&v=1'],
            'a hash in a key' => [$to, ['a#b' => '1'], $to . '?a%23b=1'],
            'nested arrays' => [$to, ['f' => ['x' => '1', 'y' => ['2']]], $to . '?f%5Bx%5D=1&f%5By%5D%5B0%5D=2'],
            'reserved and non-ASCII characters' => [$to, ['q' => 'a&b #ñ'], $to . '?q=a%26b%20%23%C3%B1'],
        ];
    }

    /** PR-3 "query kept", PR-4 "no fragment" (the section ids are pinned by the detail and methodology tests). */
    #[DataProvider('locations')]
    public function test_location_keeps_the_query_without_the_routing_arguments(string $target, array $args, string $expected): void
    {
        $location = DatosRedirect::location($target, $args);

        $this->assertSame($expected, $location);
        $this->assertStringNotContainsString('#', $location);
    }

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        return ['GET' => ['GET'], 'HEAD' => ['HEAD']];
    }

    /** PR-1 "Qualifying child", PR-2 "Headers": a temporary, uncached 302 for whoever asks. */
    #[DataProvider('methods')]
    public function test_the_datos_page_answers_an_uncached_302(string $method): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        foreach (['is_user_logged_in', 'current_user_can', 'wp_get_current_user', 'get_current_user_id'] as $visitor) {
            Functions\expect($visitor)->never();
        }

        $this->redirect();

        $this->assertSame(self::redirectTo(self::CHILD_URL), $this->calls);
    }

    public function test_the_query_is_unslashed_before_it_is_rebuilt(): void
    {
        $_GET = ['q' => "it\\'s", 'page_id' => '1734'];

        $this->redirect();

        $this->assertSame(self::redirectTo(self::CHILD_URL . '?q=it%27s'), $this->calls);
    }

    /** @return array<string, array{string, mixed}> What differs from a request that redirects. */
    public static function requestsThatAreLeftAlone(): array
    {
        return [
            'POST' => ['method', 'POST'],
            'PUT' => ['method', 'PUT'],
            'no method' => ['method', null],
            'a search on the page address, even for "0"' => ['query', ['s' => '0']],
            'preview' => ['is_preview', true],
            'feed' => ['is_feed', true],
            'embed' => ['is_embed', true],
            'trackback' => ['is_trackback', true],
            'search, 404 or archive' => ['is_page', false],
            'nothing queried' => ['queried', null],
            'another page' => ['queried', ['post_name' => 'contacto']],
            'a page titled datos with another slug' => ['queried', ['post_name' => 'datos-2', 'post_title' => 'datos']],
            'a nested page with slug datos' => ['queried', ['post_parent' => 12]],
            'the NoFires page itself' => ['queried', ['ID' => 2000, 'post_name' => 'nofires', 'post_parent' => 1734]],
            'not a page' => ['queried', ['post_type' => 'post']],
            'datos private' => ['queried', ['post_status' => 'private']],
            'datos draft' => ['queried', ['post_status' => 'draft']],
            'no NoFires page' => ['child', null],
            'a draft NoFires page' => ['child', 'draft'],
        ];
    }

    /** PR-1 "Never redirected" and "Child does not qualify": no redirect and no signal at all. */
    #[DataProvider('requestsThatAreLeftAlone')]
    public function test_other_requests_are_left_alone(string $what, mixed $value): void
    {
        if ($what === 'method') {
            $_SERVER['REQUEST_METHOD'] = $value;
            if ($value === null) {
                unset($_SERVER['REQUEST_METHOD']);
            }
        } elseif ($what === 'query') {
            $_GET = $value;
        } elseif ($what === 'queried') {
            Functions\when('get_queried_object')->justReturn($value === null ? null : $this->datos($value));
        } elseif ($what === 'child') {
            $this->nofiresPage($value === null ? null : $this->child($value));
        } else {
            Functions\when($what)->justReturn($value);
        }

        $this->redirect();

        $this->assertSame([], $this->calls);
    }

    public function test_a_cancelled_redirect_shows_the_page(): void
    {
        Functions\when('wp_redirect')->justReturn(false);

        $this->redirect();

        $this->assertSame(array_slice(self::redirectTo(self::CHILD_URL), 0, 2), $this->calls);
    }

    /** @return array<string, array{string, int}> What throws, and the steps of the response already done. */
    public static function failures(): array
    {
        return [
            'reading the request' => ['get_queried_object', 0],
            'the lookup' => ['get_page_by_path', 0],
            'the headers' => ['nocache_headers', 0],
            'a LiteSpeed listener' => ['litespeed_control_set_nocache', 1],
            'the redirect' => ['wp_redirect', 2],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failure_leaves_the_page_as_it_is(string $failing, int $done): void
    {
        $this->failing = $failing;

        $this->redirect();

        $this->assertSame(array_slice(self::redirectTo(self::CHILD_URL), 0, $done), $this->calls);
    }
}

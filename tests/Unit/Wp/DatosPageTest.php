<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CableATierra\Datos\Wp\DatosPage;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatosPageTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('has_shortcode')->alias(static fn (string $content, string $tag): bool => preg_match('/\[' . preg_quote($tag, '/') . '(\s[^\]]*)?\]/', $content) === 1);
        Functions\when('get_permalink')->alias(static fn (int $id): string => 'https://site.test/datos/');
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function page(string $status, string $content): object
    {
        return (object) ['ID' => 1734, 'post_type' => 'page', 'post_status' => $status, 'post_content' => $content];
    }

    public function test_absent_page_gives_empty_string(): void
    {
        Functions\expect('get_page_by_path')->once()->with('datos/nofires', 'OBJECT', 'page')->andReturn(null);
        Functions\expect('get_page_by_path')->once()->with('datos', 'OBJECT', 'page')->andReturn(null);

        $this->assertSame('', (new DatosPage())->url());
    }

    /** @return array<string, array{string}> */
    public static function unpublished(): array
    {
        return ['draft' => ['draft'], 'pending' => ['pending'], 'private' => ['private'], 'trash' => ['trash'], 'future' => ['future']];
    }

    #[DataProvider('unpublished')]
    public function test_a_page_that_is_not_published_gives_empty_string(string $status): void
    {
        Functions\when('get_page_by_path')->justReturn($this->page($status, '[cat_datos_detalle]'));

        $this->assertSame('', (new DatosPage())->url());
    }

    public function test_published_without_the_detail_shortcode_gives_empty_string(): void
    {
        Functions\when('get_page_by_path')->justReturn($this->page('publish', 'Hello world'));

        $this->assertSame('', (new DatosPage())->url());
    }

    public function test_methodology_shortcode_alone_does_not_open_the_gate(): void
    {
        Functions\when('get_page_by_path')->justReturn($this->page('publish', '[cat_datos_metodologia]'));

        $this->assertSame('', (new DatosPage())->url());
    }

    public function test_published_with_the_detail_shortcode_gives_the_permalink(): void
    {
        Functions\when('get_page_by_path')->justReturn($this->page('publish', 'Intro [cat_datos_detalle] [cat_datos_metodologia]'));

        $this->assertSame('https://site.test/datos/', (new DatosPage())->url());
    }

    public function test_shortcode_attributes_are_allowed(): void
    {
        Functions\when('get_page_by_path')->justReturn($this->page('publish', '[cat_datos_detalle foo="1"]'));

        $this->assertSame('https://site.test/datos/', (new DatosPage())->url());
    }

    public function test_the_lookup_runs_once_per_instance_even_when_the_answer_is_empty(): void
    {
        Functions\expect('get_page_by_path')->once()->with('datos/nofires', 'OBJECT', 'page')->andReturn(null);
        Functions\expect('get_page_by_path')->once()->with('datos', 'OBJECT', 'page')->andReturn(null);
        $page = new DatosPage();

        $this->assertSame('', $page->url());
        $this->assertSame('', $page->url());
    }

    public function test_a_password_protected_page_does_not_open_the_gate(): void
    {
        Functions\when('get_page_by_path')->justReturn((object) ['ID' => 1734, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'secret', 'post_content' => '[cat_datos_detalle]']);

        $this->assertSame('', (new DatosPage())->url());
    }

    public function test_a_non_string_permalink_gives_empty_string(): void
    {
        Functions\when('get_page_by_path')->justReturn($this->page('publish', '[cat_datos_detalle]'));
        Functions\when('get_permalink')->justReturn(false);

        $this->assertSame('', (new DatosPage())->url());
    }

    public function test_a_qualifying_nofires_page_wins_and_datos_is_never_looked_up(): void
    {
        Functions\expect('get_page_by_path')->once()->with('datos/nofires', 'OBJECT', 'page')->andReturn($this->page('publish', '[cat_datos_detalle]'));
        Functions\expect('get_page_by_path')->with('datos', 'OBJECT', 'page')->never();
        Functions\when('get_permalink')->justReturn('https://site.test/datos/nofires/');
        $page = new DatosPage();

        $this->assertSame('https://site.test/datos/nofires/', $page->childUrl());
        $this->assertSame('https://site.test/datos/nofires/', $page->url());
    }

    /** @return array<string, array{?array<string, string>}> Changes to a qualifying NoFires page; null = no page. */
    public static function childrenThatDoNotQualify(): array
    {
        return [
            'missing' => [null],
            'draft' => [['post_status' => 'draft']],
            'password protected' => [['post_password' => 'secret']],
            'methodology only' => [['post_content' => '[cat_datos_metodologia]']],
            'attachment' => [['post_type' => 'attachment']],
        ];
    }

    /** PR-1 "Child does not qualify": /datos/ keeps the gate it had. */
    #[DataProvider('childrenThatDoNotQualify')]
    public function test_a_nofires_page_that_does_not_qualify_leaves_datos_in_charge(?array $changes): void
    {
        $datos = $this->page('publish', '[cat_datos_detalle]');
        $child = $changes === null ? null : (object) ($changes + ['ID' => 2000] + (array) $datos);
        Functions\when('get_page_by_path')->alias(static fn (string $path): ?object => $path === 'datos/nofires' ? $child : $datos);
        Functions\when('get_permalink')->alias(static fn (int $id): string => $id === 2000 ? 'https://site.test/datos/nofires/' : 'https://site.test/datos/');
        $page = new DatosPage();

        $this->assertSame('', $page->childUrl());
        $this->assertSame('https://site.test/datos/', $page->url());
    }
}

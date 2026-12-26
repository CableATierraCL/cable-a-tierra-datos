<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CableATierra\Datos\Wp\PageContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageContentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('is_singular')->justReturn(true);
        Functions\when('get_queried_object_id')->justReturn(1734);
        Functions\when('get_post_field')->alias(static fn (string $field, int $id): string => $field === 'post_content' && $id === 1734 ? 'Intro [cat_datos_guia] outro' : '');
        Functions\when('has_shortcode')->alias(static fn (string $content, string $tag): bool => str_contains($content, '[' . $tag));
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_it_is_true_when_the_page_content_holds_the_tag(): void
    {
        $this->assertTrue(PageContent::has('cat_datos_guia'));
    }

    public function test_it_is_true_when_any_of_several_tags_is_there(): void
    {
        $this->assertTrue(PageContent::has('cat_datos_detalle', 'cat_datos_guia'));
        $this->assertTrue(PageContent::has('cat_datos_guia', 'cat_datos_detalle'));
    }

    public function test_it_is_false_when_none_of_the_tags_is_there(): void
    {
        $this->assertFalse(PageContent::has('cat_datos_detalle', 'cat_datos_hoy'));
    }

    public function test_it_is_false_with_no_tags(): void
    {
        $this->assertFalse(PageContent::has());
    }

    public function test_it_is_false_when_the_request_is_not_a_single_page(): void
    {
        Functions\when('is_singular')->justReturn(false);

        $this->assertFalse(PageContent::has('cat_datos_guia'));
    }

    /** @return array<string, array{string}> */
    public static function wordpressCalls(): array
    {
        return [
            'is_singular' => ['is_singular'],
            'get_queried_object_id' => ['get_queried_object_id'],
            'get_post_field' => ['get_post_field'],
            'has_shortcode' => ['has_shortcode'],
        ];
    }

    #[DataProvider('wordpressCalls')]
    public function test_a_failing_wordpress_call_gives_false_instead_of_throwing(string $function): void
    {
        Functions\when($function)->alias(static function (): never {
            throw new \RuntimeException('boom');
        });

        $this->assertFalse(PageContent::has('cat_datos_guia'));
    }
}

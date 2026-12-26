<?php

declare(strict_types=1);

namespace CableATierra\Datos\Tests\Unit\Wp;

use Brain\Monkey;
use Brain\Monkey\Actions;
use CableATierra\Datos\Format\LocalTime;
use CableATierra\Datos\Wp\PageCache;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageCacheTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return array<string, array{string, int}> */
    public static function lifetimes(): array
    {
        return [
            // PR-5 "Live page": the age of the risk data.
            'midday' => ['2026-12-26T15:00:00Z', 900],
            // PR-5 "Near midnight": the page must not outlive the day its "hoy" refers to.
            'ten minutes to midnight' => ['2026-12-27T02:50:00Z', 600],
            'last second of the day' => ['2026-12-27T02:59:59Z', 1],
            'exactly midnight' => ['2026-12-27T03:00:00Z', 900],
        ];
    }

    #[DataProvider('lifetimes')]
    public function test_it_limits_the_page_cache_lifetime(string $utc, int $seconds): void
    {
        Actions\expectDone('litespeed_control_set_ttl')->once()->with($seconds, \Mockery::type('string'));

        PageCache::limit(LocalTime::parseUtc($utc) ?? 0);
    }

    /** LiteSpeed reads 0 as "not set" and falls back to 7 days. */
    public function test_it_never_sends_zero_or_less(): void
    {
        $sent = [];
        Actions\expectDone('litespeed_control_set_ttl')->whenHappen(static function (int $seconds) use (&$sent): void {
            $sent[] = $seconds;
        });
        $start = LocalTime::parseUtc('2026-12-27T02:59:00Z') ?? 0;

        foreach (range(0, 120) as $offset) {
            PageCache::limit($start + $offset);
        }

        $this->assertCount(121, $sent);
        $this->assertSame(1, min($sent));
    }

    public function test_a_throwing_listener_never_escapes(): void
    {
        $called = false;
        Actions\expectDone('litespeed_control_set_ttl')->once()->whenHappen(static function () use (&$called): void {
            $called = true;
            throw new \RuntimeException('cache plugin broke');
        });

        PageCache::limit(LocalTime::parseUtc('2026-12-26T15:00:00Z') ?? 0);

        $this->assertTrue($called);
    }
}

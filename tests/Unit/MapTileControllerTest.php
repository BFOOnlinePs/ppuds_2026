<?php

namespace Tests\Unit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Core\Http\Controllers\MapTileController;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MapTileControllerTest extends TestCase
{
    public function test_tile_is_passed_through(): void
    {
        Http::fake(['*' => Http::response('png-bytes', 200)]);

        $response = app(MapTileController::class)(13, 4893, 3339);

        $this->assertSame('png-bytes', $response->getContent());
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
    }

    public function test_unreachable_server_pauses_tile_requests(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $this->assertStatus(503, fn () => app(MapTileController::class)(13, 4893, 3339));
        $this->assertTrue(Cache::has('map_tile_server_down'));

        // الطلب التالي يُرد فوراً دون الاتصال بالخادم
        Http::fake(['*' => Http::response('png-bytes', 200)]);
        $this->assertStatus(503, fn () => app(MapTileController::class)(13, 4893, 3340));
        Http::assertNothingSent();
    }

    private function assertStatus(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}

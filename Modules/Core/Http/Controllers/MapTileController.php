<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MapTileController extends Controller
{
    /**
     * مدة إيقاف الطلبات بعد تعذّر الوصول لخادم البلاطات، بالثواني.
     */
    private const DOWN_FOR_SECONDS = 60;

    private const DOWN_CACHE_KEY = 'map_tile_server_down';

    /**
     * يمرر بلاطة الخريطة من خادم البلاطات المستضاف ذاتياً.
     *
     * خادم البلاطات يعمل على HTTP فقط، والتطبيق يُقدَّم عبر HTTPS، فلو طلبت
     * Leaflet البلاطة منه مباشرةً لحجبها المتصفح باعتبارها mixed content ولظهرت
     * الخريطة فارغة دون أي خطأ ظاهر. تمريرها من هنا يجعل الطلب من نفس أصل الصفحة.
     */
    public function __invoke(int $z, int $x, int $y): Response
    {
        $limit = 2 ** $z;

        abort_unless($z <= 20 && $x < $limit && $y < $limit, 404);

        // حين يتعطل خادم البلاطات كانت كل بلاطة تحجز عاملاً من عمال PHP حتى نهاية المهلة،
        // والخريطة الواحدة تطلب عشرات البلاطات فيبطؤ الموقع كله. بعد أول فشل نرد فوراً
        // لدقيقة ثم نعيد المحاولة.
        abort_if(Cache::has(self::DOWN_CACHE_KEY), 503);

        try {
            $response = Http::connectTimeout(3)
                ->timeout((int) config('services.map.timeout'))
                ->get(sprintf(
                    '%s/tile/%d/%d/%d.png',
                    rtrim((string) config('services.map.tile_server'), '/'),
                    $z,
                    $x,
                    $y
                ));
        } catch (ConnectionException $exception) {
            if (Cache::add(self::DOWN_CACHE_KEY, true, self::DOWN_FOR_SECONDS)) {
                Log::warning('Map tile server is unreachable, pausing tile requests.', [
                    'tile_server' => config('services.map.tile_server'),
                    'seconds' => self::DOWN_FOR_SECONDS,
                    'error' => $exception->getMessage(),
                ]);
            }

            abort(503);
        }

        abort_unless($response->successful(), 404);

        // البلاطات ثابتة عملياً، فيتكفل المتصفح بتخزينها ولا يتكرر المرور بالتطبيق
        return response($response->body(), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=' . (int) config('services.map.cache_ttl'),
        ]);
    }
}

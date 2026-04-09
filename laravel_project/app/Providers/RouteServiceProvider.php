<?php


namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        // Normal API Rate Limit (120 requests per minute per IP/user)
        // RateLimiter::for('api', function (Request $request) {
        //     return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        // });
        
        // RateLimiter::for('api', function (Request $request) {
        //     return Limit::perMinute(5000)->by($request->user()?->id ?: $request->ip());
        // });
        
        
        
///////////--------- akash code-----------//////////////
        
//         RateLimiter::for('api', function (Request $request) {

//     $key = 'qr_api_' . $request->ip();
//     $maxPerSecond = 10;

//     if (cache()->has($key)) {
//             \Log::info('THROTTLED: ' . $request->ip());
//         return Limit::none()->response(function () {
//             return response('Too Many Requests', 429);
//         });
//     }

//     cache()->put($key, true, 1); // 1 second TTL

//     return Limit::none();
// });



/////////////--------------- muskan code---------------------//////////////////

RateLimiter::for('api', function (Request $request) {

    \Log::channel('throttle')->info('RATE LIMITER HIT', [
        'ip' => $request->ip()
    ]);


    $minuteKey = 'rpm_' . now()->format('H:i');

    // 👇 increment per minute count
    $rpm = cache()->increment($minuteKey);
    cache()->put($minuteKey, $rpm, 70); // 70 sec TTL (safe)

    // ✅ LOG RPM
    \Log::channel('throttle')->info('RPM UPDATE', [
        'time' => now()->format('H:i'),
        'rpm' => $rpm,
        'ip' => $request->ip()
    ]);
    
    // ✅ TPS KEY (per second)
    $secondKey = 'tps_' . now()->format('H:i:s');

    // 👇 increment per second count
    $tps = cache()->increment($secondKey);
    cache()->put($secondKey, $tps, 2); // 2 sec TTL

    // ✅ TPS LOG
    \Log::channel('throttle')->info('TPS UPDATE', [
        'time' => now()->format('H:i:s'),
        'tps' => $tps,
        'ip' => $request->ip()
    ]);
    
    
    $key = 'qr_api_' . $request->ip();
    $maxPerSecond = 10;

    $count = cache()->get($key, 0); // 👈 count lo

    if ($count >= $maxPerSecond) {

        // \Log::channel('throttle')->info('THROTTLED: ' . $request->ip());
                // ✅ 2. THROTTLE LOG (sirf jab limit cross hogi)
        \Log::channel('throttle')->info('THROTTLED', [
            'ip' => $request->ip(),
            'count' => $count
        ]);

        return Limit::none()->response(function () {
            return response('Too Many Requests', 429);
        });
    }

    cache()->put($key, $count + 1, 1); // 👈 increment with 1 sec TTL

    return Limit::none();
});




        $this->routes(function () {

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));

        });
    }
}

// namespace App\Providers;

// use Illuminate\Cache\RateLimiting\Limit;
// use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
// use Illuminate\Http\Request;
// use Illuminate\Support\Facades\RateLimiter;
// use Illuminate\Support\Facades\Route;

// class RouteServiceProvider extends ServiceProvider
// {
//     /**
//      * The path to your application's "home" route.
//      *
//      * Typically, users are redirected here after authentication.
//      *
//      * @var string
//      */
//     public const HOME = '/dashboard';

//     /**
//      * Define your route model bindings, pattern filters, and other route configuration.
//      */
//     public function boot(): void
//     {
//         RateLimiter::for('api', function (Request $request) {
//             return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
//         });

//         $this->routes(function () {
//             Route::middleware('api')
//                 ->prefix('api')
//                 ->group(base_path('routes/api.php'));

//             Route::middleware('web')
//                 ->group(base_path('routes/web.php'));
//         });
//     }
// }

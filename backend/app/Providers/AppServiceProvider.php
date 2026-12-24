<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Кожен POST /reports — до 10 хвилин Playwright у єдиній черзі звітів,
        // тож без ліміту кілька кліків підряд затримують ранок усій команді.
        // Адміністратор перегенеровує звіти за всіх, тому йому стеля вища.
        RateLimiter::for('reports', function (Request $request) {
            $user = $request->user();

            $limit = $user->isAdmin()
                ? Limit::perMinute(30)
                : Limit::perHour(60);

            return $limit->by('reports:'.$user->id)->response(
                fn (Request $request, array $headers) => response()->json([
                    'message' => 'Забагато запитів на генерацію звітів. Зачекайте трохи й спробуйте ще раз.',
                ], 429, $headers),
            );
        });
    }
}

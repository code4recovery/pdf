<?php

namespace App\Providers;

use App\Http\Controllers\Controller;
use App\Support\FeedIdentity;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/usage';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * The form page shows the message in place; `/pdf` returns it as plain text,
     * which the form displays when a download fails.
     *
     * @param  array<string, int>  $headers
     */
    private function tooManyRequests(Request $request, array $headers): Response
    {
        if (! $request->routeIs('home')) {
            return response(Controller::TOO_MANY_REQUESTS_MESSAGE, 429, $headers);
        }

        $response = Inertia::render('Home', ['screen' => 1, 'error' => Controller::TOO_MANY_REQUESTS_MESSAGE])
            ->toResponse($request)
            ->setStatusCode(429);
        $response->headers->add($headers);

        return $response;
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('feeds', function (Request $request) {
            // Without a feed URL nothing is fetched, so opening the empty form is free.
            if (! FeedIdentity::isUsable($request->input('json'))) {
                return Limit::none();
            }

            return Limit::perMinute(20)
                ->by($request->ip())
                ->response(fn (Request $request, array $headers) => $this->tooManyRequests($request, $headers));
        });
    }
}

<?php

namespace App\Providers;

use App\Contracts\GoogleIdTokenVerifier;
use App\Services\Audit\AuditOperation;
use App\Services\Auth\GoogleApiClientIdTokenVerifier;
use App\Services\ThreeRings\ThreeRingsClient;
use App\Services\ThreeRings\ThreeRingsConfig;
use App\Services\What3words\What3wordsClient;
use Google\Client;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(AuditOperation::class);

        $this->app->bind(GoogleIdTokenVerifier::class, function (): GoogleIdTokenVerifier {
            return new GoogleApiClientIdTokenVerifier(
                new Client(['client_id' => config('services.google.client_id')]),
            );
        });

        $this->app->singleton(ThreeRingsClient::class, function (Application $app): ThreeRingsClient {
            $services = $app->make('config')->get('services.three_rings');

            return new ThreeRingsClient(
                http: $app->make(HttpFactory::class),
                limiter: $app->make(RateLimiter::class),
                cache: $app->make(CacheRepository::class),
                logger: $app->make(LoggerInterface::class),
                config: ThreeRingsConfig::fromArray([
                    ...$services,
                    'user_agent' => sprintf(
                        '%s (%s)',
                        $app->make('config')->get('app.name'),
                        $services['contact_email'] ?? '',
                    ),
                ]),
            );
        });

        $this->app->bind(What3wordsClient::class, function (Application $app): What3wordsClient {
            $config = $app->make('config')->get('services.what3words');
            $key = $config['key'] ?? null;

            return new What3wordsClient(
                http: $app->make(HttpFactory::class),
                cache: $app->make(CacheRepository::class),
                logger: $app->make(LoggerInterface::class),
                apiKey: is_string($key) ? $key : null,
                baseUrl: (string) $config['base_url'],
                timeoutSeconds: (int) $config['timeout_seconds'],
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Queued jobs copy Context. Keep the identifiers out of the audit payload.
        Context::dehydrating(function ($context): void {
            $context->forget(['email', 'google_id']);
        });

        RateLimiterFacade::for('location-share', function (Request $request): Limit {
            $token = $request->header('X-Location-Share-Token');
            $key = is_string($token) && $token !== '' ? $token : (string) $request->ip();

            return Limit::perMinute(60)->by($key);
        });
    }
}

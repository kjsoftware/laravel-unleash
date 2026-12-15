<?php

namespace JWebb\Unleash\Providers;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider as IlluminateServiceProvider;
use JWebb\Unleash\Cache\CacheHandler;
use JWebb\Unleash\Console\Commands\Feature\CacheFeaturesDB;
use JWebb\Unleash\Contracts\Feature\FeatureRepositoryContract;
use JWebb\Unleash\Contracts\Feature\FeatureServiceContract;
use JWebb\Unleash\Interfaces\UnleashCacheHandlerInterface;
use JWebb\Unleash\Listeners\UnleashLogSubscriber;
use JWebb\Unleash\Repositories\Feature\FeatureRepository;
use JWebb\Unleash\Services\FeatureService;
use JWebb\Unleash\Unleash;
use Unleash\Client\Bootstrap\JsonSerializableBootstrapProvider;
use Unleash\Client\DTO\DefaultConstraint;
use Unleash\Client\DTO\DefaultFeature;
use Unleash\Client\DTO\DefaultFeatureDependency;
use Unleash\Client\DTO\DefaultSegment;
use Unleash\Client\DTO\DefaultStrategy;
use Unleash\Client\DTO\DefaultVariant;
use Unleash\Client\DTO\DefaultVariantOverride;
use Unleash\Client\DTO\DefaultVariantPayload;
use Unleash\Client\DTO\Internal\UnresolvedFeature;
use Unleash\Client\DTO\Internal\UnresolvedFeatureDependency;
use Unleash\Client\DTO\Internal\UnresolvedVariant;
use Unleash\Client\UnleashBuilder;

class ServiceProvider extends IlluminateServiceProvider
{
    private const CACHE_DTOS = [
        DefaultFeature::class,
        DefaultStrategy::class,
        DefaultConstraint::class,
        DefaultSegment::class,
        DefaultVariant::class,
        DefaultVariantOverride::class,
        DefaultVariantPayload::class,
        DefaultFeatureDependency::class,
        UnresolvedFeature::class,
        UnresolvedFeatureDependency::class,
        UnresolvedVariant::class,
    ];

    /**
     * Register bindings in the container.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom($this->getConfigPath(), 'unleash');

        $config = $this->app['config'];
        // Published cache settings replace the entire nested array in Laravel's package config merge.
        if (! $this->app->configurationIsCached() && ! $config->has('unleash.cache.strict')) {
            $config->set('unleash.cache.strict', env('UNLEASH_CACHE_STRICT', false));
        }
        if (! $this->app->configurationIsCached() && ! $config->has('unleash.cache.stale_ttl')) {
            $config->set('unleash.cache.stale_ttl', env('UNLEASH_STALE_TTL', 86400));
        }

        $allowed = $config->get('cache.serializable_classes');
        if (
            $config->get('unleash.cache.enabled')
            && $config->get('unleash.cache.handler') === CacheHandler::class
            && is_array($allowed)
        ) {
            $dtos = array_filter(self::CACHE_DTOS, 'class_exists');
            $config->set('cache.serializable_classes', array_values(array_unique(array_merge(
                $allowed,
                $dtos,
            ))));
        }

        $this->commands([
            CacheFeaturesDB::class,
        ]);

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');

        $this->app->bind(FeatureRepositoryContract::class, function ($app) {
            return new FeatureRepository();
        });

        $this->app->bind(FeatureServiceContract::class, function ($app) {
            return new FeatureService($app->make(FeatureRepositoryContract::class));
        });

        $this->app->singleton(Unleash::class, function ($app) {
            $strategyProvider = config('unleash.strategy_provider');
            $contextProvider = config('unleash.context_provider');

            $builder = UnleashBuilder::create()
                ->withInstanceId(config('unleash.instance_id'))
                ->withAppUrl(config('unleash.url'))
                ->withAppName(config('unleash.environment')) // Same as `withGitlabEnvironment(...)`
                ->withContextProvider(new $contextProvider())
                ->withStrategies(...(new $strategyProvider())->getStrategies())
                ->withAutomaticRegistrationEnabled(!! config('unleash.automatic_registration'))
                ->withMetricsEnabled(!! config('unleash.metrics'))
                ->withFetchingEnabled(config('unleash.fetching_enabled'))
                ->withEventSubscriber(new UnleashLogSubscriber());

            if (!! config('features')) {
                $builder = $builder->withBootstrapProvider(new JsonSerializableBootstrapProvider(config('features')));
            }

            if (!! config('unleash.http_client_override.enabled')) {
                $builder = $builder->withHttpClient(new Client(config('unleash.http_client_override.config')));
            }

            if (!! config('unleash.cache.enabled')) {
                /** @var UnleashCacheHandlerInterface $cacheHandler */
                $cacheHandler = config('unleash.cache.handler');

                $builder = $builder->withCacheHandler(
                    (new $cacheHandler())->init(),
                    config('unleash.cache.ttl')
                );
            }
            $staleTtl = $this->staleTtl();
            if ($staleTtl !== null) {
                $builder = $builder->withStaleTtl($staleTtl);
            }

            if (!! config('unleash.api_key')) {
                $builder = $builder->withHeader('Authorization', config('unleash.api_key'));
            }

            return new Unleash($builder->build());
        });
    }

    /**
     * Perform post-registration booting of services.
     *
     * @return void
     */
    public function boot(): void
    {
        if (! config('unleash.enabled')) {
            return;
        }

        $this->publishes([
            $this->getConfigPath() => config_path('unleash.php'),
            $this->getFeatureConfigPath() => config_path('features.php'),
        ]);

        Blade::if('featureEnabled', function (string $feature) {
            return app(Unleash::class)->isEnabled($feature);
        });

        Blade::if('featureDisabled', function (string $feature) {
            return !app(Unleash::class)->isEnabled($feature);
        });
    }

    /**
     * Seconds the last valid flag list stays usable when Unleash cannot be reached. Empty, zero,
     * negative or non-numeric keeps the SDK default: zero would switch the fallback off entirely.
     */
    private function staleTtl(): ?int
    {
        $ttl = config('unleash.cache.stale_ttl');

        if (! is_numeric($ttl) || (int) $ttl <= 0) {
            return null;
        }

        return (int) $ttl;
    }

    /**
     * Get the path to the config.
     *
     * @return string
     */
    private function getConfigPath(): string
    {
        return __DIR__ . '/../../config/unleash.php';
    }

    /**
     * Get the path to the feature config.
     *
     * @return string
     */
    private function getFeatureConfigPath(): string
    {
        return __DIR__ . '/../../config/features.php';
    }
}

<?php

namespace JWebb\Unleash\Tests\Feature;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use JWebb\Unleash\Exceptions\IncompleteCacheEntryException;
use JWebb\Unleash\Facades\Unleash;
use JWebb\Unleash\Providers\ServiceProvider;
use Orchestra\Testbench\Attributes\WithConfig;
use Orchestra\Testbench\TestCase;
use stdClass;
use TypeError;
use Unleash\Client\DTO\DefaultFeature;
use Unleash\Client\DTO\DefaultStrategy;
use Unleash\Client\Enum\CacheKey;

#[WithConfig('cache.serializable_classes', false)]
class CacheRoundTripTest extends TestCase
{
    private array $requests = [];

    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $payload = [
            'version' => 2,
            'segments' => [['id' => 1, 'constraints' => [[
                'contextName' => 'userId',
                'operator' => 'IN',
                'values' => ['alice'],
            ]]]],
            'features' => [
                ['name' => 'test-flag', 'enabled' => true, 'strategies' => [['name' => 'default']]],
                [
                    'name' => 'other-flag',
                    'enabled' => false,
                    'strategies' => [['name' => 'default', 'segments' => [1]]],
                    'variants' => [[
                        'name' => 'example',
                        'weight' => 1000,
                        'payload' => ['type' => 'string', 'value' => 'example'],
                        'overrides' => [['contextName' => 'userId', 'values' => ['alice']]],
                    ]],
                    'dependencies' => [
                        ['feature' => 'test-flag'],
                        ['feature' => 'missing-flag', 'variants' => ['missing-variant']],
                    ],
                ],
            ],
        ];
        $response = new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
        $handler = HandlerStack::create(new MockHandler([$response, $response]));
        $handler->push(Middleware::history($this->requests));

        $app['config']->set([
            'cache.default' => 'redis',
            'cache.prefix' => 'unleash-test-'.bin2hex(random_bytes(12)).':',
            'database.redis.client' => 'phpredis',
            'database.redis.cache' => [
                'host' => env('UNLEASH_TEST_REDIS_HOST', '127.0.0.1'),
                'port' => env('UNLEASH_TEST_REDIS_PORT', 6379),
                'database' => 0,
            ],
            'unleash.url' => 'https://unleash.test/api',
            'unleash.context_items' => [],
            'unleash.http_client_override' => ['enabled' => true, 'config' => ['handler' => $handler]],
        ]);
    }

    protected function tearDown(): void
    {
        Cache::forget(CacheKey::FEATURES);
        Cache::forget(CacheKey::FEATURES_RESPONSE);

        parent::tearDown();
    }

    public function test_flags_round_trip_through_redis_without_fetching_again(): void
    {
        for ($check = 0; $check < 10; $check++) {
            $this->app->forgetScopedInstances();

            self::assertTrue(Unleash::isEnabled('test-flag'));
        }

        self::assertContains(['enabled' => true, 'name' => 'test-flag'], Unleash::getFeatures()['toggles']);
        self::assertCount(1, $this->requests);
        self::assertInstanceOf(DefaultFeature::class, Cache::get(CacheKey::FEATURES)['test-flag']);
    }

    public function test_missing_allowlist_entry_fails_before_refetching(): void
    {
        config(['unleash.cache.strict' => true]);
        self::assertTrue(Unleash::isEnabled('test-flag'));

        config(['cache.serializable_classes' => array_values(array_diff(
            config('cache.serializable_classes'),
            [DefaultStrategy::class],
        ))]);
        Cache::forgetDriver('redis');
        $this->app->forgetScopedInstances();

        try {
            Unleash::isEnabled('test-flag');
            self::fail('Expected a Redis deserialization failure.');
        } catch (IncompleteCacheEntryException $exception) {
            self::assertSame([DefaultStrategy::class], $exception->classes);
        }

        self::assertNull(Cache::get(CacheKey::FEATURES));
        self::assertCount(1, $this->requests);
    }

    public function test_incomplete_typed_property_is_reported_as_a_cache_failure(): void
    {
        config([
            'unleash.cache.strict' => true,
            'cache.serializable_classes' => [FlagWithTypedProperty::class],
        ]);
        Cache::put(CacheKey::FEATURES, [new FlagWithTypedProperty(new stdClass())]);

        try {
            Unleash::isEnabled('test-flag');
            self::fail('Expected a Redis deserialization failure.');
        } catch (IncompleteCacheEntryException $exception) {
            self::assertInstanceOf(TypeError::class, $exception->getPrevious());
            self::assertStringContainsString(FlagWithTypedProperty::class.'::$value', $exception->getPrevious()->getMessage());
        }

        self::assertNull(Cache::get(CacheKey::FEATURES));
        self::assertCount(0, $this->requests);
    }

    public function test_non_strict_check_warns_and_refetches_immediately(): void
    {
        config(['cache.serializable_classes' => array_merge(
            [FlagWithTypedProperty::class],
            config('cache.serializable_classes'),
        )]);
        Cache::put(CacheKey::FEATURES, [new FlagWithTypedProperty(new stdClass())]);

        Log::expects('warning')->withArgs(
            static fn (string $message, array $context): bool => $context['cache_key'] === CacheKey::FEATURES
                && str_contains($context['deserialization_error'], FlagWithTypedProperty::class.'::$value'),
        )->once();

        self::assertTrue(Unleash::isEnabled('test-flag'));
        self::assertCount(1, $this->requests);
    }
}

class FlagWithTypedProperty
{
    public function __construct(public stdClass $value)
    {
    }
}

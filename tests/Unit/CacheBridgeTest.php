<?php

namespace JWebb\Unleash\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use JWebb\Unleash\Cache\CacheBridge;
use JWebb\Unleash\Exceptions\IncompleteCacheEntryException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use stdClass;
use TypeError;
use Unleash\Client\Enum\CacheKey;

class CacheBridgeTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        (new ReflectionProperty(CacheBridge::class, 'reportedIncompleteClasses'))->setValue(null, []);
    }

    #[DataProvider('strictEnvironments')]
    public function test_strict_mode_discards_the_invalid_entry_and_throws(string $environment, ?bool $override): void
    {
        $this->app->instance('env', $environment);
        config(['unleash.cache.strict' => $override]);
        $this->putInvalidEntry();

        try {
            (new CacheBridge())->get(CacheKey::FEATURES);
            self::fail('Expected an incomplete cache entry exception.');
        } catch (IncompleteCacheEntryException $exception) {
            self::assertSame(CacheKey::FEATURES, $exception->cacheKey);
            self::assertSame([stdClass::class], $exception->classes);
            self::assertStringContainsString('cache.serializable_classes', $exception->getMessage());
        }

        self::assertNull(Cache::get(CacheKey::FEATURES));
    }

    public static function strictEnvironments(): array
    {
        return [
            'local' => ['local', null],
            'testing' => ['testing', null],
            'development' => ['development', null],
            'explicit opt-in' => ['acceptance', true],
        ];
    }

    #[DataProvider('nonStrictEnvironments')]
    public function test_non_strict_mode_returns_default_and_warns_once(string $environment, ?bool $override): void
    {
        $this->app->instance('env', $environment);
        config(['unleash.cache.strict' => $override]);
        Log::expects('warning')->withArgs(
            static fn (string $message, array $context): bool => str_contains($message, 'cache.serializable_classes')
                && $context === ['cache_key' => CacheKey::FEATURES, 'classes' => [stdClass::class]],
        )->once();

        $bridge = new CacheBridge();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->putInvalidEntry();
            self::assertSame('fallback', $bridge->get(CacheKey::FEATURES, 'fallback'));
            self::assertNull(Cache::get(CacheKey::FEATURES));
        }
    }

    public static function nonStrictEnvironments(): array
    {
        return [
            'production' => ['production', null],
            'explicit opt-out' => ['testing', false],
        ];
    }

    public function test_unrelated_cache_type_errors_are_not_swallowed(): void
    {
        Cache::expects('memo')->andThrow(new TypeError('An unrelated cache failure'));

        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('An unrelated cache failure');

        (new CacheBridge())->get(CacheKey::FEATURES);
    }

    private function putInvalidEntry(): void
    {
        $incomplete = unserialize(serialize(new stdClass()), ['allowed_classes' => false]);

        Cache::put(CacheKey::FEATURES, ['nested' => (object) ['items' => [$incomplete, $incomplete]]]);
    }
}

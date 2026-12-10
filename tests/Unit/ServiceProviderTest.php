<?php

namespace JWebb\Unleash\Tests\Unit;

use Illuminate\Support\Env;
use JWebb\Unleash\Cache\CacheHandler;
use JWebb\Unleash\Providers\ServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Unleash\Client\DTO\DefaultFeature;

class ServiceProviderTest extends TestCase
{
    public function test_existing_allowlist_is_preserved_and_extended_without_duplicates(): void
    {
        config(['cache.serializable_classes' => [stdClass::class, DefaultFeature::class]]);

        (new ServiceProvider($this->app))->register();

        $classes = config('cache.serializable_classes');
        self::assertContains(stdClass::class, $classes);
        self::assertContains(DefaultFeature::class, $classes);
        self::assertGreaterThan(2, count($classes));
        self::assertSame(array_values(array_unique($classes)), $classes);
    }

    #[DataProvider('nonArrayCacheConfigurations')]
    public function test_non_array_cache_configuration_is_unchanged(?bool $allowed): void
    {
        config(['cache.serializable_classes' => $allowed]);

        (new ServiceProvider($this->app))->register();

        self::assertSame($allowed, config('cache.serializable_classes'));
    }

    public static function nonArrayCacheConfigurations(): array
    {
        return ['unset' => [null], 'allow all' => [true], 'deny all' => [false]];
    }

    #[DataProvider('unusedDefaultCacheHandlers')]
    public function test_allowlist_is_not_extended_when_the_default_cache_handler_is_unused(
        bool $enabled,
        string $handler,
    ): void {
        $allowed = [stdClass::class];
        config([
            'cache.serializable_classes' => $allowed,
            'unleash.cache' => ['enabled' => $enabled, 'handler' => $handler],
        ]);

        (new ServiceProvider($this->app))->register();

        self::assertSame($allowed, config('cache.serializable_classes'));
    }

    public static function unusedDefaultCacheHandlers(): array
    {
        return [
            'disabled' => [false, CacheHandler::class],
            'custom handler' => [true, 'CustomCacheHandler'],
        ];
    }

    #[DataProvider('strictCacheSettings')]
    public function test_strict_configuration_defaults_to_false_and_supports_opt_in(
        ?string $setting,
        bool $published,
        bool $expected,
    ): void {
        $environment = Env::getRepository();
        $previous = $environment->get('UNLEASH_CACHE_STRICT');
        if ($setting === null) {
            $environment->clear('UNLEASH_CACHE_STRICT');
        } else {
            $environment->set('UNLEASH_CACHE_STRICT', $setting);
        }

        try {
            if ($published) {
                config(['unleash.cache' => ['enabled' => true, 'ttl' => 42]]);
            }

            (new ServiceProvider($this->app))->register();

            self::assertSame($expected, config('unleash.cache.strict'));
            if ($published) {
                self::assertSame(42, config('unleash.cache.ttl'));
            }
        } finally {
            if ($previous === null) {
                $environment->clear('UNLEASH_CACHE_STRICT');
            } else {
                $environment->set('UNLEASH_CACHE_STRICT', $previous);
            }
        }
    }

    public static function strictCacheSettings(): array
    {
        return [
            'package default' => [null, false, false],
            'old published config default' => [null, true, false],
            'old published config opt-in' => ['true', true, true],
        ];
    }
}

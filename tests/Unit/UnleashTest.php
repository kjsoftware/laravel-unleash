<?php

namespace JWebb\Unleash\Tests\Unit;

use JWebb\Unleash\Exceptions\IncompleteCacheEntryException;
use JWebb\Unleash\Unleash;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Unleash\Client\Enum\CacheKey;
use Unleash\Client\Repository\UnleashRepository;
use Unleash\Client\Unleash as UnleashClient;

class UnleashTest extends TestCase
{
    public function test_feature_check_rethrows_the_cache_exception(): void
    {
        $exception = new IncompleteCacheEntryException(CacheKey::FEATURES, ['MissingDto']);
        $client = $this->createMock(UnleashClient::class);
        $client->expects(self::once())->method('isEnabled')->willThrowException($exception);

        try {
            (new Unleash($client))->isEnabled('test-flag');
            self::fail('Expected the cache exception to reach the caller.');
        } catch (IncompleteCacheEntryException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function test_feature_listing_rethrows_the_cache_exception(): void
    {
        $exception = new IncompleteCacheEntryException(CacheKey::FEATURES, ['MissingDto']);

        try {
            $this->unleashWithFailingRepository($exception)->getFeatures();
            self::fail('Expected the cache exception to reach the caller.');
        } catch (IncompleteCacheEntryException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function test_other_exceptions_keep_the_fallbacks(): void
    {
        $exception = new RuntimeException('Unleash unavailable');
        $client = $this->createMock(UnleashClient::class);
        $client->expects(self::once())->method('isEnabled')->willThrowException($exception);

        self::assertTrue((new Unleash($client))->isEnabled('test-flag', default: true));
        self::assertSame([], $this->unleashWithFailingRepository($exception)->getFeatures());
    }

    public function test_feature_listing_still_reports_other_errors_in_development(): void
    {
        config(['app.env' => 'development']);

        $this->expectExceptionMessage('Unleash error: Unleash unavailable');

        $this->unleashWithFailingRepository(new RuntimeException('Unleash unavailable'))->getFeatures();
    }

    private function unleashWithFailingRepository(RuntimeException $exception): Unleash
    {
        $repository = $this->createMock(UnleashRepository::class);
        $repository->expects(self::once())->method('getFeatures')->willThrowException($exception);

        return new class ($this->createStub(UnleashClient::class), $repository) extends Unleash {
            public function __construct(UnleashClient $client, private UnleashRepository $repository)
            {
                parent::__construct($client);
            }

            protected function getRepository(): UnleashRepository
            {
                return $this->repository;
            }
        };
    }
}

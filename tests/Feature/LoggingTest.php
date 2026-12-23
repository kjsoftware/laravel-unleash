<?php

namespace JWebb\Unleash\Tests\Feature;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use JWebb\Unleash\Providers\ServiceProvider;
use JWebb\Unleash\Unleash;
use Monolog\Handler\TestHandler;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Unleash\Client\ContextProvider\DefaultUnleashContextProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Unleash\Client\Repository\UnleashRepository;
use Unleash\Client\Unleash as UnleashClient;

class LoggingTest extends TestCase
{
    private MockHandler $http;

    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->http = new MockHandler();

        $app['config']->set([
            'cache.default' => 'array',
            'features' => [],
            'unleash.url' => 'http://unleash.invalid/api/',
            'unleash.context_provider' => DefaultUnleashContextProvider::class,
            'unleash.automatic_registration' => false,
            'unleash.metrics' => false,
            'unleash.http_client_override' => [
                'enabled' => true,
                'config' => ['handler' => HandlerStack::create($this->http)],
            ],
            'logging.channels.unleash-test' => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'unleash.log_channel' => 'unleash-test',
        ]);
    }

    public function test_failed_fetch_without_stale_cache_is_logged_and_returns_the_default(): void
    {
        $this->http->append(new ConnectException(
            'Connection refused',
            new Request('GET', 'http://unleash.invalid/api/client/features'),
        ));

        self::assertFalse($this->app->make(Unleash::class)->isEnabled('test-flag'));

        $log = $this->testLog();
        self::assertTrue($log->hasErrorThatContains('Unleash: fetching features failed'));
        self::assertSame('Connection refused', $this->firstRecord($log, 'Unleash: fetching features failed')['context']['exception']->getMessage());
    }

    public function test_error_response_is_logged_as_a_failed_fetch(): void
    {
        $this->http->append(new Response(503));

        self::assertFalse($this->app->make(Unleash::class)->isEnabled('test-flag'));

        self::assertTrue($this->testLog()->hasErrorThatContains('Unleash: fetching features failed'));
    }

    public function test_failed_fetch_with_stale_cache_keeps_the_last_flag_list(): void
    {
        config(['unleash.cache.ttl' => 0]);
        $this->http->append(
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'version' => 2,
                'features' => [['name' => 'test-flag', 'enabled' => true, 'strategies' => [['name' => 'default']]]],
            ], JSON_THROW_ON_ERROR)),
            new Response(503),
        );
        $unleash = $this->app->make(Unleash::class);

        self::assertTrue($unleash->isEnabled('test-flag'));
        self::assertTrue($unleash->isEnabled('test-flag'));

        self::assertSame(0, $this->http->count());
        self::assertTrue($this->testLog()->hasErrorThatContains('Unleash: fetching features failed'));
    }

    public function test_unknown_feature_is_logged_as_info_only(): void
    {
        $this->http->append(new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'version' => 2,
            'features' => [['name' => 'test-flag', 'enabled' => true, 'strategies' => [['name' => 'default']]]],
        ], JSON_THROW_ON_ERROR)));

        $unleash = $this->app->make(Unleash::class);
        self::assertTrue($unleash->isEnabled('test-flag'));
        self::assertFalse($unleash->isEnabled('missing-flag'));

        $log = $this->testLog();
        self::assertTrue($log->hasInfoThatContains('Unleash: feature not found'));
        self::assertSame('missing-flag', $this->firstRecord($log, 'Unleash: feature not found')['context']['feature']);
        self::assertFalse($log->hasErrorRecords());
    }

    public function test_exception_from_the_client_is_logged_with_the_feature(): void
    {
        $client = $this->createStub(UnleashClient::class);
        $client->method('isEnabled')->willThrowException(new RuntimeException('Redis went away'));

        self::assertTrue((new Unleash($client))->isEnabled('test-flag', default: true));

        $record = $this->firstRecord($this->testLog(), 'Unleash: feature check failed');
        self::assertSame('ERROR', $record['level_name']);
        self::assertSame('test-flag', $record['context']['feature']);
        self::assertSame('Redis went away', $record['context']['exception']->getMessage());
    }

    public function test_default_log_channel_is_used_without_configuration(): void
    {
        config([
            'unleash.log_channel' => null,
            'logging.default' => 'unleash-test',
        ]);
        $client = $this->createStub(UnleashClient::class);
        $client->method('isEnabled')->willThrowException(new RuntimeException('boom'));

        (new Unleash($client))->isEnabled('test-flag');

        self::assertTrue($this->testLog()->hasErrorThatContains('Unleash: feature check failed'));
    }

    public function test_empty_log_channel_uses_the_default_channel(): void
    {
        config([
            'unleash.log_channel' => '',
            'logging.default' => 'unleash-test',
        ]);
        $client = $this->createStub(UnleashClient::class);
        $client->method('isEnabled')->willThrowException(new RuntimeException('boom'));

        (new Unleash($client))->isEnabled('test-flag');

        self::assertTrue($this->testLog()->hasErrorThatContains('Unleash: feature check failed'));
    }

    public function test_failing_logger_does_not_break_the_feature_check(): void
    {
        config(['unleash.log_channel' => 'does-not-exist', 'logging.channels.emergency' => null]);
        Log::shouldReceive('channel')->andThrow(new RuntimeException('log file not writable'));
        $client = $this->createStub(UnleashClient::class);
        $client->method('isEnabled')->willThrowException(new RuntimeException('boom'));

        self::assertTrue((new Unleash($client))->isEnabled('test-flag', default: true));
    }

    public function test_failed_feature_listing_is_logged(): void
    {
        $repository = $this->createStub(UnleashRepository::class);
        $repository->method('getFeatures')->willThrowException(new RuntimeException('Unleash unavailable'));

        self::assertSame([], $this->unleashWithRepository($repository)->getFeatures());

        $record = $this->firstRecord($this->testLog(), 'Unleash: listing features failed');
        self::assertSame('ERROR', $record['level_name']);
        self::assertSame('Unleash unavailable', $record['context']['exception']->getMessage());
    }

    public function test_failed_feature_listing_in_development_is_thrown_and_not_logged(): void
    {
        config(['app.env' => 'development']);
        $repository = $this->createStub(UnleashRepository::class);
        $repository->method('getFeatures')->willThrowException(new RuntimeException('Unleash unavailable'));

        try {
            $this->unleashWithRepository($repository)->getFeatures();
            self::fail('Expected the error to be thrown in development.');
        } catch (\Exception $e) {
            self::assertSame('Unleash error: Unleash unavailable', $e->getMessage());
        }

        self::assertFalse($this->testLog()->hasErrorRecords());
    }

    public function test_stale_ttl_is_taken_from_the_configuration(): void
    {
        self::assertSame(120, $this->staleTtlFor(120));
        self::assertSame(120, $this->staleTtlFor('120'));
    }

    #[DataProvider('invalidStaleTtls')]
    public function test_invalid_stale_ttl_keeps_the_sdk_default(mixed $ttl): void
    {
        self::assertSame(1800, $this->staleTtlFor($ttl));
    }

    public static function invalidStaleTtls(): array
    {
        return ['empty' => [''], 'zero' => [0], 'negative' => [-5], 'text' => ['a day']];
    }

    public function test_published_config_without_stale_ttl_gets_the_package_default(): void
    {
        $this->app['config']->set('unleash.cache', ['enabled' => true, 'ttl' => 30]);

        (new ServiceProvider($this->app))->register();

        self::assertEquals(86400, config('unleash.cache.stale_ttl'));
    }

    private function staleTtlFor(mixed $ttl): int
    {
        config(['unleash.cache.stale_ttl' => $ttl]);
        $this->app->forgetInstance(Unleash::class);

        $client = $this->app->make(Unleash::class)->client;
        $configuration = (new \ReflectionProperty($client, 'configuration'))->getValue($client);

        return $configuration->getStaleTtl();
    }

    private function unleashWithRepository(UnleashRepository $repository): Unleash
    {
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

    private function testLog(): TestHandler
    {
        return Log::channel('unleash-test')->getLogger()->getHandlers()[0];
    }

    private function firstRecord(TestHandler $log, string $message): array
    {
        foreach ($log->getRecords() as $record) {
            $record = is_array($record) ? $record : $record->toArray();
            if (str_contains($record['message'], $message)) {
                return $record;
            }
        }

        self::fail("No log record containing '{$message}'.");
    }
}

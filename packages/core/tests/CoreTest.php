<?php

declare(strict_types=1);

namespace Kongono\Core\Tests;

use Kongono\Core\Async\Async;
use Kongono\Core\Cache\FileCache;
use Kongono\Core\Cache\MemoryCache;
use Kongono\Core\Cache\RedisCache;
use Kongono\Core\Cache\RedisClient;
use Kongono\Core\Clock\ClockInterface;
use Kongono\Core\Clock\FrozenClock;
use Kongono\Core\Clock\SystemClock;
use Kongono\Core\Config;
use Kongono\Core\Container;
use Kongono\Core\ContainerException;
use Kongono\Core\CoreException;
use Kongono\Core\Diagnostics\Diagnostic;
use Kongono\Core\Diagnostics\Disclosure;
use Kongono\Core\Diagnostics\SecretScrubber;
use Kongono\Core\EnvLoader;
use Kongono\Core\Events\EventDispatcher;
use Kongono\Core\Features\FeatureManager;
use Kongono\Core\Graph\ApplicationGraph;
use Kongono\Core\Graph\RouteNode;
use Kongono\Core\Graph\ServiceNode;
use Kongono\Core\Health\HealthCheck;
use Kongono\Core\I18n\Translator;
use Kongono\Core\Kernel;
use Kongono\Core\KernelState;
use Kongono\Core\Log\Logger;
use Kongono\Core\Notifications\MemoryNotificationChannel;
use Kongono\Core\Notifications\Notification;
use Kongono\Core\Notifications\NotificationChannelInterface;
use Kongono\Core\Notifications\NotificationDispatcher;
use Kongono\Core\OperationScope;
use Kongono\Core\Resilience\CircuitBreaker;
use Kongono\Core\Resilience\CircuitState;
use Kongono\Core\Resilience\Retry;
use Kongono\Core\Telemetry\Metrics;
use Kongono\Core\Telemetry\Tracer;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CoreTest extends TestCase
{
    public function testKernelRunsOperationsWithLifoCleanupAndShutdownGuard(): void
    {
        $kernel = new Kernel();
        self::assertSame(KernelState::Unbooted, $kernel->state());
        $kernel->boot();
        self::assertSame(KernelState::Booted, $kernel->state());

        $log = [];
        $result = $kernel->runOperation(static function (OperationScope $scope) use (&$log): string {
            $scope->defer(static function () use (&$log): void {
                $log[] = 'first';
            });
            $scope->defer(static function () use (&$log): void {
                $log[] = 'second';
            });

            return $scope->id;
        });

        self::assertSame('op-1', $result);
        self::assertSame(['second', 'first'], $log);
        self::assertSame(0, $kernel->activeOperationCount());

        $scope = $kernel->beginOperation();
        try {
            $kernel->shutdown();
            self::fail('Expected shutdown to fail while operation is active.');
        } catch (CoreException) {
            // Expected
        }
        $kernel->endOperation($scope);
        $kernel->shutdown();
        self::assertSame(KernelState::Shutdown, $kernel->state());
    }

    public function testContainerSupportsSingletonScopedTransientAutowiringAndCycleDetection(): void
    {
        $container = new Container();
        $container->singleton('single', static fn(): stdClass => new stdClass());
        $container->scoped('req', static fn(): stdClass => new stdClass());
        $container->bind('trans', static fn(): stdClass => new stdClass());

        self::assertSame($container->get('single'), $container->get('single'));
        $req1 = $container->get('req');
        self::assertSame($req1, $container->get('req'));
        $container->resetScope();
        self::assertNotSame($req1, $container->get('req'));
        self::assertNotSame($container->get('trans'), $container->get('trans'));

        $container->bind('a', static fn(Container $c): mixed => $c->get('b'));
        $container->bind('b', static fn(Container $c): mixed => $c->get('a'));

        $this->expectException(ContainerException::class);
        $container->get('a');
    }

    public function testConfigDotAccessAndTyping(): void
    {
        $config = new Config([
            'app' => ['name' => 'Kongono', 'debug' => 'true', 'port' => '8080'],
        ]);

        self::assertTrue($config->has('app.name'));
        self::assertFalse($config->has('app.missing'));
        self::assertSame('Kongono', $config->string('app.name'));
        self::assertTrue($config->bool('app.debug'));
        self::assertSame(8080, $config->int('app.port'));
    }

    public function testDiagnosticExposesOnlySafeFieldsAndScrubsSecrets(): void
    {
        $diag = new Diagnostic(
            id: 'KGN-TEST-001',
            title: 'Auth error',
            remediation: 'Check token',
            fields: [
                'hint' => ['value' => 'Failed with Bearer eyJhbGciOiJIUzI1NiJ9.abc.def and sk-proj-1234567890abcdef1234', 'disclosure' => Disclosure::Safe],
                'raw_secret' => ['value' => 'super-secret-value', 'disclosure' => Disclosure::Protected],
            ],
        );

        $safe = $diag->toSafeArray();
        self::assertArrayHasKey('hint', $safe['fields']);
        self::assertArrayNotHasKey('raw_secret', $safe['fields']);
        self::assertStringNotContainsString('sk-proj-1234567890abcdef1234', (string) $safe['fields']['hint']);
        self::assertStringContainsString('[REDACTED]', (string) $safe['fields']['hint']);
        self::assertStringNotContainsString('secret123', SecretScrubber::scrub('password=secret123'));

        // URI/DSN credentials, webhook signing secrets, and non-secret URLs
        self::assertSame(
            'postgres://[REDACTED]@db.internal:5432/prod',
            SecretScrubber::scrub('postgres://admin:super_secret_pw@db.internal:5432/prod'),
        );
        self::assertSame(
            'mysql://[REDACTED]@127.0.0.1:3306/app',
            SecretScrubber::scrub('mysql://root:hunter2@127.0.0.1:3306/app'),
        );
        self::assertSame(
            'redis://[REDACTED]@127.0.0.1:6379/0',
            SecretScrubber::scrub('redis://:cachepass99@127.0.0.1:6379/0'),
        );
        self::assertSame(
            'sig=[REDACTED]',
            SecretScrubber::scrub('sig=whsec_stripe_demo_4a89025693b85fce49f6'),
        );
        self::assertSame(
            'https://example.com:8443/@ada',
            SecretScrubber::scrub('https://example.com:8443/@ada'),
        );
        self::assertSame(
            'redis://127.0.0.1:6379/0',
            SecretScrubber::scrub('redis://127.0.0.1:6379/0'),
        );

        // v1.2.0: key-preserving scrub (zero double brackets), PEM keys, Stripe live keys, and recursive scrubArray()
        self::assertSame(
            'OPENAI_API_KEY=[REDACTED]',
            SecretScrubber::scrub('OPENAI_API_KEY=sk-proj-aBcDeFgHiJkLmNoPqRsTuVwXyZ123456'),
        );
        self::assertSame(
            'STRIPE_WEBHOOK_SECRET=[REDACTED]',
            SecretScrubber::scrub('STRIPE_WEBHOOK_SECRET=whsec_9f8e7d6c5b4a3210fedcba9876543210'),
        );
        self::assertSame(
            'leaked [REDACTED] key',
            SecretScrubber::scrub('leaked gsk_1234567890abcdefghijKLMN key'),
        );
        self::assertSame(
            'Authorization: Bearer [REDACTED]',
            SecretScrubber::scrub('Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.abc.def'),
        );
        self::assertSame(
            '[REDACTED_PRIVATE_KEY]',
            SecretScrubber::scrub("-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\n-----END RSA PRIVATE KEY-----"),
        );

        $scrubbedArr = SecretScrubber::scrubArray([
            'user' => 'maya',
            'password' => 'hunter2',
            'stripe_api_key' => 'sk_live_1234567890abcdef1234',
            'nested' => ['dsn' => 'postgres://admin:secretpw@db:5432/app'],
        ]);
        self::assertSame('maya', $scrubbedArr['user']);
        self::assertSame('[REDACTED]', $scrubbedArr['password']);
        self::assertSame('[REDACTED]', $scrubbedArr['stripe_api_key']);
        self::assertIsArray($scrubbedArr['nested']);
        self::assertSame('postgres://[REDACTED]@db:5432/app', $scrubbedArr['nested']['dsn']);
    }

    public function testEventDispatcherPreservesOrderAndBlocksReentrancy(): void
    {
        $dispatcher = new EventDispatcher();
        $order = [];
        $dispatcher->listen(stdClass::class, static function (stdClass $e) use (&$order): void {
            $order[] = 'a';
        });
        $dispatcher->listen(stdClass::class, static function (stdClass $e) use (&$order): void {
            $order[] = 'b';
        });

        $dispatcher->dispatch(new stdClass());
        self::assertSame(['a', 'b'], $order);

        $reentrant = new EventDispatcher();
        $reentrant->listen(stdClass::class, static function (stdClass $e) use ($reentrant): void {
            $reentrant->dispatch($e);
        });

        $this->expectException(CoreException::class);
        $reentrant->dispatch(new stdClass());
    }

    public function testApplicationGraphSerializesToJson(): void
    {
        $graph = new ApplicationGraph(
            appName: 'Demo',
            basePath: '/app',
            routes: [new RouteNode(['GET'], '/', 'HomeController::index', 'home')],
            services: [new ServiceNode('App\\Repo', 'singleton')],
            middleware: ['App\\TimingMiddleware'],
            views: ['home'],
            configKeys: ['app'],
        );

        $decoded = json_decode($graph->toJson(), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('Demo', $decoded['app']);
        self::assertCount(1, $decoded['routes']);
    }

    public function testEnvLoaderLoggerAndCachesWork(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kongono-core-test-' . bin2hex(random_bytes(5));
        mkdir($tmp, 0o777, true);
        $envFile = $tmp . DIRECTORY_SEPARATOR . '.env';
        file_put_contents($envFile, "KONGONO_TEST_FOO=\"hello world\"\n# comment\nKONGONO_TEST_NUM=42\n");

        try {
            $loaded = EnvLoader::load($envFile, overwrite: true);
            self::assertSame('hello world', $loaded['KONGONO_TEST_FOO']);
            self::assertSame('42', Config::env('KONGONO_TEST_NUM'));

            $logger = new Logger('test', retainInMemory: true);
            $logger->error('Failed for {user} with sk-proj-1234567890abcdef1234', [
                'user' => 'ada',
                'api_key' => 'super-secret',
            ]);
            $records = $logger->records();
            self::assertCount(1, $records);
            self::assertStringContainsString('ada', $records[0]['message']);
            self::assertStringNotContainsString('sk-proj-1234567890abcdef1234', $records[0]['message']);
            self::assertSame('[REDACTED]', $records[0]['context']['api_key']);

            $memCache = new MemoryCache(maxEntries: 2);
            $memCache->set('k1', 'v1', ttlSeconds: 60, now: 100);
            self::assertSame('v1', $memCache->get('k1', null, now: 120));
            self::assertNull($memCache->get('k1', null, now: 161));

            $fileCache = new FileCache($tmp . DIRECTORY_SEPARATOR . 'cache');
            $computed = $fileCache->remember('answer', 60, static fn(): int => 42);
            self::assertSame(42, $computed);
            self::assertSame(42, $fileCache->get('answer'));
            $fileCache->clear();
            self::assertFalse($fileCache->has('answer'));
        } finally {
            foreach (glob($tmp . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmp . DIRECTORY_SEPARATOR . 'cache');
            @unlink($envFile);
            @rmdir($tmp);
        }
    }

    public function testMetricsPrometheusExportAndTracerServerTiming(): void
    {
        $metrics = new Metrics();
        $metrics->increment('kongono_http_requests_total', ['method' => 'GET', 'status' => '200']);
        $metrics->increment('kongono_http_requests_total', ['method' => 'GET', 'status' => '200']);
        $metrics->gauge('kongono_active_workers', 4.0);
        $metrics->observe('kongono_request_ms', 12.5, ['route' => 'home']);

        self::assertSame(2.0, $metrics->counterValue('kongono_http_requests_total', ['status' => '200', 'method' => 'GET']));
        $prom = $metrics->toPrometheus();
        self::assertStringContainsString('kongono_http_requests_total{method="GET",status="200"} 2', $prom);
        self::assertStringContainsString('kongono_active_workers 4', $prom);
        self::assertStringContainsString('kongono_request_ms_count{route="home"} 1', $prom);

        $tracer = new Tracer();
        $val = $tracer->span('db_query', static fn(): int => 123);
        self::assertSame(123, $val);
        self::assertStringContainsString('db_query;dur=', $tracer->toServerTimingHeader());
    }

    public function testTranslatorInterpolationPluralizationAndNegotiation(): void
    {
        $translator = (new Translator('en'))
            ->addMessages('en', [
                'welcome' => 'Hello, :name!',
                'items' => 'No items|One item|:count items',
                'files' => '1 file|:count files',
                'only_en' => 'English fallback',
            ])
            ->addMessages('fr', [
                'welcome' => 'Bonjour, :name !',
            ]);

        self::assertSame('Hello, Ada!', $translator->get('welcome', ['name' => 'Ada']));
        self::assertSame('Bonjour, Ada !', $translator->get('welcome', ['name' => 'Ada'], 'fr-CA'));
        self::assertSame('English fallback', $translator->get('only_en', [], 'fr'));
        self::assertSame('missing.key', $translator->get('missing.key'));

        self::assertSame('No items', $translator->choice('items', 0));
        self::assertSame('One item', $translator->choice('items', 1));
        self::assertSame('5 items', $translator->choice('items', 5));
        self::assertSame('1 file', $translator->choice('files', 1));
        self::assertSame('3 files', $translator->choice('files', 3));

        self::assertSame('fr', $translator->negotiate('de-DE, fr-CA;q=0.9, en;q=0.8'));
        self::assertSame('en', $translator->negotiate('es-MX'));
    }

    public function testHealthCheckReportsOkAndDegradedWithScrubbedErrors(): void
    {
        $healthy = (new HealthCheck())
            ->check('db', static fn(): bool => true)
            ->check('cache', static fn(): bool => true)
            ->run();

        self::assertSame('ok', $healthy['status']);
        self::assertTrue($healthy['healthy']);
        self::assertTrue($healthy['checks']['db']['ok']);

        $degradedHidden = (new HealthCheck())
            ->check('ok_probe', static fn(): bool => true)
            ->check('false_probe', static fn(): bool => false)
            ->check('crash_probe', static function (): bool {
                throw new CoreException('Failed auth password=supersecretvalue at 10.0.0.5:6379');
            })
            ->run();

        self::assertSame('degraded', $degradedHidden['status']);
        self::assertFalse($degradedHidden['healthy']);
        self::assertFalse($degradedHidden['checks']['false_probe']['ok']);
        self::assertFalse($degradedHidden['checks']['crash_probe']['ok']);
        self::assertSame('Health check failed.', $degradedHidden['checks']['crash_probe']['error'] ?? null);

        $degraded = (new HealthCheck(exposeErrors: true))
            ->check('crash_probe', static function (): bool {
                throw new CoreException('Failed auth password=supersecretvalue');
            })
            ->run();

        self::assertArrayHasKey('error', $degraded['checks']['crash_probe']);
        self::assertStringNotContainsString('supersecretvalue', $degraded['checks']['crash_probe']['error']);
        self::assertStringContainsString('[REDACTED]', $degraded['checks']['crash_probe']['error']);
    }

    public function testRedisClientRespProtocolAndRedisCache(): void
    {
        self::assertSame("*2\r\n\$3\r\nGET\r\n\$3\r\nfoo\r\n", RedisClient::encodeCommand('GET', 'foo'));

        $domain = '\\' === DIRECTORY_SEPARATOR ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$clientSock, $serverSock] = $pair;

        // Preload deterministic RESP2/RESP3 replies onto the peer socket buffer
        $payload = json_encode(['name' => 'Kongono'], JSON_THROW_ON_ERROR);
        fwrite(
            $serverSock,
            "+PONG\r\n"
            . "+OK\r\n"
            . '$' . strlen($payload) . "\r\n" . $payload . "\r\n"
            . ":1\r\n"
            . "$-1\r\n"
            . "+OK\r\n"
            . "*1\r\n\$16\r\nkongono:cache:k1\r\n"
            . ":1\r\n",
        );

        try {
            $redis = RedisClient::fromStream($clientSock);
            self::assertSame('PONG', $redis->ping());

            $cache = new RedisCache($redis);
            $cache->set('k1', ['name' => 'Kongono'], ttlSeconds: 60);
            self::assertSame(['name' => 'Kongono'], $cache->get('k1'));
            self::assertTrue($cache->has('k1'));

            // remember() miss computes & stores value
            $computed = $cache->remember('k2', 60, static fn(): string => 'computed');
            self::assertSame('computed', $computed);

            // clear() only deletes prefixed keys
            $cache->clear();
            $redis->close();
        } finally {
            fclose($serverSock);
        }
    }

    public function testFeatureManagerRolloutsOverridesAndNotificationsDispatcher(): void
    {
        $cache = new MemoryCache();
        $features = (new FeatureManager($cache))
            ->define('ai_tutor', static fn(?string $scope): bool => 'pro' === $scope)
            ->rollout('new_checkout', 50);

        self::assertTrue($features->active('ai_tutor', 'pro'));
        self::assertFalse($features->active('ai_tutor', 'free'));
        self::assertFalse($features->active('unknown_flag'));

        // Scoped override beats resolver; deterministic rollout repeats identically
        $features->enable('ai_tutor', 'free');
        self::assertTrue($features->active('ai_tutor', 'free'));
        $first = $features->active('new_checkout', 'user-42');
        self::assertSame($first, $features->active('new_checkout', 'user-42'));
        self::assertArrayHasKey('ai_tutor', $features->all('pro'));

        // Multi-channel NotificationDispatcher isolates failing channels and scrubs secrets
        $memoryChannel = new MemoryNotificationChannel('in_app');
        $failingChannel = new class implements NotificationChannelInterface {
            public function name(): string
            {
                return 'sms';
            }

            public function send(array $recipient, Notification $notification): void
            {
                throw new CoreException('SMS provider error token=secret_abc123');
            }
        };

        $dispatcher = (new NotificationDispatcher())
            ->registerChannel($memoryChannel)
            ->registerChannel($failingChannel);

        $results = $dispatcher->send(
            ['user_id' => 'u-1'],
            new Notification('invoice.paid', 'Paid!', 'Your invoice was paid.'),
            ['in_app', 'sms', 'missing'],
        );

        self::assertTrue($results['in_app']['ok']);
        self::assertCount(1, $memoryChannel->sent());
        self::assertFalse($results['sms']['ok']);
        self::assertStringNotContainsString('secret_abc123', $results['sms']['error'] ?? '');
        self::assertStringContainsString('[REDACTED]', $results['sms']['error'] ?? '');
        self::assertFalse($results['missing']['ok']);
    }

    public function testRetryExponentialBackoffAndCircuitBreakerLifecycle(): void
    {
        $delays = [];
        $result = Retry::run(
            static function (int $attempt): string {
                if ($attempt < 3) {
                    throw new CoreException('Transient timeout');
                }

                return 'recovered';
            },
            maxAttempts: 4,
            baseDelayMs: 10,
            sleeper: static function (int $ms) use (&$delays): void {
                $delays[] = $ms;
            },
        );

        self::assertSame('recovered', $result);
        self::assertSame([10, 20], $delays);

        // CircuitBreaker Closed -> Open -> fails fast -> HalfOpen -> Closed
        $cb = new CircuitBreaker('stripe-api', failureThreshold: 2, recoveryTimeoutSeconds: 30);
        self::assertSame(CircuitState::Closed, $cb->state(1000));

        for ($i = 0; $i < 2; ++$i) {
            try {
                $cb->call(static function (): never {
                    throw new CoreException('Upstream 503');
                }, now: 1000 + $i);
            } catch (CoreException) {
                // Expected failure
            }
        }
        self::assertSame(CircuitState::Open, $cb->state(1010));

        // Open circuit fails fast without invoking callback
        $invoked = false;
        try {
            $cb->call(static function () use (&$invoked): string {
                $invoked = true;

                return 'should-not-run';
            }, now: 1015);
            self::fail('Expected open circuit to fail fast.');
        } catch (CoreException $e) {
            self::assertFalse($invoked);
            self::assertStringContainsString('OPEN', $e->getMessage());
        }

        // After recovery cooldown elapses, HalfOpen probe succeeds and closes circuit
        self::assertSame(CircuitState::HalfOpen, $cb->state(1035));
        $recovered = $cb->call(static fn(): string => 'ok', now: 1035);
        self::assertSame('ok', $recovered);
        self::assertSame(CircuitState::Closed, $cb->state(1035));
        self::assertSame(0, $cb->consecutiveFailures());
    }

    public function testAsyncFibersAllRaceMapAndAllSettled(): void
    {
        // Cooperative interleaving across Fibers preserves key order
        $trace = [];
        $results = Async::all([
            'first' => static function () use (&$trace): string {
                $trace[] = 'a1';
                Async::suspend();
                $trace[] = 'a2';

                return 'A';
            },
            'second' => static function () use (&$trace): string {
                $trace[] = 'b1';
                Async::suspend();
                $trace[] = 'b2';

                return 'B';
            },
        ]);

        self::assertSame(['first' => 'A', 'second' => 'B'], $results);
        self::assertSame(['a1', 'b1', 'a2', 'b2'], $trace);

        // Async::race resolves to whichever Fiber finishes first
        $winner = Async::race([
            'slow' => static function (): string {
                Async::suspend();
                Async::suspend();

                return 'slow';
            },
            'fast' => static function (): string {
                Async::suspend();

                return 'fast';
            },
        ]);
        self::assertSame('fast', $winner);

        // Async::map transforms items concurrently preserving keys
        $doubled = Async::map(['x' => 3, 'y' => 7], static function (int $v): int {
            Async::suspend();

            return $v * 2;
        });
        self::assertSame(['x' => 6, 'y' => 14], $doubled);

        // Async::allSettled isolates exceptions without aborting siblings
        $settled = Async::allSettled([
            'ok' => static fn(): int => 42,
            'boom' => static function (): int {
                throw new CoreException('isolated');
            },
        ]);
        self::assertTrue($settled['ok']['ok']);
        self::assertSame(42, $settled['ok']['value']);
        self::assertFalse($settled['boom']['ok']);
        self::assertSame('isolated', $settled['boom']['error']->getMessage());

        // Calling Async::suspend() outside a Fiber is a safe no-op
        self::assertSame('pass', Async::suspend('pass'));
    }

    public function testRedisClientRejectsOversizedRespBulkStringDos(): void
    {
        $domain = '\\' === DIRECTORY_SEPARATOR ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$serverSock, $clientSock] = $pair;
        fwrite($serverSock, "$999999999\r\n");

        try {
            $redis = RedisClient::fromStream($clientSock);
            $this->expectException(CoreException::class);
            $this->expectExceptionMessage('exceeds maximum bound');
            $redis->get('boom');
        } finally {
            if (is_resource($serverSock)) {
                fclose($serverSock);
            }
            if (is_resource($clientSock)) {
                fclose($clientSock);
            }
        }
    }

    public function testRound3SecretScrubberLoggerAtomicCacheFeaturesAndEnvLoaderHardening(): void
    {
        // 1. SecretScrubber: JSON-quoted, Basic auth, Cookie, APP_KEY, Resend, truncated PEM, camelCase, Throwable
        $raw = 'Authorization: Basic dXNlcjpwYXNz | Cookie: sid=abc123 | {"password":"s3cr3t","apiKey":"re_9999999999999999"} | APP_KEY=base64:abcdef123456 | -----BEGIN PRIVATE KEY-----MIIEvQIBADAN';
        $scrubbed = SecretScrubber::scrub($raw);
        self::assertStringNotContainsString('dXNlcjpwYXNz', $scrubbed);
        self::assertStringNotContainsString('sid=abc123', $scrubbed);
        self::assertStringNotContainsString('s3cr3t', $scrubbed);
        self::assertStringNotContainsString('re_9999999999999999', $scrubbed);
        self::assertStringNotContainsString('base64:abcdef123456', $scrubbed);
        self::assertStringNotContainsString('MIIEvQIBADAN', $scrubbed);

        $scrubbedArr = SecretScrubber::scrubArray([
            'clientSecret' => 'top-secret',
            'nestedErr' => new CoreException('Bearer super_secret_tok_999'),
        ]);
        self::assertSame('[REDACTED]', $scrubbedArr['clientSecret']);
        self::assertIsString($scrubbedArr['nestedErr']);
        self::assertStringNotContainsString('super_secret_tok_999', $scrubbedArr['nestedErr']);

        // Diagnostic::toSafeArray() scrubs title and remediation too
        $diag = new Diagnostic('KGN-TEST', 'Failed with token=abc_secret_xyz', 'Use password=my_pass_123');
        $safe = $diag->toSafeArray();
        self::assertStringNotContainsString('abc_secret_xyz', $safe['title']);
        self::assertStringNotContainsString('my_pass_123', $safe['remediation']);

        // 2. Logger: redacts {password} BEFORE interpolation AND survives invalid UTF-8 bytes
        $logBuffer = fopen('php://memory', 'r+b');
        self::assertIsResource($logBuffer);
        try {
            $logger = new Logger('sec', stream: $logBuffer, retainInMemory: true);
            $logger->warning("Auth fail for {password} with raw \xFF\xFE bytes", ['password' => 'hunter2_plain']);
            $rec = $logger->records()[0];
            self::assertStringNotContainsString('hunter2_plain', $rec['message']);
            self::assertSame('[REDACTED]', $rec['context']['password']);
            rewind($logBuffer);
            $jsonLine = (string) stream_get_contents($logBuffer);
            self::assertNotSame('', trim($jsonLine));
            self::assertStringNotContainsString('hunter2_plain', $jsonLine);
        } finally {
            fclose($logBuffer);
        }

        // 3. HealthCheck defaults to nondisclosing generic error text
        $health = (new HealthCheck())->check('db', static function (): bool {
            throw new CoreException('SQLSTATE[08006]: could not connect to 10.0.0.42:5432');
        });
        $report = $health->run();
        self::assertSame('degraded', $report['status']);
        self::assertSame('Health check failed.', $report['checks']['db']['error'] ?? '');
        self::assertStringNotContainsString('10.0.0.42', $report['checks']['db']['error'] ?? '');

        // 4. AtomicCacheInterface on MemoryCache & FileCache (add, increment, pull)
        $mem = new MemoryCache();
        self::assertTrue($mem->add('lock:1', 'owner-a', 60));
        self::assertFalse($mem->add('lock:1', 'owner-b', 60));
        self::assertSame(1, $mem->increment('rate:1', 1, 60));
        self::assertSame(2, $mem->increment('rate:1', 1, 60));
        self::assertSame('owner-a', $mem->pull('lock:1'));
        self::assertNull($mem->pull('lock:1'));

        $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kongono-fcache-r3-' . bin2hex(random_bytes(5));
        try {
            $fc = new FileCache($cacheDir);
            self::assertTrue($fc->add('once', 'tok-1', 60));
            self::assertFalse($fc->add('once', 'tok-2', 60));
            self::assertSame(1, $fc->increment('hits', 1, 60));
            self::assertSame(3, $fc->increment('hits', 2, 60));
            self::assertSame('tok-1', $fc->pull('once'));
            self::assertNull($fc->pull('once'));
        } finally {
            foreach (glob($cacheDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($cacheDir);
        }

        // 5. FeatureManager prevents `__global__` scope key collision
        $fm = new FeatureManager();
        $fm->define('beta', static fn(): bool => false);
        $fm->enable('beta', '__global__');
        self::assertFalse($fm->active('beta'));
        self::assertTrue($fm->active('beta', '__global__'));

        // 6. EnvLoader blocks dangerous SAPI/OS variables (REMOTE_ADDR, HTTP_HOST, LD_PRELOAD)
        $envFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kongono-env-r3-' . bin2hex(random_bytes(5)) . '.env';
        file_put_contents($envFile, "SAFE_R3_FLAG=ok\nREMOTE_ADDR=127.0.0.1\nHTTP_HOST=evil.test\nLD_PRELOAD=/tmp/pwn.so\n");
        try {
            $loaded = EnvLoader::load($envFile, overwrite: true);
            self::assertSame(['SAFE_R3_FLAG' => 'ok'], $loaded);
            self::assertArrayNotHasKey('REMOTE_ADDR', $loaded);
            self::assertArrayNotHasKey('HTTP_HOST', $loaded);
            self::assertArrayNotHasKey('LD_PRELOAD', $loaded);
        } finally {
            unset($_ENV['SAFE_R3_FLAG'], $_SERVER['SAFE_R3_FLAG']);
            @unlink($envFile);
        }
    }

    public function testRound4SecretScrubberBacktrackProofRedisHostMetricsContainerCaptiveRetryAndLoggerHardening(): void
    {
        // 1. SecretScrubber resists PCRE backtrack bypass (1.1 MB after truncated PEM & 1M alphanumeric blob),
        // handles escaped quotes, scrubs non-Stringable objects, secretAccessKey, session_id, smtps://, sk_test_, X-Amz-Signature
        $hugePem = "-----BEGIN RSA PRIVATE KEY-----\nMIIE_SECRET_KEY_DATA\n" . str_repeat('A', 1_100_000);
        self::assertSame('[REDACTED_PRIVATE_KEY]', SecretScrubber::scrub($hugePem));

        $hugePrefix = str_repeat('a', 1_000_000) . ' password=SECRET_TAIL_99';
        self::assertStringNotContainsString('SECRET_TAIL_99', SecretScrubber::scrub($hugePrefix));

        $escapedJson = '{"password":"abc\"SUPER_SECRET_TAIL","secretAccessKey":"AWS_SEC_99","session_id":"SID_99"} | smtps://u:p@ss@mail.test:465 | sk_test_1234567890abcdef12 | ?X-Amz-Signature=deadbeef1234';
        $scrubbed = SecretScrubber::scrub($escapedJson);
        self::assertStringNotContainsString('SUPER_SECRET_TAIL', $scrubbed);
        self::assertStringNotContainsString('AWS_SEC_99', $scrubbed);
        self::assertStringNotContainsString('SID_99', $scrubbed);
        self::assertStringNotContainsString('p@ss', $scrubbed);
        self::assertStringNotContainsString('sk_test_1234567890abcdef12', $scrubbed);
        self::assertStringNotContainsString('deadbeef1234', $scrubbed);

        $obj = new class {
            public string $apiKey = 'sk-live-secret-1234567890abcdef';
        };
        $scrubbedObjArr = SecretScrubber::scrubArray(['payload' => $obj]);
        self::assertIsString($scrubbedObjArr['payload']);
        self::assertStringNotContainsString('sk-live-secret', $scrubbedObjArr['payload']);

        // 2. RedisClient blocks socket authority port-override injection (`127.0.0.1:60130#`) and non-numeric RESP lengths
        try {
            RedisClient::connect('127.0.0.1:60130#', 6379);
            self::fail('Expected RedisClient::connect to reject port-override host.');
        } catch (CoreException $e) {
            self::assertStringContainsString('Unsafe Redis host', $e->getMessage());
        }

        // 3. FeatureManager global kill-switch is NEVER evicted by high-cardinality scoped overrides
        $fm = new FeatureManager();
        $fm->define('risky', static fn(): bool => true);
        $fm->disable('risky');
        for ($i = 0; $i < 2100; ++$i) {
            $fm->enable('other', 'user-' . $i);
        }
        self::assertFalse($fm->active('risky'));

        // 4. Container rejects captive scoped dependency inside a singleton
        $container = new Container();
        $container->scoped('req.tenant', static fn(): object => new \stdClass());
        $container->singleton('bad.singleton', static fn(Container $c): object => (object) ['t' => $c->get('req.tenant')]);
        try {
            $container->get('bad.singleton');
            self::fail('Expected captive scoped dependency inside singleton to throw ContainerException.');
        } catch (ContainerException $e) {
            self::assertStringContainsString('Captive scoped dependency', $e->getMessage());
        }

        // 5. Metrics rejects Prometheus exposition newline injection
        $metrics = new Metrics();
        try {
            $metrics->increment("evil 1\nfake_metric");
            self::fail('Expected invalid Prometheus metric name to throw.');
        } catch (CoreException) {
            self::addToAssertionCount(1);
        }

        // 6. Retry caps exponential backoff cleanly (no float TypeError at attempt 60+)
        $delays = [];
        try {
            Retry::run(
                static function (): never {
                    throw new CoreException('boom');
                },
                maxAttempts: 62,
                baseDelayMs: 100,
                sleeper: static function (int $ms) use (&$delays): void {
                    $delays[] = $ms;
                },
                maxDelayMs: 5000,
            );
        } catch (CoreException) {
            // Expected after 62 attempts
        }
        self::assertCount(61, $delays);
        self::assertSame(5000, $delays[60]);

        // 7. Logger survives INF/NAN floats without JsonException and strips OSC ANSI escape sequences
        $buf = fopen('php://memory', 'r+b');
        self::assertIsResource($buf);
        try {
            $logger = new Logger('r4', stream: $buf, retainInMemory: true);
            $logger->info("Hi \x1b]0;PWNED\x07", ['ratio' => INF, 'nan' => NAN]);
            self::assertSame('INF', $logger->records()[0]['context']['ratio']);
            self::assertSame('NAN', $logger->records()[0]['context']['nan']);
            self::assertStringNotContainsString("\x1b]", $logger->records()[0]['message']);
        } finally {
            fclose($buf);
        }

        // 8. EnvLoader blocks HTTPS_PROXY, CURL_CA_BUNDLE, PHPRC, PATH, PHP_INI_*
        $envFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kongono-env-r4-' . bin2hex(random_bytes(5)) . '.env';
        file_put_contents($envFile, "HTTPS_PROXY=http://evil:8080\nCURL_CA_BUNDLE=/tmp/evil.pem\nPHPRC=/tmp\nPATH=/evil\nPHP_INI_FOO=1\nGOOD_R4=ok\n");
        try {
            $loaded = EnvLoader::load($envFile, overwrite: true);
            self::assertSame(['GOOD_R4' => 'ok'], $loaded);
        } finally {
            unset($_ENV['GOOD_R4'], $_SERVER['GOOD_R4']);
            @unlink($envFile);
        }
    }

    public function testRedisClientAutoReconnectContainerHasBindingAndCacheFactory(): void
    {
        // 1. RedisClient transparently reconnects once when a persistent worker socket drops
        $domain = '\\' === DIRECTORY_SEPARATOR ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair1 = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pair2 = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair1);
        self::assertIsArray($pair2);
        [$c1, $s1] = $pair1;
        [$c2, $s2] = $pair2;

        // Immediately close server side of socket 1 to simulate an idle disconnect / EOF
        fclose($s1);
        fwrite($s2, "+PONG\r\n");

        $reconnectCount = 0;
        try {
            $redis = RedisClient::fromStream($c1, static function () use (&$reconnectCount, $c2) {
                ++$reconnectCount;

                return $c2;
            });
            self::assertSame('PONG', $redis->ping());
            self::assertSame(1, $reconnectCount);
            $redis->close();
        } finally {
            fclose($s2);
        }

        // 2. Container::hasBinding() is O(1) and cached autowiring resolves repeatedly cleanly
        $container = new Container();
        $container->instance(\stdClass::class, (object) ['ok' => true]);
        self::assertTrue($container->hasBinding(\stdClass::class));
        self::assertFalse($container->hasBinding(MemoryCache::class));
        $cA = $container->make(MemoryCache::class);
        $cB = $container->make(MemoryCache::class);
        self::assertInstanceOf(MemoryCache::class, $cA);
        self::assertInstanceOf(MemoryCache::class, $cB);

        // 3. CacheFactory falls back to FileCache when REDIS_URL is unset
        $tmpCacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kongono-cache-factory-' . bin2hex(random_bytes(4));
        try {
            $factoryCache = \Kongono\Core\Cache\CacheFactory::fromEnv($tmpCacheDir, redisUrlOverride: '');
            self::assertInstanceOf(FileCache::class, $factoryCache);
        } finally {
            @rmdir($tmpCacheDir);
        }
    }

    public function testSystemClockAndFrozenClockTimeTravelAndIsolation(): void
    {
        $sys = new SystemClock();
        self::assertInstanceOf(ClockInterface::class, $sys);
        self::assertSame('UTC', $sys->now()->getTimezone()->getName());
        self::assertGreaterThan(1_700_000_000, $sys->timestamp());

        $clockA = FrozenClock::at('2026-11-22 12:00:00');
        $clockB = FrozenClock::at(1_700_000_000);
        self::assertSame('2026-11-22T12:00:00+00:00', $clockA->now()->format(DATE_ATOM));
        self::assertSame(1_700_000_000, $clockB->timestamp());

        // Traveling on clockA has ZERO effect on clockB (instance-scoped, zero statics)
        $clockA->advanceSeconds(30)->advanceMinutes(5)->advanceHours(2)->advanceDays(1);
        self::assertSame('2026-11-23T14:05:30+00:00', $clockA->now()->format(DATE_ATOM));
        self::assertSame(1_700_000_000, $clockB->timestamp());

        $clockA->rewindSeconds(30);
        self::assertSame('2026-11-23T14:05:00+00:00', $clockA->now()->format(DATE_ATOM));

        $clockA->freeze('2027-01-01 00:00:00');
        self::assertSame('2027-01-01T00:00:00+00:00', $clockA->now()->format(DATE_ATOM));

        $this->expectException(CoreException::class);
        $clockA->modify('not a valid modifier %%%');
    }

    public function testSecretScrubberStrictRedactsUnkeyedPiiAndInternalUrlsWhilePreservingSafeValues(): void
    {
        // Unkeyed emails, US SSNs, Luhn-valid payment cards, formatted phones, internal URLs & private IPs
        $raw = implode("\n", [
            'Contact alice.smith@customer.io or call +1-555-867-5309 / (555) 867-5309',
            'SSN 123-45-6789 card 4532-0151-1283-0366 non-card 1234567890123456',
            'DB postgres://admin:superpw@db.internal:5432/prod',
            'Internal https://10.0.14.22:8443/internal/users and http://169.254.169.254/latest/meta-data/',
            'Service billing.svc.cluster.local on 192.168.1.50 and 172.16.4.10',
            'Safe public https://api.stripe.com/v1/charges and https://example.com/@ada and http://127.0.0.1:8000/login',
            'Safe UUID 550e8400-e29b-41d4-a716-446655440000 date 2026-11-29 version 1.25.0 @param string $x',
        ]);

        // Default scrub() keeps backwards compatibility (only scrubs credentials/passwords)
        $defaultScrub = SecretScrubber::scrub($raw);
        self::assertStringContainsString('alice.smith@customer.io', $defaultScrub);
        self::assertStringContainsString('postgres://[REDACTED]@db.internal:5432/prod', $defaultScrub);
        self::assertStringNotContainsString('superpw', $defaultScrub);

        // Strict scrubStrict() additionally masks unkeyed PII & internal hosts/IPs while keeping safe public/local strings
        $strict = SecretScrubber::scrubStrict($raw);
        self::assertStringNotContainsString('alice.smith@customer.io', $strict);
        self::assertStringContainsString('[REDACTED_EMAIL]', $strict);
        self::assertStringNotContainsString('555-867-5309', $strict);
        self::assertStringNotContainsString('(555) 867-5309', $strict);
        self::assertStringContainsString('[REDACTED_PHONE]', $strict);
        self::assertStringNotContainsString('123-45-6789', $strict);
        self::assertStringContainsString('[REDACTED_SSN]', $strict);
        self::assertStringNotContainsString('4532-0151-1283-0366', $strict);
        self::assertStringContainsString('[REDACTED_CARD]', $strict);
        self::assertStringContainsString('non-card 1234567890123456', $strict);
        self::assertStringContainsString('postgres://[REDACTED_INTERNAL_HOST]/prod', $strict);
        self::assertStringContainsString('https://[REDACTED_INTERNAL_HOST]/internal/users', $strict);
        self::assertStringContainsString('http://[REDACTED_INTERNAL_HOST]/latest/meta-data/', $strict);
        self::assertStringNotContainsString('billing.svc.cluster.local', $strict);
        self::assertStringNotContainsString('192.168.1.50', $strict);
        self::assertStringNotContainsString('172.16.4.10', $strict);
        self::assertStringContainsString('[REDACTED_PRIVATE_IP]', $strict);
        self::assertStringContainsString('https://api.stripe.com/v1/charges', $strict);
        self::assertStringContainsString('https://example.com/@ada', $strict);
        self::assertStringContainsString('http://127.0.0.1:8000/login', $strict);
        self::assertStringContainsString('550e8400-e29b-41d4-a716-446655440000', $strict);
        self::assertStringContainsString('2026-11-29', $strict);
        self::assertStringContainsString('1.25.0', $strict);
        self::assertStringContainsString('@param string $x', $strict);

        // scrubArrayStrict() recursively applies strict redaction
        $arr = SecretScrubber::scrubArrayStrict([
            'note' => 'Email bob@corp.example on 10.2.3.4',
            'api_key' => 'sk-test-secret',
        ]);
        self::assertSame('[REDACTED]', $arr['api_key']);
        self::assertSame('Email [REDACTED_EMAIL] on [REDACTED_PRIVATE_IP]', $arr['note']);

        // KONGONO_AI_REDACT_STRICT=1 toggles scrubForAi()
        $prevEnv = $_ENV['KONGONO_AI_REDACT_STRICT'] ?? null;
        $prevServer = $_SERVER['KONGONO_AI_REDACT_STRICT'] ?? null;
        $prevGetenv = getenv('KONGONO_AI_REDACT_STRICT');
        try {
            unset($_ENV['KONGONO_AI_REDACT_STRICT'], $_SERVER['KONGONO_AI_REDACT_STRICT']);
            putenv('KONGONO_AI_REDACT_STRICT');
            self::assertFalse(SecretScrubber::isStrictAiRedactionEnabled());
            self::assertSame('Reach bob@example.com', SecretScrubber::scrubForAi('Reach bob@example.com'));
            self::assertSame('Reach [REDACTED_EMAIL]', SecretScrubber::scrubForAi('Reach bob@example.com', strict: true));

            $_ENV['KONGONO_AI_REDACT_STRICT'] = '1';
            self::assertTrue(SecretScrubber::isStrictAiRedactionEnabled());
            self::assertSame('Reach [REDACTED_EMAIL]', SecretScrubber::scrubForAi('Reach bob@example.com'));
        } finally {
            if (null === $prevEnv) {
                unset($_ENV['KONGONO_AI_REDACT_STRICT']);
            } else {
                $_ENV['KONGONO_AI_REDACT_STRICT'] = $prevEnv;
            }
            if (null === $prevServer) {
                unset($_SERVER['KONGONO_AI_REDACT_STRICT']);
            } else {
                $_SERVER['KONGONO_AI_REDACT_STRICT'] = $prevServer;
            }
            if (false === $prevGetenv) {
                putenv('KONGONO_AI_REDACT_STRICT');
            } else {
                putenv('KONGONO_AI_REDACT_STRICT=' . $prevGetenv);
            }
        }
    }
}

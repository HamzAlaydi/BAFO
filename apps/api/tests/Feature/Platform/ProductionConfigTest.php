<?php

declare(strict_types=1);

use Illuminate\Mail\Transport\SesTransport;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorOptions;
use Monolog\Formatter\JsonFormatter;
use Tests\Support\Platform\EnvConfig;

/*
|--------------------------------------------------------------------------
| Production configuration on AWS (infra/aws/ENV_CONTRACT.md)
|--------------------------------------------------------------------------
|
| The config files read with the contract's variables, and without them (local development,
| the test suite and the hosted demo keep today's values).
|
*/

/**
 * The variables of the contract that the files below read.
 *
 * @return array<string, string|null>
 */
function awsContractEnv(array $overrides = []): array
{
    return [
        'APP_ENV' => 'production',
        'APP_URL' => 'https://api.bafo.test',
        'BAFO_STORAGE' => 's3',
        'AWS_DEFAULT_REGION' => 'me-central-1',
        'AWS_BUCKET' => 'bafo-prod-files-108121554690-me-central-1',
        'AWS_URL' => 'https://api.bafo.test/public',
        'AWS_ACCESS_KEY_ID' => null,
        'AWS_SECRET_ACCESS_KEY' => null,
        'REDIS_URL' => null,
        'REDIS_HOST' => 'master.bafo-prod.abc123.mec1.cache.amazonaws.com',
        'REDIS_PORT' => '6379',
        'REDIS_SCHEME' => 'tls',
        'REDIS_PASSWORD' => 'auth-token',
        'SES_REGION' => 'eu-central-1',
        'LOG_CHANNEL' => 'stderr',
        'LOG_STDERR_FORMATTER' => JsonFormatter::class,
        'REVERB_HOST' => 'reverb.bafo.internal',
        'REVERB_PORT' => '8080',
        'REVERB_SCHEME' => 'http',
        'REVERB_PUBLIC_HOST' => 'ws.bafo.test',
        'REVERB_PUBLIC_PORT' => '443',
        'REVERB_PUBLIC_SCHEME' => 'https',
        'REVERB_SERVER_HOST' => '0.0.0.0',
        'REVERB_SERVER_PORT' => '8080',
        'DB_SSLMODE' => 'require',
        'PASSPORT_PRIVATE_KEY' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----",
        'PASSPORT_PUBLIC_KEY' => "-----BEGIN PUBLIC KEY-----\ndef\n-----END PUBLIC KEY-----",
        ...$overrides,
    ];
}

describe('storage (BAFO_STORAGE)', function () {
    it('puts every application disk on S3, private files under private/ and public files under public/', function () {
        $disks = EnvConfig::load('config/filesystems.php', awsContractEnv())['disks'];

        foreach (['local', 'private', 'public'] as $disk) {
            expect($disks[$disk])->toMatchArray([
                'driver' => 's3',
                'bucket' => 'bafo-prod-files-108121554690-me-central-1',
                'region' => 'me-central-1',
                'visibility' => 'private',
                'options' => ['ACL' => 'bucket-owner-full-control'],
                'retain_visibility' => false,
                'stream_reads' => true,
            ]);
        }

        expect($disks['local']['root'])->toBe('private')
            ->and($disks['private']['root'])->toBe('private')
            ->and($disks['public']['root'])->toBe('public')
            // Laravel appends the root to `url`: https://api.bafo.test + /public/<path>.
            ->and($disks['public']['url'])->toBe('https://api.bafo.test');
    });

    it('uses the task role: no keys unless both are set', function () {
        $disk = EnvConfig::load('config/filesystems.php', awsContractEnv())['disks']['private'];

        expect($disk['key'])->toBeNull()->and($disk['secret'])->toBeNull();

        $withKeys = EnvConfig::load('config/filesystems.php', awsContractEnv([
            'AWS_ACCESS_KEY_ID' => 'AKIATEST', 'AWS_SECRET_ACCESS_KEY' => 'secret',
        ]))['disks']['private'];

        expect($withKeys['key'])->toBe('AKIATEST')->and($withKeys['secret'])->toBe('secret');
    });

    it('takes AWS_URL as the base of public/, with or without its trailing segment', function (string $awsUrl, string $diskUrl) {
        expect(EnvConfig::load('config/filesystems.php', awsContractEnv(['AWS_URL' => $awsUrl]))['disks']['public']['url'])
            ->toBe($diskUrl);
    })->with([
        'contract' => ['https://api.bafo.test/public', 'https://api.bafo.test'],
        'trailing slash' => ['https://api.bafo.test/public/', 'https://api.bafo.test'],
        'bucket-root CDN' => ['https://cdn.bafo.test', 'https://cdn.bafo.test'],
        'unset: the API host' => ['', ''],
    ]);

    it('keeps the local disks when BAFO_STORAGE is unset', function () {
        $disks = EnvConfig::load('config/filesystems.php', awsContractEnv(['BAFO_STORAGE' => null]))['disks'];

        expect($disks['private'])->toMatchArray(['driver' => 'local', 'root' => storage_path('app/private')])
            ->and($disks['local'])->toMatchArray(['driver' => 'local', 'root' => storage_path('app/private')])
            ->and($disks['public'])->toMatchArray(['driver' => 'local', 'root' => storage_path('app/public'), 'visibility' => 'public']);
    });
});

describe('Redis / Valkey', function () {
    it('connects every Redis connection over TLS with the AUTH token', function () {
        $redis = EnvConfig::load('config/database.php', awsContractEnv())['redis'];

        expect($redis['client'])->toBe('predis');

        foreach (['default', 'cache'] as $connection) {
            expect($redis[$connection])->toMatchArray([
                'host' => 'master.bafo-prod.abc123.mec1.cache.amazonaws.com',
                'port' => '6379',
                'scheme' => 'tls',
                'password' => 'auth-token',
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
        }

        $reverb = EnvConfig::load('config/reverb.php', awsContractEnv())['servers']['reverb']['scaling']['server'];

        expect($reverb)->toMatchArray(['scheme' => 'tls', 'password' => 'auth-token']);
    });

    it('stays on plain tcp locally, and follows a rediss:// URL', function () {
        expect(EnvConfig::load('config/database.php', awsContractEnv(['REDIS_SCHEME' => null]))['redis']['default']['scheme'])->toBe('tcp')
            ->and(EnvConfig::load('config/database.php', awsContractEnv(['REDIS_SCHEME' => '']))['redis']['default']['scheme'])->toBe('tcp')
            ->and(EnvConfig::load('config/database.php', awsContractEnv([
                'REDIS_SCHEME' => null, 'REDIS_URL' => 'rediss://default:pw@valkey.example:6379',
            ]))['redis']['default']['scheme'])->toBe('tls');
    });

    it('hands predis the TLS scheme, the password and the peer checks', function () {
        config()->set('database.redis.client', 'predis');
        config()->set('database.redis.tls-probe', [
            ...EnvConfig::load('config/database.php', awsContractEnv())['redis']['default'],
        ]);

        $client = app('redis')->connection('tls-probe')->client();
        $parameters = $client->getConnection()->getParameters();

        expect($parameters->scheme)->toBe('tls')
            ->and($parameters->host)->toBe('master.bafo-prod.abc123.mec1.cache.amazonaws.com')
            ->and($parameters->password)->toBe('auth-token')
            ->and($parameters->ssl)->toBe(['verify_peer' => true, 'verify_peer_name' => true]);
    });

    it('asks Postgres for TLS', function () {
        expect(EnvConfig::load('config/database.php', awsContractEnv())['connections']['pgsql']['sslmode'])->toBe('require')
            ->and(EnvConfig::load('config/database.php', awsContractEnv(['DB_SSLMODE' => null]))['connections']['pgsql']['sslmode'])->toBe('prefer');
    });
});

describe('mail (SES)', function () {
    it('sends through SES in SES_REGION, falling back to AWS_DEFAULT_REGION', function () {
        expect(EnvConfig::load('config/services.php', awsContractEnv())['ses']['region'])->toBe('eu-central-1')
            ->and(EnvConfig::load('config/services.php', awsContractEnv(['SES_REGION' => null]))['ses']['region'])->toBe('me-central-1');
    });

    it('builds the SES transport with the task role', function () {
        config()->set('services.ses', EnvConfig::load('config/services.php', awsContractEnv())['ses']);
        config()->set('mail.default', 'ses');

        $transport = app('mail.manager')->mailer('ses')->getSymfonyTransport();

        expect($transport)->toBeInstanceOf(SesTransport::class)
            ->and((string) $transport)->toBe('ses')
            ->and($transport->ses()->getRegion())->toBe('eu-central-1');
    });
});

describe('realtime (Reverb)', function () {
    it('publishes inside the VPC and hands clients the public endpoint', function () {
        $env = awsContractEnv();
        $broadcasting = EnvConfig::load('config/broadcasting.php', $env)['connections']['reverb']['options'];
        $server = EnvConfig::load('config/reverb.php', $env)['servers']['reverb'];
        $clients = EnvConfig::load('app/Modules/Platform/config.php', $env)['realtime'];

        expect($broadcasting)->toMatchArray(['host' => 'reverb.bafo.internal', 'port' => '8080', 'scheme' => 'http', 'useTLS' => false])
            ->and($server)->toMatchArray(['host' => '0.0.0.0', 'port' => '8080'])
            ->and($clients)->toMatchArray(['host' => 'ws.bafo.test', 'port' => 443, 'scheme' => 'https']);
    });

    it('falls back to REVERB_HOST/PORT/SCHEME for clients (hosted demo, local)', function () {
        $clients = EnvConfig::load('app/Modules/Platform/config.php', awsContractEnv([
            'REVERB_HOST' => 'bafo-reverb-demo.onrender.com',
            'REVERB_PORT' => '443',
            'REVERB_SCHEME' => 'https',
            'REVERB_PUBLIC_HOST' => 'bafo-reverb-demo.onrender.com',
            'REVERB_PUBLIC_PORT' => null,
            'REVERB_PUBLIC_SCHEME' => null,
        ]))['realtime'];

        expect($clients)->toMatchArray(['host' => 'bafo-reverb-demo.onrender.com', 'port' => 443, 'scheme' => 'https']);
    });

    it('accepts every origin unless REVERB_ALLOWED_ORIGINS lists some', function () {
        expect(EnvConfig::load('config/reverb.php', awsContractEnv())['apps']['apps'][0]['allowed_origins'])->toBe(['*'])
            ->and(EnvConfig::load('config/reverb.php', awsContractEnv(['REVERB_ALLOWED_ORIGINS' => 'bafo.sa, *.bafo.sa']))['apps']['apps'][0]['allowed_origins'])
            ->toBe(['bafo.sa', '*.bafo.sa']);
    });
});

describe('logging', function () {
    it('writes JSON to stderr, the dedicated channels too', function () {
        $logging = EnvConfig::load('config/logging.php', awsContractEnv());

        foreach (['stderr', 'push', 'api_access'] as $channel) {
            expect($logging['channels'][$channel])->toMatchArray([
                'driver' => 'monolog',
                'handler_with' => ['stream' => 'php://stderr'],
                'formatter' => JsonFormatter::class,
            ]);
        }

        expect($logging['channels']['push']['name'])->toBe('push')
            ->and($logging['channels']['api_access']['name'])->toBe('api_access');
    });

    it('formats stderr records as JSON lines', function () {
        config()->set('logging.channels.json-probe', [
            ...EnvConfig::load('config/logging.php', awsContractEnv())['channels']['stderr'],
            'handler_with' => ['stream' => 'php://memory'],
        ]);

        $handler = app('log')->channel('json-probe')->getLogger()->getHandlers()[0];

        expect($handler->getFormatter())->toBeInstanceOf(JsonFormatter::class);
    });

    it('keeps exception stack traces (and the previous exceptions) in the JSON lines', function () {
        config()->set('logging.channels.json-probe', [
            ...EnvConfig::load('config/logging.php', awsContractEnv())['channels']['stderr'],
            'handler_with' => ['stream' => 'php://memory'],
        ]);

        $logger = app('log')->channel('json-probe')->getLogger();
        $logger->error('wrapper', ['exception' => new LogicException('wrapper', 0, new RuntimeException('boom'))]);

        $stream = $logger->getHandlers()[0]->getStream();
        rewind($stream);
        $line = json_decode((string) stream_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);
        $exception = $line['context']['exception'];

        expect($exception['class'])->toBe(LogicException::class)
            ->and($exception['trace'])->toBeArray()->not->toBeEmpty()
            ->and($exception['previous']['class'])->toBe(RuntimeException::class)
            ->and($exception['previous']['trace'])->toBeArray()->not->toBeEmpty()
            ->and(implode("\n", $exception['trace']))->toContain('vendor/pestphp');
    });

    it('takes the formatter class with or without a leading backslash, and the default without one', function () {
        $stderr = fn (?string $formatter): array => EnvConfig::load('config/logging.php', awsContractEnv(['LOG_STDERR_FORMATTER' => $formatter]))['channels']['stderr'];

        expect($stderr('\\'.JsonFormatter::class))->toMatchArray(['formatter' => JsonFormatter::class, 'formatter_with' => ['includeStacktraces' => true]])
            ->and($stderr(null))->toMatchArray(['formatter' => null, 'formatter_with' => []])
            ->and($stderr(''))->toMatchArray(['formatter' => null, 'formatter_with' => []]);
    });

    it('keeps daily files for the dedicated channels locally', function () {
        $logging = EnvConfig::load('config/logging.php', awsContractEnv(['LOG_CHANNEL' => 'stack']));

        expect($logging['channels']['push']['driver'])->toBe('daily')
            ->and($logging['channels']['api_access']['driver'])->toBe('daily');
    });
});

describe('names and key prefixes', function () {
    it('pins the Redis, cache, Horizon and session-cookie names whatever APP_NAME is', function (?string $appName) {
        $env = awsContractEnv([
            'APP_NAME' => $appName,
            'REDIS_PREFIX' => null,
            'CACHE_PREFIX' => null,
            'HORIZON_PREFIX' => null,
            'SESSION_COOKIE' => null,
        ]);

        expect(EnvConfig::load('config/database.php', $env)['redis']['options']['prefix'])->toBe('bafo-database-')
            ->and(EnvConfig::load('config/cache.php', $env)['prefix'])->toBe('bafo-cache-')
            ->and(EnvConfig::load('config/horizon.php', $env)['prefix'])->toBe('bafo_horizon:')
            ->and(EnvConfig::load('config/session.php', $env)['cookie'])->toBe('bafo-session')
            ->and(EnvConfig::load('config/app.php', $env)['name'])->toBe($appName ?? 'BAFO');
    })->with([
        'unset (the AWS task definitions, the hosted demo)' => [null],
        'BAFO (.env.example)' => ['BAFO'],
        'renamed' => ['Something Else'],
    ]);

    it('still takes explicit prefixes from the environment', function () {
        $env = awsContractEnv([
            'REDIS_PREFIX' => 'bafo-test-',
            'CACHE_PREFIX' => 'bafo-test-cache-',
            'HORIZON_PREFIX' => 'bafo_test_horizon:',
            'SESSION_COOKIE' => 'bafo-test-session',
        ]);

        expect(EnvConfig::load('config/database.php', $env)['redis']['options']['prefix'])->toBe('bafo-test-')
            ->and(EnvConfig::load('config/cache.php', $env)['prefix'])->toBe('bafo-test-cache-')
            ->and(EnvConfig::load('config/horizon.php', $env)['prefix'])->toBe('bafo_test_horizon:')
            ->and(EnvConfig::load('config/session.php', $env)['cookie'])->toBe('bafo-test-session');
    });
});

describe('maintenance mode', function () {
    it('shares `artisan down` across the API tasks through the cache in production', function () {
        $env = awsContractEnv(['APP_MAINTENANCE_DRIVER' => null, 'APP_MAINTENANCE_STORE' => null, 'CACHE_STORE' => 'redis']);

        expect(EnvConfig::load('config/app.php', $env)['maintenance'])->toBe(['driver' => 'cache', 'store' => 'redis'])
            ->and(EnvConfig::load('config/app.php', [...$env, 'APP_ENV' => 'local'])['maintenance']['driver'])->toBe('file');
    });
});

describe('Passport', function () {
    it('reads its keys from PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY', function () {
        $passport = EnvConfig::load('config/passport.php', awsContractEnv());

        expect($passport['private_key'])->toStartWith('-----BEGIN PRIVATE KEY-----')
            ->and($passport['public_key'])->toStartWith('-----BEGIN PUBLIC KEY-----');
    });
});

describe('Horizon', function () {
    it('runs every queue the app dispatches to in production, within one small task', function () {
        $plan = (new ProvisioningPlan('bafo', config('horizon.environments'), config('horizon.defaults')))
            ->toSupervisorOptions()['production'];

        /** @var array<string, SupervisorOptions> $plan */
        $queues = collect($plan)->flatMap(fn (SupervisorOptions $options): array => explode(',', $options->queue))->sort()->values()->all();

        expect($queues)->toBe(['billing', 'default', 'imports', 'live', 'mail', 'notifications', 'pdf', 'webhooks'])
            ->and($plan['live']->balance)->toBe('simple')
            ->and($plan['live']->maxProcesses)->toBe(2)
            ->and($plan['main']->queue)->toBe('mail,billing,notifications,default')
            ->and($plan['main']->balancing())->toBeFalse()
            ->and([$plan['main']->minProcesses, $plan['main']->maxProcesses])->toBe([1, 2])
            ->and($plan['low']->balancing())->toBeFalse()
            ->and([$plan['low']->minProcesses, $plan['low']->maxProcesses])->toBe([1, 1]);

        // Worst case: every worker at its memory limit stays under the task's 1 GB.
        $worstCase = $plan['live']->maxProcesses * $plan['live']->memory
            + $plan['main']->maxProcesses * $plan['main']->memory
            + $plan['low']->maxProcesses * $plan['low']->memory;

        expect($worstCase)->toBeLessThanOrEqual(800);
    });

    it('covers every queue named in the code', function () {
        $named = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all("/(?:onQueue\\('|\\\$queue = ')([a-z_]+)'/", (string) file_get_contents($file->getPathname()), $matches);
            $named = [...$named, ...$matches[1]];
        }

        $served = collect(config('horizon.environments.production'))
            ->keys()
            ->flatMap(fn (string $supervisor): array => (array) (config("horizon.environments.production.{$supervisor}.queue") ?? config("horizon.defaults.{$supervisor}.queue")))
            ->all();

        expect(array_values(array_diff(array_unique($named), $served)))->toBe([]);
    });
});

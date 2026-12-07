<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/*
 * The image's part of the guided upgrade (install.sh upgrade): the migrate role refuses to run
 * between the upgrade's file swap and its own migration, and upgrade-eval checks the candidate
 * Compose configuration before anything changes.
 */

function upgradeImageRuntime(): string
{
    foreach (['deploy/openhdid/repo/docker/runtime.php', 'docker/runtime.php'] as $path) {
        if (is_file(base_path($path))) {
            return base_path($path);
        }
    }

    test()->markTestSkipped('The container runtime helper is not part of this tree.');
}

/**
 * @param  array<string, string>  $env
 */
function upgradeImageCheckEnv(string $role, array $env = []): ProcessResult
{
    return Process::env([
        'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'APP_URL' => 'https://hdid.example.org', 'DB_CONNECTION' => 'mariadb', 'DB_HOST' => 'mariadb', 'DB_DATABASE' => 'openhdid',
        'DB_USERNAME' => 'openhdid_migrate', 'DB_PASSWORD' => 'secret', 'SESSION_DRIVER' => 'redis', 'CACHE_STORE' => 'redis',
        'QUEUE_CONNECTION' => 'redis', 'REDIS_PASSWORD' => 'secret', 'REDIS_SESSION_HOST' => 'valkey-sessions',
        'SESSION_SECURE_COOKIE' => 'true', 'TRUSTED_PROXIES' => '', 'MAIL_MAILER' => 'smtp', 'SMS_DRIVER' => 'ozeki',
        'OPENHDID_UPGRADE_RUN' => '', 'OPENHDID_UPGRADE_ACK' => '',
        ...$env,
    ])->run([PHP_BINARY, '-d', 'max_execution_time=300', upgradeImageRuntime(), 'check-env', $role]);
}

/**
 * @param  array<string, mixed>  $merged
 * @param  array<string, mixed>|null  $official
 */
function upgradeImageEval(array $merged, ?array $official = null, string ...$invariants): ProcessResult
{
    return Process::input((string) json_encode(['merged' => ['services' => $merged], 'official' => ['services' => $official ?? $merged]]))
        ->run([PHP_BINARY, upgradeImageRuntime(), 'upgrade-eval', ...$invariants]);
}

it('refuses to migrate during a guided upgrade unless the upgrade itself runs the migration', function (): void {
    $manual = upgradeImageCheckEnv('migrate', ['OPENHDID_UPGRADE_RUN' => '1.17.0-20261201-120000']);
    $upgrade = upgradeImageCheckEnv('migrate', ['OPENHDID_UPGRADE_RUN' => '1.17.0-20261201-120000', 'OPENHDID_UPGRADE_ACK' => '1.17.0-20261201-120000']);
    $web = upgradeImageCheckEnv('web', ['OPENHDID_UPGRADE_RUN' => '1.17.0-20261201-120000']);

    expect($manual->exitCode())->toBe(64)
        ->and($manual->errorOutput())->toContain('ERROR: a guided upgrade is in progress (run 1.17.0-20261201-120000)', './install.sh upgrade --resume', './install.sh upgrade --rollback')
        ->and($upgrade->exitCode())->toBe(0, $upgrade->errorOutput())
        ->and($web->errorOutput())->not->toContain('guided upgrade');
});

it('stops an upgrade whose worker would not listen on the priority queue', function (): void {
    $old = upgradeImageEval(['worker' => ['command' => ['worker', 'default'], 'environment' => ['HDID_PRIORITY_QUEUE' => 'priority']]], null, 'worker-watches-priority');
    $listed = upgradeImageEval(['worker' => ['command' => ['worker'], 'environment' => ['HDID_PRIORITY_QUEUE' => 'priority', 'OPENHDID_WORKER_QUEUES' => 'default,sync']]], null, 'worker-watches-priority');
    $good = upgradeImageEval(['worker' => ['command' => ['worker'], 'environment' => ['HDID_PRIORITY_QUEUE' => 'priority']]], null, 'worker-watches-priority');
    $oneQueue = upgradeImageEval(['worker' => ['command' => ['worker', 'default'], 'environment' => ['HDID_PRIORITY_QUEUE' => 'default']]], null, 'worker-watches-priority');

    expect($old->exitCode())->toBe(64)
        ->and($old->output())->toContain('ERROR: the worker listens on "default" but HDID_PRIORITY_QUEUE=priority')
        ->and($listed->exitCode())->toBe(64)
        ->and($good->exitCode())->toBe(0)
        ->and($oneQueue->exitCode())->toBe(0);
});

it('names what an own Compose file overrides of the release', function (): void {
    $official = ['worker' => ['command' => ['worker'], 'mem_limit' => '402653184', 'environment' => ['REDIS_SESSION_HOST' => 'valkey-sessions']]];
    $merged = ['worker' => ['command' => ['worker', 'default'], 'mem_limit' => '402653184', 'environment' => ['REDIS_SESSION_HOST' => 'sessions.internal']]];

    $result = upgradeImageEval($merged, $official, 'no-override-shadow');

    expect($result->exitCode())->toBe(0)
        ->and($result->output())->toContain('notice: an own Compose file changes worker.command', 'notice: an own Compose file changes worker.environment.REDIS_SESSION_HOST')
        ->and($result->output())->not->toContain('worker.mem_limit');
});

it('refuses an unknown check and an input that is not a configuration', function (): void {
    expect(upgradeImageEval(['web' => []], null, 'moon-phase')->exitCode())->toBe(64)
        ->and(Process::input('not json')->run([PHP_BINARY, upgradeImageRuntime(), 'upgrade-eval', 'no-override-shadow'])->exitCode())->toBe(64);
});

it('offers check-connect and upgrade-eval in the container entrypoint', function (): void {
    $entrypoint = (string) file_get_contents(dirname(upgradeImageRuntime()).'/openhdid');

    expect($entrypoint)->toContain(
        "    check-connect)\n        load_file_secrets\n        session_store\n        cd \"\$APP_DIR\"\n        exec php \"\$SHARE/runtime.php\" check-connect",
        "    upgrade-eval)\n        exec php \"\$SHARE/runtime.php\" upgrade-eval \"\$@\"",
        '#   check-connect',
        '#   upgrade-eval',
    );
});

it('writes the Valkey probe key of check-connect in a form phpredis and Predis both take', function (): void {
    $runtime = (string) file_get_contents(upgradeImageRuntime());
    preg_match('/^function check_connect\(\): void\n\{.*?^\}/ms', $runtime, $function);

    // phpredis takes SET's expiry only as an options array: set(key, value, 'EX', 120) is an error there.
    expect($function[0] ?? '')->toContain("command('setex', [\$probe.'key', 120, '1'])")
        ->and($function[0] ?? '')->not->toContain("command('set',");
});

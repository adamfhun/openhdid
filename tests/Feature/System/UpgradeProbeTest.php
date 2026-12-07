<?php

use App\Enums\SyncRunStatus;
use App\Models\ApiKey;
use App\Models\Client;
use App\Models\SyncRun;
use App\Models\User;
use App\System\UpgradeProbe;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The guided upgrade (install.sh upgrade) runs the new image against the installation as it is
 * before anything changes, on any older schema from 1.0.0 on: the probes only read and never fail
 * on a missing table, and the rollback signs everybody out over a restored older schema.
 */

function upgradeProbeLines(string ...$probes): array
{
    Artisan::call('hdid:upgrade-probe', ['probes' => $probes]);

    return array_values(array_filter(explode("\n", trim(Artisan::output()))));
}

it('answers every probe in one machine line, an unknown one as unknown', function (): void {
    expect(upgradeProbeLines(...[...array_keys(UpgradeProbe::PROBES), 'moon_phase']))->toBe([
        'probe api_key_mobile 0 0',
        'probe audit_hot_days 0 0',
        'probe demo_data 0 0',
        'probe ids_template_quoted 0 no',
        'probe pending_jobs 0 0',
        'probe running_sync 0 0',
        'probe valkey_used_memory 0 n/a',
        'probe moon_phase 0 unknown',
    ]);
});

it('finds what the upgrade plan has to name', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    config(['queue.default' => 'database']);
    User::factory()->create(['email' => 'agent@demo.test']);
    ApiKey::factory()->create(['scope' => 'mobile_backend']);
    SyncRun::factory()->create(['status' => SyncRunStatus::Running, 'started_at' => now()->subMinutes(5)]);
    SyncRun::factory()->create(['status' => SyncRunStatus::Running, 'started_at' => now()->subHours(3)]);
    DB::table('audit_log')->insert(['id' => (string) Str::uuid7(), 'event' => 'login.succeeded', 'created_at' => now()->subDays(200)]);
    DB::table('settings')->updateOrInsert(['key' => 'sync.export_payload'], ['value' => json_encode('{"ids": "{{ ids }}"}')]);
    DB::table('jobs')->insert(['queue' => 'priority', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);

    expect(upgradeProbeLines('demo_data', 'api_key_mobile', 'running_sync', 'audit_hot_days', 'ids_template_quoted', 'pending_jobs'))->toBe([
        'probe demo_data 1 1',
        'probe api_key_mobile 1 1',
        'probe running_sync 1 1',
        'probe audit_hot_days 1 1',
        'probe ids_template_quoted 1 yes',
        'probe pending_jobs 1 1',
    ]);
})->skip(fn (): bool => ! Schema::hasTable('jobs'), 'the database queue table is not migrated');

it('only reads', function (): void {
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter|truncate)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    upgradeProbeLines(...array_keys(UpgradeProbe::PROBES));

    expect($writes)->toBe([]);
});

it('answers n/a instead of failing on a schema without the tables it reads', function (): void {
    Schema::drop('api_keys');
    Schema::drop('sync_runs');
    Schema::drop('audit_log');
    Schema::drop('settings');

    expect(upgradeProbeLines('api_key_mobile', 'running_sync', 'audit_hot_days', 'ids_template_quoted'))->toBe([
        'probe api_key_mobile 0 n/a',
        'probe running_sync 0 n/a',
        'probe audit_hot_days 0 n/a',
        'probe ids_template_quoted 0 n/a',
    ]);
});

it('signs everybody out over an older schema, without the session epoch of 1.2.0', function (): void {
    $user = User::factory()->create(['remember_token' => 'staff-remember-token']);
    $client = Client::factory()->create(['remember_token' => 'client-remember-token']);
    DB::table('sessions')->insert(['id' => 'session-of-the-backup', 'payload' => 'x', 'last_activity' => time()]);
    foreach (['users', 'clients'] as $table) {
        Schema::table($table, fn ($blueprint) => $blueprint->dropColumn('session_epoch'));
    }
    Schema::table('one_time_codes', fn ($blueprint) => $blueprint->dropColumn('secret_encrypted'));
    config(['session.driver' => 'database']);

    $exit = Artisan::call('hdid:sign-out-all', ['--force' => true, '--reason' => 'upgrade_rollback', '--schema-tolerant' => true]);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('signed-out 1 1 0 0 database')
        ->and($user->fresh()->remember_token)->toBeNull()
        ->and($client->fresh()->remember_token)->toBeNull()
        ->and(DB::table('sessions')->count())->toBe(0);
});

it('finishes the schema-tolerant sign-out when the old audit table cannot take the entry', function (): void {
    Schema::drop('audit_log');

    expect(Artisan::call('hdid:sign-out-all', ['--force' => true, '--reason' => 'upgrade_rollback', '--schema-tolerant' => true]))->toBe(0);
});

it('still fails the ordinary sign-out loudly on a broken schema', function (): void {
    Schema::drop('audit_log');

    Artisan::call('hdid:sign-out-all', ['--force' => true]);
})->throws(QueryException::class);

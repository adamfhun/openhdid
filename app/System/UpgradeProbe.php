<?php

namespace App\System;

use App\Enums\SyncRunStatus;
use App\Jobs\RunDirectorySync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The read-only probes of the guided upgrade (install.sh upgrade): the new image asks the database
 * and the stores of the installation as they are before the upgrade (an older schema, from 1.0.0
 * on), and the upgrade plan names what it found. A probe never writes, never fails on a missing
 * table or column (it answers "n/a"), and its value is a count or a size, never a secret.
 *
 * Each answer is one line: "probe <id> <0|1> <value>", 1 when the upgrade has to say something
 * (block, ask for an acknowledgement, wait). The installer reads these lines without jq.
 */
final class UpgradeProbe
{
    /** The probes of upgrade.manifest (format 1), and what each answers. */
    public const PROBES = [
        'api_key_mobile' => 'live mobile backend keys without a signing secret',
        'audit_hot_days' => 'audit entries older than 150 days (the first nightly run archives them)',
        'demo_data' => 'demo accounts and records in a production database',
        'ids_template_quoted' => 'an export request body with "{{ ids }}" in quotes',
        'pending_jobs' => 'queued jobs not yet taken',
        'running_sync' => 'a directory sync running now',
        'valkey_used_memory' => 'MB used by the main Valkey (above 200: over 80 % of the new 256 MB limit)',
    ];

    /** Audit entries older than this are archived by the first nightly run of 1.7.0 on. */
    private const AUDIT_HOT_DAYS = 150;

    /** The main Valkey's new limit is 256 MB; above this the plan warns. */
    private const VALKEY_WARN_MB = 200;

    /**
     * @return array{active: bool, value: string}
     */
    public function probe(string $id): array
    {
        try {
            return match ($id) {
                'api_key_mobile' => $this->count($this->apiKeysWithoutSecret()),
                'audit_hot_days' => $this->count($this->oldAuditEntries()),
                'demo_data' => $this->count($this->demoRows()),
                'ids_template_quoted' => $this->flag($this->quotedIdsTemplate()),
                'pending_jobs' => $this->count($this->pendingJobs()),
                'running_sync' => $this->count($this->runningSyncs()),
                'valkey_used_memory' => $this->valkeyMemory(),
                default => ['active' => false, 'value' => 'unknown'],
            };
        } catch (Throwable) {
            return ['active' => false, 'value' => 'n/a'];
        }
    }

    /**
     * @return array{active: bool, value: string}
     */
    private function count(?int $count): array
    {
        return $count === null ? ['active' => false, 'value' => 'n/a'] : ['active' => $count > 0, 'value' => (string) $count];
    }

    /**
     * @return array{active: bool, value: string}
     */
    private function flag(?bool $flag): array
    {
        return $flag === null ? ['active' => false, 'value' => 'n/a'] : ['active' => $flag, 'value' => $flag ? 'yes' : 'no'];
    }

    private function apiKeysWithoutSecret(): ?int
    {
        if (! Schema::hasTable('api_keys') || ! Schema::hasColumn('api_keys', 'scope')) {
            return null;
        }
        $query = DB::table('api_keys')->where('scope', 'mobile_backend');
        if (Schema::hasColumn('api_keys', 'revoked_at')) {
            $query->whereNull('revoked_at');
        }

        return Schema::hasColumn('api_keys', 'hmac_secret') ? $query->whereNull('hmac_secret')->count() : $query->count();
    }

    private function oldAuditEntries(): ?int
    {
        if (! Schema::hasTable('audit_log')) {
            return null;
        }

        return DB::table('audit_log')->where('created_at', '<', now()->subDays(self::AUDIT_HOT_DAYS))->count();
    }

    /**
     * Demo accounts and records (the reserved .test domain) while the installation runs in production:
     * from 1.14.0 on the migrate role stops on them (exit 64).
     */
    private function demoRows(): ?int
    {
        if (! app()->isProduction()) {
            return 0;
        }
        $count = 0;
        foreach (['users', 'clients', 'external_records'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'email')) {
                continue;
            }
            $count += DB::table($table)->where('email', 'like', '%'.DemoData::RESERVED_DOMAIN)->count();
        }

        return $count;
    }

    /**
     * The export request body of a directory that expects a list: "{{ ids }}" in quotes gives a text,
     * 1.6.0 on wants [{{ ids }}].
     */
    private function quotedIdsTemplate(): ?bool
    {
        if (! Schema::hasTable('settings')) {
            return null;
        }
        $value = DB::table('settings')->where('key', 'sync.export_payload')->value('value');
        if (! is_string($value)) {
            return false;
        }
        $decoded = json_decode($value, true);
        $text = is_string($decoded) ? $decoded : $value;

        return preg_match('/"\{\{\s*ids\s*\}\}"/', $text) === 1;
    }

    /**
     * Jobs waiting in the queues the workers serve: the priority, the default and the sync queue.
     */
    private function pendingJobs(): ?int
    {
        $queues = array_unique(['priority', 'default', 'sync', (string) config('hdid.messages.priority_queue', 'default'), (string) config('hdid.sync.queue', 'default')]);
        $connection = Queue::connection();
        $total = 0;
        foreach ($queues as $queue) {
            if ($queue !== '') {
                $total += $connection->size($queue);
            }
        }

        return $total;
    }

    /**
     * A directory sync that runs now: the upgrade waits for it (at most the job's timeout) before it
     * stops the sync worker.
     */
    private function runningSyncs(): ?int
    {
        if (! Schema::hasTable('sync_runs')) {
            return null;
        }

        return DB::table('sync_runs')
            ->where('status', SyncRunStatus::Running->value)
            ->where('started_at', '>', now()->subSeconds(RunDirectorySync::TIMEOUT + 60))
            ->count();
    }

    /**
     * @return array{active: bool, value: string}
     */
    private function valkeyMemory(): array
    {
        if (config('cache.default') !== 'redis' && config('queue.default') !== 'redis') {
            return ['active' => false, 'value' => 'n/a'];
        }
        $info = Redis::connection('default')->command('info', ['memory']);
        $bytes = (int) ($info['used_memory'] ?? $info['Memory']['used_memory'] ?? 0);
        $megabytes = intdiv($bytes, 1024 * 1024);

        return ['active' => $megabytes > self::VALKEY_WARN_MB, 'value' => (string) $megabytes];
    }
}

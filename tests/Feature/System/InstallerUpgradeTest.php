<?php

use Illuminate\Contracts\Process\ProcessResult;
use Tests\Support\InstallerSandbox;

/*
 * The guided upgrade (install.sh upgrade) on a throwaway installation with a fake docker: the
 * manifest's items applied to a candidate .env, the plan and its hash, the refusals before anything
 * changes, and the steps after the approval (quiesce, backup, swap, migration, start, check), with
 * --status, --resume and --rollback. The release files come from a --from folder whose SHA256SUMS
 * hash the test gives (--trust-from); the signature path runs against the fake cosign.
 */

afterEach(fn () => InstallerSandbox::cleanUpAll());

const UPGRADE_TEST_MANIFEST = <<<'MANIFEST'
format 1

release 2.0.0 date=2026-11-01 status=published rolling=yes downtime=restart signout=none

release 2.0.1 date=2026-11-15 status=unreleased rolling=yes downtime=restart signout=none
  env.add HDID_ERROR_MAIL_STATUSES

release 2.1.0 date=2026-12-01 status=published rolling=no downtime=db-restart signout=all signout_reason=SESSIONS-MOVED
  env.add HDID_ERROR_MAIL_TO
  env.add OPENHDID_NFS_SERVER active=no
  env.remove USER_ENTRA_MOBILE_CLIENT_ID
  env.default OPENHDID_NGINX_WORKERS to=@empty -- auto
  env.default OPENHDID_FPM_MAX_CHILDREN to=@comment -- 8
  image.db valkey
  migration 2026_12_01_100000_add_things kind=additive down=ok
  note NEW-THING
  manual ROLES-REVIEW when=after
  text SESSIONS-MOVED hu -- A munkamenetek átköltöznek: mindenki egyszer kilép.
  text SESSIONS-MOVED en -- Sessions move: everybody signs out once.
  text NEW-THING hu -- Új működés.
  text NEW-THING en -- A new behaviour.
  text ROLES-REVIEW hu -- Nézze át a szerepköröket.
  text ROLES-REVIEW en -- Review the roles.
MANIFEST;

/**
 * An installed 2.0.0 on 5k with keys the manifest acts on, and a release folder of 2.1.0.
 *
 * @param  array<string, string>  $env
 * @return array{0: InstallerSandbox, 1: string, 2: string}
 */
function upgradeSandbox(array $env = [], string $manifest = UPGRADE_TEST_MANIFEST, string $target = '2.1.0'): array
{
    $sandbox = (new InstallerSandbox)->installed(['OPENHDID_NGINX_WORKERS' => 'auto', 'OPENHDID_FPM_MAX_CHILDREN' => '10', 'USER_ENTRA_MOBILE_CLIENT_ID' => 'old-client', ...$env], version: '2.0.0');
    $lines = array_filter(explode("\n", (string) file_get_contents($sandbox->dir.'/.env')), fn (string $line): bool => ! preg_match('/^(HDID_ERROR_MAIL_TO|HDID_ERROR_MAIL_STATUSES)=|^# ?OPENHDID_NFS_SERVER=/', $line));
    file_put_contents($sandbox->dir.'/.env', implode("\n", $lines)."\n");
    // As the installation left it: older than the running containers (else SVC-03).
    $sandbox->age($sandbox->dir.'/.env', time() - 7200);
    [$release, $sum] = $sandbox->upgradeRelease($manifest, $target);
    $sandbox->rule('docker compose ps -q web*', 0, "c0ffee\n")
        ->rule('docker inspect -f {{index .Config.Labels "com.docker.compose.project"}}*', 0, "openhdid\n")
        ->rule('docker compose --project-directory*config --services*', 0, "migrate\nweb\nworker\nsync-worker\nscheduler\nmariadb\nvalkey\nvalkey-sessions\n")
        ->rule('*hdid:upgrade-probe*', 0, "probe pending_jobs 0 0\nprobe running_sync 0 0\n")
        ->rule('*migrate artisan migrate:status*', 0, "  2026_11_01_100000_old_things ........ [1] Ran\n  2026_12_01_100000_add_things ........ Pending\n");

    return [$sandbox, $release, $sum];
}

/**
 * @param  list<string>  $arguments
 */
function upgradeRun(InstallerSandbox $sandbox, string $release, string $sum, array $arguments = [], string $input = ''): ProcessResult
{
    return $sandbox->run(['upgrade', '--from', $release, '--trust-from', $sum, '--lang', 'en', ...$arguments], $input);
}

it('plans the upgrade from the manifest without changing anything', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox();
    $before = file_get_contents($sandbox->dir.'/.env');

    $result = upgradeRun($sandbox, $release, $sum, ['--plan-only']);

    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput())
        ->and($result->output())->toContain(
            'Upgrade 2.0.0 → 2.1.0',
            'releases on the way: 2.0.1 2.1.0',
            'HDID_ERROR_MAIL_TO: a new key from the target release\'s example, with its comment',
            'HDID_ERROR_MAIL_STATUSES: a new key',
            'OPENHDID_NFS_SERVER: a new commented sample',
            'USER_ENTRA_MOBILE_CLIENT_ID: a removed key, commented out with a date (not deleted)',
            'OPENHDID_NGINX_WORKERS: empty instead of the old default (auto)',
            'OPENHDID_FPM_MAX_CHILDREN: an own value (10) instead of the old default (8): it stays',
            'migrations: 1 pending',
            'created again: valkey',
            'sign-out: everybody signs in once more:',
            '2.1.0: Sessions move: everybody signs out once.',
            'A new behaviour.',
            'Review the roles.',
            'The plan hash (--plan-hash): ',
        )
        ->and(file_get_contents($sandbox->dir.'/.env'))->toBe($before)
        ->and(is_dir($sandbox->dir.'/.install/upgrade/current'))->toBeFalse()
        ->and(glob($sandbox->dir.'/.install/upgrade/2.1.0-*'))->toBe([]);
});

it('refuses an installation whose version is no release, and a running container on another one', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox(['OPENHDID_VERSION' => '0.0.0-dev']);
    $dev = upgradeRun($sandbox, $release, $sum, ['--plan-only']);

    [$other, $release2, $sum2] = upgradeSandbox();
    $other->rule('docker compose ps -a --format*', 0, "web|running|healthy|0|ghcr.io/adamfhun/openhdid:1.99.0\n");
    $mismatch = upgradeRun($other, $release2, $sum2, ['--plan-only']);

    expect($dev->exitCode())->toBe(1)
        ->and($dev->errorOutput())->toContain('OPENHDID_VERSION in .env is no released version (0.0.0-dev)')
        ->and($mismatch->exitCode())->toBe(1)
        ->and($mismatch->errorOutput())->toContain('.env says 2.0.0, the running web container runs image 1.99.0');
});

it('refuses files whose SHA256SUMS is not the trusted one, and a file that does not match it', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox();
    $wrongTrust = upgradeRun($sandbox, $release, str_repeat('0', 64), ['--plan-only']);
    file_put_contents($release.'/compose.yaml', "# changed after the release\n", FILE_APPEND);
    $tampered = upgradeRun($sandbox, $release, $sum, ['--plan-only']);

    expect($wrongTrust->exitCode())->toBe(1)
        ->and($wrongTrust->errorOutput())->toContain('not the --trust-from value')
        ->and($tampered->exitCode())->toBe(1)
        ->and($tampered->errorOutput())->toContain('compose.yaml');
});

it('takes no target that the newest manifest marks unreleased', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox(target: '2.0.1');

    $result = upgradeRun($sandbox, $release, $sum, ['--plan-only']);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('2.0.1 cannot be the target (its status: unreleased)');
});

it('says so when the installation is on the target already', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox(target: '2.0.0');

    $result = upgradeRun($sandbox, $release, $sum, ['--plan-only']);

    expect($result->exitCode())->toBe(0)
        ->and($result->output())->toContain('The installation is already on 2.0.0, nothing to do.');
});

it('needs the approved plan hash for an unattended run, and stops on another one', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox();
    $plan = upgradeRun($sandbox, $release, $sum, ['--plan-only']);
    preg_match('/--plan-hash\): ([0-9a-f]{64})/', $plan->output(), $hash);

    $noHash = upgradeRun($sandbox, $release, $sum, ['--yes']);
    $otherHash = upgradeRun($sandbox, $release, $sum, ['--yes', '--plan-hash', str_repeat('a', 64)]);

    expect($hash[1] ?? null)->not->toBeNull()
        ->and($noHash->exitCode())->toBe(1)
        ->and($noHash->errorOutput())->toContain('--yes needs --plan-hash too')
        ->and($otherHash->exitCode())->toBe(3)
        ->and($otherHash->errorOutput().$otherHash->output())->toContain('the plan changed');
});

/** The fake "docker compose ps" of a running 5k installation on a version. */
function upgradePs(string $version): string
{
    $lines = ["migrate|exited||0|ghcr.io/adamfhun/openhdid:{$version}"];
    foreach (['web', 'worker', 'sync-worker', 'scheduler'] as $service) {
        $lines[] = "{$service}|running|".($service === 'web' ? 'healthy' : '')."|0|ghcr.io/adamfhun/openhdid:{$version}";
    }
    foreach (['mariadb', 'valkey', 'valkey-sessions'] as $service) {
        $lines[] = "{$service}|running|healthy|0|{$service}";
    }

    return implode("\n", $lines)."\n";
}

/**
 * The approved plan's hash, then the unattended run with it.
 *
 * @return array{0: ProcessResult, 1: string}
 */
function upgradeApproved(InstallerSandbox $sandbox, string $release, string $sum): array
{
    $plan = upgradeRun($sandbox, $release, $sum, ['--plan-only']);
    expect($plan->exitCode())->toBe(0, $plan->output().$plan->errorOutput());
    preg_match('/--plan-hash\): ([0-9a-f]{64})/', $plan->output(), $hash);

    return [upgradeRun($sandbox, $release, $sum, ['--yes', '--plan-hash', $hash[1]]), $hash[1]];
}

it('quiesces, backs up, swaps, migrates, starts and checks, in this order', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox();
    $sandbox->rule('docker compose ps -a --format*', 0, [upgradePs('2.0.0'), upgradePs('2.0.0'), upgradePs('2.1.0')])
        ->rule('docker compose run -d --no-deps -e OPENHDID_UPGRADE_ACK=*', 0, "openhdid-migrate-run-1\n")
        ->rule('docker wait *', 0, "0\n");

    [$result] = upgradeApproved($sandbox, $release, $sum);
    $lines = $sandbox->callLines('docker');
    $position = function (string $needle) use ($lines): int {
        foreach ($lines as $index => $line) {
            if (str_contains($line, $needle)) {
                return $index;
            }
        }

        return -1;
    };
    $env = (string) file_get_contents($sandbox->dir.'/.env');
    $last = (string) file_get_contents($sandbox->dir.'/.install/upgrade/last');

    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput())
        ->and($position('artisan down'))->toBeGreaterThan(-1)
        ->and($position('stop scheduler worker'))->toBeGreaterThan($position('artisan down'))
        ->and($position('stop sync-worker'))->toBeGreaterThan($position('stop scheduler worker'))
        ->and($position('--force-recreate --wait --wait-timeout 300 valkey'))->toBeGreaterThan($position('stop sync-worker'))
        ->and($position('OPENHDID_UPGRADE_ACK='))->toBeGreaterThan($position('--force-recreate --wait --wait-timeout 300 valkey'))
        ->and($position('up -d --remove-orphans --wait'))->toBeGreaterThan($position('OPENHDID_UPGRADE_ACK='))
        ->and($position('artisan up'))->toBeGreaterThan($position('up -d --remove-orphans --wait'))
        ->and((string) file_get_contents($sandbox->root.'/fake/backup.log'))->toMatch('/^backup\.sh backup caller=2\.1\.0-\d{8}-\d{6}\nbackup\.sh verify caller=2\.1\.0-/')
        ->and($env)->toContain("OPENHDID_VERSION=2.1.0\n", "\nHDID_ERROR_MAIL_TO=\n", "\nHDID_ERROR_MAIL_STATUSES=\n", "\nOPENHDID_NGINX_WORKERS=\n", "\nOPENHDID_FPM_MAX_CHILDREN=10\n", '# USER_ENTRA_MOBILE_CLIENT_ID=old-client')
        ->and($env)->not->toContain('OPENHDID_UPGRADE_RUN')
        ->and($sandbox->mode($sandbox->dir.'/.env'))->toBe('600')
        ->and($sandbox->mode($sandbox->dir.'/install.sh'))->toBe('755')
        ->and((string) file_get_contents($sandbox->dir.'/.install/state'))->toContain("openhdid_version=2.1.0\n", "upgraded_from=2.0.0\n")
        ->and(file_exists($sandbox->dir.'/.install/upgrade/current'))->toBeFalse()
        ->and($last)->toContain("source=2.0.0\ntarget=2.1.0\n", 'backup=2026-12-01_120000_frissites-2.0.0-2.1.0', "migrate=done\n")
        ->and(glob($sandbox->dir.'/.install/upgrade/2.1.0-*/before/.env'))->toHaveCount(1)
        ->and(glob($sandbox->dir.'/.install/upgrade/2.1.0-*/teendok.txt')[0] ?? '')->not->toBe('')
        ->and($result->output())->toContain('Done: 2.0.0 → 2.1.0', 'Review the roles.');
});

it('keeps the migration guard in .env until the migration is done, so a manual up does not migrate', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox();
    $sandbox->rule('docker compose ps -a --format*', 0, upgradePs('2.0.0'))
        ->rule('docker compose run -d --no-deps -e OPENHDID_UPGRADE_ACK=*', 0, "openhdid-migrate-run-1\n")
        ->rule('docker wait *', 0, "1\n");

    [$result] = upgradeApproved($sandbox, $release, $sum);
    $status = $sandbox->run(['upgrade', '--status', '--lang', 'en']);

    expect($result->exitCode())->toBe(2)
        ->and($result->errorOutput())->toContain('the migration stopped with an error (code: 1)', './install.sh upgrade --status')
        ->and((string) file_get_contents($sandbox->dir.'/.env'))->toMatch('/^OPENHDID_UPGRADE_RUN=2\.1\.0-\d{8}-\d{6}$/m')
        ->and((string) file_get_contents($sandbox->dir.'/.install/upgrade/current'))->toContain("migrate=failed\n", "step=stores_recreated\n")
        ->and($status->exitCode())->toBe(2)
        ->and($status->output())->toContain('Upgrade in progress', 'migration: failed', 'only the rollback is left');
});

it('steps back after a failed migration from the backup, keeping the newer database images', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox();
    $oldCompose = (string) file_get_contents($sandbox->dir.'/compose.yaml');
    $newerValkey = 'valkey/valkey:9.9.9-alpine3.24@sha256:'.str_repeat('b', 64);
    [$release, $sum] = $sandbox->upgradeRelease(UPGRADE_TEST_MANIFEST, '2.1.0', [
        'compose.yaml' => (string) preg_replace('#valkey/valkey:[^@"\s]+@sha256:[0-9a-f]{64}#', $newerValkey, $oldCompose),
    ]);
    $sandbox->rule('docker compose ps -a --format*', 0, upgradePs('2.0.0'))
        ->rule('docker compose run -d --no-deps -e OPENHDID_UPGRADE_ACK=*', 0, "openhdid-migrate-run-1\n")
        ->rule('docker wait *', 0, "1\n");
    upgradeApproved($sandbox, $release, $sum);
    $resume = $sandbox->run(['upgrade', '--resume', '--lang', 'en']);

    $rollback = $sandbox->run(['upgrade', '--rollback', '--yes', '--lang', 'en']);
    $compose = (string) file_get_contents($sandbox->dir.'/compose.yaml');

    expect($resume->exitCode())->toBe(1)
        ->and($resume->errorOutput())->toContain('only --rollback is left')
        ->and($rollback->exitCode())->toBe(0, $rollback->output().$rollback->errorOutput())
        ->and((string) file_get_contents($sandbox->root.'/fake/backup.log'))->toContain('backup.sh restore caller=2.1.0-')
        ->and((string) file_get_contents($sandbox->dir.'/.env'))->toContain("OPENHDID_VERSION=2.0.0\n", 'USER_ENTRA_MOBILE_CLIENT_ID=old-client')
        ->and((string) file_get_contents($sandbox->dir.'/.env'))->not->toContain('OPENHDID_UPGRADE_RUN')
        ->and($compose)->toContain($newerValkey)
        ->and(str_replace($newerValkey, '', $compose))->toBe(str_replace((string) preg_match('#valkey/valkey:[^@"\s]+@sha256:[0-9a-f]{64}#', $oldCompose, $old) ? $old[0] : '', '', $oldCompose))
        ->and(file_exists($sandbox->dir.'/.install/upgrade/current'))->toBeFalse()
        ->and($rollback->output())->toContain('Stepped back: 2.0.0 runs', 'the newer database or Valkey image stays');
});

it('goes on from the step after the last one done', function (): void {
    [$sandbox, $release, $sum] = upgradeSandbox();
    $sandbox->rule('docker compose ps -a --format*', 0, [upgradePs('2.0.0'), upgradePs('2.0.0'), upgradePs('2.1.0')])
        ->rule('docker compose run -d --no-deps -e OPENHDID_UPGRADE_ACK=*', 0, "openhdid-migrate-run-1\n")
        ->rule('docker wait *', 0, "0\n")
        ->rule('docker compose up -d --remove-orphans --wait*', 1, '', 'container web is unhealthy');
    [$stopped] = upgradeApproved($sandbox, $release, $sum);

    $sandbox->resetRules();
    $sandbox->rule('docker compose ps -a --format*', 0, upgradePs('2.1.0'))
        ->rule('docker compose ps -q web*', 0, "c0ffee\n");
    $resumed = $sandbox->run(['upgrade', '--resume', '--lang', 'en']);

    expect($stopped->exitCode())->toBe(2)
        ->and($stopped->errorOutput())->toContain('the services did not start healthy', './install.sh upgrade --status')
        ->and($resumed->exitCode())->toBe(0, $resumed->output().$resumed->errorOutput())
        ->and($resumed->output())->toContain('Going on: 2.1.0-', 'Done: 2.0.0 → 2.1.0')
        ->and(substr_count(implode("\n", $sandbox->callLines('docker')), 'OPENHDID_UPGRADE_ACK='))->toBe(1);
});

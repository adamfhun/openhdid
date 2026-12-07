<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/*
 * The parts of backup.sh the guided upgrade (install.sh upgrade) relies on: a protected backup the
 * nightly rotation keeps, a check of a backup without restoring it, the operator's own Compose
 * files in the configuration archive, and no second run while an upgrade owns the installation.
 */

function backupUpgradeScript(): string
{
    return openhdidReleaseFile('backup.sh') ?? test()->markTestSkipped('backup.sh is not part of this tree.');
}

/** A folder with the script, an installation's files and a docker that answers nothing. */
function backupUpgradeFolder(): string
{
    $dir = sys_get_temp_dir().'/hdid-backup-upgrade-'.bin2hex(random_bytes(4));
    mkdir($dir.'/bin', 0o755, true);
    file_put_contents($dir.'/backup.sh', backupUpgradeScript());
    chmod($dir.'/backup.sh', 0o755);
    file_put_contents($dir.'/bin/docker', "#!/bin/sh\nexit 0\n");
    chmod($dir.'/bin/docker', 0o755);
    file_put_contents($dir.'/compose.yaml', "services: {}\n");
    file_put_contents($dir.'/db.env', "DB_USERNAME=openhdid_migrate\n");
    file_put_contents($dir.'/.env', "OPENHDID_VERSION=1.16.2\nCOMPOSE_FILE=compose.yaml:profiles/5k/compose.yaml:compose.nfs.yaml:own/replica.yml:../outside.yaml:missing.yaml\n");
    file_put_contents($dir.'/compose.nfs.yaml', "volumes: {}\n");
    mkdir($dir.'/own');
    file_put_contents($dir.'/own/replica.yml', "services: {}\n");
    mkdir($dir.'/profiles/5k', 0o755, true);
    file_put_contents($dir.'/profiles/5k/compose.yaml', "services: {}\n");

    return $dir;
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 */
function backupUpgradeRun(string $dir, array $arguments, array $env = []): ProcessResult
{
    return Process::path($dir)->env(['PATH' => $dir.'/bin:'.getenv('PATH'), ...$env])->run(['bash', $dir.'/backup.sh', ...$arguments]);
}

afterEach(function (): void {
    foreach (glob(sys_get_temp_dir().'/hdid-backup-upgrade-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
});

it('archives the own Compose files of COMPOSE_FILE and takes them back on a restore', function (): void {
    $script = backupUpgradeScript();
    preg_match('/^config_archive\(\) \{.*?^\}\n/ms', $script, $archive);
    preg_match('/^own_compose_files\(\) \{.*?^\}\n/ms', $script, $own);
    preg_match('/^check_config_archive\(\) \{.*?^\}\n/ms', $script, $check);
    $dir = backupUpgradeFolder();

    $result = Process::path($dir)->run(['bash', '-c', 'set -euo pipefail; die() { echo "DIE: $*"; exit 1; }; '
        .$archive[0].$own[0].$check[0].'mkdir -m 700 work && config_archive work > config.tar.gz && check_config_archive config.tar.gz && tar tzf config.tar.gz']);

    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput())
        ->and(explode("\n", trim($result->output())))->toEqualCanonicalizing(['.env', 'db.env', 'compose.yaml', 'profiles/5k/compose.yaml', 'compose.nfs.yaml', 'own/replica.yml']);
});

it('refuses a configuration archive that would write a script or a dotted path', function (string $name): void {
    $script = backupUpgradeScript();
    preg_match('/^check_config_archive\(\) \{.*?^\}\n/ms', $script, $check);
    $dir = backupUpgradeFolder();
    @mkdir(dirname($dir.'/payload/'.$name), 0o755, true);
    file_put_contents($dir.'/payload/'.$name, "x\n");

    $result = Process::path($dir)->run(['bash', '-c', 'set -euo pipefail; die() { echo "DIE: $*"; exit 1; }; '
        .$check[0].'(cd payload && tar czf ../config.tar.gz '.escapeshellarg($name).') && check_config_archive config.tar.gz']);

    expect($result->output())->toContain('DIE: A beállítások mentésében nem várt fájl van');
})->with(['the backup script' => ['backup.sh'], 'the installer' => ['install.sh'], 'a dotted folder' => ['.install/state'], 'a deep path' => ['a/b/c.yaml']]);

it('checks a backup without restoring it', function (): void {
    $script = backupUpgradeScript();
    preg_match('/^verify_backup\(\) \{.*?^\}\n/ms', $script, $verify);
    preg_match('/^check_config_archive\(\) \{.*?^\}\n/ms', $script, $check);
    $dir = backupUpgradeFolder();
    $set = $dir.'/backup/2026-12-01_120000_frissites-1.16.2-1.17.0';
    mkdir($set, 0o700, true);
    Process::path($dir)->run(['bash', '-c', 'tar czf '.escapeshellarg($set.'/config.tar.gz').' .env db.env compose.yaml']);
    foreach (['tls', 'storage'] as $part) {
        Process::run(['bash', '-c', 'printf x | gzip -c > '.escapeshellarg("{$set}/{$part}.tar.gz")]);
    }
    Process::run(['bash', '-c', 'printf -- "-- dump\n-- Dump completed on 2026-12-01\n" | gzip -c > '.escapeshellarg($set.'/database.sql.gz')]);
    file_put_contents($set.'/info.txt', "openhdid_version=1.16.2\ndatabase=included\n");
    Process::path($set)->run(['bash', '-c', 'shasum -a 256 -- *.gz info.txt > SHA256SUMS']);
    $run = fn (): ProcessResult => Process::path($dir)->run(['bash', '-c', 'set -euo pipefail; QUIET=0; BACKUPS=$PWD/backup; NAME='.basename($set).'; '
        .'say() { echo "$*"; }; die() { echo "DIE: $*"; exit 1; }; checksum() { shasum -a 256 "$@"; }; '.$check[0].$verify[0].'verify_backup']);

    $good = $run();
    file_put_contents($set.'/info.txt', "openhdid_version=1.16.2\ndatabase=included\nchanged=1\n");
    $damaged = $run();

    expect($good->output())->toContain('rendben: backup/2026-12-01_120000_frissites-1.16.2-1.17.0')
        ->and($damaged->output())->toContain('DIE: A mentés ellenőrzőösszege nem egyezik');
});

it('leaves the protected upgrade backup out of the rotation', function (): void {
    $script = backupUpgradeScript();

    expect($script)->toContain('backup) lock; create_backup "${LABEL:+_$LABEL}"; prune ;;')
        ->and(preg_match('/^STAMP_PATTERN=\'(.*)\'$/m', $script, $pattern))->toBe(1)
        ->and(preg_match('/'.$pattern[1].'/', '2026-12-01_120000_frissites-1.16.2-1.17.0'))->toBe(0)
        ->and(preg_match('/'.$pattern[1].'/', '2026-12-01_120000'))->toBe(1);
});

it('skips the nightly backup while an upgrade owns the installation, and lets the upgrade run it', function (): void {
    $dir = backupUpgradeFolder();
    mkdir($dir.'/.install/upgrade', 0o700, true);
    file_put_contents($dir.'/.install/upgrade/current', "run=1.17.0-20261201-120000\nstep=backed_up\n");

    $nightly = backupUpgradeRun($dir, ['--quiet']);
    $manual = backupUpgradeRun($dir, ['restore']);
    $upgrade = backupUpgradeRun($dir, ['--label', 'frissites-1.16.2-1.17.0'], ['OPENHDID_UPGRADE_CALLER' => '1.17.0-20261201-120000']);

    expect($nightly->exitCode())->toBe(0)
        ->and($nightly->output().$nightly->errorOutput())->toBe('')
        ->and((string) file_get_contents($dir.'/backup/kihagyva.log'))->toContain('frissítés folyamatban (1.17.0-20261201-120000): az ütemezett mentés kimaradt')
        ->and($manual->exitCode())->toBe(1)
        ->and($manual->errorOutput())->toContain('Frissítés folyamatban (1.17.0-20261201-120000)', './install.sh upgrade --status')
        // The upgrade's own call passes the guard (and stops further on: the fake docker runs nothing).
        ->and($upgrade->errorOutput())->not->toContain('Frissítés folyamatban');
});

it('takes the upgrade options only where they belong', function (array $arguments, string $error): void {
    $result = backupUpgradeRun(backupUpgradeFolder(), $arguments);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($error);
})->with([
    'a label of another shape' => [['--label', 'before-upgrade'], 'A --label alakja: frissites-<forrás>-<cél>'],
    'a data-only backup' => [['--data-only'], 'A --data-only csak visszaállításhoz'],
    'a label on a restore' => [['restore', '--label', 'frissites-1.16.2-1.17.0'], 'A --label csak mentéshez adható'],
    'a relative folder' => [['--dir', 'opt/openhdid'], 'A --dir után egy telepítés abszolút útja kell'],
]);

it('restores data only with the schema-tolerant sign-out and starts nothing', function (): void {
    $script = backupUpgradeScript();
    preg_match('/^restore_data_only\(\) \{.*?^\}\n/ms', $script, $function);

    expect($function[0] ?? '')->toContain('SIGN_OUT_COMMAND=(artisan hdid:sign-out-all --force --reason=upgrade_rollback --schema-tolerant)', 'restore_database "$source" "$db_state"', 'restore_storage "$source"', 'sign_out_everyone')
        ->and($function[0] ?? '')->not->toContain('restore_config', 'up -d --wait --wait-timeout 300 >');
});

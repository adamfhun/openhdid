<?php

use App\System\UpgradeProbe;
use Tests\Support\UpgradeManifest;

/**
 * The upgrade manifest of the container release (upgrade.manifest): the installer's guided
 * upgrade follows it, and UPGRADE.md and the CHANGELOG "Before upgrading" part come from it.
 * The tag-based checks (what changed between two releases) run in the preflight
 * (deploy/openhdid/manifest.php); these run on any tree, the published one too.
 */
function upgradeManifestText(): string
{
    return openhdidReleaseFile('upgrade.manifest') ?? test()->markTestSkipped('upgrade.manifest is not part of this tree.');
}

function upgradeManifest(): UpgradeManifest
{
    return UpgradeManifest::parse(upgradeManifestText());
}

it('reads the manifest without an error', function (): void {
    expect(upgradeManifest()->errors())->toBe([]);
});

it('lists every migration after the first release once, in the order they run', function (): void {
    // The first release (1.0.0) shipped the migrations up to this one; there is no older source to upgrade from.
    $lastOfTheFirstRelease = '2026_09_17_120001_add_missing_event_table_indexes';
    $files = array_map(fn (string $file): string => basename($file, '.php'), glob(database_path('migrations/*.php')) ?: []);
    sort($files);

    expect($files)->toContain($lastOfTheFirstRelease)
        ->and(upgradeManifest()->migrations())->toBe(array_values(array_filter($files, fn (string $name): bool => strcmp($name, $lastOfTheFirstRelease) > 0)));
});

it('adds only keys the env examples still have, and removes only keys they lost', function (): void {
    $manifest = upgradeManifest();

    foreach (['env' => '.env.example', 'db.env' => 'db.env.example'] as $file => $example) {
        $text = (string) openhdidReleaseFile($example);
        foreach ($manifest->envState($file) as $key => $op) {
            $active = preg_match('/^'.$key.'=/m', $text) === 1;
            $sample = preg_match('/^# ?'.$key.'=/m', $text) === 1;
            match ($op) {
                'env.add' => expect($active || $sample)->toBeTrue("{$example} lacks {$key}, which the manifest adds"),
                'env.remove' => expect($active)->toBeFalse("{$example} still has {$key}, which the manifest removes"),
                default => null,
            };
        }
    }
});

it('marks the releases without a published release as unreleased', function (): void {
    $statuses = [];
    foreach (upgradeManifest()->releases as $release) {
        $statuses[$release['version']] = $release['keys']['status'];
    }

    expect($statuses)->toMatchArray(['1.7.0' => 'defective', '1.11.0' => 'unreleased', '1.13.0' => 'unreleased', '1.15.1' => 'unreleased'])
        ->and(array_keys($statuses)[0])->toBe('1.0.0');
});

it('marks a non-additive migration and a changed queued class as not rolling', function (): void {
    foreach (upgradeManifest()->releases as $release) {
        $risky = array_filter($release['ops'], fn (array $op): bool => $op['op'] === 'queue.compat' || ($op['op'] === 'migration' && $op['keys']['kind'] !== 'additive'));
        if ($risky !== []) {
            expect($release['keys']['rolling'])->toBe('no', "release {$release['version']}");
        }
    }
});

it('refuses a manifest that breaks the grammar or the rules', function (string $manifest, string $error): void {
    $errors = UpgradeManifest::parse($manifest)->errors();

    expect(implode("\n", $errors))->toContain($error);
})->with([
    'no format line' => ["release 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n", 'the first item must be "format 1"'],
    'an unknown item' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  env.drop FOO\n", 'unknown item "env.drop"'],
    'an unknown key' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  env.add FOO colour=red\n", 'env.add takes no key "colour"'],
    'versions out of order' => ["format 1\nrelease 1.1.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\nrelease 1.0.9 date=2026-09-24 status=published rolling=yes downtime=restart signout=none\n", 'release 1.0.9 does not follow 1.1.0'],
    'a missing text' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  note SOMETHING\n  text SOMETHING hu -- Valami.\n", 'ID SOMETHING (note) has 0 "en" text line(s), not one'],
    'an unused text' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  text NOBODY hu -- Senki.\n", 'text NOBODY: no item uses this ID'],
    'a data migration on a rolling release' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  migration 2026_09_23_100000_fill_things kind=data down=empty\n", 'a data migration needs rolling=no'],
    'a database image under restart' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  image.db mariadb\n", 'needs downtime=db-restart or stricter'],
    'a generated secret of another kind' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  env.secret DB_PASSWORD detect=external_db gen=alnum32 recreate=valkey\n", 'env.secret only for detect=bundled_valkey'],
    'a secret-looking key without secret=yes' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  env.add HDID_WEBHOOK_SECRET\n", 'looks like a secret and needs secret=yes'],
    'an unknown detector' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  behavior X detect=moon_phase\n  text X hu -- X.\n  text X en -- X.\n", 'unknown detector "moon_phase"'],
    'a decide default outside its options' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=none\n  decide D options=a,b default=c\n  text D hu -- D.\n  text D en -- D.\n  text D.a hu -- a\n  text D.a en -- a\n  text D.b hu -- b\n  text D.b en -- b\n", 'a default among them'],
    'a defective release without its fix' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=defective rolling=yes downtime=restart signout=none\n", 'fixed_by goes with status=defective'],
    'a sign-out without its reason' => ["format 1\nrelease 1.0.0 date=2026-09-23 status=published rolling=yes downtime=restart signout=all\n", 'signout_reason goes with signout=remember|all'],
]);

it('keeps the sections of the published releases apart from the growable lines', function (): void {
    $manifest = upgradeManifest();
    $grown = UpgradeManifest::parse(upgradeManifestText()."\nadvisory 1.14.0 LATE-NOTICE severity=warn\ntext LATE-NOTICE hu -- Késői figyelmeztetés.\ntext LATE-NOTICE en -- A late notice.\n");

    expect($grown->errors())->toBe([])
        ->and($grown->frozenLines('1.14.0'))->toBe($manifest->frozenLines('1.14.0'))
        ->and($manifest->frozenLines('1.14.0'))->toContain('migration 2026_10_25_100000_widen_outbound_message_body kind=alter down=lossy single_statement=yes')
        ->and(array_filter($manifest->frozenLines('1.14.0'), fn (string $line): bool => str_starts_with($line, 'manual ') || str_starts_with($line, 'note ')))->toBe([]);
});

it('knows every detector and probe the manifest may name, in the installer and the image', function (): void {
    $installer = openhdidReleaseFile('install.sh') ?? test()->markTestSkipped('install.sh is not part of this tree.');
    preg_match('/^upg_detect\(\) \{.*?^\}/ms', $installer, $detect);

    foreach (UpgradeManifest::DETECTORS as $detector) {
        expect($detect[0] ?? '')->toContain("        {$detector})");
    }
    foreach (UpgradeManifest::KEYED_DETECTORS as $detector) {
        expect($detect[0] ?? '')->toContain("        {$detector}:*)");
    }
    $probes = array_keys(UpgradeProbe::PROBES);
    sort($probes);
    expect($probes)->toBe(UpgradeManifest::PROBES)
        ->and((string) openhdidReleaseFile('docker/runtime.php'))->toContain(...array_map(fn (string $id): string => "'{$id}'", UpgradeManifest::INVARIANTS));
});

it('signs the checksum list of a release and attaches the upgrade files', function (): void {
    $workflow = (string) openhdidReleaseFile('.github/workflows/release.yml');
    $sums = strpos($workflow, '(cd "$assets" && sha256sum -- * > SHA256SUMS)');
    $sign = strpos($workflow, 'cosign sign-blob --yes --bundle "$assets/SHA256SUMS.sigstore.json" "$assets/SHA256SUMS"');

    expect($workflow)->toContain('cp upgrade.manifest "$assets/"', 'tar cf - kubernetes | gzip -n -c > "$assets/kubernetes.tar.gz"', '} > "$assets/release.txt"', "printf 'version=%s\\nimage=%s\\nindex_digest=%s")
        ->and(strpos($workflow, 'cp upgrade.manifest'))->toBeLessThan($sums)
        ->and($sign)->toBeGreaterThan($sums);
});

it('checks the signature with the pinned cosign image the bootstrap of UPGRADE.md shows too', function (): void {
    $installer = (string) openhdidReleaseFile('install.sh');
    preg_match('/^COSIGN_IMAGE=(ghcr\.io\/sigstore\/cosign\/cosign:v[0-9.]+@sha256:[0-9a-f]{64})$/m', $installer, $pin);

    expect($pin[1] ?? null)->not->toBeNull()
        ->and(substr_count((string) openhdidReleaseFile('UPGRADE.md'), $pin[1]))->toBe(2)
        ->and($installer)->toContain('--certificate-identity "$RELEASE_WORKFLOW$version" --certificate-oidc-issuer "$RELEASE_ISSUER"', 'RELEASE_WORKFLOW=https://github.com/adamfhun/openhdid/.github/workflows/release.yml@refs/tags/v');
});

it('lets the release scripts publish the manifest, check it against the tags and keep the pins current', function (): void {
    $main = fn (string $path): string => is_file(base_path($path)) ? (string) file_get_contents(base_path($path)) : test()->markTestSkipped("{$path} lives in the main repository only.");
    $preflight = $main('deploy/openhdid/preflight.sh');
    $platform = $main('deploy/openhdid/platform.sh');

    preg_match('/^ALLOWED_TOP=\(([^)]*)\)/ms', $preflight, $allowed);
    expect(preg_split('/\s+/', trim($allowed[1] ?? '')))->toContain('upgrade.manifest')
        ->and($preflight)->toContain('php "$HERE/manifest.php" check --clone "$CLONE" --tree "$OUT" --version "$VERSION"', 'php "$HERE/manifest.php" docs --tree "$OUT" --check')
        ->and($platform)->toContain('"$HERE/repo/install.sh" "$HERE/repo/UPGRADE.md")', '"ghcr.io/sigstore/cosign/cosign sigstore/cosign v"');
});

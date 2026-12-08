<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/*
 * deploy/openhdid/manifest.php: the preflight's check of the upgrade manifest against the tagged
 * releases of the published repository. A throwaway clone with one tag (1.0.0) and a release
 * folder of 1.1.0 stand for them.
 */

function manifestScript(): string
{
    $script = base_path('deploy/openhdid/manifest.php');
    if (! is_file($script)) {
        test()->markTestSkipped('manifest.php lives in the main repository only.');
    }

    return $script;
}

/**
 * The tagged 1.0.0 in a clone and the 1.1.0 release folder; returns [clone, tree].
 *
 * @return array{0: string, 1: string}
 */
function manifestScriptRepositories(): array
{
    $root = sys_get_temp_dir().'/hdid-manifest-'.bin2hex(random_bytes(4));
    $clone = $root.'/clone';
    $tree = $root.'/tree';
    foreach ([$clone.'/database/migrations', $tree.'/database/migrations', $clone.'/app/Jobs', $tree.'/app/Jobs'] as $folder) {
        mkdir($folder, 0o755, true);
    }
    $compose = fn (string $tag): string => "services:\n  mariadb:\n    image: mariadb:12.3.{$tag}@sha256:".str_repeat($tag, 64)."\n";
    $job = fn (string $constructor): string => "<?php\nnamespace App\\Jobs;\nclass SendThing implements ShouldQueue\n{\n    public function __construct({$constructor}) {}\n}\n";
    $migration = "<?php\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::create('things', fn (\$table) => \$table->id());\n    }\n\n    public function down(): void\n    {\n        Schema::drop('things');\n    }\n};\n";
    file_put_contents($clone.'/.env.example', "OPENHDID_VERSION=1.0.0\nKEEP_ME=1\n");
    file_put_contents($clone.'/compose.yaml', $compose('1'));
    file_put_contents($clone.'/app/Jobs/SendThing.php', $job('public string $id'));
    file_put_contents($clone.'/database/migrations/2026_01_01_000000_create_base.php', $migration);
    file_put_contents($clone.'/upgrade.manifest', "format 1\nrelease 1.0.0 date=2026-01-01 status=published rolling=yes downtime=restart signout=none\n");
    foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.name=t', '-c', 'user.email=t@example.org', 'commit', '-qm', 'v1.0.0'], ['tag', 'v1.0.0']] as $command) {
        Process::path($clone)->run(['git', ...$command])->throw();
    }

    File::copyDirectory($clone, $tree);
    File::deleteDirectory($tree.'/.git');
    file_put_contents($tree.'/.env.example', "OPENHDID_VERSION=1.1.0\nKEEP_ME=1\nNEW_SETTING=\n");
    file_put_contents($tree.'/compose.yaml', $compose('2'));
    file_put_contents($tree.'/app/Jobs/SendThing.php', $job('public string $id, public bool $urgent = false'));
    file_put_contents($tree.'/database/migrations/2026_02_01_000000_add_things.php', $migration);

    return [$clone, $tree];
}

/**
 * @param  list<string>  $arguments
 */
function manifestScriptRun(array $arguments): ProcessResult
{
    return Process::run([PHP_BINARY, manifestScript(), ...$arguments]);
}

afterEach(function (): void {
    foreach (glob(sys_get_temp_dir().'/hdid-manifest-*') ?: [] as $folder) {
        File::deleteDirectory($folder);
    }
});

it('names every change of a release that its section lacks, with a draft line', function (): void {
    [$clone, $tree] = manifestScriptRepositories();
    file_put_contents($tree.'/upgrade.manifest', "format 1\nrelease 1.0.0 date=2026-01-01 status=published rolling=yes downtime=restart signout=none\nrelease 1.1.0 date=2026-02-01 status=published rolling=yes downtime=restart signout=none\n");

    $check = manifestScriptRun(['check', '--clone', $clone, '--tree', $tree, '--version', '1.1.0', '--date', '2026-02-01']);

    expect($check->exitCode())->toBe(1)
        ->and($check->errorOutput())->toContain(
            '.env.example: NEW_SETTING (new active key)', 'env.add NEW_SETTING',
            'new migration 2026_02_01_000000_add_things',
            'compose.yaml changed', 'sum compose.yaml '.hash('sha256', (string) file_get_contents($tree.'/compose.yaml')),
            'queued class App\Jobs\SendThing: constructor changed', 'queue.compat -- App\Jobs\SendThing',
            'the mariadb image changed', 'image.db mariadb',
        );
});

it('passes a complete section and the history of the tags', function (): void {
    [$clone, $tree] = manifestScriptRepositories();
    $sum = hash('sha256', (string) file_get_contents($tree.'/compose.yaml'));
    file_put_contents($tree.'/upgrade.manifest', "format 1\nrelease 1.0.0 date=2026-01-01 status=published rolling=yes downtime=restart signout=none\n"
        ."release 1.1.0 date=2026-02-01 status=published rolling=no downtime=db-restart signout=none\n"
        ."  env.add NEW_SETTING\n  migration 2026_02_01_000000_add_things kind=additive down=ok\n  image.db mariadb\n  queue.compat -- App\\Jobs\\SendThing\n  sum compose.yaml {$sum}\n");

    $check = manifestScriptRun(['check', '--clone', $clone, '--tree', $tree, '--version', '1.1.0', '--date', '2026-02-01']);
    $wrongDate = manifestScriptRun(['check', '--clone', $clone, '--tree', $tree, '--version', '1.1.0', '--date', '2026-02-02']);

    expect($check->exitCode())->toBe(0, $check->errorOutput())
        ->and($wrongDate->exitCode())->toBe(1)
        ->and($wrongDate->errorOutput())->toContain('date=2026-02-01, the CHANGELOG says 2026-02-02');
});

it('refuses a changed item of a published section, but takes a late note', function (): void {
    [$clone, $tree] = manifestScriptRepositories();
    $sum = hash('sha256', (string) file_get_contents($tree.'/compose.yaml'));
    $rest = "release 1.1.0 date=2026-02-01 status=published rolling=no downtime=db-restart signout=none\n"
        ."  env.add NEW_SETTING\n  migration 2026_02_01_000000_add_things kind=additive down=ok\n  image.db mariadb\n  queue.compat -- App\\Jobs\\SendThing\n  sum compose.yaml {$sum}\n";
    file_put_contents($tree.'/upgrade.manifest', "format 1\nrelease 1.0.0 date=2026-01-01 status=published rolling=no downtime=restart signout=none\n".$rest);
    $changed = manifestScriptRun(['check', '--clone', $clone, '--tree', $tree, '--version', '1.1.0']);
    file_put_contents($tree.'/upgrade.manifest', "format 1\nrelease 1.0.0 date=2026-01-01 status=published rolling=yes downtime=restart signout=none\n  note LATE\n  text LATE hu -- Késői megjegyzés.\n  text LATE en -- A late note.\n".$rest);
    $grown = manifestScriptRun(['check', '--clone', $clone, '--tree', $tree, '--version', '1.1.0']);

    expect($changed->exitCode())->toBe(1)
        ->and($changed->errorOutput())->toContain('release 1.0.0 was published with other items')
        ->and($grown->exitCode())->toBe(0, $grown->errorOutput());
});

it('checks the CHANGELOG list in the newest release\'s own block, also below an unreleased one', function (): void {
    $installer = base_path('deploy/openhdid/repo/install.sh');
    if (! is_file($installer)) {
        test()->markTestSkipped('The installer is not part of this tree.');
    }
    $tree = sys_get_temp_dir().'/hdid-manifest-'.bin2hex(random_bytes(4));
    mkdir($tree, 0o755, true);
    copy($installer, $tree.'/install.sh');
    file_put_contents($tree.'/upgrade.manifest', "format 1\nrelease 1.0.0 date=2026-01-01 status=published rolling=yes downtime=restart signout=none\n"
        ."release 1.1.0 date=2026-02-01 status=published rolling=no downtime=db-restart signout=none\n  image.db mariadb\n");
    file_put_contents($tree.'/UPGRADE.md', "<!-- install.sh upgrade doc --lang hu -->\n<!-- /install.sh upgrade doc -->\n<!-- install.sh upgrade doc --lang en -->\n<!-- /install.sh upgrade doc -->\n");
    manifestScriptRun(['docs', '--tree', $tree]);
    $list = fn (string $language): string => rtrim(Process::path($tree)->run(['bash', $tree.'/install.sh', 'upgrade', 'doc', '--changelog', '--since', '1.0.0', '--until', '1.1.0', '--lang', $language])->output());
    $release = "## [1.1.0] – 2026-02-01\n\n### Magyar\n- Javítás.\n\n**Frissítés előtt:**\n{$list('hu')}\n\n### English\n- A fix.\n\n**Before upgrading:**\n{$list('en')}\n\n";
    $unreleased = "## [Unreleased]\n\n### Magyar\n- Kivétel.\n\n**Frissítés előtt:** migráció nincs.\n\n### English\n- A waiver.\n\n**Before upgrading:** no migration.\n\n";
    $check = function (string $changelog) use ($tree): ProcessResult {
        file_put_contents($tree.'/CHANGELOG.md', "# Changelog\n\n".$changelog);

        return manifestScriptRun(['docs', '--tree', $tree, '--check']);
    };

    $alone = $check($release);
    $below = $check($unreleased.$release);
    $missing = $check($unreleased."## [1.1.0] – 2026-02-01\n\n### Magyar\n- Javítás.\n\n### English\n- A fix.\n\n");
    $upcoming = $check(str_replace('## [1.1.0] – 2026-02-01', '## [Unreleased]', $release));

    expect($list('hu'))->toContain('mariadb')
        ->and($alone->exitCode())->toBe(0, $alone->output().$alone->errorOutput())
        ->and($below->exitCode())->toBe(0, $below->output().$below->errorOutput())
        ->and($missing->exitCode())->toBe(1)
        ->and($missing->output().$missing->errorOutput())->toContain('CHANGELOG.md (hu, 1.1.0)')
        ->and($upcoming->exitCode())->toBe(0, $upcoming->output().$upcoming->errorOutput());
});

it('asks for the full upgrade matrix on a minor release and names the previous one', function (): void {
    [$clone, $tree] = manifestScriptRepositories();
    file_put_contents($tree.'/upgrade.manifest', "format 1\nrelease 1.0.0 date=2026-01-01 status=published rolling=yes downtime=restart signout=none\n");

    expect(trim(manifestScriptRun(['matrix', '--clone', $clone, '--tree', $tree, '--version', '1.1.0'])->output()))->toBe('full 1.0.0 (minor or major release)')
        ->and(trim(manifestScriptRun(['matrix', '--clone', $clone, '--tree', $tree, '--version', '1.0.1'])->output()))->toBe('previous 1.0.0');
});

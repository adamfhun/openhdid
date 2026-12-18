<?php

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * The platform pins of the container release (deploy/openhdid/platform.sh, the Dockerfile, the scans).
 *
 * - A new curl or nginx source is pinned, and the curl source is built, only when a pinned key signed
 *   it: the downloaded key files may hold other keys, and those sign nothing (F44, TEL-4).
 * - Every image is pinned by digest in every file that names it, and a rebuilt image of the same tag
 *   is a change of its own; an unreachable registry never leaves an empty digest behind (F55).
 * - The bundled MariaDB and Valkey images are scanned in the preflight and every week (F55, TEL-5). A
 *   finding that no publisher rebuild removes is waived for these scans alone, by its id and exact path,
 *   with a reason and a review date at most a year ahead.
 * - The image of OpenHDID is scanned without waivers. The release gates alone (the preflight, release.yml)
 *   read its own public waiver file while it exists: a fixed Alpine package published for one
 *   architecture only, for code the image does not contain, by exact package version, with a reason and
 *   a review date at most 45 days ahead; the weekly scan never reads it (owner decision, 2026-12-18).
 *
 * platform.sh runs in a throwaway copy of deploy/openhdid with a fake docker and curl in front of PATH:
 * the fake curl serves every version feed with the versions pinned now, so only digests differ, and
 * the fake docker answers "buildx imagetools inspect" from a registry table. platform.sh and the
 * preflight live in the main repository only; the Dockerfile and the workflows also in an exported tree.
 */

/**
 * A release file: under deploy/openhdid/repo in the main repository, at the root of an exported tree.
 */
function platformScriptRelease(string $path): string
{
    foreach ([base_path('deploy/openhdid/repo/'.$path), base_path($path)] as $candidate) {
        if (is_file($candidate)) {
            return (string) file_get_contents($candidate);
        }
    }

    test()->markTestSkipped("{$path} is not part of this tree.");
}

function platformScriptMain(string $path): string
{
    if (! is_file(base_path($path))) {
        test()->markTestSkipped("{$path} lives in the main repository only.");
    }

    return (string) file_get_contents(base_path($path));
}

/**
 * Every pinned image reference in the files under a folder (not the Markdown texts): "name:tag" => "sha256:…".
 *
 * @return array<string, string>
 */
function platformScriptPins(string $folder): array
{
    $pins = [];
    foreach (File::allFiles($folder, true) as $file) {
        // A changelog may quote a digest; only the files that pin one count.
        if ($file->getExtension() === 'md') {
            continue;
        }
        preg_match_all('/([a-z0-9][a-z0-9.\/_-]*:[^@"\s]+)@(sha256:[0-9a-f]{64})/', $file->getContents(), $matches, PREG_SET_ORDER);
        foreach ($matches as [, $tag, $digest]) {
            $pins[$tag] = $digest;
        }
    }
    ksort($pins);

    return $pins;
}

/**
 * The content hash of every file under a folder, by relative path.
 *
 * @return array<string, string>
 */
function platformScriptHashes(string $folder): array
{
    $hashes = [];
    foreach (File::allFiles($folder, true) as $file) {
        $hashes[$file->getRelativePathname()] = hash_file('sha256', $file->getPathname());
    }
    ksort($hashes);

    return $hashes;
}

function platformScriptFolders(?string $add = null, bool $forget = false): array
{
    static $folders = [];

    if ($add !== null) {
        $folders[] = $add;
    }
    $current = $folders;
    if ($forget) {
        $folders = [];
    }

    return $current;
}

afterEach(function (): void {
    foreach (platformScriptFolders(forget: true) as $folder) {
        File::deleteDirectory($folder);
    }
});

/**
 * The first pinned tag of an image ("mariadb" => "mariadb:12.3.3").
 *
 * @param  array<string, string>  $pins
 */
function platformScriptTag(array $pins, string $image): string
{
    foreach (array_keys($pins) as $tag) {
        if (str_starts_with($tag, $image.':')) {
            return $tag;
        }
    }

    return '';
}

/**
 * What the test registry answers: the pinned digests, except where a test says otherwise.
 *
 * @param  array{root: string, pins: array<string, string>}  $sandbox
 * @param  array<string, string|null>  $answers  "name:tag" => the digest the registry gives now; null: the
 *                                               lookup fails, '': it answers with an empty digest
 */
function platformScriptRegistry(array $sandbox, array $answers): void
{
    $table = [];
    foreach ([...$sandbox['pins'], ...$answers] as $tag => $digest) {
        $table[] = $tag.' '.($digest === null ? 'unreachable' : ($digest === '' ? 'empty' : $digest));
    }
    file_put_contents($sandbox['root'].'/registry', implode("\n", $table)."\n");
}

/**
 * A copy of deploy/openhdid in a repository of its own, a fake docker and curl, and the version feeds.
 *
 * @return array{root: string, here: string, pins: array<string, string>, before: array<string, string>}
 */
function platformScriptSandbox(): array
{
    if (! is_file(base_path('deploy/openhdid/platform.sh'))) {
        test()->markTestSkipped('platform.sh lives in the main repository only.');
    }

    $root = realpath(sys_get_temp_dir()).'/openhdid-platform-'.bin2hex(random_bytes(6));
    platformScriptFolders($root);
    $here = $root.'/deploy/openhdid';
    File::copyDirectory(base_path('deploy/openhdid'), $here);
    foreach (['bin', 'feeds'] as $folder) {
        mkdir($root.'/'.$folder, 0700, true);
    }
    Process::path($root)->run(['git', 'init', '-q']);

    $pins = platformScriptPins($here);
    platformScriptRegistry(['root' => $root, 'pins' => $pins], []);

    $dockerfile = (string) file_get_contents($here.'/repo/Dockerfile');
    $arg = function (string $name) use ($dockerfile): string {
        preg_match('/^ARG '.$name.'=(\S+)$/m', $dockerfile, $match);

        return $match[1] ?? '';
    };
    $tagOf = fn (string $image): string => substr(platformScriptTag($pins, $image), strlen($image) + 1);
    preg_match('/^php:([0-9.]+)-fpm-alpine([0-9.]+)@/', $arg('PHP_IMAGE'), $php);
    preg_match('/^node:([0-9.]+)-alpine/', $arg('NODE_IMAGE'), $node);
    preg_match('/^composer:([0-9.]+)@/', $arg('COMPOSER_IMAGE'), $composer);
    [$phpVersion, $alpine] = [$php[1] ?? '', $php[2] ?? ''];
    $maria = $tagOf('mariadb');
    $valkey = $tagOf('valkey/valkey');
    $branch = fn (string $version): string => implode('.', array_slice(explode('.', $version), 0, 2));
    $release = fn (string $tag): string => json_encode(['tag_name' => 'v'.ltrim($tag, 'v')]);

    $feeds = [
        'https://endoflife.date/api/php.json' => json_encode([['cycle' => $branch($phpVersion), 'latest' => $phpVersion]]),
        'https://www.php.net/releases/index.php?json&max=100&version='.$branch($phpVersion) => json_encode([$phpVersion => ['date' => '01 Jan 2000', 'tags' => ['security']]]),
        'https://endoflife.date/api/alpine-linux.json' => json_encode([['cycle' => $alpine, 'eol' => '2999-12-31']]),
        'https://endoflife.date/api/nodejs.json' => json_encode([['cycle' => explode('.', $node[1] ?? '')[0], 'lts' => '2000-01-01', 'eol' => '2999-12-31', 'latest' => $node[1] ?? '']]),
        'https://api.github.com/repos/composer/composer/releases/latest' => json_encode(['tag_name' => $composer[1] ?? '']),
        'https://nginx.org/en/download.html' => '<a href="/download/nginx-'.$arg('NGINX_VERSION').'.tar.gz">nginx-'.$arg('NGINX_VERSION').'</a>',
        'https://api.github.com/repos/openresty/headers-more-nginx-module/tags?per_page=20' => json_encode([['name' => 'v'.$arg('HEADERS_MORE_VERSION')]]),
        'https://api.github.com/repos/phpredis/phpredis/releases/latest' => json_encode(['tag_name' => $arg('PHPREDIS_VERSION')]),
        'https://endoflife.date/api/mariadb.json' => json_encode([['cycle' => $branch($maria), 'latest' => $maria, 'lts' => true, 'releaseDate' => '2000-01-01']]),
        "https://hub.docker.com/v2/repositories/valkey/valkey/tags?page_size=100&name=-alpine{$alpine}" => json_encode(['results' => [['name' => $valkey]]]),
        'https://api.github.com/repos/gitleaks/gitleaks/releases/latest' => $release($tagOf('ghcr.io/gitleaks/gitleaks')),
        'https://api.github.com/repos/aquasecurity/trivy/releases/latest' => $release($tagOf('ghcr.io/aquasecurity/trivy')),
        'https://api.github.com/repos/hadolint/hadolint/releases/latest' => $release($tagOf('ghcr.io/hadolint/hadolint')),
        'https://api.github.com/repos/yannh/kubeconform/releases/latest' => $release($tagOf('ghcr.io/yannh/kubeconform')),
        'https://api.github.com/repos/koalaman/shellcheck/releases/latest' => $release($tagOf('koalaman/shellcheck')),
        'https://api.github.com/repos/sigstore/cosign/releases/latest' => $release($tagOf('ghcr.io/sigstore/cosign/cosign')),
        'https://api.github.com/repos/kubernetes-sigs/kustomize/releases?per_page=30' => json_encode([['tag_name' => 'kustomize/'.$tagOf('registry.k8s.io/kustomize/kustomize')]]),
    ];
    $index = [];
    foreach (array_values(array_keys($feeds)) as $number => $url) {
        file_put_contents($root.'/feeds/'.$number, $feeds[$url]);
        $index[] = $url."\t".$number;
    }
    file_put_contents($root.'/feeds/index', implode("\n", $index)."\n");

    file_put_contents($root.'/bin/docker', <<<'BASH'
#!/usr/bin/env bash
# The registry of the platform.sh tests: "buildx imagetools inspect <ref>" answers from the table.
dir=$(cd "$(dirname "$0")/.." && pwd)
printf 'docker %s\n' "$*" >> "$dir/calls"
if [[ ${1-} == buildx && ${2-} == imagetools && ${3-} == inspect ]]; then
    while read -r ref digest; do
        [[ $ref == "${4-}" ]] || continue
        case $digest in
            unreachable) echo "ERROR: failed to do request: dial tcp: i/o timeout" >&2; exit 1 ;;
            empty) echo '""'; exit 0 ;;
            *) printf '"%s"\n' "$digest"; exit 0 ;;
        esac
    done < "$dir/registry"
    echo "ERROR: ${4-}: not found" >&2
    exit 1
fi
# The signature check in the pinned Alpine: the verdict is the "signature" file of the test.
if [[ ${1-} == run && -f $dir/signature ]]; then
    if [[ $(cat "$dir/signature") == good ]]; then
        echo 'gpgv: Good signature from "Test Signer <signer@example.invalid>"'
        exit 0
    fi
    echo "gpgv: Can't check signature: No public key" >&2
    exit 2
fi
echo "unexpected docker call: $*" >&2
exit 1
BASH);
    file_put_contents($root.'/bin/curl', <<<'BASH'
#!/usr/bin/env bash
# The feeds of the platform.sh tests: a known URL is served from feeds/, anything else is a 404.
dir=$(cd "$(dirname "$0")/.." && pwd)
target="" url=""
while [[ $# -gt 0 ]]; do
    case $1 in
        -o) target=$2; shift 2 ;;
        --retry) shift 2 ;;
        -*) shift ;;
        *) url=$1; shift ;;
    esac
done
printf 'curl %s\n' "$url" >> "$dir/calls"
while IFS=$'\t' read -r known file; do
    [[ $known == "$url" ]] || continue
    if [[ -n $target ]]; then cp "$dir/feeds/$file" "$target"; else cat "$dir/feeds/$file"; fi
    exit 0
done < "$dir/feeds/index"
echo "curl: (22) The requested URL returned error: 404" >&2
exit 22
BASH);
    chmod($root.'/bin/docker', 0755);
    chmod($root.'/bin/curl', 0755);

    return ['root' => $root, 'here' => $here, 'pins' => $pins, 'before' => platformScriptHashes($here)];
}

/**
 * Serve other answers for some feed URLs (or new ones: a download, a signature, a key file).
 *
 * @param  array{root: string}  $sandbox
 * @param  array<string, string>  $feeds  URL => body
 */
function platformScriptFeeds(array $sandbox, array $feeds): void
{
    $index = array_filter(explode("\n", (string) file_get_contents($sandbox['root'].'/feeds/index')));
    foreach ($feeds as $url => $body) {
        $index = array_filter($index, fn (string $line): bool => ! str_starts_with($line, $url."\t"));
        $file = 'extra-'.bin2hex(random_bytes(6));
        file_put_contents($sandbox['root'].'/feeds/'.$file, $body);
        $index[] = $url."\t".$file;
    }
    file_put_contents($sandbox['root'].'/feeds/index', implode("\n", $index)."\n");
}

/**
 * @param  array{root: string, here: string}  $sandbox
 */
function platformScriptRun(array $sandbox, string $mode): ProcessResult
{
    // The script's temporary folders (downloads) stay inside the sandbox, also when it stops.
    File::ensureDirectoryExists($sandbox['root'].'/tmp');

    return Process::path($sandbox['root'])
        ->env([
            'PATH' => $sandbox['root'].'/bin:'.getenv('PATH'),
            'HOME' => $sandbox['root'],
            'TMPDIR' => $sandbox['root'].'/tmp',
            'LC_ALL' => 'C',
            'GIT_CONFIG_NOSYSTEM' => '1',
        ])
        ->timeout(60)
        ->run(['bash', $sandbox['here'].'/platform.sh', $mode]);
}

/**
 * The digest a test registry gives for a rebuilt image of the same tag.
 */
function platformScriptRebuilt(string $tag): string
{
    return 'sha256:'.hash('sha256', 'rebuilt '.$tag);
}

it('reports a rebuilt image of the same version as a change and repins it on its own', function (): void {
    $sandbox = platformScriptSandbox();
    $maria = platformScriptTag($sandbox['pins'], 'mariadb');
    $old = $sandbox['pins'][$maria];
    $new = platformScriptRebuilt($maria);
    platformScriptRegistry($sandbox, [$maria => $new]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->toBe(0, $check->output().$check->errorOutput())
        ->and($check->output())->toContain($maria)
        ->and($check->output())->toContain('új digest')
        ->and($check->output())->toContain('1 frissíthető összetevő')
        ->and($check->output())->not->toContain('Minden rögzítés naprakész');

    $apply = platformScriptRun($sandbox, 'apply');
    $compose = (string) file_get_contents($sandbox['here'].'/repo/compose.yaml');
    $infra = (string) file_get_contents($sandbox['here'].'/repo/profiles/10k/infra.yaml');

    expect($apply->exitCode())->toBe(0, $apply->output().$apply->errorOutput())
        ->and($compose)->toContain("{$maria}@{$new}")->not->toContain($old)
        ->and($infra)->toContain("{$maria}@{$new}")->not->toContain($old);

    // Only the files that pin MariaDB changed, and nothing was downloaded or run.
    $changed = array_keys(array_diff_assoc(platformScriptHashes($sandbox['here']), $sandbox['before']));
    expect($changed)->toEqualCanonicalizing(['repo/compose.yaml', 'repo/profiles/10k/infra.yaml'])
        ->and((string) file_get_contents($sandbox['root'].'/calls'))->not->toContain('docker run');
});

it('repins every image in every file that pins it when the registry has rebuilt them all', function (): void {
    $sandbox = platformScriptSandbox();
    $tags = array_keys($sandbox['pins']);
    $rebuilt = array_combine($tags, array_map('platformScriptRebuilt', $tags));
    platformScriptRegistry($sandbox, $rebuilt);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->toBe(0, $check->output().$check->errorOutput())
        ->and($check->output())->toContain(count($sandbox['pins']).' frissíthető összetevő');

    $apply = platformScriptRun($sandbox, 'apply');

    expect($apply->exitCode())->toBe(0, $apply->output().$apply->errorOutput());

    // Any file still naming an old digest pins an image that platform.sh does not manage there.
    $left = [];
    foreach (File::allFiles($sandbox['here'], true) as $file) {
        foreach ($sandbox['pins'] as $tag => $digest) {
            if ($file->getExtension() !== 'md' && str_contains($file->getContents(), $digest)) {
                $left[] = $file->getRelativePathname().": {$tag}";
            }
        }
    }
    expect($left)->toBe([])
        ->and(platformScriptPins($sandbox['here']))->toBe($rebuilt);
});

/**
 * The MariaDB feed announcing the next patch release of the pinned branch.
 *
 * @return string the next version
 */
function platformScriptNextMariadb(array $sandbox): string
{
    $current = substr(platformScriptTag($sandbox['pins'], 'mariadb'), strlen('mariadb:'));
    [$major, $minor, $patch] = explode('.', $current);
    $next = $major.'.'.$minor.'.'.((int) $patch + 1);
    platformScriptFeeds($sandbox, ['https://endoflife.date/api/mariadb.json' => json_encode([['cycle' => $major.'.'.$minor, 'latest' => $next, 'lts' => true, 'releaseDate' => '2000-01-01']])]);

    return $next;
}

/**
 * A new release announced before its image is published (MariaDB 12.3.4, 2026-11-19): that image keeps
 * its pin, checked like any other, and the rest is updated (owner's decision); nothing empty is written.
 */
it('keeps an image whose newer version is not published yet on its pin and updates the rest', function (): void {
    $sandbox = platformScriptSandbox();
    $maria = platformScriptTag($sandbox['pins'], 'mariadb');
    $valkey = platformScriptTag($sandbox['pins'], 'valkey/valkey');
    $rebuilt = platformScriptRebuilt($valkey);
    $next = platformScriptNextMariadb($sandbox);
    // mariadb:<next> is not in the registry (not found); Valkey was rebuilt.
    platformScriptRegistry($sandbox, [$valkey => $rebuilt]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->toBe(0, $check->output().$check->errorOutput())
        ->and($check->output())->toContain("mariadb:{$next}", 'még nincs közzétéve, marad: '.$maria, 'Még nem közzétett image');

    $apply = platformScriptRun($sandbox, 'apply');
    $compose = (string) file_get_contents($sandbox['here'].'/repo/compose.yaml');

    expect($apply->exitCode())->toBe(0, $apply->output().$apply->errorOutput())
        ->and($compose)->toContain("{$maria}@{$sandbox['pins'][$maria]}", "{$valkey}@{$rebuilt}")
        ->and($compose)->not->toContain("mariadb:{$next}");
});

it('still writes nothing when neither the newer nor the pinned tag of an image has a digest', function (): void {
    $sandbox = platformScriptSandbox();
    $maria = platformScriptTag($sandbox['pins'], 'mariadb');
    $valkey = platformScriptTag($sandbox['pins'], 'valkey/valkey');
    $next = platformScriptNextMariadb($sandbox);
    platformScriptRegistry($sandbox, [$maria => null, $valkey => platformScriptRebuilt($valkey)]);

    $apply = platformScriptRun($sandbox, 'apply');

    expect($apply->exitCode())->not->toBe(0)
        ->and($apply->output().$apply->errorOutput())->toContain("mariadb:{$next}", 'semmi nem íródott át')
        ->and(platformScriptHashes($sandbox['here']))->toBe($sandbox['before']);
});

it('never writes an empty digest into a pin when the registry gives none', function (?string $answer): void {
    $sandbox = platformScriptSandbox();
    $maria = platformScriptTag($sandbox['pins'], 'mariadb');
    $valkey = platformScriptTag($sandbox['pins'], 'valkey/valkey');
    // MariaDB cannot be looked up, while Valkey was rebuilt: nothing may be written, not even Valkey.
    platformScriptRegistry($sandbox, [$maria => $answer, $valkey => platformScriptRebuilt($valkey)]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->not->toBe(0)
        ->and($check->output().$check->errorOutput())->toContain($maria)
        ->and($check->output())->not->toContain('Minden rögzítés naprakész');

    $apply = platformScriptRun($sandbox, 'apply');

    expect($apply->exitCode())->not->toBe(0)
        ->and($apply->output().$apply->errorOutput())->toContain($maria)
        ->and($apply->output().$apply->errorOutput())->toContain('semmi nem íródott át')
        ->and(platformScriptHashes($sandbox['here']))->toBe($sandbox['before']);
})->with([
    'the lookup fails' => [null],
    'the registry answers with an empty digest' => [''],
]);

it('pins a new nginx source only after a pinned key signed it, and writes nothing at all when none did', function (bool $signed): void {
    $sandbox = platformScriptSandbox();
    $maria = platformScriptTag($sandbox['pins'], 'mariadb');
    $rebuilt = platformScriptRebuilt($maria);
    // A rebuilt MariaDB waits to be repinned while a newer nginx mainline release comes out.
    platformScriptRegistry($sandbox, [$maria => $rebuilt]);
    preg_match('/^ARG NGINX_VERSION=(\d+)\.(\d+)\.(\d+)$/m', (string) file_get_contents($sandbox['here'].'/repo/Dockerfile'), $current);
    $version = ($current[1] ?? '1').'.'.($current[2] ?? '0').'.'.(((int) ($current[3] ?? 0)) + 1);
    $tarball = "nginx {$version} source\n";
    platformScriptFeeds($sandbox, [
        'https://nginx.org/en/download.html' => "<a href=\"/download/nginx-{$version}.tar.gz\">nginx-{$version}</a>",
        "https://nginx.org/download/nginx-{$version}.tar.gz" => $tarball,
        "https://nginx.org/download/nginx-{$version}.tar.gz.asc" => "signature\n",
        'https://nginx.org/en/pgp_keys.html' => '<a href="/keys/pluknet.key">key</a> <a href="/keys/added.key">key</a>',
        'https://nginx.org/keys/pluknet.key' => "pinned key\n",
        'https://nginx.org/keys/added.key' => "added key\n",
    ]);
    file_put_contents($sandbox['root'].'/signature', $signed ? 'good' : 'refused');
    preg_match('/^NGINX_PGP_FINGERPRINTS=\(([^)]*)\)$/m', (string) file_get_contents($sandbox['here'].'/platform.sh'), $pinned);

    $apply = platformScriptRun($sandbox, 'apply');

    if ($signed) {
        $dockerfile = (string) file_get_contents($sandbox['here'].'/repo/Dockerfile');
        expect($apply->exitCode())->toBe(0, $apply->output().$apply->errorOutput())
            ->and($apply->output())->toContain('aláíró: "Test Signer')
            ->and($dockerfile)->toContain("ARG NGINX_VERSION={$version}\n")
            ->and($dockerfile)->toContain('ARG NGINX_SHA256='.hash('sha256', $tarball)."\n")
            ->and((string) file_get_contents($sandbox['here'].'/repo/compose.yaml'))->toContain("{$maria}@{$rebuilt}");
    } else {
        // Not even the rebuilt MariaDB, which needs no signature, is written.
        expect($apply->exitCode())->not->toBe(0)
            ->and(platformScriptHashes($sandbox['here']))->toBe($sandbox['before'])
            ->and($apply->errorOutput())->toContain('NGINX_PGP_FINGERPRINTS');
    }

    // The check runs over the downloaded key files with the pinned fingerprints, nothing else.
    expect((string) file_get_contents($sandbox['root'].'/calls'))->toContain('sh nginx.tar.gz '.trim($pinned[1] ?? ''));
})->with([
    'a pinned key signed it' => [true],
    'no pinned key signed it' => [false],
]);

it('builds no libcurl of its own: PHP loads the Alpine package, and NTLM is the EWS transport\'s own', function (): void {
    $dockerfile = platformScriptRelease('Dockerfile');

    // curl 8.24 removed NTLM; the EWS Windows sign-in is our own NTLMv2 (MD4 and HMAC-MD5 from PHP's
    // hash extension), so the image needs neither a libcurl built from source nor its signing key.
    expect($dockerfile)->not->toMatch('/^FROM \S+ AS libcurl$/m')
        ->and($dockerfile)->not->toContain('CURL_')
        ->and($dockerfile)->not->toContain('/usr/local/lib/libcurl')
        ->and($dockerfile)->toContain('in_array("md4", hash_algos(), true)');
});

it('upgrades the Alpine packages again in every release, never from a layer cached by an earlier one', function (): void {
    $dockerfile = platformScriptRelease('Dockerfile');
    preg_match('/^FROM \S+ AS php$(.*?)^FROM /ms', $dockerfile, $stage);
    $php = $stage[1] ?? '';
    $upgrade = strpos($php, 'apk upgrade --no-cache');
    $argument = strpos($php, "\nARG OPENHDID_VERSION\n");

    // The CI build cache is shared between releases (one scope per platform), and the base image
    // digest often stays: only the release version, passed as a build argument, makes it a new layer.
    expect($upgrade)->toBeInt()
        ->and($argument)->toBeInt()
        ->and($argument)->toBeLessThan($upgrade)
        ->and(substr_count(platformScriptRelease('.github/workflows/release.yml'), 'build-args: OPENHDID_VERSION=${{ steps.version.outputs.version }}'))->toBe(2);
});

it('keeps pipes into an early-exiting grep or head out of every pipefail stage of the Dockerfile', function (): void {
    $dockerfile = (string) preg_replace('/\\\\\n/', ' ', platformScriptRelease('Dockerfile'));
    $offending = array_values(array_filter(
        explode("\n", $dockerfile),
        fn (string $line): bool => str_starts_with($line, 'RUN ') && preg_match('/\|\s*(?:grep\s+(?:-[a-zA-Z]*q|--quiet)|head\b)/', $line) === 1,
    ));

    expect($offending)->toBe([]);
});

it('keeps pipes into an early-exiting grep or head out of platform.sh', function (): void {
    $platform = platformScriptMain('deploy/openhdid/platform.sh');

    expect(preg_match_all('/\|\s*(?:grep\s+(?:-[a-zA-Z]*q|--quiet)|head\b)/', $platform))->toBe(0);
});

it('lets platform.sh pin a new nginx source only when a pinned key signed it', function (): void {
    $platform = platformScriptMain('deploy/openhdid/platform.sh');
    preg_match('/^NGINX_PGP_FINGERPRINTS=\(([^)]*)\)$/m', $platform, $nginx);
    $fingerprints = preg_split('/\s+/', trim($nginx[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    expect($fingerprints)->not->toBeEmpty();
    foreach ($fingerprints as $fingerprint) {
        expect($fingerprint)->toMatch('/^[0-9A-F]{40}$/');
    }

    expect($platform)->toContain('pgp_verify "$work" nginx.tar.gz "${NGINX_PGP_FINGERPRINTS[@]}"')
        ->and($platform)->not->toContain('CURL_')
        ->and($platform)->toContain('gpg --batch --export "$fingerprint"')
        ->and($platform)->toContain('gpgv --keyring "$GNUPGHOME/pinned.gpg" "$file.asc" "$file"')
        // The whole downloaded key file never decides: no gpg --verify anywhere.
        ->and($platform)->not->toMatch('/gpg\s+(?:--\S+\s+)*--verify\b/');
});

it('refuses a signature by a key that the downloaded key file adds beside the pinned one', function (): void {
    $script = base_path('deploy/openhdid/platform.sh');
    if (! is_file($script)) {
        test()->markTestSkipped('platform.sh lives in the main repository only.');
    }
    if (! Process::run(['sh', '-c', 'command -v gpg && command -v gpgv && command -v gpgconf'])->successful()) {
        test()->markTestSkipped('GnuPG (gpg, gpgv) is not installed here; the preflight runs the same probe in the pinned Alpine.');
    }

    $probe = Process::timeout(120)->env(['LC_ALL' => 'C'])->run(['bash', $script, 'probe', '--local']);

    expect($probe->exitCode())->toBe(0, $probe->output().$probe->errorOutput())
        ->and($probe->output())->toContain('elutasítva');
});

it('runs the signature probe in the pinned Alpine before every release', function (): void {
    $preflight = platformScriptMain('deploy/openhdid/preflight.sh');

    expect($preflight)->toContain('"$HERE/platform.sh" probe </dev/null');
});

it('scans the bundled MariaDB and Valkey images in the preflight, without stopping the release', function (): void {
    $preflight = platformScriptMain('deploy/openhdid/preflight.sh');
    preg_match('/^step "7\..*?^step "8\./ms', $preflight, $step);
    $seven = $step[0] ?? '';

    expect($seven)->toContain('compose.yaml profiles/*/*.yaml')
        ->and($seven)->toContain('for ref in $helper_images; do')
        ->and($seven)->toContain('"$TRIVY_IMAGE" image --scanners vuln --severity HIGH,CRITICAL --ignore-unfixed')
        ->and($seven)->toContain('figyelem:');

    // The reviewed waivers of the published tree apply to the helper images, never to the image of OpenHDID.
    expect($seven)->toContain('--input /image.tar')
        ->and($seven)->toContain('helper_waivers=.github/scripts/helper-images.trivyignore.yaml')
        ->and($seven)->toContain('[[ -f $helper_waivers ]] || fail')
        ->and($seven)->toContain('-v "$PWD/$helper_waivers":/waivers.yaml:ro "$TRIVY_IMAGE" image --scanners vuln')
        ->and($seven)->toContain('--ignorefile /waivers.yaml --exit-code 5');
    $imageScan = substr($seven, 0, (int) strpos($seven, 'helper_waivers='));
    expect($imageScan)->toContain('--input /image.tar')
        ->and($imageScan)->not->toContain('helper-images.trivyignore')
        ->and($imageScan)->not->toContain('$helper_waivers')
        ->and(substr_count($preflight, '--ignorefile'))->toBe(substr_count($seven, '--ignorefile'));

    // The image of OpenHDID reads its own waiver file alone, and only while the file exists.
    expect($imageScan)->toContain('image_waivers=.github/scripts/openhdid-image.trivyignore.yaml')
        ->and($imageScan)->toContain("if [[ -f \$image_waivers ]]; then\n    check_waivers \"\$image_waivers\" || fail")
        ->and($imageScan)->toContain('    probe_waivers "$image_waivers"'."\n")
        ->and($imageScan)->toContain('image_waiver_mount=(-v "$PWD/$image_waivers":/waivers.yaml:ro)')
        ->and($imageScan)->toContain('image_waiver_flags=(--ignorefile /waivers.yaml --show-suppressed)')
        ->and($imageScan)->toContain('-v openhdid-trivy-cache:/root/.cache ${image_waiver_mount[@]+"${image_waiver_mount[@]}"} "$TRIVY_IMAGE" image --input /image.tar')
        ->and($imageScan)->toContain('--ignore-unfixed ${image_waiver_flags[@]+"${image_waiver_flags[@]}"} --exit-code 1')
        // Two mounts of a waiver file before the helper images: the parse probe's and the image's own.
        ->and(substr_count($imageScan, ':/waivers.yaml:ro'))->toBe(2)
        ->and(strpos($imageScan, 'probe_waivers "$image_waivers"'))->toBeLessThan((int) strpos($imageScan, 'docker buildx build'));

    // Before the scans: the dates, a parse by the pinned Trivy itself, and the gosu the evidence was made for.
    expect($seven)->toContain('check_waivers "$helper_waivers" || fail')
        ->and($seven)->toContain('probe_waivers "$helper_waivers"')
        ->and($seven)->toContain('docker run --rm --network none -v "$PWD/$file":/waivers.yaml:ro -v "$probe":/scan:ro "$TRIVY_IMAGE" fs --scanners secret')
        ->and($seven)->toContain("reviewed_gosu=\$(sed -n 's/^# felülvizsgált gosu: //p' \"\$helper_waivers\")")
        ->and($seven)->toContain('shipped_gosu=$(docker run --rm --entrypoint gosu "$ref" --version </dev/null) || fail')
        ->and($seven)->toContain('[[ -n $reviewed_gosu && $shipped_gosu == "$reviewed_gosu" ]]')
        ->and(strpos($seven, 'check_waivers "$helper_waivers"'))->toBeLessThan((int) strpos($seven, 'for ref in $helper_images; do'."\n".'    status=0'));
});

it('stops the preflight on an expired, far, malformed or missing waiver date', function (string $date, bool $accepted): void {
    $preflight = platformScriptMain('deploy/openhdid/preflight.sh');
    preg_match('/^check_waivers\(\) \{\n.*?^\}\n/ms', $preflight, $function);
    expect($function)->not->toBe([]);

    $folder = sys_get_temp_dir().'/openhdid-waivers-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($folder);
    $entry = "  - id: CVE-2026-00001\n    paths:\n      - usr/local/bin/gosu\n    statement: \"A próbalelet indoklása, elég hosszan\"\n";
    file_put_contents($folder.'/waivers.yaml', "# fejléc\nvulnerabilities:\n".$entry.($date === '' ? '' : "    expired_at: {$date}\n"));

    try {
        $result = Process::path($folder)->run(['bash', '-c', $function[0].'check_waivers waivers.yaml']);
    } finally {
        File::deleteDirectory($folder);
    }

    expect($result->successful())->toBe($accepted, $result->output());
})->with(fn (): array => [
    // The dates come from today: an expired waiver is no waiver to Trivy (00:00 UTC of that day).
    'a month ahead' => [now('UTC')->addDays(30)->format('Y-m-d'), true],
    'a year ahead' => [now('UTC')->addYear()->format('Y-m-d'), true],
    'today' => [now('UTC')->format('Y-m-d'), false],
    'yesterday' => [now('UTC')->subDay()->format('Y-m-d'), false],
    'more than a year ahead' => [now('UTC')->addYear()->addDay()->format('Y-m-d'), false],
    'no date' => ['soon', false],
    'no expiry at all' => ['', false],
]);

it('scans the bundled MariaDB and Valkey images of the latest release every week', function (): void {
    $scan = platformScriptRelease('.github/workflows/security-scan.yml');
    $root = is_dir(base_path('deploy/openhdid/repo')) ? base_path('deploy/openhdid/repo') : base_path();

    // Every release file that pins a helper image is read under the name the release attaches it.
    $assets = [];
    foreach (['compose.yaml', ...array_map(fn (string $file): string => substr($file, strlen($root) + 1), glob($root.'/profiles/*/*.yaml') ?: [])] as $file) {
        if (preg_match('/^\s*image:\s*\S+@sha256:[0-9a-f]{64}\s*$/m', (string) file_get_contents($root.'/'.$file))) {
            [, $folder, $name] = array_pad(explode('/', $file), 3, '');
            $assets[] = $file === 'compose.yaml' ? 'compose.yaml' : ($name === 'compose.yaml' ? "profile-{$folder}.yaml" : "profile-{$folder}-".basename($name, '.yaml').'.yaml');
        }
    }

    expect($assets)->toContain('compose.yaml', 'profile-10k-infra.yaml');
    foreach ($assets as $asset) {
        expect($scan)->toContain('"$base/'.$asset.'"');
    }
    // The release files and the waivers come from one release: its tag is looked up once and checked out.
    expect($scan)->toContain('gh api "repos/$GITHUB_REPOSITORY/releases/latest" --jq .tag_name')
        ->and($scan)->toContain('base="$GITHUB_SERVER_URL/$GITHUB_REPOSITORY/releases/download/$TAG"')
        ->and($scan)->toContain('ref: ${{ steps.release.outputs.tag }}')
        ->and($scan)->toContain('TAG: ${{ steps.release.outputs.tag }}')
        ->and($scan)->toContain('waivers=.github/scripts/helper-images.trivyignore.yaml')
        ->and($scan)->toContain('for ref in $refs; do')
        // One database download for every image of the job: a failed second download would be a false alert.
        // The waived findings are listed with their reasons in the log of every run.
        ->and($scan)->toContain('docker run --rm -v trivy-cache:/root/.cache -v "$PWD/$waivers:/waivers.yaml:ro" "$TRIVY_IMAGE" image --platform "$PLATFORM" --scanners vuln --severity HIGH,CRITICAL --ignore-unfixed --ignorefile /waivers.yaml --show-suppressed --exit-code 1');

    // The image of OpenHDID itself is scanned without any waiver.
    preg_match('/^  scan:\n(?:(?:    .*|)\n)*/m', $scan, $imageJob);
    expect($imageJob[0] ?? '')->toContain('"$TRIVY_IMAGE" image --platform "$PLATFORM" \\'."\n".'            --scanners vuln --severity HIGH,CRITICAL --ignore-unfixed --exit-code 1 --no-progress "$IMAGE"')
        ->and($imageJob[0] ?? '')->not->toMatch('/ignorefile|trivyignore|waivers/i')
        ->and(substr_count($scan, '--ignorefile'))->toBe(1);
});

it('waives a finding in the release gate of the OpenHDID image only through its own waiver file', function (): void {
    $release = platformScriptRelease('.github/workflows/release.yml');
    preg_match('/^      - name: Vulnerability and secret scan.*?(?=^      - )/ms', $release, $gate);
    $gate = $gate[0] ?? '';

    expect($gate)->toContain("if [ -f \"\$WAIVERS\" ]; then\n            mount=(-v \"\$PWD/\$WAIVERS:/waivers.yaml:ro\")\n            flags=(--ignorefile /waivers.yaml --show-suppressed)\n          fi")
        ->and($gate)->toContain('docker run --rm -v "$RUNNER_TEMP/image.tar:/image.tar:ro" "${mount[@]}" "$TRIVY_IMAGE" image --input /image.tar')
        ->and($gate)->toContain('--scanners vuln,secret --severity HIGH,CRITICAL --ignore-unfixed "${flags[@]}" --exit-code 1')
        ->and($gate)->toContain('WAIVERS: .github/scripts/openhdid-image.trivyignore.yaml')
        ->and(substr_count($release, 'ignorefile'))->toBe(1)
        ->and($release)->not->toContain('helper-images');
});

it('waives a helper image finding only by its id and exact path or exact package version, with a reason, for the reviewed gosu', function (): void {
    // The file belongs to both layouts (deploy/openhdid/repo in the main repository, the root of the
    // exported tree); a missing file is a defect, not a reason to skip.
    $path = platformScriptWaiverFile('helper-images.trivyignore.yaml');
    expect($path)->not->toBeNull();
    $waivers = (string) file_get_contents((string) $path);

    expect(platformScriptWaiverEntries($waivers))->not->toBeEmpty();

    // The evidence names the gosu binary it was made for; the preflight compares it with the pinned image.
    expect($waivers)->toMatch('/^# felülvizsgált gosu: \d+(\.\d+)+ \(go\d+(\.\d+)+\)$/m');
});

it('waives a finding of the OpenHDID image only by its id and exact package version, with a reason, for at most 45 days', function (): void {
    // The file exists only while a release needs it; the next release removes the waiver and the file.
    $path = platformScriptWaiverFile('openhdid-image.trivyignore.yaml');
    if ($path === null) {
        $this->markTestSkipped('This release has no waiver for the image of OpenHDID.');
    }
    $waivers = (string) file_get_contents($path);
    $entries = platformScriptWaiverEntries($waivers);

    expect($entries)->not->toBeEmpty();
    foreach ($entries as $waiver) {
        // A system package of the image, never a path: a path would waive a binary the release builds.
        $purls = $waiver['purls'] ?? '';
        expect($purls)->not->toBe('', "{$waiver['id']}: only an Alpine package version can be waived")
            ->and(preg_match_all('/^      - pkg:apk\/alpine\//m', $purls))->toBe(substr_count($purls, "\n"), "{$waiver['id']}: only Alpine package versions can be waived")
            ->and($waiver['paths'] ?? '')->toBe('');
        // Short: the publisher's other architecture is expected within weeks, the next release fixes it.
        expect(CarbonImmutable::createFromFormat('!Y-m-d', $waiver['date'], 'UTC')->lessThanOrEqualTo(now('UTC')->addDays(45)->startOfDay()))
            ->toBeTrue("{$waiver['id']}: {$waiver['date']} is more than 45 days ahead");
    }
});

/**
 * A waiver file of .github/scripts in either layout: under deploy/openhdid/repo in the main repository, at
 * the root of an exported tree.
 */
function platformScriptWaiverFile(string $name): ?string
{
    return collect([base_path('deploy/openhdid/repo/.github/scripts/'.$name), base_path('.github/scripts/'.$name)])
        ->first(fn (string $candidate): bool => is_file($candidate));
}

/**
 * The entries of a Trivy waiver file, checked for their exact form.
 *
 * Comments aside, the file is the one key and complete entries in exactly this form: Trivy stops on a
 * YAML error (an unquoted ": " or a backslash escape in a statement), and a glob, a quoted or escaped
 * path or a missing path would waive too much. A system package (an apk finding has no path) is named by
 * its package URL with the exact version and no qualifiers: every architecture, no other version.
 * The dates are the preflight's to check against today; here they are only real dates.
 *
 * @return list<array{id: string, paths?: string, purls?: string, statement: string, date: string}>
 */
function platformScriptWaiverEntries(string $waivers): array
{
    $entry = '  - id: (?<id>CVE-\d{4}-\d{4,}|GHSA(?:-[0-9a-z]{4}){3})\n'
        .'(?:    paths:\n(?<paths>(?:      - [A-Za-z0-9._+-][A-Za-z0-9._\/+-]*\n)+)'
        .'|    purls:\n(?<purls>(?:      - pkg:[a-z]+\/[a-z0-9._-]+\/[a-z0-9._+-]+@[0-9][A-Za-z0-9._+-]*\n)+))'
        .'    statement: "(?<statement>[^"\\\\\x00-\x1f]{20,})"\n'
        .'    expired_at: (?<date>\d{4}-\d{2}-\d{2})\n';
    $body = (string) preg_replace('/^#.*\n/m', '', $waivers);
    expect($body)->toStartWith("vulnerabilities:\n");
    $list = substr($body, strlen("vulnerabilities:\n"));
    preg_match_all('/'.$entry.'/', $list, $entries, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

    expect(preg_replace('/'.$entry.'/', '', $list))->toBe('');

    $ids = array_column($entries, 'id');
    expect($ids)->toBe(array_values(array_unique($ids)));
    foreach ($entries as $waiver) {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $waiver['date'], 'UTC');
        expect($date instanceof CarbonImmutable && $date->format('Y-m-d') === $waiver['date'])->toBeTrue("{$waiver['id']}: {$waiver['date']} is no date");
    }

    return array_map(fn (array $waiver): array => array_filter($waiver, fn (mixed $value, int|string $key): bool => is_string($key) && $value !== null, ARRAY_FILTER_USE_BOTH), $entries);
}

/**
 * An ARG of the sandbox's Dockerfile, as platform.sh left it.
 *
 * @param  array{here: string}  $sandbox
 */
function platformScriptArg(array $sandbox, string $name): string
{
    preg_match('/^ARG '.$name.'=(\S+)$/m', (string) file_get_contents($sandbox['here'].'/repo/Dockerfile'), $match);

    return $match[1] ?? '';
}

it('keeps Valkey on its pinned Alpine branch, and says so, while no Valkey image exists for a newer Alpine yet', function (): void {
    // 2026-12-08: Alpine 3.25 was out, Valkey had no -alpine3.25 tag, and the check stopped without a word.
    $sandbox = platformScriptSandbox();
    $php = platformScriptArg($sandbox, 'PHP_IMAGE');
    $node = platformScriptArg($sandbox, 'NODE_IMAGE');
    preg_match('/^php:([0-9.]+)-fpm-alpine(\d+)\.(\d+)@/', $php, $parts);
    preg_match('/^node:([0-9.]+)-alpine/', $node, $nodeParts);
    $alpine = $parts[2].'.'.$parts[3];
    $newer = $parts[2].'.'.((int) $parts[3] + 1);
    $valkey = platformScriptTag($sandbox['pins'], 'valkey/valkey');
    platformScriptFeeds($sandbox, [
        'https://endoflife.date/api/alpine-linux.json' => json_encode([['cycle' => $newer, 'eol' => '2999-12-31'], ['cycle' => $alpine, 'eol' => '2999-12-31']]),
        "https://hub.docker.com/v2/repositories/valkey/valkey/tags?page_size=100&name=-alpine{$newer}" => json_encode(['results' => []]),
    ]);
    platformScriptRegistry($sandbox, [
        "php:{$parts[1]}-fpm-alpine{$newer}" => platformScriptRebuilt('php new alpine'),
        "node:{$nodeParts[1]}-alpine{$newer}" => platformScriptRebuilt('node new alpine'),
        "alpine:{$newer}" => platformScriptRebuilt('alpine new'),
    ]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->toBe(0, $check->output().$check->errorOutput())
        ->and($check->output())->toMatch('/Alpine\s+'.preg_quote($alpine, '/').'\s+→ '.preg_quote($newer, '/').'/u')
        ->and($check->output())->toMatch('/Valkey\s+\S+\s+naprakész \(az Alpine '.preg_quote($newer, '/').'-ra még nincs Valkey \d+-image: az Alpine '.preg_quote($alpine, '/').' ágon marad\)/u');

    $apply = platformScriptRun($sandbox, 'apply');

    expect($apply->exitCode())->toBe(0, $apply->output().$apply->errorOutput())
        ->and(platformScriptArg($sandbox, 'PHP_IMAGE'))->toStartWith("php:{$parts[1]}-fpm-alpine{$newer}@")
        ->and((string) file_get_contents($sandbox['here'].'/repo/compose.yaml'))->toContain("{$valkey}@{$sandbox['pins'][$valkey]}");
});

it('names the missing Valkey tags instead of stopping without a word', function (): void {
    $sandbox = platformScriptSandbox();
    preg_match('/-fpm-alpine([0-9.]+)@/', platformScriptArg($sandbox, 'PHP_IMAGE'), $alpine);
    platformScriptFeeds($sandbox, [
        "https://hub.docker.com/v2/repositories/valkey/valkey/tags?page_size=100&name=-alpine{$alpine[1]}" => json_encode(['results' => [['name' => 'latest']]]),
    ]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->not->toBe(0)
        ->and($check->errorOutput())->toContain('valkey/valkey:')
        ->and($check->errorOutput())->toContain("-alpine{$alpine[1]}");
});

it('moves PHP to a release that php.net lists while endoflife.date still shows the previous one', function (): void {
    // 2026-12-17: PHP 8.5.14 (security) and its image were out, endoflife.date still said 8.5.13, and the
    // check called the pinned PHP up to date while the advisory check below it called it affected.
    $sandbox = platformScriptSandbox();
    preg_match('/^php:(\d+\.\d+)\.(\d+)-fpm-alpine([0-9.]+)@/', platformScriptArg($sandbox, 'PHP_IMAGE'), $parts);
    [$branch, $current, $alpine] = [$parts[1], $parts[1].'.'.$parts[2], $parts[3]];
    $next = $branch.'.'.((int) $parts[2] + 1);
    platformScriptFeeds($sandbox, [
        'https://www.php.net/releases/index.php?json&max=100&version='.$branch => json_encode([
            $next => ['date' => '02 Jan 2000', 'tags' => ['security']],
            $current => ['date' => '01 Jan 2000', 'tags' => ['security']],
        ]),
    ]);
    platformScriptRegistry($sandbox, ["php:{$next}-fpm-alpine{$alpine}" => platformScriptRebuilt('php next')]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->toBe(0, $check->output().$check->errorOutput())
        ->and($check->output())->toMatch('/PHP\s+'.preg_quote($current, '/').'\s+→ '.preg_quote($next, '/').'/u');

    $apply = platformScriptRun($sandbox, 'apply');

    expect($apply->exitCode())->toBe(0, $apply->output().$apply->errorOutput())
        ->and(platformScriptArg($sandbox, 'PHP_IMAGE'))->toBe("php:{$next}-fpm-alpine{$alpine}@".platformScriptRebuilt('php next'));
});

it('keeps the newer PHP release of endoflife.date when php.net lists only older ones', function (): void {
    $sandbox = platformScriptSandbox();
    preg_match('/^php:(\d+\.\d+)\.(\d+)-fpm-alpine([0-9.]+)@/', platformScriptArg($sandbox, 'PHP_IMAGE'), $parts);
    [$branch, $current, $alpine] = [$parts[1], $parts[1].'.'.$parts[2], $parts[3]];
    $next = $branch.'.'.((int) $parts[2] + 1);
    platformScriptFeeds($sandbox, [
        'https://endoflife.date/api/php.json' => json_encode([['cycle' => $branch, 'latest' => $next]]),
    ]);
    platformScriptRegistry($sandbox, ["php:{$next}-fpm-alpine{$alpine}" => platformScriptRebuilt('php next')]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->toBe(0, $check->output().$check->errorOutput())
        ->and($check->output())->toMatch('/PHP\s+'.preg_quote($current, '/').'\s+→ '.preg_quote($next, '/').'/u');
});

it('stops with the reason when the php.net release list has no release of the pinned branch', function (): void {
    $sandbox = platformScriptSandbox();
    preg_match('/^php:(\d+\.\d+)\./', platformScriptArg($sandbox, 'PHP_IMAGE'), $parts);
    platformScriptFeeds($sandbox, [
        'https://www.php.net/releases/index.php?json&max=100&version='.$parts[1] => json_encode(['error' => 'Unknown version']),
    ]);

    $check = platformScriptRun($sandbox, 'check');

    expect($check->exitCode())->not->toBe(0)
        ->and($check->errorOutput())->toContain('php.net')
        ->and(platformScriptHashes($sandbox['here']))->toBe($sandbox['before']);
});

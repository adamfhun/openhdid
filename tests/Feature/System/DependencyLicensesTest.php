<?php

/**
 * The preflight stops a release when a Composer or npm package carries a licence that is not on its
 * ALLOWED_LICENSES list (dependency step). A package may switch its licence in a patch release
 * (graceful-fs 4.2.12: ISC → BlueOak-1.0.0, 2026-11-30), so the same check runs here against the lock
 * files of the tree: a weekly update shows it with the tests, not twenty minutes into the preflight.
 * The list lives in preflight.sh, which only the main repository has.
 *
 * @return list<string>
 */
function dependencyLicensesAllowed(): array
{
    $preflight = base_path('deploy/openhdid/preflight.sh');
    if (! is_file($preflight)) {
        test()->markTestSkipped('preflight.sh lives in the main repository only.');
    }

    if (preg_match('/^ALLOWED_LICENSES=\(([^)]*)\)$/m', (string) file_get_contents($preflight), $match) !== 1) {
        test()->fail('preflight.sh has no ALLOWED_LICENSES=(…) line.');
    }

    return preg_split('/\s+/', trim($match[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/**
 * The npm rule of the preflight: an "A AND B" expression needs every licence, any other expression one.
 *
 * @param  list<string>  $allowed
 */
function dependencyLicensesNpmAllowed(?string $license, array $allowed): bool
{
    $expression = $license ?? 'UNKNOWN';
    $ids = preg_split('/\s+(?:OR|AND)\s+|\s+/', trim(str_replace(['(', ')'], ' ', $expression)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $known = array_intersect($ids, $allowed);

    return str_contains($expression, ' AND ') ? count($known) === count($ids) : $known !== [];
}

it('keeps the licence of every npm package in the lock file on the release allowlist', function (): void {
    $allowed = dependencyLicensesAllowed();
    $lock = json_decode((string) file_get_contents(base_path('package-lock.json')), true, flags: JSON_THROW_ON_ERROR);

    $refused = [];
    foreach ($lock['packages'] as $path => $package) {
        if ($path !== '' && ! dependencyLicensesNpmAllowed($package['license'] ?? null, $allowed)) {
            $refused[] = $path.' ('.($package['license'] ?? 'UNKNOWN').')';
        }
    }

    expect($refused)->toBe([], 'Not on ALLOWED_LICENSES in preflight.sh: '.implode('; ', $refused));
});

it('keeps the licence of every Composer runtime package in the lock file on the release allowlist', function (): void {
    $allowed = dependencyLicensesAllowed();
    $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);

    $refused = [];
    foreach ($lock['packages'] as $package) {
        if (array_intersect($package['license'] ?? [], $allowed) === []) {
            $refused[] = $package['name'].' ('.implode(', ', $package['license'] ?? ['UNKNOWN']).')';
        }
    }

    expect($refused)->toBe([], 'Not on ALLOWED_LICENSES in preflight.sh: '.implode('; ', $refused));
});

it('reads licence expressions the way the preflight does', function (?string $license, bool $accepted): void {
    expect(dependencyLicensesNpmAllowed($license, ['MIT', 'ISC']))->toBe($accepted);
})->with([
    'a single allowed licence' => ['MIT', true],
    'a single other licence' => ['SSPL-1.0', false],
    'a choice with one allowed' => ['(MIT OR CC0-1.0)', true],
    'both required, one missing' => ['(MIT AND CC0-1.0)', false],
    'both required and allowed' => ['(MIT AND ISC)', true],
    'no licence at all' => [null, false],
]);

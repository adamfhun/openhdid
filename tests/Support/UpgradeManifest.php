<?php

namespace Tests\Support;

/**
 * The upgrade manifest of the container release (upgrade.manifest), read the way the
 * installer reads it: one item a line, "op arg… key=value… [-- text]". The installer
 * (install.sh upgrade) follows it; this reader checks it for the tests and the preflight
 * (deploy/openhdid/manifest.php), without Laravel, so a plain PHP script can load it.
 */
final class UpgradeManifest
{
    /** Downtime classes, mildest first. */
    public const DOWNTIME = ['restart', 'scheduler-stop', 'recreate', 'db-restart', 'maintenance'];

    /** The host-side detectors of install.sh (detect_*); a parameter after the colon. */
    public const DETECTORS = [
        'bundled_valkey', 'external_valkey', 'external_valkey_without_password', 'external_db', 'database_stores',
        'db_secret_file', 'adfs_configured', 'smtp_without_tls', 'container_proxy_env', 'single_source_address',
        'tls_off', 'profile_none_production', 'empty_security_switch', 'override_present',
    ];

    /** Detectors that take a key (empty:KEY) or a key and a value (value:KEY=VALUE). */
    public const KEYED_DETECTORS = ['empty', 'production_empty', 'production_false', 'value'];

    /** The read-only probes of the target image (hdid:upgrade-probe). */
    public const PROBES = ['api_key_mobile', 'audit_hot_days', 'demo_data', 'ids_template_quoted', 'pending_jobs', 'running_sync', 'valkey_used_memory'];

    /** The checks of the target image's upgrade-eval on the candidate configuration. */
    public const INVARIANTS = ['worker-watches-priority', 'no-override-shadow'];

    /** The release assets whose released versions the sum lines list. */
    public const SUM_ASSETS = ['compose.yaml', 'backup.sh', 'profile-5k.yaml', 'profile-10k.yaml', 'profile-10k-single.yaml', 'profile-10k-infra.yaml'];

    /** Lines a released section may gain later; every other line of it is frozen. */
    public const GROWABLE = ['text', 'advisory', 'manual', 'note'];

    private const FILTERS = ['role', 'profile', 'detect'];

    /**
     * Per op: the positional arguments (min, max), the keys it takes, the keys it needs,
     * and whether the "-- text" part is required (true), allowed (null) or not (false).
     */
    private const OPS = [
        'format' => [1, 1, [], [], false],
        'release' => [1, 1, ['date', 'status', 'fixed_by', 'rolling', 'downtime', 'signout', 'signout_reason'], ['date', 'status', 'rolling', 'downtime', 'signout'], false],
        'advisory' => [2, 2, ['severity'], ['severity'], false],
        'text' => [2, 2, [], [], true],
        'env.add' => [1, 1, ['active', 'unless_file', 'alias', 'secret', 'value', 'file'], [], false],
        'env.remove' => [1, 1, ['file'], [], false],
        'env.rename' => [2, 2, ['file'], [], false],
        'env.default' => [1, 1, ['to', 'file'], ['to'], true],
        'env.keep' => [1, 1, ['file'], [], true],
        'env.secret' => [1, 1, ['gen', 'recreate'], ['detect', 'gen', 'recreate'], false],
        'migration' => [1, 1, ['kind', 'down', 'single_statement', 'guarded'], ['kind', 'down'], false],
        'image.db' => [1, 1, ['major'], [], false],
        'image-runtime' => [1, 1, [], [], false],
        'service.add' => [1, 1, [], [], false],
        'service.remove' => [1, 1, [], [], false],
        'service.command' => [1, 1, [], [], true],
        'service.recreate' => [1, 1, ['reason'], ['reason'], false],
        'queue.compat' => [0, 0, [], [], true],
        'sched.clear-locks' => [0, 0, [], [], false],
        'invariant' => [1, 1, [], [], false],
        'behavior' => [1, 1, ['decide'], ['detect'], false],
        'decide' => [1, 1, ['options', 'default'], ['options', 'default'], false],
        'option' => [2, 2, ['set', 'fix', 'stop', 'downtime', 'signout'], [], null],
        'manual' => [1, 1, ['when', 'ack', 'block', 'probe', 'doc'], ['when'], false],
        'note' => [1, 1, [], [], false],
        'requires' => [0, 0, ['compose', 'disk_mb'], [], false],
        'check' => [1, 1, ['severity'], ['severity'], false],
        'k8s.changed' => [1, 99, [], [], false],
        'k8s.manual' => [1, 1, [], [], false],
        'sum' => [2, 2, [], [], false],
    ];

    public int $format = 0;

    /**
     * @var list<array{version: string, keys: array<string, string>, line: int, ops: list<array{op: string, args: list<string>, keys: array<string, string>, text: ?string, line: int, raw: string}>}>
     */
    public array $releases = [];

    /** @var array<string, array<string, list<string>>> ID => language => texts */
    public array $texts = [];

    /** @var list<array{version: string, id: string, severity: string, line: int}> */
    public array $advisories = [];

    /** @var list<string> */
    private array $errors = [];

    public static function fromFile(string $path): self
    {
        return self::parse((string) file_get_contents($path));
    }

    public static function parse(string $content): self
    {
        $manifest = new self;
        $current = null;
        foreach (preg_split('/\n/', $content) ?: [] as $index => $raw) {
            $number = $index + 1;
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_contains($raw, "\r") || str_contains($raw, "\t")) {
                $manifest->errors[] = "line {$number}: tab or carriage return";
            }
            $item = self::item($line, $number);
            if (is_string($item)) {
                $manifest->errors[] = $item;

                continue;
            }
            if ($manifest->format === 0) {
                if ($item['op'] !== 'format' || $item['args'] !== ['1']) {
                    $manifest->errors[] = "line {$number}: the first item must be \"format 1\"";
                }
                $manifest->format = (int) ($item['args'][0] ?? 0);

                continue;
            }

            switch ($item['op']) {
                case 'format':
                    $manifest->errors[] = "line {$number}: a second format line";
                    break;
                case 'release':
                    $manifest->releases[] = ['version' => $item['args'][0], 'keys' => $item['keys'], 'line' => $number, 'ops' => []];
                    $current = array_key_last($manifest->releases);
                    break;
                case 'text':
                    [$id, $language] = $item['args'];
                    $manifest->texts[$id][$language][] = (string) $item['text'];
                    break;
                case 'advisory':
                    $manifest->advisories[] = ['version' => $item['args'][0], 'id' => $item['args'][1], 'severity' => $item['keys']['severity'], 'line' => $number];
                    break;
                default:
                    if ($current === null) {
                        $manifest->errors[] = "line {$number}: {$item['op']} before the first release";
                        break;
                    }
                    $manifest->releases[$current]['ops'][] = $item;
            }
        }

        return $manifest;
    }

    /**
     * One line: op, positional arguments, key=value pairs and the text after " -- ".
     *
     * @return array{op: string, args: list<string>, keys: array<string, string>, text: ?string, line: int, raw: string}|string
     */
    private static function item(string $line, int $number): array|string
    {
        $text = null;
        if (preg_match('/^(.*?) --(?: (.*))?$/', $line, $match) === 1) {
            $line = $match[1];
            $text = $match[2] ?? '';
        }
        $tokens = preg_split('/ +/', $line) ?: [];
        $op = (string) array_shift($tokens);
        $spec = self::OPS[$op] ?? null;
        if ($spec === null) {
            return "line {$number}: unknown item \"{$op}\"";
        }
        [$min, $max, $allowed, $required, $textRule] = $spec;

        $args = [];
        $keys = [];
        foreach ($tokens as $token) {
            if (! str_contains($token, '=')) {
                if ($keys !== []) {
                    return "line {$number}: argument \"{$token}\" after a key";
                }
                $args[] = $token;

                continue;
            }
            [$key, $value] = explode('=', $token, 2);
            $known = in_array($key, $allowed, true) || in_array($key, $required, true)
                || (! in_array($op, ['format', 'release', 'advisory', 'text', 'sum'], true) && in_array($key, self::FILTERS, true))
                || ($op === 'requires' && str_starts_with($key, 'mem_gb.'));
            if (! $known) {
                return "line {$number}: {$op} takes no key \"{$key}\"";
            }
            if ($value === '' || isset($keys[$key])) {
                return "line {$number}: empty or repeated key \"{$key}\"";
            }
            $keys[$key] = $value;
        }
        if (count($args) < $min || count($args) > $max) {
            return "line {$number}: {$op} takes ".($min === $max ? $min : "{$min}–{$max}").' argument(s)';
        }
        foreach ($required as $key) {
            if (! isset($keys[$key])) {
                return "line {$number}: {$op} needs {$key}=";
            }
        }
        if ($textRule === true && $text === null) {
            return "line {$number}: {$op} needs \" -- \" and a text";
        }
        if ($textRule === false && $text !== null) {
            return "line {$number}: {$op} takes no \" -- \" text";
        }

        return ['op' => $op, 'args' => $args, 'keys' => $keys, 'text' => $text, 'line' => $number, 'raw' => $line.($text === null ? '' : ' -- '.$text)];
    }

    /**
     * Everything wrong with the manifest on its own: grammar, values, order, the
     * hu/en texts of every ID, and the rules that tie the items together.
     *
     * @return list<string>
     */
    public function errors(): array
    {
        $errors = $this->errors;
        if ($this->format !== 1) {
            $errors[] = 'format: only format 1 is known';
        }

        $previous = null;
        $previousDate = '';
        $versions = array_column($this->releases, 'version');
        $ids = [];
        $define = function (string $id, int $line, string $kind) use (&$ids, &$errors): void {
            if (preg_match('/^[A-Z0-9]+(?:-[A-Z0-9]+)*(?:\.[a-z0-9-]+)?$/', $id) !== 1) {
                $errors[] = "line {$line}: ID \"{$id}\" is not UPPER-KEBAB";
            }
            if (isset($ids[$id]) && ! ($ids[$id] === 'decide' && $kind === 'behavior' || $ids[$id] === 'behavior' && $kind === 'decide')) {
                $errors[] = "line {$line}: ID {$id} defined twice";
            }
            $ids[$id] = $kind;
        };

        foreach ($this->releases as $release) {
            $version = $release['version'];
            $keys = $release['keys'];
            $line = $release['line'];
            if (! self::isVersion($version)) {
                $errors[] = "line {$line}: release version \"{$version}\" is not X.Y.Z";
            } elseif ($previous !== null && version_compare($version, $previous, '<=')) {
                $errors[] = "line {$line}: release {$version} does not follow {$previous}";
            }
            $previous = $version;
            $date = $keys['date'];
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                $errors[] = "line {$line}: date \"{$date}\" is not a date";
            } elseif ($date < $previousDate) {
                $errors[] = "line {$line}: date {$date} is before the previous release's {$previousDate}";
            }
            $previousDate = max($previousDate, $date);
            $this->enum($errors, $line, 'status', $keys['status'], ['published', 'unreleased', 'defective']);
            $this->enum($errors, $line, 'rolling', $keys['rolling'], ['yes', 'no']);
            $this->enum($errors, $line, 'downtime', $keys['downtime'], self::DOWNTIME);
            $this->enum($errors, $line, 'signout', $keys['signout'], ['none', 'remember', 'all']);
            if (($keys['signout'] === 'none') !== ! isset($keys['signout_reason'])) {
                $errors[] = "line {$line}: signout_reason goes with signout=remember|all, and only with them";
            }
            if (isset($keys['signout_reason'])) {
                $define($keys['signout_reason'], $line, 'signout');
            }
            if (($keys['status'] === 'defective') !== isset($keys['fixed_by'])) {
                $errors[] = "line {$line}: fixed_by goes with status=defective, and only with it";
            }
            if (isset($keys['fixed_by'])) {
                $fix = $this->release($keys['fixed_by']);
                if ($fix === null || $fix['keys']['status'] !== 'published' || version_compare($keys['fixed_by'], $version, '<=')) {
                    $errors[] = "line {$line}: fixed_by {$keys['fixed_by']} is not a later published release";
                }
            }

            $decides = [];
            $optionTexts = [];
            $implied = 'restart';
            foreach ($release['ops'] as $op) {
                $errors = [...$errors, ...$this->opErrors($op, $release, $define)];
                $implied = match (true) {
                    $op['op'] === 'image.db' || ($op['op'] === 'service.recreate' && in_array($op['args'][0], ['mariadb', 'valkey', 'valkey-sessions'], true)) => self::stricter($implied, 'db-restart'),
                    $op['op'] === 'service.recreate' => self::stricter($implied, 'recreate'),
                    $op['op'] === 'sched.clear-locks' => self::stricter($implied, 'scheduler-stop'),
                    default => $implied,
                };
                if ($op['op'] === 'decide') {
                    $decides[$op['args'][0]] = explode(',', $op['keys']['options']);
                }
            }
            if (self::stricter($implied, $keys['downtime']) !== $keys['downtime']) {
                $errors[] = "line {$line}: release {$version} needs downtime={$implied} or stricter for its items";
            }
            foreach ($release['ops'] as $op) {
                if ($op['op'] === 'decide') {
                    $options = $decides[$op['args'][0]];
                    if (! in_array($op['keys']['default'], $options, true) || count($options) < 2 || count($options) !== count(array_unique($options))) {
                        $errors[] = "line {$op['line']}: decide {$op['args'][0]} needs two or more distinct options and a default among them";
                    }
                    foreach ($options as $option) {
                        $optionTexts[] = $op['args'][0].'.'.$option;
                    }
                }
                if ($op['op'] === 'option' && ! in_array($op['args'][1], $decides[$op['args'][0]] ?? [], true)) {
                    $errors[] = "line {$op['line']}: option {$op['args'][0]} {$op['args'][1]} has no decide in this release";
                }
                if ($op['op'] === 'behavior' && isset($op['keys']['decide']) && ! isset($decides[$op['keys']['decide']])) {
                    $errors[] = "line {$op['line']}: behavior {$op['args'][0]} names decide {$op['keys']['decide']}, which this release lacks";
                }
                if ($op['op'] === 'migration' && $op['keys']['kind'] !== 'additive' && $keys['rolling'] !== 'no') {
                    $errors[] = "line {$op['line']}: a {$op['keys']['kind']} migration needs rolling=no";
                }
                if ($op['op'] === 'queue.compat' && $keys['rolling'] !== 'no') {
                    $errors[] = "line {$op['line']}: queue.compat needs rolling=no";
                }
            }
            foreach ($optionTexts as $id) {
                $define($id, $line, 'option');
            }
        }

        foreach ($this->advisories as $advisory) {
            $this->enum($errors, $advisory['line'], 'severity', $advisory['severity'], ['info', 'warn', 'block']);
            if (! in_array($advisory['version'], $versions, true)) {
                $errors[] = "line {$advisory['line']}: advisory for unknown release {$advisory['version']}";
            }
            $define($advisory['id'], $advisory['line'], 'advisory');
        }

        foreach ($ids as $id => $kind) {
            foreach (['hu', 'en'] as $language) {
                $count = count($this->texts[$id][$language] ?? []);
                if ($count !== 1) {
                    $errors[] = "ID {$id} ({$kind}) has {$count} \"{$language}\" text line(s), not one";
                }
            }
        }
        foreach ($this->texts as $id => $languages) {
            if (! isset($ids[$id])) {
                $errors[] = "text {$id}: no item uses this ID";
            }
            foreach (array_keys($languages) as $language) {
                if (! in_array($language, ['hu', 'en'], true)) {
                    $errors[] = "text {$id}: unknown language \"{$language}\"";
                }
                foreach ($languages[$language] as $text) {
                    if (trim($text) === '') {
                        $errors[] = "text {$id} {$language}: empty";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * The checks of one item inside a release section.
     *
     * @param  array{op: string, args: list<string>, keys: array<string, string>, text: ?string, line: int, raw: string}  $op
     * @param  array{version: string, keys: array<string, string>, line: int, ops: list<array<string, mixed>>}  $release
     * @return list<string>
     */
    private function opErrors(array $op, array $release, callable $define): array
    {
        $errors = [];
        $line = $op['line'];
        $keys = $op['keys'];
        $first = $op['args'][0] ?? '';

        if (isset($keys['detect']) && ! self::isDetector($keys['detect'])) {
            $errors[] = "line {$line}: unknown detector \"{$keys['detect']}\"";
        }
        if (isset($keys['role'])) {
            $this->enum($errors, $line, 'role', $keys['role'], ['single', 'leader', 'follower', 'infra', 'k8s']);
        }
        if (isset($keys['profile'])) {
            $this->enum($errors, $line, 'profile', $keys['profile'], ['trial', '5k', '10k-single', '10k-ha', '20k', 'redis']);
        }
        if (str_starts_with($op['op'], 'env.')) {
            foreach ($op['args'] as $key) {
                if (preg_match('/^[A-Z][A-Z0-9_]*$/', $key) !== 1) {
                    $errors[] = "line {$line}: \"{$key}\" is not an env key";
                }
            }
            if (isset($keys['file'])) {
                $this->enum($errors, $line, 'file', $keys['file'], ['env', 'db.env']);
            }
        }

        switch ($op['op']) {
            case 'env.add':
                foreach (['active', 'unless_file', 'secret'] as $flag) {
                    if (isset($keys[$flag])) {
                        $this->enum($errors, $line, $flag, $keys[$flag], $flag === 'active' ? ['no'] : ['yes']);
                    }
                }
                if (isset($keys['value'])) {
                    $this->enum($errors, $line, 'value', $keys['value'], ['@computed:profile']);
                }
                if (isset($keys['alias']) && preg_match('/^[A-Z][A-Z0-9_]*$/', $keys['alias']) !== 1) {
                    $errors[] = "line {$line}: alias \"{$keys['alias']}\" is not an env key";
                }
                if (self::looksSecret($first) && ($keys['secret'] ?? '') !== 'yes') {
                    $errors[] = "line {$line}: {$first} looks like a secret and needs secret=yes";
                }
                break;
            case 'env.default':
                if (preg_match('/^(@comment|@empty|=\S*)$/', $keys['to']) !== 1) {
                    $errors[] = "line {$line}: to= is @comment, @empty or =<value>";
                }
                break;
            case 'env.keep':
                if (trim((string) $op['text']) === '') {
                    $errors[] = "line {$line}: env.keep needs the reason after \" -- \"";
                }
                break;
            case 'env.secret':
                if ($keys['detect'] !== 'bundled_valkey') {
                    $errors[] = "line {$line}: env.secret only for detect=bundled_valkey (a secret whose other side our Compose sets)";
                }
                $this->enum($errors, $line, 'gen', $keys['gen'], ['alnum32', 'hex32']);
                foreach (explode(',', $keys['recreate']) as $service) {
                    $this->enum($errors, $line, 'recreate', $service, ['valkey', 'valkey-sessions']);
                }
                break;
            case 'migration':
                $this->enum($errors, $line, 'kind', $keys['kind'], ['additive', 'alter', 'data', 'destructive']);
                $this->enum($errors, $line, 'down', $keys['down'], ['ok', 'empty', 'lossy']);
                if (preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+$/', $first) !== 1) {
                    $errors[] = "line {$line}: \"{$first}\" is not a migration file name without .php";
                }
                if ($keys['kind'] === 'alter' && ! isset($keys['single_statement']) && ! isset($keys['guarded']) && $this->isNewerThan($release['version'], '1.16.2')) {
                    $errors[] = "line {$line}: an alter migration is single_statement=yes or guarded=yes";
                }
                break;
            case 'image.db':
                $this->enum($errors, $line, 'service', $first, ['mariadb', 'valkey', 'valkey-sessions']);
                break;
            case 'service.recreate':
                $this->enum($errors, $line, 'reason', $keys['reason'], ['configs', 'mem_limit', 'logging', 'secret', 'environment', 'command']);
                break;
            case 'invariant':
                $this->enum($errors, $line, 'invariant', $first, self::INVARIANTS);
                break;
            case 'image-runtime':
            case 'note':
            case 'k8s.manual':
                $define($first, $line, $op['op']);
                break;
            case 'behavior':
                $define($first, $line, 'behavior');
                break;
            case 'decide':
                $define($first, $line, 'decide');
                break;
            case 'manual':
                $define($first, $line, 'manual');
                $this->enum($errors, $line, 'when', $keys['when'], ['before', 'after', 'external']);
                foreach (['ack', 'block'] as $flag) {
                    if (isset($keys[$flag])) {
                        $this->enum($errors, $line, $flag, $keys[$flag], ['yes']);
                    }
                }
                if (isset($keys['probe'])) {
                    $this->enum($errors, $line, 'probe', $keys['probe'], self::PROBES);
                }
                if (isset($keys['block']) && $keys['when'] !== 'before') {
                    $errors[] = "line {$line}: block=yes only with when=before";
                }
                break;
            case 'option':
                if (isset($keys['set']) && $op['text'] === null) {
                    $errors[] = "line {$line}: option with set= needs the value after \" -- \"";
                }
                if (! isset($keys['set']) && $op['text'] !== null) {
                    $errors[] = "line {$line}: option text is the value of set=";
                }
                if (isset($keys['stop'])) {
                    $this->enum($errors, $line, 'stop', $keys['stop'], ['yes']);
                }
                if (isset($keys['downtime'])) {
                    $this->enum($errors, $line, 'downtime', $keys['downtime'], self::DOWNTIME);
                }
                if (isset($keys['signout'])) {
                    $this->enum($errors, $line, 'signout', $keys['signout'], ['none', 'remember', 'all']);
                }
                break;
            case 'requires':
                if ($keys === []) {
                    $errors[] = "line {$line}: requires needs compose=, disk_mb= or mem_gb.<profile>=";
                }
                foreach ($keys as $key => $value) {
                    if ($key === 'compose' ? preg_match('/^\d+\.\d+$/', $value) !== 1 : preg_match('/^\d+$/', $value) !== 1) {
                        $errors[] = "line {$line}: requires {$key}={$value} is not a number";
                    }
                }
                break;
            case 'check':
                $this->enum($errors, $line, 'severity', $keys['severity'], ['offer', 'accepted']);
                break;
            case 'sum':
                $this->enum($errors, $line, 'asset', $first, self::SUM_ASSETS);
                if (preg_match('/^[0-9a-f]{64}$/', $op['args'][1]) !== 1) {
                    $errors[] = "line {$line}: sum needs a SHA-256 in hex";
                }
                break;
        }

        return $errors;
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $allowed
     */
    private function enum(array &$errors, int $line, string $name, string $value, array $allowed): void
    {
        if (! in_array($value, $allowed, true)) {
            $errors[] = "line {$line}: {$name}=\"{$value}\" is not one of ".implode(', ', $allowed);
        }
    }

    public static function isVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.\d+$/', $version) === 1;
    }

    public static function isDetector(string $detector): bool
    {
        if (in_array($detector, self::DETECTORS, true)) {
            return true;
        }
        [$name, $parameter] = array_pad(explode(':', $detector, 2), 2, '');

        return in_array($name, self::KEYED_DETECTORS, true)
            && preg_match($name === 'value' ? '/^[A-Z][A-Z0-9_]*=[A-Za-z0-9._-]+$/' : '/^[A-Z][A-Z0-9_]*$/', $parameter) === 1;
    }

    /**
     * The installer's secret classification: such a value never reaches a plan, a log or the JSON.
     */
    public static function looksSecret(string $key): bool
    {
        return preg_match('/(_PASSWORD|_SECRET|_TOKEN|_KEY|_API_KEY)$|_HMAC_/', $key) === 1 && ! str_ends_with($key, '_PASSWORD_FILE');
    }

    public static function stricter(string $a, string $b): string
    {
        return array_search($a, self::DOWNTIME, true) >= array_search($b, self::DOWNTIME, true) ? $a : $b;
    }

    private function isNewerThan(string $version, string $than): bool
    {
        return self::isVersion($version) && version_compare($version, $than, '>');
    }

    /**
     * @return array{version: string, keys: array<string, string>, line: int, ops: list<array{op: string, args: list<string>, keys: array<string, string>, text: ?string, line: int, raw: string}>}|null
     */
    public function release(string $version): ?array
    {
        foreach ($this->releases as $release) {
            if ($release['version'] === $version) {
                return $release;
            }
        }

        return null;
    }

    /**
     * The items of a release that may never change once it is out: its release line and every
     * item except the growable ones (text, advisory, manual, note).
     *
     * @return list<string>
     */
    public function frozenLines(string $version): array
    {
        $release = $this->release($version);
        if ($release === null) {
            return [];
        }
        $keys = $release['keys'];
        ksort($keys);
        $lines = ['release '.$version.' '.implode(' ', array_map(fn (string $key, string $value): string => $key.'='.$value, array_keys($keys), $keys))];
        foreach ($release['ops'] as $op) {
            if (! in_array($op['op'], self::GROWABLE, true)) {
                $lines[] = $op['raw'];
            }
        }

        return $lines;
    }

    /**
     * Every migration item, in order.
     *
     * @return list<string>
     */
    public function migrations(): array
    {
        $names = [];
        foreach ($this->releases as $release) {
            foreach ($release['ops'] as $op) {
                if ($op['op'] === 'migration') {
                    $names[] = $op['args'][0];
                }
            }
        }

        return $names;
    }

    /**
     * The env items of one env file across the manifest: key => the last op that touched it.
     *
     * @return array<string, string>
     */
    public function envState(string $file = 'env'): array
    {
        $state = [];
        foreach ($this->releases as $release) {
            foreach ($release['ops'] as $op) {
                if (! str_starts_with($op['op'], 'env.') || ($op['keys']['file'] ?? 'env') !== $file) {
                    continue;
                }
                if ($op['op'] === 'env.rename') {
                    $state[$op['args'][0]] = 'env.remove';
                    $state[$op['args'][1]] = 'env.add';
                } else {
                    $state[$op['args'][0]] = $op['op'];
                }
            }
        }

        return $state;
    }
}

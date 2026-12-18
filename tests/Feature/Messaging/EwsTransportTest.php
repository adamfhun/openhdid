<?php

use App\Mail\Transport\EwsTransport;
use App\Models\OutboundMessage;
use App\System\CheckStatus;
use App\System\HealthChecks;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('mail.default', 'ews');
    config()->set('hdid.ews', ['url' => 'https://mail.example.test/EWS/Exchange.asmx', 'auth' => 'basic', 'username' => 'svc', 'password' => 'secret', 'oauth' => [], 'verify_tls' => true]);
});

function testMailError(): string
{
    test()->artisan('hdid:test-mail', ['address' => 'ops@example.test', '--now' => true])->assertFailed();

    return (string) OutboundMessage::query()->latest('id')->firstOrFail()->error;
}

it('names the status and the offered authentication methods when Exchange refuses the sign-in with an empty body', function (): void {
    Http::fake(['https://mail.example.test/*' => Http::response('', 401, ['WWW-Authenticate' => 'Negotiate, NTLM'])]);

    $error = testMailError();

    expect($error)->toContain('HTTP 401')
        ->and($error)->toContain('the server offers: Negotiate, NTLM')
        ->and($error)->toContain('empty response body');
});

it('reports the EWS response code and message of a SOAP error answer', function (): void {
    Http::fake(['https://mail.example.test/*' => Http::response(<<<'XML'
<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><m:CreateItemResponse xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">
<m:ResponseMessages><m:CreateItemResponseMessage ResponseClass="Error"><m:MessageText>The SMTP address has no mailbox associated with it.</m:MessageText><m:ResponseCode>ErrorNonExistentMailbox</m:ResponseCode></m:CreateItemResponseMessage></m:ResponseMessages>
</m:CreateItemResponse></s:Body></s:Envelope>
XML, 200)]);

    $error = testMailError();

    expect($error)->toContain('HTTP 200')
        ->and($error)->toContain('EWS ErrorNonExistentMailbox')
        ->and($error)->toContain('The SMTP address has no mailbox associated with it.');
});

it('tells when the answer is a sign-in page instead of EWS, and when the server is unreachable', function (): void {
    Http::fake(['https://mail.example.test/*' => Http::response('<html><body><form>Sign in</form></body></html>', 200, ['Content-Type' => 'text/html'])]);
    expect(testMailError())->toContain('HTML answer (sign-in page or proxy?)');

    Http::fake(['https://mail.example.test/*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect')]);
    expect(testMailError())->toContain('could not be reached')->toContain('EWS_URL');
});

it('says the Windows sign-in did not start when the server sends no NTLM challenge', function (): void {
    config()->set('hdid.ews.auth', 'ntlm');
    config()->set('hdid.ews.username', 'DOMAIN\\svc');
    Http::fake(['https://mail.example.test/*' => Http::response('', 401, ['WWW-Authenticate' => 'Negotiate'])]);

    expect(testMailError())->toContain('the server offers: Negotiate')
        ->toContain('the Windows sign-in (NTLM) did not start')
        ->and(app(HealthChecks::class)->mail()->status)->toBe(CheckStatus::Ok);
    // Only NEGOTIATE messages went out: without a challenge there is nothing to answer.
    Http::assertNotSent(fn ($request): bool => ! str_starts_with($request->header('Authorization')[0] ?? '', 'NTLM TlRMTVNTUAAB'));
});

/**
 * A stand-in Exchange on a local port, answering like IIS with Windows authentication. A NEGOTIATE
 * message gets 401 and a CHALLENGE (with a server timestamp, so the client owes a MIC). An
 * AUTHENTICATE message counts only on the connection that got the challenge, and only when its
 * NTLMv2 proof, MIC, service name and channel binding check out against the password "secret":
 * then the CreateItem succeeds, otherwise 401 again. The checks are written here from MS-NLMP,
 * apart from the client code. Every request is logged as a JSON line.
 *
 * @param  'plain'|'tls'|'close'  $mode  close: the server drops the connection after the challenge
 * @return array{0: resource, 1: int, 2: list<string>, 3: string}
 */
function fakeNtlmExchange(string $mode = 'plain'): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);

    $id = bin2hex(random_bytes(4));
    $log = sys_get_temp_dir().'/hdid-ntlm-'.$id.'.log';
    $script = sys_get_temp_dir().'/hdid-ntlm-'.$id.'.php';
    $certificate = sys_get_temp_dir().'/hdid-ntlm-'.$id.'.pem';

    if ($mode === 'tls') {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $signed = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['digest_alg' => 'sha256']), null, $key, 1, ['digest_alg' => 'sha256']);
        openssl_x509_export($signed, $pem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($certificate, $pem.$keyPem);
    }

    file_put_contents($script, <<<'PHP'
<?php
[$port, $log, $mode, $certificate] = [(int) $argv[1], $argv[2], $argv[3], $argv[4]];
$u = fn (string $s): string => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
$serverChallenge = "\x01\x23\x45\x67\x89\xab\xcd\xef";
$targetInfo = pack('vv', 2, 12).$u('DOMAIN').pack('vv', 1, 12).$u('SERVER').pack('vv', 7, 8).pack('P', 133800000000000000).pack('vv', 0, 0);
$type2 = "NTLMSSP\0".pack('V', 2).pack('vvV', 0, 0, 56).pack('V', 0x22898205).$serverChallenge.str_repeat("\0", 8)
    .pack('vvV', strlen($targetInfo), strlen($targetInfo), 56)."\x0a\x00\x00\x00\x00\x00\x00\x0f".$targetInfo;

// The channel binding the client must send: MD5 of an empty gss_channel_bindings_struct carrying
// "tls-server-end-point:" and the SHA-256 of this certificate (RFC 5929); 16 zero bytes without TLS.
$binding = str_repeat("\0", 16);
if ($mode === 'tls') {
    preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END/s', file_get_contents($certificate), $m);
    $data = 'tls-server-end-point:'.hash('sha256', base64_decode(preg_replace('/\s+/', '', $m[1])), true);
    $binding = md5(pack('V5', 0, 0, 0, 0, strlen($data)).$data, true);
}

function verdict(string $type1, string $type2, string $msg, string $serverChallenge, string $binding, callable $u): string
{
    $field = function (int $at) use ($msg): string {
        $f = unpack('vlen/vmax/Voff', $msg, $at);
        return substr($msg, $f['off'], $f['len']);
    };
    [$lm, $nt, $domain, $user] = [$field(12), $field(20), $field(28), $field(36)];
    $user = mb_convert_encoding($user, 'UTF-8', 'UTF-16LE');
    $domain = mb_convert_encoding($domain, 'UTF-8', 'UTF-16LE');
    $key = hash_hmac('md5', $u(mb_strtoupper($user).$domain), hash('md4', $u('secret'), true), true);
    [$proof, $blob] = [substr($nt, 0, 16), substr($nt, 16)];
    if ($user !== 'svc' || $domain !== 'DOMAIN' || ! hash_equals(hash_hmac('md5', $serverChallenge.$blob, $key, true), $proof)) {
        return 'bad-proof';
    }
    if ($lm !== str_repeat("\0", 24) || substr($blob, 0, 2) !== "\x01\x01") {
        return 'lm-or-v1';
    }
    $pairs = [];
    for ($at = 28; $at + 4 <= strlen($blob); $at += 4 + $len) {
        ['id' => $id, 'len' => $len] = unpack('vid/vlen', $blob, $at);
        if ($id === 0) {
            break;
        }
        $pairs[$id] = substr($blob, $at + 4, $len);
    }
    if (($pairs[7] ?? null) !== pack('P', 133800000000000000) || ((unpack('V', $pairs[6] ?? "\0\0\0\0")[1] & 2) === 0)) {
        return 'no-mic-flag';
    }
    if (($pairs[9] ?? null) !== $u('HTTP/127.0.0.1')) {
        return 'bad-service-name';
    }
    if (($pairs[10] ?? null) !== $binding) {
        return 'bad-channel-binding';
    }
    $sessionKey = hash_hmac('md5', $proof, $key, true);
    $zeroed = substr_replace($msg, str_repeat("\0", 16), 72, 16);

    return hash_equals(hash_hmac('md5', $type1.$type2.$zeroed, $sessionKey, true), substr($msg, 72, 16)) ? 'ok' : 'bad-mic';
}

$context = stream_context_create($mode === 'tls' ? ['ssl' => ['local_cert' => $certificate, 'verify_peer' => false]] : []);
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
$connection = 0;
while (($client = @stream_socket_accept($server, 30)) !== false) {
    // TLS after the accept: the readiness probe connects without a handshake.
    if ($mode === 'tls' && @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($client);
        continue;
    }
    // Numbered at the first request: the readiness probe connects without one.
    $number = null;
    $type1 = null;
    while (($head = stream_get_line($client, 65536, "\r\n\r\n")) !== false && $head !== '') {
        $number ??= ++$connection;
        preg_match('/^Authorization: *NTLM +(\S+)/mi', $head, $auth);
        preg_match('/^Content-Length: *(\d+)$/mi', $head, $length);
        $body = '';
        while (strlen($body) < (int) ($length[1] ?? 0) && ($chunk = fread($client, (int) $length[1] - strlen($body))) !== false && $chunk !== '') {
            $body .= $chunk;
        }
        $message = base64_decode($auth[1] ?? '', true) ?: '';
        $type = strlen($message) >= 12 ? unpack('V', $message, 8)[1] : 0;
        $verdict = match (true) {
            $type === 3 && $type1 === null => 'no-challenge-on-this-connection',
            $type === 3 => verdict($type1, $type2, $message, $serverChallenge, $binding, $u),
            default => '',
        };
        file_put_contents($log, json_encode(['connection' => $number, 'type' => $type, 'length' => strlen($body), 'verdict' => $verdict]).PHP_EOL, FILE_APPEND);
        if ($verdict === 'ok') {
            $answer = '<m:CreateItemResponseMessage ResponseClass="Success"/>';
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/xml\r\nContent-Length: ".strlen($answer)."\r\n\r\n".$answer);
        } elseif ($type === 1) {
            $type1 = $message;
            $close = $mode === 'close' ? "Connection: close\r\n" : '';
            fwrite($client, "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: NTLM ".base64_encode($type2)."\r\n{$close}Content-Length: 0\r\n\r\n");
            if ($close !== '') {
                break;
            }
        } else {
            fwrite($client, "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: NTLM\r\nContent-Length: 0\r\n\r\n");
        }
    }
    fclose($client);
}
PHP);

    $server = proc_open([PHP_BINARY, $script, (string) $port, $log, $mode, $certificate], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    for ($attempt = 0; $attempt < 100; $attempt++) {
        if (($socket = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1)) !== false) {
            fclose($socket);
            break;
        }
        usleep(50_000);
    }

    return [$server, $port, [$script, $log, $certificate], $log];
}

/** @return list<array{connection: int, type: int, length: int, verdict: string}> */
function ntlmRequests(string $log): array
{
    return array_values(array_map(fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), array_filter(explode("\n", (string) @file_get_contents($log)))));
}

it('runs the NTLMv2 handshake itself on one connection: NEGOTIATE without a body, AUTHENTICATE with the SOAP body', function (string $mode): void {
    [$server, $port, $files, $log] = fakeNtlmExchange($mode);
    $scheme = $mode === 'tls' ? 'https' : 'http';
    config()->set('hdid.ews', ['url' => "{$scheme}://127.0.0.1:{$port}/EWS/Exchange.asmx", 'auth' => 'ntlm', 'username' => 'DOMAIN\\svc', 'password' => 'secret', 'oauth' => [], 'verify_tls' => $mode !== 'tls']);

    try {
        $this->artisan('hdid:test-mail', ['address' => 'ops@example.test', '--now' => true])->assertSuccessful();
        expect(OutboundMessage::query()->latest('id')->firstOrFail()->error)->toBeNull();

        // The NTLMv2 proof, the MIC, the service name and (over TLS) the channel binding of the
        // server certificate were checked by the stand-in, on the connection that got the challenge.
        $requests = ntlmRequests($log);
        expect($requests)->toHaveCount(2)
            ->and($requests[0])->toMatchArray(['connection' => 1, 'type' => 1, 'length' => 0])
            ->and($requests[1])->toMatchArray(['connection' => 1, 'type' => 3, 'verdict' => 'ok'])
            ->and($requests[1]['length'])->toBeGreaterThan(1000);
    } finally {
        proc_terminate($server);
        array_map(fn (string $file): bool => @unlink($file), $files);
    }
})->with(['plain', 'tls']);

it('says the Windows sign-in was refused and what to check when the password is wrong', function (): void {
    [$server, $port, $files, $log] = fakeNtlmExchange();
    config()->set('hdid.ews', ['url' => "http://127.0.0.1:{$port}/EWS/Exchange.asmx", 'auth' => 'ntlm', 'username' => 'DOMAIN\\svc', 'password' => 'wrong', 'oauth' => [], 'verify_tls' => true]);

    try {
        expect(testMailError())->toContain('HTTP 401')->toContain('the Windows sign-in (NTLM) was refused')->toContain('EWS_PASSWORD')
            ->and(ntlmRequests($log)[1]['verdict'])->toBe('bad-proof');
    } finally {
        proc_terminate($server);
        array_map(fn (string $file): bool => @unlink($file), $files);
    }
});

it('says when the connection was not kept open between the NTLM steps', function (): void {
    [$server, $port, $files, $log] = fakeNtlmExchange('close');
    config()->set('hdid.ews', ['url' => "http://127.0.0.1:{$port}/EWS/Exchange.asmx", 'auth' => 'ntlm', 'username' => 'DOMAIN\\svc', 'password' => 'secret', 'oauth' => [], 'verify_tls' => true]);

    try {
        expect(testMailError())->toContain('the connection was not kept open between the two NTLM steps')
            ->and(ntlmRequests($log)[1])->toMatchArray(['connection' => 2, 'type' => 3, 'verdict' => 'no-challenge-on-this-connection']);
    } finally {
        proc_terminate($server);
        array_map(fn (string $file): bool => @unlink($file), $files);
    }
});

it('accepts a successful CreateItem answer', function (): void {
    Http::fake(['https://mail.example.test/*' => Http::response('<m:CreateItemResponseMessage ResponseClass="Success"/>', 200)]);

    $this->artisan('hdid:test-mail', ['address' => 'ops@example.test', '--now' => true])->assertSuccessful();
    expect(OutboundMessage::query()->latest('id')->firstOrFail()->error)->toBeNull();
});

it('describes a response on its own', function (): void {
    expect(EwsTransport::describe(new Illuminate\Http\Client\Response(new Response(503, [], ''))))->toBe('HTTP 503 Service Unavailable · empty response body');
});

<?php

use App\Mail\Transport\Ntlm;
use Symfony\Component\Mailer\Exception\TransportException;

/*
 * The NTLMv2 client of the EWS transport against MS-NLMP: the specification's
 * test vectors (section 4.2.4), the message layout, and what is never sent (LM
 * or NTLMv1 responses). The full handshake with a checking server is in
 * EwsTransportTest.
 */

afterEach(function (): void {
    Ntlm::$clientChallenge = null;
});

function ntlmUtf16(string $value): string
{
    return mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');
}

/** A CHALLENGE message with the given AV pairs (id => value), flags like a Windows server. */
function ntlmChallenge(array $pairs, int $flags = 0x22898205): string
{
    $info = '';
    foreach ($pairs as $id => $value) {
        $info .= pack('vv', $id, strlen($value)).$value;
    }
    $info .= pack('vv', 0, 0);

    return "NTLMSSP\0".pack('V', 2).pack('vvV', 0, 0, 56).pack('V', $flags)."\x01\x23\x45\x67\x89\xab\xcd\xef"
        .str_repeat("\0", 8).pack('vvV', strlen($info), strlen($info), 56)."\x0a\x00\x00\x00\x00\x00\x00\x0f".$info;
}

/** @return array<int, string> the AV pairs of an AUTHENTICATE message's NTLMv2 response */
function ntlmSentPairs(string $authenticate): array
{
    $nt = unpack('vlen/vmax/Voff', $authenticate, 20);
    $blob = substr($authenticate, $nt['off'] + 16, $nt['len'] - 16);
    $pairs = [];
    for ($at = 28; $at + 4 <= strlen($blob); $at += 4 + $length) {
        ['id' => $id, 'length' => $length] = unpack('vid/vlength', $blob, $at);
        if ($id === 0) {
            break;
        }
        $pairs[$id] = substr($blob, $at + 4, $length);
    }

    return $pairs;
}

it('computes NTLMv2 exactly as the MS-NLMP test vectors', function (): void {
    $key = Ntlm::ntowfv2('User', 'Domain', 'Password');
    $targetInfo = pack('vv', 2, 12).ntlmUtf16('Domain').pack('vv', 1, 12).ntlmUtf16('Server').pack('vv', 0, 0);
    $response = Ntlm::ntlmv2Response($key, hex2bin('0123456789abcdef'), str_repeat("\xaa", 8), str_repeat("\0", 8), $targetInfo);

    expect(bin2hex($key))->toBe('0c868a403bfd7a93a3001ef22ef02e3f')
        ->and(bin2hex($response['ntProofStr']))->toBe('68cd0ab851e51c96aabc927bebef6a1c')
        ->and(bin2hex($response['sessionBaseKey']))->toBe('8de40ccadbc14a82f15cb0ad0de95ca3')
        ->and(bin2hex($response['lmResponse']))->toBe('86c35097ac9cec102554764a57cccc19aaaaaaaaaaaaaaaa');
});

it('splits the account like Windows: DOMAIN\\user, or a user principal name with an empty domain', function (): void {
    $sentNames = function (Ntlm $ntlm): array {
        $ntlm->negotiate();
        $message = $ntlm->authenticate(ntlmChallenge([7 => pack('P', 1)]), 'HTTP/mail.example.test', null);
        $field = fn (int $at): string => mb_convert_encoding(substr($message, unpack('vlen/vmax/Voff', $message, $at)['off'], unpack('vlen/vmax/Voff', $message, $at)['len']), 'UTF-8', 'UTF-16LE');

        return [$field(28), $field(36)];
    };

    expect($sentNames(Ntlm::forAccount('CORP\\svc-hdid', 'x')))->toBe(['CORP', 'svc-hdid'])
        ->and($sentNames(Ntlm::forAccount('svc-hdid@corp.example', 'x')))->toBe(['', 'svc-hdid@corp.example']);
});

it('sends a MIC, the service name and the channel binding, and never an LM or NTLMv1 response', function (): void {
    Ntlm::$clientChallenge = str_repeat("\xaa", 8);
    $ntlm = Ntlm::forAccount('DOMAIN\\svc', 'secret');
    $negotiate = $ntlm->negotiate();
    $challenge = ntlmChallenge([2 => ntlmUtf16('DOMAIN'), 7 => pack('P', 133800000000000000)]);
    $binding = random_bytes(16);
    $message = $ntlm->authenticate($challenge, 'HTTP/mail.example.test', $binding);
    $pairs = ntlmSentPairs($message);
    $lm = unpack('vlen/vmax/Voff', $message, 12);
    $nt = unpack('vlen/vmax/Voff', $message, 20);

    expect(substr($negotiate, 0, 12))->toBe("NTLMSSP\0\x01\0\0\0")
        ->and(substr($message, 0, 12))->toBe("NTLMSSP\0\x03\0\0\0")
        ->and(substr($message, $lm['off'], $lm['len']))->toBe(str_repeat("\0", 24))
        ->and($nt['len'])->toBeGreaterThan(24)
        ->and(substr($message, $nt['off'] + 16, 2))->toBe("\x01\x01")
        ->and($pairs[7])->toBe(pack('P', 133800000000000000))
        ->and(unpack('V', $pairs[6])[1] & 0x2)->toBe(0x2)
        ->and($pairs[9])->toBe(ntlmUtf16('HTTP/mail.example.test'))
        ->and($pairs[10])->toBe($binding)
        ->and(substr($message, 72, 16))->not->toBe(str_repeat("\0", 16));

    // The MIC covers all three messages, keyed by the session base key.
    $key = Ntlm::ntowfv2('svc', 'DOMAIN', 'secret');
    $sessionKey = hash_hmac('md5', substr($message, $nt['off'], 16), $key, true);
    $zeroed = substr_replace($message, str_repeat("\0", 16), 72, 16);
    expect(substr($message, 72, 16))->toBe(hash_hmac('md5', $negotiate.$challenge.$zeroed, $sessionKey, true));
});

it('marks a missing channel binding with zeros, and sends no MIC to a server without a timestamp', function (): void {
    $ntlm = Ntlm::forAccount('DOMAIN\\svc', 'secret');
    $ntlm->negotiate();
    $message = $ntlm->authenticate(ntlmChallenge([2 => ntlmUtf16('DOMAIN')]), 'HTTP/mail.example.test', null);
    $pairs = ntlmSentPairs($message);
    $lm = unpack('vlen/vmax/Voff', $message, 12);

    expect($pairs[10])->toBe(str_repeat("\0", 16))
        ->and(unpack('V', $pairs[6])[1] & 0x2)->toBe(0)
        ->and(substr($message, 72, 16))->toBe(str_repeat("\0", 16))
        // Without the server's timestamp NTLMv2 still sends its LMv2 twin (an HMAC, not an LM hash).
        ->and($lm['len'])->toBe(24)
        ->and(substr($message, $lm['off'], 24))->not->toBe(str_repeat("\0", 24));
});

it('binds the channel to the hash of the server certificate as RFC 5929 says', function (): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $expected = function (string $pem, string $algorithm): string {
        preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END/s', $pem, $match);
        $data = 'tls-server-end-point:'.hash($algorithm, base64_decode(preg_replace('/\s+/', '', $match[1])), true);

        return md5(pack('V5', 0, 0, 0, 0, strlen($data)).$data, true);
    };

    foreach (['sha256' => 'sha256', 'sha384' => 'sha384', 'sha512' => 'sha512', 'sha1' => 'sha256'] as $signedWith => $hashedWith) {
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'mail.example.test'], $key, ['digest_alg' => $signedWith]), null, $key, 1, ['digest_alg' => $signedWith]), $pem);

        expect(Ntlm::channelBinding($pem))->toBe($expected($pem, $hashedWith));
    }

    expect(Ntlm::channelBinding('not a certificate'))->toBeNull();
});

it('refuses a server answer that is not a usable CHALLENGE', function (string $answer, string $error): void {
    $ntlm = Ntlm::forAccount('DOMAIN\\svc', 'secret');
    $ntlm->negotiate();

    expect(fn () => $ntlm->authenticate($answer, 'HTTP/mail.example.test', null))->toThrow(TransportException::class, $error);
})->with([
    'not NTLM' => ['<html>', 'not an NTLM CHALLENGE message'],
    'truncated target information' => [substr(ntlmChallenge([2 => ntlmUtf16('DOMAIN')]), 0, -6), 'truncated'],
    'OEM only' => [ntlmChallenge([], 0x22898206), 'no Unicode names'],
]);

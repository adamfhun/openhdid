<?php

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * The client side of NTLMv2 (MS-NLMP) for Windows authentication over HTTP:
 * the NEGOTIATE message (type 1), and the AUTHENTICATE message (type 3) built
 * from the server's CHALLENGE (type 2). One instance runs one handshake.
 *
 * Only NTLMv2 is spoken: no LM or NTLMv1 response is ever computed. The
 * AUTHENTICATE message carries a message integrity code (MIC), the service
 * name (HTTP/<host>) and the channel binding of the TLS connection
 * (tls-server-end-point, RFC 5929), so a server with Extended Protection
 * accepts it. No session security (signing, sealing) is negotiated: HTTP needs
 * none, the TLS connection protects the traffic.
 *
 * MD4 and HMAC-MD5 come from PHP's own hash extension, so neither libcurl nor
 * the OpenSSL legacy provider has to support NTLM.
 */
final class Ntlm
{
    private const SIGNATURE = "NTLMSSP\0";

    private const NEGOTIATE_UNICODE = 0x00000001;

    private const REQUEST_TARGET = 0x00000004;

    private const NEGOTIATE_NTLM = 0x00000200;

    private const NEGOTIATE_ALWAYS_SIGN = 0x00008000;

    private const NEGOTIATE_EXTENDED_SESSIONSECURITY = 0x00080000;

    private const NEGOTIATE_TARGET_INFO = 0x00800000;

    private const NEGOTIATE_VERSION = 0x02000000;

    private const NEGOTIATE_128 = 0x20000000;

    /** What the client asks for; the AUTHENTICATE message carries the part the server agreed to. */
    private const FLAGS = self::NEGOTIATE_UNICODE | self::REQUEST_TARGET | self::NEGOTIATE_NTLM
        | self::NEGOTIATE_ALWAYS_SIGN | self::NEGOTIATE_EXTENDED_SESSIONSECURITY
        | self::NEGOTIATE_TARGET_INFO | self::NEGOTIATE_VERSION | self::NEGOTIATE_128;

    /** Version 10.0, build 0, NTLM revision 15: for the server's debugging only. */
    private const VERSION = "\x0a\x00\x00\x00\x00\x00\x00\x0f";

    private const AV_EOL = 0;

    private const AV_FLAGS = 6;

    private const AV_TIMESTAMP = 7;

    private const AV_TARGET_NAME = 9;

    private const AV_CHANNEL_BINDINGS = 10;

    /** MsvAvFlags bit: the AUTHENTICATE message carries a MIC. */
    private const AV_FLAG_MIC = 0x2;

    /** Where the MIC sits in the AUTHENTICATE message, and where its payload starts. */
    private const MIC_OFFSET = 72;

    private const AUTHENTICATE_HEADER = 88;

    /** Seconds between 1601-01-01 (Windows FILETIME) and 1970-01-01. */
    private const FILETIME_EPOCH = 11644473600;

    /** Test seam: a fixed client challenge (8 bytes) instead of a random one. */
    public static ?string $clientChallenge = null;

    private ?string $negotiateMessage = null;

    public function __construct(
        private readonly string $user,
        private readonly string $domain,
        #[\SensitiveParameter]
        private readonly string $password,
    ) {}

    /**
     * Splits an EWS_USERNAME into user and domain: DOMAIN\user, or a user
     * principal name (user@domain) or plain name with an empty domain, as
     * Windows does.
     */
    public static function forAccount(string $account, #[\SensitiveParameter] string $password): self
    {
        if (str_contains($account, '\\')) {
            [$domain, $user] = explode('\\', $account, 2);

            return new self($user, $domain, $password);
        }

        return new self($account, '', $password);
    }

    /** The NEGOTIATE message (type 1): no domain or workstation, they come with the AUTHENTICATE message. */
    public function negotiate(): string
    {
        return $this->negotiateMessage = self::SIGNATURE.pack('V', 1).pack('V', self::FLAGS)
            .pack('vvV', 0, 0, 40).pack('vvV', 0, 0, 40).self::VERSION;
    }

    /**
     * The AUTHENTICATE message (type 3) to the server's CHALLENGE.
     *
     * @param  string  $challengeMessage  the decoded CHALLENGE message
     * @param  string  $servicePrincipal  the service the client means, e.g. HTTP/mail.example.com
     * @param  string|null  $channelBinding  the channel binding hash of the TLS connection, null without TLS
     */
    public function authenticate(string $challengeMessage, string $servicePrincipal, ?string $channelBinding): string
    {
        if ($this->negotiateMessage === null) {
            throw new TransportException('NTLM: the AUTHENTICATE message needs a NEGOTIATE message first.');
        }

        $challenge = self::parseChallenge($challengeMessage);

        if (($challenge['flags'] & self::NEGOTIATE_UNICODE) === 0) {
            throw new TransportException('NTLM: the server offers no Unicode names (OEM-only NTLM is not supported).');
        }

        $pairs = self::parseTargetInfo($challenge['targetInfo']);
        $timestamp = $pairs[self::AV_TIMESTAMP] ?? null;
        // The server's timestamp is what it checks against; MS-NLMP asks for a MIC
        // (and no LMv2 response) whenever the server sends one.
        $withMic = $timestamp !== null && strlen($timestamp) === 8;
        $flags = (int) (unpack('V', $pairs[self::AV_FLAGS] ?? "\0\0\0\0")[1] ?? 0) | ($withMic ? self::AV_FLAG_MIC : 0);

        unset($pairs[self::AV_FLAGS], $pairs[self::AV_TARGET_NAME], $pairs[self::AV_CHANNEL_BINDINGS]);
        $pairs[self::AV_FLAGS] = pack('V', $flags);
        $pairs[self::AV_CHANNEL_BINDINGS] = $channelBinding ?? str_repeat("\0", 16);
        $pairs[self::AV_TARGET_NAME] = self::utf16($servicePrincipal);

        $time = $withMic ? $timestamp : self::filetime(microtime(true));
        $clientChallenge = self::$clientChallenge ?? random_bytes(8);
        $key = self::ntowfv2($this->user, $this->domain, $this->password);
        $response = self::ntlmv2Response($key, $challenge['serverChallenge'], $clientChallenge, $time, self::targetInfo($pairs));
        $lmResponse = $withMic ? str_repeat("\0", 24) : $response['lmResponse'];

        $domain = self::utf16($this->domain);
        $user = self::utf16($this->user);
        $payload = [$domain, $user, '', $lmResponse, $response['ntResponse'], ''];
        $fields = '';
        $offset = self::AUTHENTICATE_HEADER;

        foreach ($payload as $part) {
            $fields .= pack('vvV', strlen($part), strlen($part), $offset);
            $offset += strlen($part);
        }

        // Header order: LM, NT, domain, user, workstation, session key.
        $f = str_split($fields, 8);
        $message = self::SIGNATURE.pack('V', 3).$f[3].$f[4].$f[0].$f[1].$f[2].$f[5]
            .pack('V', $challenge['flags'] & self::FLAGS).self::VERSION.str_repeat("\0", 16)
            .implode('', $payload);

        if ($withMic) {
            // Without key exchange the exported session key is the session base key.
            $mic = hash_hmac('md5', $this->negotiateMessage.$challengeMessage.$message, $response['sessionBaseKey'], true);
            $message = substr_replace($message, $mic, self::MIC_OFFSET, 16);
        }

        return $message;
    }

    /** NTOWFv2: HMAC-MD5 over the upper-cased user name and the domain, keyed by the MD4 of the password. */
    public static function ntowfv2(string $user, string $domain, #[\SensitiveParameter] string $password): string
    {
        return hash_hmac('md5', self::utf16(mb_strtoupper($user, 'UTF-8').$domain), hash('md4', self::utf16($password), true), true);
    }

    /**
     * The NTLMv2 computation (MS-NLMP 3.3.2), apart from randomness and time so
     * the specification's test vectors can check it.
     *
     * @return array{ntProofStr: string, ntResponse: string, lmResponse: string, sessionBaseKey: string}
     */
    public static function ntlmv2Response(#[\SensitiveParameter] string $key, string $serverChallenge, string $clientChallenge, string $time, string $targetInfo): array
    {
        $temp = "\x01\x01".str_repeat("\0", 6).$time.$clientChallenge.str_repeat("\0", 4).$targetInfo.str_repeat("\0", 4);
        $proof = hash_hmac('md5', $serverChallenge.$temp, $key, true);

        return [
            'ntProofStr' => $proof,
            'ntResponse' => $proof.$temp,
            'lmResponse' => hash_hmac('md5', $serverChallenge.$clientChallenge, $key, true).$clientChallenge,
            'sessionBaseKey' => hash_hmac('md5', $proof, $key, true),
        ];
    }

    /**
     * The channel binding hash of a TLS server certificate for NTLM: the MD5
     * of an empty gss_channel_bindings_struct whose application data is
     * "tls-server-end-point:" and the certificate's hash (RFC 5929: the hash of
     * the signature algorithm, SHA-256 for MD5 and SHA-1). Null when the
     * certificate cannot be read.
     */
    public static function channelBinding(string $certificatePem): ?string
    {
        if (preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $certificatePem, $match) !== 1
            || ($der = base64_decode(preg_replace('/\s+/', '', $match[1]) ?? '', true)) === false || $der === ''
            || ($parsed = openssl_x509_parse($certificatePem)) === false) {
            return null;
        }

        $signature = strtoupper((string) ($parsed['signatureTypeSN'] ?? ''));
        $algorithm = match (true) {
            str_contains($signature, 'SHA512') => 'sha512',
            str_contains($signature, 'SHA384') => 'sha384',
            default => 'sha256',
        };
        $applicationData = 'tls-server-end-point:'.hash($algorithm, $der, true);

        return md5(pack('VVVVV', 0, 0, 0, 0, strlen($applicationData)).$applicationData, true);
    }

    /**
     * @return array{flags: int, serverChallenge: string, targetInfo: string}
     */
    private static function parseChallenge(string $message): array
    {
        if (strlen($message) < 48 || ! str_starts_with($message, self::SIGNATURE) || unpack('V', $message, 8)[1] !== 2) {
            throw new TransportException('NTLM: the server\'s answer is not an NTLM CHALLENGE message.');
        }

        ['length' => $length, 'offset' => $offset] = unpack('vlength/vmax/Voffset', $message, 40);

        if ($length > 0 && $offset + $length > strlen($message)) {
            throw new TransportException('NTLM: the CHALLENGE message is truncated.');
        }

        return [
            'flags' => unpack('V', $message, 20)[1],
            'serverChallenge' => substr($message, 24, 8),
            'targetInfo' => $length > 0 ? substr($message, $offset, $length) : '',
        ];
    }

    /**
     * The server's AV pairs by id, in its order, without the terminator.
     *
     * @return array<int, string>
     */
    private static function parseTargetInfo(string $targetInfo): array
    {
        $pairs = [];
        $position = 0;

        while ($position + 4 <= strlen($targetInfo)) {
            ['id' => $id, 'length' => $length] = unpack('vid/vlength', $targetInfo, $position);

            if ($id === self::AV_EOL) {
                break;
            }
            if ($position + 4 + $length > strlen($targetInfo)) {
                throw new TransportException('NTLM: the target information of the CHALLENGE message is truncated.');
            }

            $pairs[$id] = substr($targetInfo, $position + 4, $length);
            $position += 4 + $length;
        }

        return $pairs;
    }

    /** @param  array<int, string>  $pairs */
    private static function targetInfo(array $pairs): string
    {
        $bytes = '';

        foreach ($pairs as $id => $value) {
            $bytes .= pack('vv', $id, strlen($value)).$value;
        }

        return $bytes.pack('vv', self::AV_EOL, 0);
    }

    /** Windows FILETIME: 100-nanosecond intervals since 1601, little-endian. */
    private static function filetime(float $unix): string
    {
        return pack('P', (int) (($unix + self::FILETIME_EPOCH) * 10_000_000));
    }

    private static function utf16(string $value): string
    {
        return mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');
    }
}

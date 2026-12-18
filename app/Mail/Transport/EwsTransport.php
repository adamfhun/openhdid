<?php

namespace App\Mail\Transport;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends mail through Exchange Web Services (CreateItem with MIME content).
 * Authentication is basic, NTLM (Windows authentication, our own NTLMv2
 * client, see Ntlm), or an Entra client-credentials token, chosen by
 * `hdid.ews.auth`.
 *
 * A refused request is reported with what the operator needs to act: the
 * HTTP status, the authentication methods the server offers on a 401, the
 * EWS response code and message text when the SOAP answer carries one, and
 * an explicit note when the body is empty.
 *
 * Exchange keeps a SendAndSaveCopy message in the Sent Items of the sending
 * mailbox, where anyone who can read that mailbox finds it. So every message
 * goes out SendOnly unless its mailable says it carries no secret with
 * keepSavedCopyHeaders(): a mailable that forgets to say anything (a new one,
 * a framework notification such as a password reset) never leaves a login
 * link or a code in the mailbox. The marker is removed before the message is
 * built. In a failover chain a later leg (SMTP) may send the marker header on
 * to the recipient; it only says "keep a copy" and carries no data.
 */
class EwsTransport extends AbstractTransport
{
    /** Internal marker of a mail without a secret, whose copy may stay in the Sent Items; never sent by EWS. */
    public const KEEP_SAVED_COPY_HEADER = 'X-HDID-Keep-Saved-Copy';

    /** The marker of earlier versions (a mail with a secret); removed if a mailable still sets it. */
    public const NO_SAVED_COPY_HEADER = 'X-HDID-No-Saved-Copy';

    /** Whether the message send() is handing to doSend() keeps a copy in the Sent Items. */
    private bool $saveCopy = false;

    /**
     * The marker header for a mail that carries no secret, so Exchange may
     * keep its copy. Only a mailer that sends through EWS (alone, or as a
     * named leg of a failover or round-robin mailer) gets it, because only
     * this transport removes it again.
     *
     * @return array<string, string>
     */
    public static function keepSavedCopyHeaders(?string $mailer = null): array
    {
        $config = (array) config('mail.mailers.'.($mailer ?? config('mail.default')), []);
        $legs = array_filter((array) ($config['mailers'] ?? []), is_string(...));
        $viaEws = ($config['transport'] ?? null) === 'ews'
            || array_filter($legs, fn (string $leg): bool => config("mail.mailers.{$leg}.transport") === 'ews') !== [];

        return $viaEws ? [self::KEEP_SAVED_COPY_HEADER => '1'] : [];
    }

    private const OAUTH_SCOPE = 'https://outlook.office365.com/.default';

    /**
     * @param  array{url: string, auth: string, username: ?string, password: ?string, oauth: array{tenant: ?string, client_id: ?string, client_secret: ?string, scope?: string}, verify_tls: bool}  $config
     */
    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
        private readonly array $config,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'ews';
    }

    /**
     * Reads and removes the markers, so they never reach Exchange or the
     * recipient, then sends as usual: SendOnly unless the mail is marked as
     * carrying no secret.
     */
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $headers = $message instanceof Message ? $message->getHeaders() : null;
        $saveCopy = $headers !== null && $headers->has(self::KEEP_SAVED_COPY_HEADER) && ! $headers->has(self::NO_SAVED_COPY_HEADER);

        if ($headers !== null && ($headers->has(self::KEEP_SAVED_COPY_HEADER) || $headers->has(self::NO_SAVED_COPY_HEADER))) {
            $message = clone $message;
            $message->getHeaders()->remove(self::KEEP_SAVED_COPY_HEADER);
            $message->getHeaders()->remove(self::NO_SAVED_COPY_HEADER);
        }

        $this->saveCopy = $saveCopy;

        try {
            return parent::send($message, $envelope);
        } finally {
            $this->saveCopy = false;
        }
    }

    protected function doSend(SentMessage $message): void
    {
        $mime = base64_encode($message->toString());

        // SendOnly takes no SavedItemFolderId: Exchange keeps no copy of the message.
        [$disposition, $savedItemFolder] = $this->saveCopy
            ? ['SendAndSaveCopy', '<m:SavedItemFolderId><t:DistinguishedFolderId Id="sentitems"/></m:SavedItemFolderId>']
            : ['SendOnly', ''];

        $body = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"
               xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"
               xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">
  <soap:Header><t:RequestServerVersion Version="Exchange2016"/></soap:Header>
  <soap:Body>
    <m:CreateItem MessageDisposition="{$disposition}">{$savedItemFolder}
      <m:Items><t:Message><t:MimeContent CharacterSet="UTF-8">{$mime}</t:MimeContent></t:Message></m:Items>
    </m:CreateItem>
  </soap:Body>
</soap:Envelope>
XML;

        try {
            $response = $this->config['auth'] === 'ntlm'
                ? $this->postWithNtlm($body)
                : $this->request()->withBody($body, 'text/xml; charset=utf-8')->post($this->config['url']);
        } catch (ConnectionException $e) {
            throw new TransportException('EWS CreateItem failed: the server could not be reached ('.$e->getMessage().'). Check EWS_URL, the firewall, the outbound proxy (HDID_HTTP_PROXY) and the CA of an internal certificate.', 0, $e);
        }

        if ($response->failed() || ! str_contains($response->body(), 'ResponseClass="Success"')) {
            // A refused token (revoked, its permission withdrawn) is not tried again.
            if ($response->status() === 401 && $this->config['auth'] === 'oauth') {
                $this->cache->forget(self::oauthCacheKey($this->config['oauth']));
            }

            throw new TransportException('EWS CreateItem failed: '.self::describe($response));
        }
    }

    /**
     * What went wrong, in one line: status, the server's authentication
     * offer on a 401, the EWS response code and text when there is one, the
     * start of any other body, or the fact that the body is empty.
     */
    public static function describe(Response $response): string
    {
        $status = $response->status();
        $parts = ['HTTP '.$status.($response->reason() !== '' ? ' '.$response->reason() : '')];

        if ($status === 401 && ($offer = $response->header('WWW-Authenticate')) !== '') {
            $parts[] = 'the server offers: '.$offer;
        }

        $body = trim($response->body());

        if ($body === '') {
            $parts[] = 'empty response body';
        } elseif (preg_match('/<(?:[a-z]+:)?ResponseCode>([^<]+)</i', $body, $code) === 1) {
            $parts[] = 'EWS '.trim($code[1]);
            if (preg_match('/<(?:[a-z]+:)?MessageText>([^<]+)</i', $body, $text) === 1) {
                $parts[] = html_entity_decode(trim($text[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        } elseif (preg_match('/<(?:[a-z]+:)?faultstring>([^<]+)</i', $body, $fault) === 1) {
            $parts[] = 'SOAP fault: '.html_entity_decode(trim($fault[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
        } else {
            $contentType = $response->header('Content-Type');
            $parts[] = (str_contains($contentType, 'text/html') ? 'HTML answer (sign-in page or proxy?): ' : '')
                .mb_substr(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '', 0, 300);
        }

        return implode(' · ', $parts);
    }

    /**
     * Windows authentication binds the sign-in to the connection: the
     * NEGOTIATE message goes out without the body, the server answers 401
     * with its CHALLENGE, and the AUTHENTICATE message goes with the SOAP body
     * over the same connection. Both requests run on one curl handler, whose
     * pooled handle keeps that connection open between them; the first also
     * asks curl for the server certificate, the source of the channel binding
     * that Exchange with Extended Protection checks. libcurl's own NTLM is not
     * used: curl 8.24 removed it.
     */
    private function postWithNtlm(string $body): Response
    {
        $url = (string) $this->config['url'];
        $ntlm = Ntlm::forAccount((string) $this->config['username'], (string) $this->config['password']);
        $handler = new CurlHandler;

        $first = $this->request()->setHandler($handler)
            ->withOptions(['curl' => [CURLOPT_CERTINFO => true]])
            ->withHeaders(['Authorization' => 'NTLM '.base64_encode($ntlm->negotiate())])
            ->withBody('', 'text/xml; charset=utf-8')
            ->post($url);

        if (($challenge = self::ntlmChallenge($first)) === null) {
            throw new TransportException('EWS CreateItem failed: '.self::describe($first).' · the Windows sign-in (NTLM) did not start: the server sent no NTLM challenge. EWS_AUTH=ntlm needs Windows authentication (NTLM) on the EWS virtual directory.');
        }

        $binding = null;
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' && is_string($certificate = $first->handlerStats()['certinfo'][0]['Cert'] ?? null)) {
            $binding = Ntlm::channelBinding($certificate);
        }

        $second = $this->request()->setHandler($handler)
            ->withHeaders(['Authorization' => 'NTLM '.base64_encode($ntlm->authenticate($challenge, 'HTTP/'.parse_url($url, PHP_URL_HOST), $binding))])
            ->withBody($body, 'text/xml; charset=utf-8')
            ->post($url);

        if ($second->status() === 401) {
            $before = self::connectionOf($first);
            $after = self::connectionOf($second);
            $kept = $before === null || $after === null || $before === $after;

            throw new TransportException('EWS CreateItem failed: '.self::describe($second).' · the Windows sign-in (NTLM) was refused: '.($kept
                ? 'check EWS_USERNAME (DOMAIN\\user or user@domain), EWS_PASSWORD and whether the account may use NTLM. With Extended Protection on Exchange, a proxy that inspects TLS or a load balancer that ends TLS in front of Exchange breaks the channel binding.'
                : 'the connection was not kept open between the two NTLM steps (a proxy or load balancer in between closed it, or sent the second request to another server).'));
        }

        return $second;
    }

    /** The decoded NTLM CHALLENGE of a 401 answer, or null when the server sent none. */
    private static function ntlmChallenge(Response $response): ?string
    {
        if ($response->status() !== 401) {
            return null;
        }

        foreach ($response->toPsrResponse()->getHeader('WWW-Authenticate') as $offer) {
            foreach (explode(',', $offer) as $part) {
                if (preg_match('/^\s*NTLM\s+([A-Za-z0-9+\/]+=*)\s*$/i', $part, $match) === 1 && ($decoded = base64_decode($match[1], true)) !== false) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    /** Which connection curl used: its connection id, or the local address where the PHP build has none. */
    private static function connectionOf(Response $response): ?string
    {
        $stats = $response->handlerStats();

        if (isset($stats['conn_id']) && $stats['conn_id'] >= 0) {
            return 'id '.$stats['conn_id'];
        }

        return ! empty($stats['local_port']) ? ($stats['local_ip'] ?? '').':'.$stats['local_port'] : null;
    }

    private function request(): PendingRequest
    {
        $request = $this->http->timeout(30)->withOptions(['verify' => $this->config['verify_tls']]);

        // Guzzle 8 handles basic and digest itself and ignores other `auth` types; NTLM is
        // our own handshake (postWithNtlm), which sets the Authorization header per step.
        return match ($this->config['auth']) {
            'ntlm' => $request,
            'oauth' => $request->withToken($this->oauthToken()),
            default => $request->withBasicAuth((string) $this->config['username'], (string) $this->config['password']),
        };
    }

    /**
     * Where the access token of an app registration is cached: keyed by the
     * registration (a cache shared with another installation must never hand
     * this one the other's token) and by its secret, so a new secret fetches
     * a new token.
     *
     * @param  array<string, mixed>  $oauth
     */
    public static function oauthCacheKey(array $oauth): string
    {
        return 'ews.oauth.token.'.hash('sha256', implode('|', [
            (string) ($oauth['tenant'] ?? ''),
            (string) ($oauth['client_id'] ?? ''),
            (string) ($oauth['scope'] ?? self::OAUTH_SCOPE),
            hash_hmac('sha256', (string) ($oauth['client_secret'] ?? ''), (string) config('app.key')),
        ]));
    }

    /**
     * The access token, cached encrypted (bound to APP_KEY) until five
     * minutes before the lifetime Entra gave it. A value that cannot be
     * decrypted (an older release's plain token, a new APP_KEY) is dropped
     * and a new token fetched; an empty one is never cached.
     */
    private function oauthToken(): string
    {
        $oauth = $this->config['oauth'];
        $key = self::oauthCacheKey($oauth);
        $stored = $this->cache->get($key);

        if (is_string($stored)) {
            try {
                return Crypt::decryptString($stored);
            } catch (DecryptException) {
                $this->cache->forget($key);
            }
        }

        $response = $this->http->asForm()->post(
            "https://login.microsoftonline.com/{$oauth['tenant']}/oauth2/v2.0/token",
            [
                'grant_type' => 'client_credentials',
                'client_id' => $oauth['client_id'],
                'client_secret' => $oauth['client_secret'],
                'scope' => $oauth['scope'] ?? self::OAUTH_SCOPE,
            ],
        )->throw();

        $token = (string) $response->json('access_token', '');

        if ($token === '') {
            throw new TransportException('EWS sign-in failed: Entra returned no access token for the app registration (check EWS_OAUTH_TENANT, EWS_OAUTH_CLIENT_ID, EWS_OAUTH_CLIENT_SECRET and the API permission).');
        }

        $lifetime = (int) $response->json('expires_in', 0);
        $this->cache->put($key, Crypt::encryptString($token), $lifetime > 0 ? max(min(60, $lifetime), $lifetime - 300) : 300);

        return $token;
    }
}

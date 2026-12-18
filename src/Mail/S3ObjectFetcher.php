<?php

namespace Escalated\Laravel\Mail;

use Illuminate\Support\Facades\Http;

/**
 * Reads one object from Amazon S3 with a Signature Version 4 signed GET,
 * using the framework HTTP client. Used for SES messages stored in S3,
 * so the package needs no AWS SDK.
 *
 * Credentials come from escalated.inbound_email.ses.s3_key / s3_secret /
 * s3_session_token, which default to the standard AWS_ACCESS_KEY_ID,
 * AWS_SECRET_ACCESS_KEY and AWS_SESSION_TOKEN variables. Instance-profile
 * credentials (fetched from the metadata service) are not looked up.
 */
final class S3ObjectFetcher
{
    /** SES accepts messages up to 40 MB; refuse anything larger. */
    public const MAX_BYTES = 40 * 1024 * 1024;

    protected const EMPTY_PAYLOAD_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function __construct(
        protected string $region,
        protected string $accessKey,
        protected string $secretKey,
        protected ?string $sessionToken = null,
    ) {}

    /**
     * Build a fetcher from config, or null when no credentials are set.
     */
    public static function fromConfig(): ?self
    {
        $config = (array) config('escalated.inbound_email.ses', []);
        $key = (string) ($config['s3_key'] ?? '');
        $secret = (string) ($config['s3_secret'] ?? '');
        if ($key === '' || $secret === '') {
            return null;
        }

        $region = (string) (($config['s3_region'] ?? null) ?: ($config['region'] ?? null) ?: 'us-east-1');
        $token = (string) ($config['s3_session_token'] ?? '');

        return new self($region, $key, $secret, $token !== '' ? $token : null);
    }

    /**
     * Fetch an object's bytes.
     *
     * @throws \RuntimeException when S3 answers with an error or the object is too large.
     */
    public function get(string $bucket, string $key): string
    {
        [$host, $path] = $this->location($bucket, $key);
        $headers = $this->signedHeaders('GET', $host, $path, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        unset($headers['host']);

        $response = Http::withHeaders($headers)
            ->withoutRedirecting()
            ->timeout(30)
            ->withOptions(['stream' => true, 'read_timeout' => 30, 'decode_content' => false])
            ->get('https://'.$host.$path);

        $stream = $response->toPsrResponse()->getBody();
        try {
            if (! $response->ok()) {
                throw new \RuntimeException("S3 returned HTTP {$response->status()} for the stored SES message.");
            }
            $length = $response->header('Content-Length');
            if ((int) $length > self::MAX_BYTES) {
                throw new \RuntimeException('The stored SES message is larger than 40 MB.');
            }

            $body = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '' && ! $stream->eof()) {
                    throw new \RuntimeException('The stored SES message could not be read completely.');
                }
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    throw new \RuntimeException('The stored SES message is larger than 40 MB.');
                }
                $body .= $chunk;
            }
            if ($body === '' || ($length !== '' && (int) $length !== strlen($body))) {
                throw new \RuntimeException('The stored SES message is empty or incomplete.');
            }

            return $body;
        } finally {
            $stream->close();
        }
    }

    /**
     * Host and canonical path for an object. Virtual-hosted style, except
     * for bucket names with dots, which the S3 TLS certificate does not
     * cover and which therefore use path style.
     *
     * @return array{0: string, 1: string}
     */
    public function location(string $bucket, string $key): array
    {
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));

        return str_contains($bucket, '.')
            ? ["s3.{$this->region}.amazonaws.com", '/'.rawurlencode($bucket).'/'.$encodedKey]
            : ["{$bucket}.s3.{$this->region}.amazonaws.com", '/'.$encodedKey];
    }

    /**
     * The request headers, including Authorization, for an unsigned-body
     * request (GET) under AWS Signature Version 4.
     *
     * @param  array<string, string>  $extraHeaders  Further headers to sign, e.g. Range.
     * @return array<string, string> Lower-cased header names.
     */
    public function signedHeaders(string $method, string $host, string $path, \DateTimeInterface $now, array $extraHeaders = []): array
    {
        $amzDate = gmdate('Ymd\THis\Z', $now->getTimestamp());
        $date = substr($amzDate, 0, 8);

        $headers = array_change_key_case($extraHeaders, CASE_LOWER) + [
            'host' => $host,
            'x-amz-content-sha256' => self::EMPTY_PAYLOAD_HASH,
            'x-amz-date' => $amzDate,
        ];
        if ($this->sessionToken !== null) {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.trim((string) preg_replace('/\s+/', ' ', $value))."\n";
        }
        $signedHeaderNames = implode(';', array_keys($headers));

        $canonicalRequest = implode("\n", [
            $method, $path, '', $canonicalHeaders, $signedHeaderNames, self::EMPTY_PAYLOAD_HASH,
        ]);

        $scope = "{$date}/{$this->region}/s3/aws4_request";
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $signingKey = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', 's3',
                hash_hmac('sha256', $this->region,
                    hash_hmac('sha256', $date, 'AWS4'.$this->secretKey, true), true), true), true);

        $headers['authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s,SignedHeaders=%s,Signature=%s',
            $this->accessKey, $scope, $signedHeaderNames, hash_hmac('sha256', $stringToSign, $signingKey),
        );

        return $headers;
    }
}

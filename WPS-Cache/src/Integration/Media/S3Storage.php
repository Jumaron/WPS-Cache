<?php

declare(strict_types=1);

namespace WPSCache\Integration\Media;

use WPSCache\Config\Settings;

/** Path-style S3 storage for local WordPress uploads. */
final readonly class S3Storage
{
    private const int MAX_BYTES = 64 * 1024 * 1024;
    private string $endpoint;
    private string $publicBase;
    private string $destination;

    public function __construct(private Settings $settings)
    {
        $this->endpoint = rtrim($settings->string('media_offload_endpoint'), '/');
        $this->destination = $this->endpoint . '/' . rawurlencode($settings->string('media_offload_bucket'));
        $this->publicBase = rtrim($settings->string('media_offload_public_url'), '/') ?: $this->destination;
    }

    public function delete(string $key, ?string $destination = null, ?string $legacyUrl = null): void
    {
        // Old manifests did not record the bucket. A custom CDN hostname
        // cannot prove that the configured bucket is still the upload target.
        if ($destination === null && $legacyUrl !== null && $legacyUrl !== $this->destination . '/' . $this->encodePath($key)) {
            return;
        }
        if ($destination === null || $destination === $this->destination) {
            $this->s3Request('DELETE', $key, '', 'application/octet-stream');
        }
    }

    /** @return array{url:string, provider_key:string, provider:string, destination:string, verified:bool}|null */
    public function upload(string $file): ?array
    {
        $upload = UploadFile::resolve($file);
        if (!$upload || !$this->validBase($this->publicBase) || !$this->validBase($this->endpoint)) {
            return null;
        }
        $size = (int) @filesize($upload['path']);
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        // The WordPress HTTP transport can also buffer the request body.
        if ($size <= 0 || $size > self::MAX_BYTES ||
            ($limit > 0 && memory_get_usage(true) + 2 * $size + 4194304 > $limit)) {
            return null;
        }
        $key = $upload['key'];
        $body = @file_get_contents($upload['path'], false, null, 0, $size + 1);
        if (!is_string($body) || strlen($body) !== $size) {
            return null;
        }
        $mime = wp_check_filetype($file)['type'] ?: 'application/octet-stream';
        if (!$this->s3Request('PUT', $key, $body, $mime)) {
            return null;
        }
        return [
            'url' => $this->publicBase . '/' . $this->encodePath($key),
            'provider_key' => $key,
            'provider' => 's3',
            'destination' => $this->destination,
            'verified' => true,
        ];
    }

    /** A successful signed PUT does not prove that visitors can read the URL. */
    public function readable(string $url, int $size): bool
    {
        if ($size <= 0 || !str_starts_with($url, $this->publicBase . '/')) {
            return false;
        }
        $response = wp_safe_remote_request($url, [
            'method' => 'HEAD', 'redirection' => 0, 'timeout' => 5, 'limit_response_size' => 1024,
        ]);
        return !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
            && (int) ($response['headers']['content-length'] ?? 0) === $size;
    }

    private function validBase(string $url): bool
    {
        $parts = parse_url($url);
        return isset($parts['host']) && ($parts['scheme'] ?? '') === 'https' &&
            !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']) && !isset($parts['query']) &&
            !preg_match('~[\x00-\x20\x7f\\\\]|/\.\.?(?:/|$)~', rawurldecode($url));
    }

    private function s3Request(string $method, string $key, string $body, string $contentType): bool
    {
        $bucket = $this->settings->string('media_offload_bucket');
        $region = $this->settings->string('media_offload_region');
        $accessKey = defined('WPSC_S3_ACCESS_KEY') ? (string) WPSC_S3_ACCESS_KEY : $this->settings->string('media_offload_access_key');
        $secretKey = defined('WPSC_S3_SECRET_KEY') ? (string) WPSC_S3_SECRET_KEY : $this->settings->string('media_offload_secret_key');
        if (!$this->validBase($this->endpoint) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,62}$/D', $bucket) ||
            !preg_match('/^[a-zA-Z0-9-]+$/D', $region) || $accessKey === '' || $secretKey === '' ||
            preg_match('/[\r\n]/', $accessKey) || $key === '' || strlen($key) > 1024 ||
            preg_match('~^/|[\x00-\x1f\x7f\\\\]|(?:^|/)\.\.?(?:/|$)~', $key)) {
            return false;
        }
        $parts = parse_url($this->endpoint);
        $host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $canonicalUri = rtrim($parts['path'] ?? '', '/') . '/' . rawurlencode($bucket) . '/' . $this->encodePath($key);
        $url = 'https://' . $host . $canonicalUri;
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $payloadHash = hash('sha256', $body);
        $canonicalHeaders = 'content-type:' . trim($contentType) . "\n" . 'host:' . strtolower($host) . "\n" . 'x-amz-content-sha256:' . $payloadHash . "\n" . 'x-amz-date:' . $amzDate . "\n";
        $signedHeaders = 'content-type;host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = $method . "\n" . $canonicalUri . "\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $dateKey = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $response = wp_safe_remote_request($url, [
            'method' => $method,
            'timeout' => 60,
            'redirection' => 0,
            'limit_response_size' => 8192,
            'headers' => [
                'Authorization' => 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
                'Content-Type' => $contentType,
                'Host' => $host,
                'x-amz-content-sha256' => $payloadHash,
                'x-amz-date' => $amzDate,
            ],
            'body' => $body,
        ]);
        $status = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
        return $method === 'PUT' ? $status === 200 : ($status >= 200 && $status < 300);
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }
}

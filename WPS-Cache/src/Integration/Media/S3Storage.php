<?php

declare(strict_types=1);

namespace WPSCache\Integration\Media;

use WPSCache\Config\Settings;

/** Path-style S3 storage for local WordPress uploads. */
final readonly class S3Storage
{
    public function __construct(private Settings $settings)
    {
    }

    public function delete(string $key): void
    {
        $this->s3Request('DELETE', $key, '', 'application/octet-stream');
    }

    /** @return array{url: string, provider_key: string, provider: string, verified: bool}|null */
    public function upload(string $file): ?array
    {
        $size = (int) filesize($file);
        if ($size <= 0 || $size > 64 * 1024 * 1024) {
            return null;
        }
        $uploads = wp_get_upload_dir();
        $base = realpath((string) ($uploads['basedir'] ?? ''));
        $real = realpath($file);
        if ($base === false || $real === false || !str_starts_with($real, rtrim($base, '/\\') . DIRECTORY_SEPARATOR)) {
            return null;
        }
        $key = ltrim(str_replace('\\', '/', substr($real, strlen(rtrim($base, '/\\')))), '/');
        $body = file_get_contents($real);
        if (!is_string($body) || strlen($body) !== $size) {
            return null;
        }
        $mime = wp_check_filetype($file)['type'] ?: 'application/octet-stream';
        if (!$this->s3Request('PUT', $key, $body, $mime)) {
            return null;
        }
        $publicBase = $this->settings->string('media_offload_public_url');
        $url = $publicBase !== ''
            ? rtrim($publicBase, '/') . '/' . $this->encodePath($key)
            : rtrim($this->settings->string('media_offload_endpoint'), '/') . '/' . rawurlencode($this->settings->string('media_offload_bucket')) . '/' . $this->encodePath($key);
        return ['url' => $url, 'provider_key' => $key, 'provider' => 's3', 'verified' => true];
    }

    private function s3Request(string $method, string $key, string $body, string $contentType): bool
    {
        $endpoint = $this->settings->string('media_offload_endpoint');
        $bucket = $this->settings->string('media_offload_bucket');
        $region = $this->settings->string('media_offload_region');
        $accessKey = defined('WPSC_S3_ACCESS_KEY') ? (string) WPSC_S3_ACCESS_KEY : $this->settings->string('media_offload_access_key');
        $secretKey = defined('WPSC_S3_SECRET_KEY') ? (string) WPSC_S3_SECRET_KEY : $this->settings->string('media_offload_secret_key');
        if ($endpoint === '' || $bucket === '' || $region === '' || $accessKey === '' || $secretKey === '') {
            return false;
        }
        $parts = parse_url($endpoint);
        if (!isset($parts['host']) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['query'])) {
            return false;
        }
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
        return $status >= 200 && $status < 300;
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }
}

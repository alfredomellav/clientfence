<?php

declare(strict_types=1);
/**
 * Copyright 2026 Datandes
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicesitioweb;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Signed server-to-server calls to the site platform (the "midware"). No database and no container: it takes the
 * settings and an HTTP client, so it is tested with a mock server.
 *
 * Every request is a POST of a JSON body with three headers:
 *   X-CF-Timestamp  Unix seconds when signed (the receiver refuses what is older than a few minutes)
 *   X-CF-Signature  "sha256=" . hex(HMAC-SHA256(secret, timestamp . "." . body))
 *   X-CF-Event-Id   the event's id: a retry repeats it, so the receiver answers it once
 */
final class Midware
{
    public const PATH_EVENTS = '/integraciones/clientfence/eventos';
    public const PATH_SSO = '/integraciones/clientfence/sso';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $secret,
        private readonly int $timeout = 5,
    ) {
    }

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function verify(string $secret, int $timestamp, string $body, string $signature, int $now, int $tolerance = 300): bool
    {
        return abs($now - $timestamp) <= $tolerance && hash_equals(self::sign($secret, $timestamp, $body), $signature);
    }

    /** Whether `$url` is one the module may call: https (http only for localhost, for tests), no credentials in it. */
    public static function validBaseUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return $parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true));
    }

    /**
     * Sends a lifecycle event.
     *
     * @param array<string, mixed> $payload
     *
     * @throws \RuntimeException when the midware does not answer 2xx (the caller records it and retries later)
     */
    public function sendEvent(string $eventId, array $payload): void
    {
        $this->post(self::PATH_EVENTS, $eventId, $payload);
    }

    /**
     * Asks for a one-use editor link (valid for 60 seconds) for a service.
     *
     * @param array<string, mixed> $payload
     *
     * @throws \RuntimeException when no valid https link comes back
     */
    public function requestEditorUrl(string $requestId, array $payload): string
    {
        $data = $this->post(self::PATH_SSO, $requestId, $payload);
        $url = $data['url'] ?? null;
        if (!is_string($url) || !self::sameSite($this->baseUrl, $url)) {
            throw new \RuntimeException('The site platform did not return a valid editor link');
        }

        return $url;
    }

    /** The editor link must stay on the platform's own host: a compromised answer never sends a client elsewhere. */
    private static function sameSite(string $baseUrl, string $url): bool
    {
        $a = parse_url($baseUrl);
        $b = parse_url($url);

        return self::validBaseUrl($url)
            && is_array($a) && is_array($b)
            && strcasecmp((string) $a['host'], (string) $b['host']) === 0;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function post(string $path, string $eventId, array $payload): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = time();

        try {
            $response = $this->http->request('POST', rtrim($this->baseUrl, '/') . $path, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-CF-Timestamp' => (string) $timestamp,
                    'X-CF-Signature' => self::sign($this->secret, $timestamp, $body),
                    'X-CF-Event-Id' => $eventId,
                ],
                'body' => $body,
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout * 2,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (\Throwable $e) {
            // Never carry the URL or the signature into a message that is logged or shown.
            throw new \RuntimeException('The site platform could not be reached (' . $e::class . ')', 0, $e);
        }

        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('The site platform answered HTTP ' . $status);
        }
        $data = json_decode($content, true);

        return is_array($data) ? $data : [];
    }
}

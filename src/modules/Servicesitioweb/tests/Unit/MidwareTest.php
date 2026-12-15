<?php

declare(strict_types=1);

use ClientFence\Mod\Servicesitioweb\Midware;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** A simulated site platform: records requests, answers like the real one will. */
function fakeMidware(array &$seen, int $status = 200, string $body = '{"ok":true}'): MockHttpClient
{
    return new MockHttpClient(function (string $method, string $url, array $options) use (&$seen, $status, $body): MockResponse {
        $seen[] = ['method' => $method, 'url' => $url, 'headers' => $options['normalized_headers'] ?? [], 'body' => $options['body'], 'options' => $options];

        return new MockResponse($body, ['http_code' => $status]);
    });
}

function header_of(array $request, string $name): string
{
    return preg_replace('/^[^:]+: /', '', $request['headers'][strtolower($name)][0]);
}

test('an event is a signed POST that the receiver can verify', function (): void {
    $seen = [];
    $m = new Midware(fakeMidware($seen), 'https://midware.example', 's3cret');
    $m->sendEvent('7-1', ['event' => 'activated', 'service_id' => 7]);

    expect($seen)->toHaveCount(1)
        ->and($seen[0]['method'])->toBe('POST')
        ->and($seen[0]['url'])->toBe('https://midware.example' . Midware::PATH_EVENTS)
        ->and(header_of($seen[0], 'X-CF-Event-Id'))->toBe('7-1')
        ->and(Midware::verify('s3cret', (int) header_of($seen[0], 'X-CF-Timestamp'), $seen[0]['body'], header_of($seen[0], 'X-CF-Signature'), time()))->toBeTrue()
        ->and(Midware::verify('wrong', (int) header_of($seen[0], 'X-CF-Timestamp'), $seen[0]['body'], header_of($seen[0], 'X-CF-Signature'), time()))->toBeFalse();
});

test('a tampered body or an old timestamp does not verify', function (): void {
    $sig = Midware::sign('k', 1000, '{"a":1}');
    expect(Midware::verify('k', 1000, '{"a":1}', $sig, 1100))->toBeTrue()
        ->and(Midware::verify('k', 1000, '{"a":2}', $sig, 1100))->toBeFalse()
        ->and(Midware::verify('k', 1000, '{"a":1}', $sig, 1000 + 301))->toBeFalse();
});

test('known vector: sha256 HMAC of "<timestamp>.<body>"', function (): void {
    // Cross-checked with node's crypto (tests/mock/mock-midware.mjs --vector).
    expect(Midware::sign('secret', 1700000000, '{"a":1}'))->toBe('sha256=49f24e537407743fa4a0242bb63b94b9a47ee99cbbe071ccd8a22550ae411686');
});

test('a non-2xx answer or a network failure throws without leaking the url or secret', function (): void {
    $seen = [];
    $m = new Midware(fakeMidware($seen, 503), 'https://midware.example', 'topsecret');
    try {
        $m->sendEvent('1-1', ['x' => 1]);
        $this->fail('should throw');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('The site platform answered HTTP 503');
    }

    $broken = new MockHttpClient(static fn () => throw new RuntimeException('connect to https://midware.example failed key topsecret'));
    try {
        (new Midware($broken, 'https://midware.example', 'topsecret'))->sendEvent('1-1', []);
        $this->fail('should throw');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->not->toContain('topsecret')->not->toContain('midware.example');
    }
});

test('the editor link must be https on the platform host', function (): void {
    $seen = [];
    $ok = new Midware(fakeMidware($seen, 200, '{"url":"https://midware.example/editor/abc"}'), 'https://midware.example', 'k');
    expect($ok->requestEditorUrl('r1', ['service_id' => 1]))->toBe('https://midware.example/editor/abc');

    foreach (['{"url":"https://evil.example/x"}', '{"url":"http://midware.example/x"}', '{"url":"javascript:alert(1)"}', '{}', 'nope'] as $body) {
        $bad = new Midware(fakeMidware($seen, 200, $body), 'https://midware.example', 'k');
        expect(fn () => $bad->requestEditorUrl('r2', []))->toThrow(RuntimeException::class);
    }
});

test('base URL validation', function (): void {
    expect(Midware::validBaseUrl('https://midware.example'))->toBeTrue()
        ->and(Midware::validBaseUrl('http://localhost:8080'))->toBeTrue()
        ->and(Midware::validBaseUrl('http://midware.example'))->toBeFalse()
        ->and(Midware::validBaseUrl('https://user:pw@midware.example'))->toBeFalse()
        ->and(Midware::validBaseUrl('ftp://x'))->toBeFalse()
        ->and(Midware::validBaseUrl(''))->toBeFalse();
});

test('redirects are not followed', function (): void {
    $seen = [];
    (new Midware(fakeMidware($seen), 'https://midware.example', 'k'))->sendEvent('1-1', []);
    expect($seen[0]['options']['max_redirects'])->toBe(0);
});

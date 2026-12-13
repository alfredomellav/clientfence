<?php

declare(strict_types=1);

use ClientFence\Mod\Servicehosting\Panel\Dns;

// Datandes: each mail record of the panel's zone checked in public DNS (Dns::records()).
afterEach(function (): void {
    Dns::$resolver = null;
});

test('mail records are ok, different or missing in public DNS', function (): void {
    Dns::$resolver = static fn (string $name, int $type): array => match ([$name, $type]) {
        ['empresa.cl', DNS_MX] => [['target' => 'mx.other.test', 'pri' => 10]],
        ['mx.other.test', DNS_A] => [['ip' => '198.51.100.1']],
        ['empresa.cl', DNS_TXT] => [['entries' => ['v=spf1 include:other.test ~all']], ['txt' => 'google-site-verification=x']],
        ['default._domainkey.empresa.cl', DNS_TXT] => [['entries' => ['v=DKIM1; k=rsa; ', 'p=ABC']]],
        default => [],
    };

    $records = Dns::records('empresa.cl', [
        ['type' => 'MX', 'name' => '@', 'value' => 'mail.panel.test', 'priority' => 10],
        ['type' => 'TXT', 'name' => '@', 'value' => 'v=spf1 a mx ~all', 'priority' => null],
        ['type' => 'TXT', 'name' => '_dmarc', 'value' => 'v=DMARC1; p=none', 'priority' => null],
        ['type' => 'TXT', 'name' => 'default._domainkey', 'value' => 'v=DKIM1; k=rsa; p=ABC', 'priority' => null],
    ], ['203.0.113.5']);

    expect(array_column($records, 'status'))->toBe(['different', 'different', 'missing', 'ok'])
        ->and(array_column($records, 'host'))->toBe(['empresa.cl', 'empresa.cl', '_dmarc.empresa.cl', 'default._domainkey.empresa.cl']);
});

test('an MX is ok when the domain mail already reaches the server', function (): void {
    Dns::$resolver = static fn (string $name, int $type): array => match ([$name, $type]) {
        ['empresa.cl', DNS_MX] => [['target' => 'mail.empresa.cl', 'pri' => 10]],
        ['mail.empresa.cl', DNS_A] => [['ip' => '203.0.113.5']],
        default => [],
    };

    expect(Dns::records('empresa.cl', [['type' => 'MX', 'name' => '@', 'value' => 'mail.panel.test', 'priority' => 10]], ['203.0.113.5'])[0]['status'])->toBe('ok');
});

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

test('the mail host A record is ok, different or missing in public DNS', function (string $now, string $status): void {
    Dns::$resolver = static fn (string $name, int $type): array => $name === 'mail.empresa.cl' && $type === DNS_A && $now !== '' ? [['ip' => $now]] : [];

    expect(Dns::records('empresa.cl', [['type' => 'A', 'name' => 'mail', 'value' => '203.0.113.5', 'priority' => null]], [])[0]['status'])->toBe($status);
})->with([
    'points here' => ['203.0.113.5', 'ok'],
    'points elsewhere' => ['198.51.100.1', 'different'],
    'no address' => ['', 'missing'],
]);

test('nameservers say whether the domain already uses the panel ones', function (array $now, bool $ok): void {
    Dns::$resolver = static fn (string $name, int $type): array => $type === DNS_NS ? array_map(static fn (string $t): array => ['target' => $t], $now) : [];

    $ns = Dns::nameservers('empresa.cl', ['ns1.panel.test', 'ns2.panel.test']);

    expect($ns['ok'])->toBe($ok)->and($ns['expected'])->toBe(['ns1.panel.test', 'ns2.panel.test']);
})->with([
    'the panel ones' => [['NS2.panel.test.', 'ns1.panel.test'], true],
    'cloudflare' => [['ana.ns.cloudflare.com', 'bob.ns.cloudflare.com'], false],
    'mixed' => [['ns1.panel.test', 'ns.other.test'], false],
    'none' => [[], false],
]);

test('the zone file holds only the missing records, with absolute names and a long DKIM split', function (): void {
    $key = 'v=DKIM1; k=rsa; p=' . str_repeat('A', 380);
    $zone = Dns::zoneFile('empresa.cl', [
        ['type' => 'MX', 'name' => '@', 'host' => 'empresa.cl', 'value' => 'mail.panel.test', 'priority' => 10, 'status' => 'missing'],
        ['type' => 'A', 'name' => 'mail', 'host' => 'mail.empresa.cl', 'value' => '203.0.113.5', 'priority' => null, 'status' => 'missing'],
        ['type' => 'TXT', 'name' => '@', 'host' => 'empresa.cl', 'value' => 'v=spf1 a mx ~all', 'priority' => null, 'status' => 'different'],
        ['type' => 'TXT', 'name' => '_dmarc', 'host' => '_dmarc.empresa.cl', 'value' => 'v=DMARC1; p=none', 'priority' => null, 'status' => 'ok'],
        ['type' => 'TXT', 'name' => 'default._domainkey', 'host' => 'default._domainkey.empresa.cl', 'value' => $key, 'priority' => null, 'status' => 'missing'],
    ]);

    expect($zone)->toBe("; empresa.cl: mail records\n"
        . "empresa.cl.\t3600\tIN\tMX\t10 mail.panel.test.\n"
        . "mail.empresa.cl.\t3600\tIN\tA\t203.0.113.5\n"
        . "default._domainkey.empresa.cl.\t3600\tIN\tTXT\t\"" . substr($key, 0, 255) . '" "' . substr($key, 255) . "\"\n");
});

test('no zone file when every record is there or only differs', function (): void {
    expect(Dns::zoneFile('empresa.cl', [['type' => 'MX', 'name' => '@', 'host' => 'empresa.cl', 'value' => 'mail.panel.test', 'priority' => 10, 'status' => 'ok']]))->toBe('');
});

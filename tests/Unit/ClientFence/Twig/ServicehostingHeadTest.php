<?php

declare(strict_types=1);

/**
 * ClientFence: the hosting part of the client service page header (palisade mod_servicehosting_head): an order an
 * extension narrowed to mail only (no `login`, no `usage`) shows neither Login to Control Panel nor Visit website.
 */

use Tests\Support\StrictTemplateRenderer;

function servicehostingHeadHtml(?array $features): string
{
    $client = new class($features === null ? [] : [['order_id' => 7, 'features' => $features]]) {
        public function __construct(private readonly array $accounts)
        {
        }

        public function servicehosting_accounts(): array
        {
            return $this->accounts;
        }
    };

    return (new StrictTemplateRenderer())->renderTemplate(PATH_THEMES . '/palisade/html/mod_servicehosting_head.html.twig', [
        'part' => 'actions',
        'order' => ['id' => 7],
        'service' => ['domain' => 'example.com'],
        'client' => $client,
    ]);
}

test('the service header offers the control panel and the website only when the order has them', function (?array $features, bool $login, bool $visit): void {
    $html = servicehostingHeadHtml($features);

    expect(str_contains($html, 'Login to Control Panel'))->toBe($login)
        ->and(str_contains($html, 'Visit website'))->toBe($visit);
})->with([
    'not on a panel' => [null, true, true],
    'full hosting' => [['usage', 'server', 'email', 'dns', 'backups', 'login'], true, true],
    'mail only' => [['email', 'dns'], false, false],
]);

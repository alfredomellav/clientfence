<?php

declare(strict_types=1);

/**
 * Datandes: the pages of a hosting account whose product is email only (Panel/MailOnly.php narrows its features to
 * `email`). The client's account page (Servicehosting mod_servicehosting_account, through Palisade, which Datandes
 * extends) shows the Email tab alone and no control panel; Palisade's service card (mod_servicehosting_manage) shows the
 * domain and the plan's email accounts, no server, username, password or website; the staff product settings
 * (mod_servicehosting_config) carry the two fields and the order page (admin mod_servicehosting_manage) says so.
 */

use Tests\Support\StrictTemplateRenderer;

/** The client API as the templates call it: order #7's features and what the panel calls answer. */
function mailOnlyClientApi(array $features): object
{
    return new class($features) {
        public function __construct(private readonly array $features)
        {
        }

        public function servicehosting_accounts(): array
        {
            return [['order_id' => 7, 'features' => $this->features]];
        }

        public function servicehosting_sections(): array
        {
            return ['mail' => !in_array('usage', $this->features, true), 'hosting' => in_array('usage', $this->features, true)];
        }

        public function servicehosting_server(array $data): array
        {
            return ['hostname' => 'live.example.net', 'ip' => '203.0.113.9'];
        }

        public function order_get_list(array $data): array
        {
            return ['list' => []];
        }
    };
}

const MAIL_ONLY_FEATURES = ['email', 'dns']; // Datandes: and the Mail DNS tab (Panel/MailOnly.php)
const HOSTING_FEATURES = ['usage', 'server', 'email', 'dns', 'backups', 'login'];

function mailOnlyAccountHtml(array $features): string
{
    return (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_account.html.twig', [
        'account' => ['order_id' => 7, 'title' => 'Correo Equipo', 'domain' => 'example.com', 'plan' => 'Correo Equipo', 'status' => 'active', 'expires_at' => null, 'email' => true, 'features' => $features],
        'client' => mailOnlyClientApi($features),
    ]);
}

test('the account page of a mail-only order has the Email and Mail DNS tabs and no control panel or website', function (): void {
    $html = mailOnlyAccountHtml(MAIL_ONLY_FEATURES);

    expect($html)->toContain('data-bs-target="#clientfence-hosting-email"')
        ->toContain('class="nav-link active" data-bs-toggle="pill" data-bs-target="#clientfence-hosting-email"')
        ->toContain('<bdi class="d-block text-truncate" dir="ltr">example.com</bdi>')
        ->toContain('aria-controls="clientfence-hosting-domains"')
        ->toContain('Mail DNS')
        ->toContain('id="cf-mail-pending" role="status" hidden')
        ->not->toContain('aria-controls="clientfence-hosting-overview"')
        ->not->toContain('aria-controls="clientfence-hosting-backups"')
        ->not->toContain('data-clientfence-panel-login="7"')
        ->not->toContain('Visit website');
});

test('the account page of an ordinary hosting order keeps every tab and the control panel', function (): void {
    $html = mailOnlyAccountHtml(HOSTING_FEATURES);

    expect($html)->toContain('aria-controls="clientfence-hosting-overview"')->toContain('aria-controls="clientfence-hosting-domains"')->toContain('aria-controls="clientfence-hosting-email"')
        ->toContain('aria-controls="clientfence-hosting-backups"')->toContain('data-clientfence-panel-login="7"')->toContain('Visit website')
        ->toContain('class="nav-link active" data-bs-toggle="pill" data-bs-target="#clientfence-hosting-overview"');
});

test('the Email tab form takes the product size from the API answer', function (): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_account_email.html.twig', [
        'account' => ['order_id' => 7, 'status' => 'active'],
    ]);

    expect($html)->toContain('data-quota-note hidden')
        ->toContain('const max = data.mailbox_quota_mb;')
        ->toContain('planQuota(body, null);')
        ->toContain('planQuota(body, account.quota_mb);')
        ->toContain('"quota_max":"Your plan gives every mailbox :size; you can choose less."');
});

function mailOnlyServiceCardHtml(array $features): string
{
    return (new StrictTemplateRenderer())->renderTemplate(PATH_THEMES . '/palisade/html/mod_servicehosting_manage.html.twig', [
        'order' => ['id' => 7, 'status' => 'active'],
        'service' => ['domain' => 'example.com', 'username' => 'u7', 'domain_order_id' => null, 'server' => ['ip' => '198.51.100.1', 'hostname' => 'api.example.net'], 'hosting_plan' => ['name' => 'Correo Equipo', 'quota' => '150000', 'bandwidth' => 'unlimited', 'max_pop' => '15']],
        'client' => mailOnlyClientApi($features),
        'request' => ['password' => '', 'password_confirm' => ''],
    ]);
}

test('the service card of a mail-only order shows the domain and the plan\'s email accounts, nothing of a website', function (): void {
    $html = mailOnlyServiceCardHtml(MAIL_ONLY_FEATURES);

    expect($html)->toContain('<bdi dir="ltr">example.com</bdi>')->toContain('Correo Equipo')->toContain('Email accounts')->toContain('<dd>15</dd>')
        ->not->toContain('href="http://example.com"')
        ->not->toContain('Server IP')->not->toContain('Server Hostname')->not->toContain('198.51.100.1')->not->toContain('203.0.113.9')
        ->not->toContain('Username')->not->toContain('Disk Quota')->not->toContain('Bandwidth')
        ->not->toContain('id="hosting-password-tab"')->not->toContain('Change Password');
});

test('the service card of an ordinary hosting order is as before', function (): void {
    $html = mailOnlyServiceCardHtml(HOSTING_FEATURES);

    expect($html)->toContain('href="http://example.com"')->toContain('Server IP')->toContain('203.0.113.9')->toContain('live.example.net')
        ->toContain('Username')->toContain('Disk Quota')->toContain('Bandwidth')->toContain('id="hosting-password-tab"')->toContain('Change Password')
        ->not->toContain('Email accounts');
});

test('the product settings carry Email only and the mailbox size, kept as the product has them', function (): void {
    $renderer = new StrictTemplateRenderer();
    $template = PATH_MODS . '/Servicehosting/templates/admin/mod_servicehosting_config.html.twig';

    $mailOnly = $renderer->renderTemplate($template, ['product' => ['id' => 2, 'config' => ['server_id' => '1', 'mail_only' => '1', 'mailbox_quota_gb' => '10']]]);
    expect($mailOnly)->toContain('name="config[mail_only]" value="1" checked')
        ->toContain('name="config[mail_only]" value="0">')
        ->toContain('name="config[mailbox_quota_gb]" value="10"');

    $hosting = $renderer->renderTemplate($template, ['product' => ['id' => 3, 'config' => ['server_id' => '1']]]);
    expect($hosting)->toContain('name="config[mail_only]" value="1">')
        ->toContain('name="config[mail_only]" value="0" checked')
        ->toContain('name="config[mailbox_quota_gb]" value=""');
});

test('the staff order page says the product is email only and the mailbox size', function (): void {
    $renderer = new StrictTemplateRenderer();
    $template = PATH_MODS . '/Servicehosting/templates/admin/mod_servicehosting_manage.html.twig';
    $service = ['domain' => 'example.com', 'sld' => 'example', 'tld' => '.com', 'reseller' => false, 'ip' => '198.51.100.1', 'username' => 'u7', 'panel_org_id' => '', 'panel_subscription_id' => '',
        'server' => ['id' => 1, 'name' => 'SCL', 'ip' => '198.51.100.1', 'manager' => 'Enhance', 'ns1' => '', 'ns2' => '', 'ns3' => '', 'ns4' => '', 'ns5' => ''],
        'hosting_plan' => ['id' => 4, 'name' => 'Correo Equipo', 'quota' => '150000', 'bandwidth' => 'unlimited', 'max_pop' => '15']];

    $mailOnly = $renderer->renderTemplate($template, ['order' => ['id' => 7, 'status' => 'active'], 'service' => $service + ['mail_only' => true, 'mailbox_quota_mb' => 10_000]]);
    expect($mailOnly)->toContain('>Email only</span>')->toContain('<dt>Email accounts</dt><dd>15</dd>')->toContain('<dt>Mailbox size</dt><dd>10 GB</dd>');

    $noSize = $renderer->renderTemplate($template, ['order' => ['id' => 7, 'status' => 'active'], 'service' => $service + ['mail_only' => true, 'mailbox_quota_mb' => null]]);
    expect($noSize)->toContain('Not set: the client chooses');

    $hosting = $renderer->renderTemplate($template, ['order' => ['id' => 7, 'status' => 'active'], 'service' => $service + ['mail_only' => false, 'mailbox_quota_mb' => null]]);
    expect($hosting)->not->toContain('Email only')->not->toContain('Mailbox size');
});

// Datandes: the account list shows one kind at a time; the menu names it.
test('the account list shows the mail-only accounts under Email accounts', function (): void {
    $render = fn (array $features): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_accounts.html.twig', [
        'accounts' => [['order_id' => 7, 'title' => 'Correo Equipo', 'domain' => 'example.com', 'plan' => 'Correo Equipo', 'status' => 'active', 'expires_at' => null, 'email' => true, 'features' => $features]],
        'client' => mailOnlyClientApi($features),
    ]);

    expect($render(MAIL_ONLY_FEATURES))->toContain('<h1>Email accounts</h1>')->toContain('example.com')
        ->and($render(HOSTING_FEATURES))->toContain('<h1>Hosting accounts</h1>')->toContain('example.com');
});

<?php

declare(strict_types=1);

/**
 * ClientFence: staff move one invoice whose site cannot serve now to the main site (Invoice\Api\Admin::move_to_main_site(),
 * ClientFence\Site::moveToPrimary()); its PDF, charges and emails then run there.
 */

use ClientFence\Mod\Invoice\Api\Admin;
use ClientFence\Site;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    // Client 9 is on the closed site: invoice 7 follows it (no site of its own), 8 was made there. Client 11 is on the
    // open site (invoice 10), client 13 on the main site (invoice 12).
    foreach ([9 => 'shop/closed', 11 => 'shop/open', 13 => null] as $id => $key) {
        $this->db->insert('client', ['id' => $id, 'site' => $key]);
    }
    foreach ([7 => [9, null], 8 => [9, 'shop/closed'], 10 => [11, null], 12 => [13, null]] as $id => [$client, $key]) {
        $this->db->insert('invoice', ['id' => $id, 'client_id' => $client, 'site' => $key]);
    }
    $this->di = container();
    $this->di['dbal'] = $this->db;
    $this->di['logger'] = new Tests\Helpers\TestLogger();
    $shop = new class {
        public function siteByKey(string $key): ?Site
        {
            return $key === 'open' ? new Site('https://open.example.test/', 'open.example.test', $key) : null;
        }
    };
    $extension = Tests\Helpers\extensionServiceWithoutClientfence();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $this->staff = Mockery::mock(ClientFence\Mod\Staff\Service::class)->shouldIgnoreMissing();
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService(['extension' => $extension, 'shop' => $shop, 'staff' => $this->staff]));
    $module = Mockery::mock(ClientFence\Module::class);
    $module->allows('hasManifest')->andReturn(true);
    $module->allows('getManifest')->andReturn(['sites' => true]);
    $module->allows('cannotRun')->andReturn(null);
    $this->di['mod'] = $this->di->protect(fn (): object => $module);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->allows('getExistingModelById')->andReturnUsing(function (string $type, int|string $id): Model_Invoice {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        $invoice->id = (int) $id;

        return $invoice;
    });
    $this->di['db'] = $db;
    $admin = new Model_Admin();
    $admin->loadBean(new Tests\Helpers\DummyBean());
    $admin->id = 3;
    $admin->name = 'Ann';
    $this->api = new Admin();
    $this->api->setDi($this->di);
    $this->api->setIdentity($admin);
    $this->sites = fn (): array => $this->db->fetchAllKeyValue('SELECT id, site FROM invoice ORDER BY id') + ['client 9' => $this->db->fetchOne('SELECT site FROM client WHERE id = 9')];
});

test('a waiting invoice moves to the main site: its PDF, charges and emails then run there; its client and other invoices stay', function (): void {
    expect(Site::waits($this->di, 'invoice', 7))->toBeTrue()
        ->and(fn () => Site::forDocument($this->di, 'invoice', 7))->toThrow(fn (ClientFence\InformationException $e) => expect($e->getCode())->toBe(503))
        ->and(fn () => Site::on($this->di, 'invoice', 7, fn (): bool => true))->toThrow(ClientFence\SiteUnavailableException::class);

    expect($this->api->move_to_main_site(['id' => 7]))->toBeTrue()
        ->and(($this->sites)())->toBe([7 => '', 8 => 'shop/closed', 10 => null, 12 => null, 'client 9' => 'shop/closed'])
        ->and(Site::waits($this->di, 'invoice', 7))->toBeFalse()
        // The PDF on its next download, a cron or staff charge (Site::on()) and an email about it (forRecordStrict()).
        ->and(Site::forDocument($this->di, 'invoice', 7)->key)->toBeNull()
        ->and(Site::on($this->di, 'invoice', 7, fn (): ?string => Site::current($this->di)->key))->toBeNull()
        ->and(Site::forRecordStrict($this->di, 'invoice', 7)->key)->toBeNull()
        ->and($this->di['logger']->calls)->toContain(['method' => 'info', 'params' => ['%s #%d moved from site %s to the main site by staff member %s (#%d)', 'Invoice', 7, 'shop/closed', 'Ann', 3]])
        // The client's other invoice still waits.
        ->and(Site::waits($this->di, 'invoice', 8))->toBeTrue();
});

test('an invoice of an available site or of the main site is not moved, nor one by staff who may not manage invoices', function (): void {
    $before = ($this->sites)();

    expect(fn () => $this->api->move_to_main_site(['id' => 10]))->toThrow(ClientFence\InformationException::class)
        ->and(fn () => $this->api->move_to_main_site(['id' => 12]))->toThrow(ClientFence\InformationException::class)
        ->and(($this->sites)())->toBe($before);

    $this->staff->allows('checkPermissionsAndThrowException')->with('invoice', 'manage_invoices', null, Mockery::any())
        ->andThrow(new ClientFence\InformationException('You need the "invoice.manage_invoices" permission to perform this action', null, 403));

    expect(fn () => $this->api->move_to_main_site(['id' => 7]))->toThrow(ClientFence\InformationException::class)
        ->and(($this->sites)())->toBe($before)
        ->and(Site::waits($this->di, 'invoice', 7))->toBeTrue();
});

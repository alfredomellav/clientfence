<?php

declare(strict_types=1);

/**
 * ClientFence: staff move one invoice whose site cannot serve now to the main site (Invoice\Api\Admin::move_to_main_site(),
 * ClientFence\Site::moveToPrimary()); its PDF, charges and emails then run there.
 */

use ClientFence\Mod\Invoice\Api\Admin;
use ClientFence\Mod\Invoice\Service;
use ClientFence\Site;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    $this->db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, taxed INTEGER, price REAL, quantity INTEGER)');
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
    $this->system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $this->system->allows('getCompany')->byDefault()->andReturn([]);
    // The main site's tax rate and name for the client.
    $this->tax = new class {
        public array $answer = [0, ''];
        public float $location = 0.0;

        public function getTaxRateForClient(Model_Client $client, &$title = null): mixed
        {
            [$rate, $title] = $this->answer;

            return $rate;
        }

        public function getLocationTaxRate(Model_Client $client): float
        {
            return $this->location;
        }
    };
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService(['extension' => $extension, 'shop' => $shop, 'staff' => $this->staff, 'system' => $this->system, 'invoice:tax' => $this->tax]));
    $module = Mockery::mock(ClientFence\Module::class);
    $module->allows('hasManifest')->andReturn(true);
    $module->allows('getManifest')->andReturn(['sites' => true]);
    $module->allows('cannotRun')->andReturn(null);
    $this->di['mod'] = $this->di->protect(fn (): object => $module);
    $db = Mockery::mock(ClientFence\Database::class);
    $this->invoice = new Model_Invoice();
    $this->invoice->loadBean(new Tests\Helpers\DummyBean());
    $this->invoice->id = 7;
    $this->invoice->client_id = 9;
    $db->allows('getExistingModelById')->andReturnUsing(function (string $type, int|string $id): Model_Invoice {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        $invoice->id = (int) $id;

        return $invoice;
    });
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->lang = 'de_DE';
    $db->allows('load')->with('Client', 9)->andReturn($client);
    $db->allows('load')->with('Invoice', 7)->andReturn($this->invoice);
    $db->allows('store')->byDefault()->andReturn(7);
    $this->di['db'] = $db;
    $admin = new Model_Admin();
    $admin->loadBean(new Tests\Helpers\DummyBean());
    $admin->id = 3;
    $admin->name = 'Ann';
    $this->api = new Admin();
    $this->api->setDi($this->di);
    $this->api->setIdentity($admin);
    $service = new Service();
    $service->setDi($this->di);
    $this->api->setService($service);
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

test('moving an invoice saves the main site seller in the client language', function (): void {
    $this->system->shouldReceive('getCompany')->once()->with('de_DE')->andReturnUsing(function (): array {
        expect(Site::current($this->di)->key)->toBeNull()
            ->and($this->db->fetchOne('SELECT site FROM invoice WHERE id = 7'))->toBe('');

        return [
            'name' => 'Main GmbH', 'vat_number' => 'DE123', 'number' => 'HRB 456',
            'address_1' => 'Hauptstraße 1', 'address_2' => 'Berlin', 'tel' => '+49 30 123',
            'email' => 'billing@example.test',
        ];
    });
    $seller = [
        'seller_company' => 'Main GmbH', 'seller_company_vat' => 'DE123', 'seller_company_number' => 'HRB 456',
        'seller_address' => "Hauptstraße 1\nBerlin", 'seller_phone' => '+49 30 123', 'seller_email' => 'billing@example.test',
    ];
    $this->invoice->status = Model_Invoice::STATUS_UNPAID;
    $service = Mockery::mock(Service::class)->makePartial();
    $service->setDi($this->di);
    $service->allows('getAmountPaid')->andReturn(0.0);
    $service->allows('pricesIncludeTax')->andReturn(false);
    $this->api->setService($service);
    foreach (array_keys($seller) as $field) {
        $this->invoice->$field = 'Old seller';
    }
    $this->di['db']->shouldReceive('store')->once()->with($this->invoice)->andReturnUsing(function (Model_Invoice $invoice) use ($seller): int {
        foreach ($seller as $field => $value) {
            expect($invoice->$field)->toBe($value);
        }

        return 7;
    });

    $this->api->move_to_main_site(['id' => 7]);
});

test('moving a paid or part paid invoice keeps the seller it was booked with', function (string $status, float $received): void {
    $this->invoice->status = $status;
    $service = Mockery::mock(Service::class)->makePartial();
    $service->setDi($this->di);
    $service->allows('getAmountPaid')->andReturn($received);
    $this->api->setService($service);
    $this->invoice->seller_company = 'Old seller';
    $this->system->shouldNotReceive('getCompany');
    $this->di['db']->shouldNotReceive('store');

    $this->api->move_to_main_site(['id' => 7]);

    expect($this->invoice->seller_company)->toBe('Old seller')
        ->and($this->db->fetchOne('SELECT site FROM invoice WHERE id = 7'))->toBe('');
})->with([
    'paid' => [Model_Invoice::STATUS_PAID, 10.0],
    'part paid' => [Model_Invoice::STATUS_UNPAID, 5.0],
]);

test('a moved unpaid invoice takes the main site tax for its client, as a rate changed on Manage', function (float $price, float $adjust, float $rate, float $location, string $name, bool $inclusive, float $newPrice, float $newAdjust, float $total): void {
    // Three taxed units booked at the closed site's 20% and a line without tax.
    $this->db->insert('invoice_item', ['id' => 1, 'invoice_id' => 7, 'type' => 'custom', 'taxed' => 1, 'price' => $price, 'quantity' => 3]);
    $this->db->insert('invoice_item', ['id' => 2, 'invoice_id' => 7, 'type' => 'custom', 'taxed' => 0, 'price' => 10.0, 'quantity' => 1]);
    $this->invoice->status = Model_Invoice::STATUS_UNPAID;
    $this->invoice->taxname = 'Shop VAT';
    $this->invoice->taxrate = '20';
    $this->invoice->tax_adjust = $adjust;
    $this->tax->answer = [$rate, $name];
    $this->tax->location = $location;
    $service = Mockery::mock(Service::class)->makePartial();
    $service->setDi($this->di);
    $service->allows('getAmountPaid')->andReturn(0.0);
    $service->allows('pricesIncludeTax')->andReturn($inclusive);
    $this->api->setService($service);

    $this->api->move_to_main_site(['id' => 7]);

    expect($this->invoice->taxname)->toBe($name)
        ->and((float) $this->invoice->taxrate)->toBe($rate)
        ->and((float) $this->invoice->tax_adjust)->toBe($newAdjust)
        ->and(array_map('floatval', $this->db->fetchAllKeyValue('SELECT id, price FROM invoice_item ORDER BY id')))->toBe([1 => $newPrice, 2 => 10.0])
        ->and(round(3 * $newPrice + 10 + Service::taxOf(round(3 * $newPrice, 2), $rate, $newAdjust), 2))->toBe($total);
})->with([
    // Totals before the move: 370.00 for prices without tax (300 + 20% + 10), 310.00 with tax in the price.
    'prices exclude tax, 20% to 10%' => [100.0, 0.0, 10.0, 0.0, 'VAT', false, 100.0, 0.0, 340.0],
    'prices exclude tax, the main site has no tax' => [100.0, 0.0, 0.0, 0.0, '', false, 100.0, 0.0, 310.0],
    'prices include tax, 20% to 7%: the shown total is kept' => [83.33, 0.01, 7.0, 7.0, 'VAT', true, 93.46, -0.01, 310.0],
    'prices include tax, a client exempt from tax: the lines keep their price without tax' => [83.33, 0.01, 0.0, 20.0, '', true, 83.33, 0.0, 259.99],
    'prices include tax, no tax rule for the client: the shown total is kept without tax' => [83.33, 0.01, 0.0, 0.0, '', true, 100.0, 0.0, 310.0],
]);

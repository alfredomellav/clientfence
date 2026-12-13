<?php

declare(strict_types=1);

use ClientFence\InformationException;
use ClientFence\Mod\Servicehosting\Api\Client;
use ClientFence\Mod\Servicehosting\Panel\Mailboxes;
use ClientFence\Mod\Servicehosting\Panel\MailOnly;
use ClientFence\Mod\Servicehosting\Panel\Panels;
use ClientFence\Mod\Servicehosting\Service;

use function Tests\Helpers\container;

/**
 * Datandes: a hosting product marked email only (Panel/MailOnly.php). Client #1's active Enhance hosting order #7
 * (service #3) of product #2, whose config is $product; no extension listens to any event.
 */
function mailOnlyDi(array $product, ?Mailboxes $mailboxes = null): Pimple\Container
{
    $di = container();
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_config'] = $di->protect(fn (string $name): array => $name === 'servicehosting' ? ['panel_enhance' => '1'] : []);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')->andReturn(['id' => 7, 'client_id' => 1, 'product_id' => 2, 'status' => 'active', 'service_id' => 3, 'service_type' => 'hosting', 'title' => 'Correo Equipo']);
    $connection->shouldReceive('fetchAllAssociative')->andReturn([['id' => 7, 'title' => 'Correo Equipo', 'status' => 'active', 'expires_at' => null, 'domain' => 'example.com', 'plan' => 'Correo Equipo', 'max_pop' => '15', 'manager' => 'Enhance']]);
    // The product's config (MailOnly::config()) or the account's server manager (Api\Client::assertLogin()).
    $connection->shouldReceive('fetchOne')->andReturnUsing(static fn (string $sql): string => str_contains($sql, 'INNER JOIN product p') ? json_encode($product) : 'Enhance');
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldReceive('getConnection')->andReturn($connection)->getMock();
    $service = new Model_ServiceHosting();
    $service->loadBean(new Tests\Helpers\DummyBean());
    $service->id = 3;
    $di['db'] = Mockery::mock(ClientFence\Database::class)->shouldReceive('load')->andReturn($service)->getMock();
    $manager = Mockery::mock(Server_Manager_Enhance::class);
    $manager->shouldReceive('clientfenceMailboxes')->andReturn($mailboxes);
    $manager->shouldReceive('clientfenceWebsites')->andReturn([]);
    $di['mod_service'] = $di->protect(fn (): object => Mockery::mock(Service::class)->shouldReceive('_getAM')->andReturn([$manager, new Server_Account()])->getMock());
    $di['events_manager'] = Mockery::mock()->shouldReceive('fire')->andReturn(null)->getMock();
    $di['rate_limit_cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();

    return $di;
}

function mailOnlyApi(Pimple\Container $di): Client
{
    $api = new Client();
    $api->setDi($di);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;
    $api->setIdentity($client);

    return $api;
}

/** A panel whose plan allows 15 mailboxes, $used in use, recording the size every mailbox is made or set with. */
function mailOnlyMailboxes(array &$sizes, int $used = 1): Mailboxes
{
    $mail = Mockery::mock(Mailboxes::class);
    $mail->shouldReceive('allowance')->andReturn(['used' => $used, 'limit' => 15]);
    $mail->shouldReceive('list')->andReturn([]);
    $mail->shouldReceive('domains')->andReturn([['id' => 'd1', 'domain' => 'example.com']]);
    $mail->shouldReceive('create')->andReturnUsing(static function (string $domainId, string $username, ?string $password, ?int $quotaMb) use (&$sizes): string {
        $sizes[] = $quotaMb;

        return $username . '@example.com';
    });
    $mail->shouldReceive('update')->andReturnUsing(static function (string $address, ?int $quotaMb) use (&$sizes): void {
        $sizes[] = $quotaMb;
    });

    return $mail;
}

const MAIL_ONLY_PRODUCT = ['server_id' => '1', 'hosting_plan_id' => '4', 'mail_only' => '1', 'mailbox_quota_gb' => '10'];
const HOSTING_PRODUCT = ['server_id' => '1', 'hosting_plan_id' => '4', 'client_backup_restore' => '1'];

test('the product config says whether it is email only and the mailbox size, in the MB Enhance speaks', function (array|string|null $config, bool $mailOnly, ?int $quota): void {
    expect(MailOnly::fromConfig($config))->toBe(['mail_only' => $mailOnly, 'quota_mb' => $quota]);
})->with([
    'email only, 10 GB' => [MAIL_ONLY_PRODUCT, true, 10_000],
    'email only, 25 GB as JSON' => [json_encode(['mail_only' => '1', 'mailbox_quota_gb' => '25']), true, 25_000],
    'email only, no size' => [['mail_only' => '1'], true, null],
    'email only, size not a whole GB' => [['mail_only' => '1', 'mailbox_quota_gb' => '1,5'], true, null],
    'email only, size over the most' => [['mail_only' => '1', 'mailbox_quota_gb' => '1001'], true, null],
    'size without email only' => [['mail_only' => '0', 'mailbox_quota_gb' => '10'], false, null],
    'ordinary hosting' => [HOSTING_PRODUCT, false, null],
    'no config' => [null, false, null],
    'broken config' => ['Enhance', false, null],
]);

test('a mail-only order offers the email feature only: no usage, server, DNS, backups or control panel sign-in', function (): void {
    $di = mailOnlyDi(MAIL_ONLY_PRODUCT);

    expect(Panels::clientAccounts($di, 1)[0]['features'])->toBe(['email', 'dns'])
        ->and(Panels::orderFeatures($di, 7, 'enhance'))->toBe(['email', 'dns'])
        ->and(Panels::orderFeatures($di, 7, null))->toBe(['email', 'dns'])
        ->and(Panels::forClientOrder($di, 7, 1, 'email')['panel'])->toBe('enhance');
    foreach (['usage', 'server', 'backups'] as $feature) {
        expect(fn () => Panels::forClientOrder($di, 7, 1, $feature))->toThrow(InformationException::class, 'This hosting account does not offer this feature.');
    }

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $service = new Model_ServiceHosting();
    $service->loadBean(new Tests\Helpers\DummyBean());
    $api = Mockery::mock(Client::class)->makePartial();
    $api->setDi($di);
    $api->shouldReceive('_getService')->andReturn([$order, $service]);
    $api->setService(Mockery::mock(Service::class)->shouldNotReceive('generateLoginUrl')->getMock());
    expect(fn () => $api->get_login_url(['order_id' => 7]))->toThrow(InformationException::class, 'This hosting account does not offer this feature.')
        ->and(fn () => $api->change_password(['order_id' => 7, 'password' => 'Aa1!aaaaaaaa']))->toThrow(InformationException::class, 'This hosting account does not offer this feature.');
});

test('an extension can still narrow a mail-only order, never widen it', function (): void {
    $di = mailOnlyDi(MAIL_ONLY_PRODUCT);
    $di['events_manager'] = Mockery::mock()->shouldReceive('fire')->andReturn(['usage', 'login', 'dns'])->getMock();

    expect(Panels::orderFeatures($di, 7, 'enhance'))->toBe(['dns']);
});

test('a client mailbox on a mail-only product gets the product size by default and never more', function (): void {
    $sizes = [];
    $api = mailOnlyApi(mailOnlyDi(MAIL_ONLY_PRODUCT, mailOnlyMailboxes($sizes)));

    expect($api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa']))->toBe(['address' => 'ana@example.com'])
        ->and($api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa', 'quota_mb' => '0']))->toBe(['address' => 'ana@example.com'])
        ->and($api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa', 'quota_mb' => '2500']))->toBe(['address' => 'ana@example.com'])
        ->and($api->email_update(['order_id' => 7, 'address' => 'ana@example.com']))->toBeTrue()
        ->and($api->email_update(['order_id' => 7, 'address' => 'ana@example.com', 'quota_mb' => '10000']))->toBeTrue()
        ->and($sizes)->toBe([10_000, 10_000, 2_500, 10_000, 10_000]);

    expect(fn () => $api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa', 'quota_mb' => '10001']))
        ->toThrow(InformationException::class, 'Mailboxes on your plan are up to 10 GB each.')
        ->and(fn () => $api->email_update(['order_id' => 7, 'address' => 'ana@example.com', 'quota_mb' => '25000']))
        ->toThrow(InformationException::class, 'Mailboxes on your plan are up to 10 GB each.')
        ->and($sizes)->toHaveCount(5);
    // Forwarders only have no size.
    expect($api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ventas', 'forwarders' => 'ana@example.com']))->toBe(['address' => 'ventas@example.com'])
        ->and($sizes[5])->toBeNull();
});

test('the plan\'s mailbox limit still holds on a mail-only product', function (): void {
    $sizes = [];
    $api = mailOnlyApi(mailOnlyDi(MAIL_ONLY_PRODUCT, mailOnlyMailboxes($sizes, used: 15)));

    expect(fn () => $api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa']))
        ->toThrow(InformationException::class, 'Your plan allows 15 mailboxes, and all are in use.')
        ->and($sizes)->toBe([]);
});

test('the Email tab learns the product size, and the form gives it in GB', function (): void {
    $sizes = [];
    expect(mailOnlyApi(mailOnlyDi(MAIL_ONLY_PRODUCT, mailOnlyMailboxes($sizes)))->emails(['order_id' => 7])['mailbox_quota_mb'])->toBe(10_000)
        ->and(mailOnlyApi(mailOnlyDi(HOSTING_PRODUCT, mailOnlyMailboxes($sizes)))->emails(['order_id' => 7])['mailbox_quota_mb'])->toBeNull()
        ->and(MailOnly::gb(10_000))->toBe('10')
        ->and(MailOnly::gb(2_500))->toBe('2,5');
});

test('a mail-only product without a size narrows the features and leaves the size to the client', function (): void {
    $sizes = [];
    $di = mailOnlyDi(['mail_only' => '1'], mailOnlyMailboxes($sizes));

    expect(Panels::orderFeatures($di, 7, 'enhance'))->toBe(['email', 'dns'])
        ->and(mailOnlyApi($di)->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa', 'quota_mb' => '50000']))->toBe(['address' => 'ana@example.com'])
        ->and($sizes)->toBe([50_000]);
});

test('an ordinary hosting product changes in nothing', function (): void {
    $sizes = [];
    $di = mailOnlyDi(HOSTING_PRODUCT, mailOnlyMailboxes($sizes));
    $api = mailOnlyApi($di);

    expect(Panels::clientAccounts($di, 1)[0]['features'])->toBe(['usage', 'server', 'email', 'dns', 'backups', 'login'])
        ->and(Panels::forClientOrder($di, 7, 1, 'backups')['panel'])->toBe('enhance')
        ->and($api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa']))->toBe(['address' => 'ana@example.com'])
        ->and($api->email_create(['order_id' => 7, 'domain_id' => 'd1', 'username' => 'ana', 'password' => 'Aa1!aaaaaaaa', 'quota_mb' => '50000']))->toBe(['address' => 'ana@example.com'])
        ->and($api->email_update(['order_id' => 7, 'address' => 'ana@example.com', 'quota_mb' => '']))->toBeTrue()
        ->and($sizes)->toBe([null, 50_000, null]);
});

test('staff see on the order whether the product is email only and the mailbox size', function (array $product, bool $mailOnly, ?int $quota): void {
    $di = mailOnlyDi($product);
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->manager = 'Enhance';
    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $di['db'] = Mockery::mock(ClientFence\Database::class)->shouldReceive('load')->andReturnUsing(static fn (string $type): object => $type === 'ServiceHostingServer' ? $server : $plan)->getMock();
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->shouldReceive('getServiceOrder')->andReturn(null)->getMock();
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'extension' ? Tests\Helpers\extensionServiceWithoutClientfence() : $orderService);
    $di['server_manager'] = $di->protect(fn (): object => Mockery::mock()->shouldIgnoreMissing());
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 3;
    $service = new Service();
    $service->setDi($di);

    $staff = $service->toApiArray($model, false, new Model_Admin());
    expect($staff['mail_only'])->toBe($mailOnly)->and($staff['mailbox_quota_mb'])->toBe($quota);
    // Clients do not get the staff fields.
    $client = $service->toApiArray($model, false, new Model_Client());
    expect($client)->not->toHaveKeys(['mail_only', 'mailbox_quota_mb', 'panel_org_id']);
})->with([
    'email only' => [MAIL_ONLY_PRODUCT, true, 10_000],
    'ordinary hosting' => [HOSTING_PRODUCT, false, null],
]);

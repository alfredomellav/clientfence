<?php

declare(strict_types=1);

use ClientFence\Mod\Servicesitioweb\Entity\ServiceSitioweb;
use ClientFence\Mod\Servicesitioweb\Service;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function Tests\Helpers\container;

function sitioService(array $config, ?MockHttpClient $http = null, ?ServiceSitioweb $model = null): array
{
    $em = Mockery::mock(\Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $orderService = Mockery::mock();
    $orderService->shouldReceive('getOrderService')->andReturn($model);

    $di = container();
    $di['mod_config'] = $di->protect(static fn (): array => $config);
    $di['mod_service'] = $di->protect(static fn () => $orderService);
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);
    if ($http) {
        $service->setHttpClient($http);
    }

    return [$service, $em];
}

function sitioOrder(): Model_ClientOrder
{
    $order = new Model_ClientOrder();
    $order->id = 5;
    $order->client_id = 9;
    $order->product_id = 2;

    return $order;
}

$ready = ['enabled' => 'on', 'midware_url' => 'https://midware.example', 'secret' => 'k'];

test('off by default and until configured: not orderable', function () use ($ready): void {
    expect(sitioService([])[0]->isReady())->toBeFalse()
        ->and(sitioService([])[0]->orderable())->toBeFalse()
        ->and(sitioService(['midware_url' => 'https://x.example', 'secret' => 'k'])[0]->isReady())->toBeFalse()
        ->and(sitioService(['enabled' => 'on', 'midware_url' => 'http://x.example', 'secret' => 'k'])[0]->isReady())->toBeFalse()
        ->and(sitioService($ready)[0]->isReady())->toBeTrue();
});

test('while off, an order action succeeds, sends nothing and keeps the event pending', function (): void {
    $calls = 0;
    $http = new MockHttpClient(function () use (&$calls): MockResponse {
        ++$calls;

        return new MockResponse('{}');
    });
    $model = (new ServiceSitioweb())->setClientId(9);
    [$service] = sitioService([], $http, $model);

    expect($service->action_activate(sitioOrder()))->toBeTrue()
        ->and($calls)->toBe(0)
        ->and($model->getSyncState())->toBe(ServiceSitioweb::SYNC_PENDING)
        ->and($model->getState())->toBe(ServiceSitioweb::STATE_ACTIVE)
        ->and($model->getLastEvent())->toBe('activated');
});

test('a platform that is down never fails the order action; the event stays retryable', function () use ($ready): void {
    $http = new MockHttpClient(static fn () => new MockResponse('', ['http_code' => 500]));
    $model = (new ServiceSitioweb())->setClientId(9);
    [$service] = sitioService($ready, $http, $model);

    foreach (['action_activate', 'action_suspend', 'action_unsuspend', 'action_cancel', 'action_uncancel'] as $action) {
        expect($service->$action(sitioOrder()))->toBeTrue();
    }
    expect($model->getSyncState())->toBe(ServiceSitioweb::SYNC_FAILED)
        ->and($model->getAttempts())->toBe(1)
        ->and($model->getLastError())->toBe('The site platform answered HTTP 500');
});

test('an exception inside the module never reaches the order', function () use ($ready): void {
    $di = container();
    $di['mod_config'] = $di->protect(static fn (): array => throw new LogicException('boom'));
    $di['mod_service'] = $di->protect(static fn () => throw new LogicException('boom'));
    $service = new Service();
    $service->setDi($di);

    expect($service->action_activate(sitioOrder()))->toBeTrue();
});

test('each event gets a new event id and a retry keeps it', function () use ($ready): void {
    $ids = [];
    $fail = true;
    $http = new MockHttpClient(function (string $m, string $u, array $o) use (&$ids, &$fail): MockResponse {
        $ids[] = $o['normalized_headers']['x-cf-event-id'][0];

        return new MockResponse('{}', ['http_code' => $fail ? 500 : 200]);
    });
    $model = (new ServiceSitioweb())->setClientId(9);
    [$service] = sitioService($ready, $http, $model);

    $service->action_activate(sitioOrder());
    $fail = false;
    $service->send($model);
    $service->action_suspend(sitioOrder());

    expect($ids[0])->toBe($ids[1])->and($ids[2])->not->toBe($ids[0])
        ->and($model->getSyncState())->toBe(ServiceSitioweb::SYNC_SYNCED);
});

test('the payload carries only the minimum', function () use ($ready): void {
    $model = (new ServiceSitioweb())->setClientId(9)->setOrderId(5)->setPlan('Sitio Pro');
    $model->nextEvent('activated', ServiceSitioweb::STATE_ACTIVE);
    [$service] = sitioService($ready, null, $model);

    expect(array_keys($service->payload($model)))->toBe(['event', 'event_id', 'service_id', 'client_id', 'order_id', 'plan', 'state']);
});

test('uninstall keeps a table that holds services', function (): void {
    $di = container();
    $di['dbal'] = Mockery::mock(\Doctrine\DBAL\Connection::class)->shouldReceive('fetchOne')->andReturn(3)->getMock();
    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldNotReceive('exec');
    $di['db'] = $db;
    $service = new Service();
    $service->setDi($di);

    expect($service->uninstall())->toBeTrue();
});

<?php

declare(strict_types=1);

use ClientFence\Mod\Order\Controller\Client;

use function Tests\Helpers\container;

test('a category store link checks the category through the guest API before rendering', function (): void {
    $di = container();
    $di['api_guest'] = Mockery::mock()
        ->shouldReceive('product_category_get')->once()->with(['slug' => 'missing'])
        ->andThrow(new ClientFence\InformationException('Category not found', null, 404))->getMock();
    $app = Mockery::mock(ClientFence\App::class);
    $app->shouldNotReceive('render');
    $controller = new Client();
    $controller->setDi($di);

    expect(fn () => $controller->get_category($app, 'missing'))->toThrow(ClientFence\InformationException::class, 'Category not found');
});

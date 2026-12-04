<?php

declare(strict_types=1);

use ClientFence\Mod\Servicedomain\Controller\Client;
use Symfony\Component\HttpFoundation\RedirectResponse;

use function Tests\Helpers\container;

test('a client theme with the Domains page switched off redirects to Services', function (): void {
    $di = container();
    $di['is_client_logged'] = true;
    $theme = Mockery::mock(ClientFence\Mod\Theme\Model\Theme::class);
    $themes = Mockery::mock(ClientFence\Mod\Theme\Service::class);
    $themes->expects('getCurrentClientAreaTheme')->andReturn($theme);
    $themes->expects('getThemeSettings')->with($theme)->andReturn(['domains_page' => '0']);
    $di['mod_service'] = $di->protect(fn () => $themes);
    $app = Mockery::mock(ClientFence\App::class);
    $app->expects('redirect')->with('/order/service')->andReturn(new RedirectResponse('/order/service'));
    $controller = new Client();
    $controller->setDi($di);

    expect($controller->get_domains($app)->getTargetUrl())->toBe('/order/service');
});

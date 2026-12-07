<?php

declare(strict_types=1);

namespace ClientFence\Mod\Servicedomain\Controller;

use ClientFence\App;
use Symfony\Component\HttpFoundation\RedirectResponse;

class Client implements \ClientFence\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function register(App &$app): void
    {
        $app->get('/domains', 'get_domains', [], static::class);
    }

    public function get_domains(App $app): string|RedirectResponse
    {
        $this->di['is_client_logged'];
        $themes = $this->di['mod_service']('theme');
        $settings = $themes->getThemeSettings($themes->getCurrentClientAreaTheme());
        if (($settings['domains_page'] ?? '1') === '0') {
            return $app->redirect('/order/service');
        }

        return $app->render('mod_servicedomain_index');
    }
}

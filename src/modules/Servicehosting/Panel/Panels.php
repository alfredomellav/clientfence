<?php

declare(strict_types=1);

/**
 * ClientFence: the hosting control panels the Servicehosting module works with, each an optional
 * feature in its settings (Hosting Plans and Servers page). A panel is a FOSSBilling server manager that ClientFence ships (in
 * library/Server/Manager/) and declares here with the features its client pages offer. The
 * client and admin pages ask this class, never a panel directly: with a panel switched off (or
 * the module off) its features are gone and its server manager refuses to act.
 */

namespace ClientFence\Mod\Servicehosting\Panel;

use ClientFence\InformationException;

final class Panels
{
    /**
     * id => label, server manager (file name in library/Server/Manager/), its class, the module
     * setting that switches it on, the features it offers and its options (module settings, off
     * by default, that only count while the panel is on).
     */
    public const PANELS = [
        'enhance' => [
            'label' => 'Enhance',
            'manager' => 'Enhance',
            'class' => 'Server_Manager_Enhance',
            'setting' => 'panel_enhance',
            'features' => ['usage', 'server', 'email', 'dns', 'backups'],
            'options' => ['enhance_global_webmail'],
            // Datandes: text settings; enhance_webmail_url is the address every Webmail button opens (Enhance/Mail.php).
            'texts' => ['enhance_webmail_url'],
        ],
    ];

    public const HOSTING_STATUSES = ['active', 'suspended'];

    /**
     * The panels' setting keys (each panel's switch and its options): Extension\Service::setConfig()
     * keeps them when another form saves mod_servicehosting.
     *
     * @return list<string>
     */
    public static function settingKeys(): array
    {
        $keys = [];
        foreach (self::PANELS as $panel) {
            $keys = [...$keys, $panel['setting'], ...$panel['options'], ...($panel['texts'] ?? [])];
        }

        return $keys;
    }

    /**
     * The panels' settings (Hosting Plans and Servers page), kept in mod_servicehosting.
     *
     * @return array<string, mixed>
     */
    private static function settings(\Pimple\Container $di): array
    {
        return $di['mod_config']('servicehosting');
    }

    public static function on(\Pimple\Container $di, string $panel): bool
    {
        $setting = self::PANELS[$panel]['setting'] ?? null;

        return $setting !== null && (string) (self::settings($di)[$setting] ?? '0') === '1';
    }

    /**
     * Whether one of a panel's options is on (and the panel with it).
     */
    public static function option(\Pimple\Container $di, string $panel, string $setting): bool
    {
        return in_array($setting, self::PANELS[$panel]['options'] ?? [], true) && self::on($di, $panel) && (string) (self::settings($di)[$setting] ?? '0') === '1';
    }

    /** Datandes: one of a panel's text settings, '' when unset (or the panel is off). */
    public static function text(\Pimple\Container $di, string $panel, string $setting): string
    {
        return in_array($setting, self::PANELS[$panel]['texts'] ?? [], true) && self::on($di, $panel) ? trim((string) (self::settings($di)[$setting] ?? '')) : '';
    }

    /** Datandes: a webmail address as saved: https://… (with an optional {email}), else ''. */
    public static function webmailUrl(string $url): string
    {
        $url = trim($url);
        $check = str_replace('{email}', 'x', $url);

        return $url !== '' && str_starts_with(strtolower($url), 'https://') && filter_var($check, FILTER_VALIDATE_URL) !== false ? $url : '';
    }

    public static function anyOn(\Pimple\Container $di): bool
    {
        foreach (array_keys(self::PANELS) as $panel) {
            if (self::on($di, $panel)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The panel a server manager belongs to, or null when it is not one of ours.
     */
    public static function panelOf(object $manager): ?string
    {
        foreach (self::PANELS as $id => $panel) {
            if ($manager instanceof PanelManager && $manager instanceof $panel['class']) {
                return $id;
            }
        }

        return null;
    }

    public static function supports(string $panel, string $feature): bool
    {
        return in_array($feature, self::PANELS[$panel]['features'] ?? [], true);
    }

    /**
     * One of the client's hosting orders with its server manager and account, for a panel feature.
     * The order ID comes from the browser, so it is looked up for that client only; the panel must
     * be on and offer the feature.
     *
     * @return array{order: array, panel: string, manager: PanelManager, account: \Server_Account}
     */
    public static function forClientOrder(\Pimple\Container $di, int $orderId, int $clientId, string $feature): array
    {
        $order = $di['em']->getConnection()->fetchAssociative(
            'SELECT id, client_id, product_id, status, service_id, service_type, title FROM client_order WHERE id = ? AND client_id = ? AND service_type = ?',
            [$orderId, $clientId, 'hosting']
        );
        if ($order === false || !in_array($order['status'], self::HOSTING_STATUSES, true) || empty($order['service_id'])) {
            throw new InformationException('Hosting account not found');
        }

        $found = self::forService($di, (int) $order['service_id'], $feature);
        if (!in_array($feature, self::orderFeatures($di, (int) $order['id'], $found['panel']), true)) {
            throw new InformationException('This hosting account does not offer this feature.');
        }

        return ['order' => $order] + $found;
    }

    /**
     * The client features one hosting order offers: its panel's (none when its server is not on one) and `login`
     * (the control panel sign-in), or MailOnly::FEATURES on a mail-only product. An extension's onServicehostingOrderFeatures listener (params `order_id`, `panel`,
     * `features`) may narrow it with $event->setReturnValue(list); it cannot add one. Staff pages do not ask.
     *
     * @return list<string>
     */
    public static function orderFeatures(\Pimple\Container $di, int $orderId, ?string $panel): array
    {
        // An order off any panel keeps every tab (each says it is unavailable), as before; forService() still refuses.
        $features = [...($panel === null ? array_values(array_unique(array_merge(...array_column(self::PANELS, 'features')))) : self::PANELS[$panel]['features']), 'login'];
        // Datandes: an order of a mail-only product keeps the email feature only (Panel/MailOnly.php), before any extension's say.
        $features = MailOnly::features($di, $orderId, $features);
        $narrowed = $di['events_manager']->fire(['event' => 'onServicehostingOrderFeatures', 'params' => ['order_id' => $orderId, 'panel' => $panel, 'features' => $features]]);

        return is_array($narrowed) ? array_values(array_intersect($features, $narrowed)) : $features;
    }

    /**
     * The panel whose server manager is $manager (a service_hosting_server.manager), or null.
     */
    public static function panelNamed(string $manager): ?string
    {
        foreach (self::PANELS as $id => $panel) {
            if ($panel['manager'] === $manager) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The server manager and account of a hosting service, for a panel feature.
     *
     * @return array{panel: string, manager: PanelManager, account: \Server_Account}
     */
    public static function forService(\Pimple\Container $di, int $serviceId, string $feature): array
    {
        $model = $di['db']->load('ServiceHosting', $serviceId);
        if (!$model instanceof \Model_ServiceHosting || empty($model->id)) {
            throw new InformationException('Hosting account not found');
        }
        [$manager, $account] = $di['mod_service']('servicehosting')->_getAM($model);
        $panel = self::panelOf($manager);
        if ($panel === null || !$manager instanceof PanelManager || !self::on($di, $panel) || !self::supports($panel, $feature)) {
            throw new InformationException('This hosting account does not offer this feature.');
        }

        return ['panel' => $panel, 'manager' => $manager, 'account' => $account];
    }

    /**
     * The client's active and suspended hosting orders (no panel calls): the order title, the
     * domain, the hosting plan's name, when the order renews (null: never), whether the plan allows
     * email accounts (its email accounts limit is not 0) and the order's features (orderFeatures()). On a site that
     * keeps its records apart, that site's orders only (ClientFence\Site::recordScope()).
     *
     * @return list<array{order_id: int, title: string, domain: string, plan: string, status: string, expires_at: ?string, email: bool, features: list<string>}>
     */
    public static function clientAccounts(\Pimple\Container $di, int $clientId): array
    {
        $scope = \ClientFence\Site::scopeSql($di, 'o.site', 'o.client_id');
        $rows = $di['em']->getConnection()->fetchAllAssociative(
            "SELECT o.id, o.title, o.status, o.expires_at, CONCAT(COALESCE(h.sld, ''), COALESCE(h.tld, '')) AS domain, COALESCE(hp.name, '') AS plan, hp.max_pop, COALESCE(s.manager, '') AS manager
             FROM client_order o LEFT JOIN service_hosting h ON h.id = o.service_id
             LEFT JOIN service_hosting_hp hp ON hp.id = h.service_hosting_hp_id
             LEFT JOIN service_hosting_server s ON s.id = h.service_hosting_server_id
             WHERE o.client_id = ? AND o.service_type = 'hosting' AND o.status IN ('active', 'suspended')" . ($scope === null ? '' : ' AND ' . $scope[0]) . '
             ORDER BY o.id',
            [$clientId, ...($scope[1] ?? [])]
        );

        return array_map(static fn (array $r): array => ['order_id' => (int) $r['id'], 'title' => (string) $r['title'], 'domain' => (string) $r['domain'],
            'plan' => (string) $r['plan'], 'status' => (string) $r['status'], 'expires_at' => $r['expires_at'] !== null ? (string) $r['expires_at'] : null,
            'email' => (string) $r['max_pop'] !== '0', 'features' => self::orderFeatures($di, (int) $r['id'], self::panelNamed((string) $r['manager']))], $rows);
    }

    /**
     * The servers of a panel (id, name, hostname), for the admin pages.
     *
     * @return list<array{id: int, name: string, hostname: string}>
     */
    public static function servers(\Pimple\Container $di, string $panel): array
    {
        $manager = self::PANELS[$panel]['manager'] ?? null;
        if ($manager === null) {
            return [];
        }
        $rows = $di['em']->getConnection()->fetchAllAssociative('SELECT id, name, hostname FROM service_hosting_server WHERE manager = ? ORDER BY name', [$manager]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'hostname' => (string) $r['hostname']], $rows);
    }

    /**
     * The server manager of one of a panel's servers.
     */
    public static function serverManager(\Pimple\Container $di, string $panel, int $serverId): PanelManager
    {
        $server = $di['db']->load('ServiceHostingServer', $serverId);
        if (!$server instanceof \Model_ServiceHostingServer || empty($server->id) || $server->manager !== (self::PANELS[$panel]['manager'] ?? '')) {
            throw new InformationException('Server not found');
        }
        $manager = $di['mod_service']('servicehosting')->getServerManager($server);
        if (!$manager instanceof PanelManager) {
            throw new InformationException('Server not found');
        }

        return $manager;
    }
}

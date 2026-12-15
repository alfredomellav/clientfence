<?php

declare(strict_types=1);
/**
 * Copyright 2026 Datandes
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicesitioweb;

use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Servicesitioweb\Entity\ServiceSitioweb;

/**
 * "Managed website" product type. ClientFence bills and runs the order as for any product; this module only tells
 * the site platform (midware) what happens to it.
 *
 * Safety rules of this module:
 *  - Off by default: the extension must be activated AND "enabled" ticked in its settings. While off, events are
 *    kept as pending and nothing leaves the server.
 *  - A failure of the platform (down, slow, wrong answer) never fails an order action, an invoice or a payment:
 *    notify() catches everything, logs it, keeps the event pending and the cron retries it with the same event id.
 *  - It reads and writes only its own table (service_sitioweb) and never touches orders, invoices or payments.
 */
class Service implements \ClientFence\InjectionAwareInterface
{
    public const MAX_ATTEMPTS = 10;

    protected ?\Pimple\Container $di = null;
    private ?\Symfony\Contracts\HttpClient\HttpClientInterface $httpClient = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /** Tests give the mock server's client. */
    public function setHttpClient(\Symfony\Contracts\HttpClient\HttpClientInterface $client): void
    {
        $this->httpClient = $client;
    }

    public function getModulePermissions(): array
    {
        return [
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage websites'),
                'description' => __trans('Allows the staff member to see the site platform sync state of managed websites and retry it.'),
            ],
        ];
    }

    /* ---------- settings ---------- */

    /** @return array{enabled: bool, url: string, secret: string, timeout: int} */
    public function settings(): array
    {
        $c = (array) $this->di['mod_config']('servicesitioweb');

        return [
            'enabled' => !empty($c['enabled']),
            'url' => trim((string) ($c['midware_url'] ?? '')),
            'secret' => (string) ($c['secret'] ?? ''),
            'timeout' => max(1, min(15, (int) ($c['timeout'] ?? 5))),
        ];
    }

    public function isReady(): bool
    {
        $s = $this->settings();

        return $s['enabled'] && $s['secret'] !== '' && Midware::validBaseUrl($s['url']);
    }

    /** Core hook (ServiceTypes "orderable"): the product cannot be bought until the platform is configured and on. */
    public function orderable(): bool
    {
        return $this->isReady();
    }

    public function health(): array
    {
        $unsynced = (int) $this->di['dbal']->fetchOne("SELECT COUNT(*) FROM service_sitioweb WHERE sync_state <> 'synced'");
        if ($unsynced === 0) {
            return [];
        }

        return [[
            'id' => 'unsynced',
            'state' => $this->isReady() ? 'warn' : 'ok',
            'title' => 'Websites waiting for the site platform',
            'detail' => ':n website events were not delivered to the site platform yet.',
            'url' => '/servicesitioweb',
            'params' => [':n' => $unsynced],
        ]];
    }

    /* ---------- install: additive only ---------- */

    /** Creates its own table; never alters or reads another one. Safe to run again. */
    public function install(): bool
    {
        $this->di['db']->exec('
        CREATE TABLE IF NOT EXISTS `service_sitioweb` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `client_id` int(11) NOT NULL,
            `order_id` int(11) DEFAULT NULL,
            `product_id` int(11) DEFAULT NULL,
            `plan` varchar(255) DEFAULT NULL,
            `state` varchar(16) NOT NULL DEFAULT \'pending\',
            `last_event` varchar(32) DEFAULT NULL,
            `event_seq` int(11) NOT NULL DEFAULT 0,
            `sync_state` varchar(16) NOT NULL DEFAULT \'pending\',
            `attempts` int(11) NOT NULL DEFAULT 0,
            `last_error` varchar(500) DEFAULT NULL,
            `last_attempt_at` int(11) DEFAULT NULL,
            `created_at` datetime DEFAULT NULL,
            `updated_at` datetime DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `client_id_idx` (`client_id`),
            KEY `sync_state_idx` (`sync_state`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;');

        return true;
    }

    /**
     * Removes the table only when it holds no rows: a website's history is never dropped by removing the module.
     * With rows, it keeps the table (reinstalling finds it again) and says so in the log.
     */
    public function uninstall(): bool
    {
        $rows = (int) $this->di['dbal']->fetchOne('SELECT COUNT(*) FROM service_sitioweb');
        if ($rows > 0) {
            $this->di['logger']->setChannel('servicesitioweb')->warning('service_sitioweb kept on uninstall: it holds :n services', ['n' => $rows]);

            return true;
        }
        $this->di['db']->exec('DROP TABLE IF EXISTS `service_sitioweb`');

        return true;
    }

    /* ---------- order lifecycle (called by the core) ---------- */

    public function attachOrderConfig(Product $product, array $data): array
    {
        return array_merge(json_decode($product->getConfig() ?? '', true) ?? [], $data);
    }

    public function action_create(\Model_ClientOrder $order): ServiceSitioweb
    {
        $model = new ServiceSitioweb();
        $model->setClientId((int) $order->client_id)->setOrderId((int) $order->id)->setProductId((int) $order->product_id);
        $model->setPlan($this->planOf($order));
        $this->di['em']->persist($model);
        $this->di['em']->flush();

        return $model;
    }

    public function action_activate(\Model_ClientOrder $order): bool
    {
        return $this->dispatch($order, 'activated', ServiceSitioweb::STATE_ACTIVE);
    }

    public function action_renew(\Model_ClientOrder $order): bool
    {
        return true;
    }

    public function action_suspend(\Model_ClientOrder $order): bool
    {
        return $this->dispatch($order, 'suspended', ServiceSitioweb::STATE_SUSPENDED);
    }

    public function action_unsuspend(\Model_ClientOrder $order): bool
    {
        return $this->dispatch($order, 'unsuspended', ServiceSitioweb::STATE_ACTIVE);
    }

    public function action_cancel(\Model_ClientOrder $order): bool
    {
        return $this->dispatch($order, 'canceled', ServiceSitioweb::STATE_CANCELED);
    }

    public function action_uncancel(\Model_ClientOrder $order): bool
    {
        return $this->dispatch($order, 'uncanceled', ServiceSitioweb::STATE_ACTIVE);
    }

    /** The row goes with the order; the platform hears "deleted" once, best effort (it keeps the site's data by its own retention policy). */
    public function action_delete(\Model_ClientOrder $order): void
    {
        $model = $this->findByOrder($order);
        if (!$model instanceof ServiceSitioweb) {
            return;
        }
        try {
            $model->nextEvent('deleted', ServiceSitioweb::STATE_CANCELED);
            $this->di['em']->flush();
            $this->send($model);
        } catch (\Throwable $e) {
            $this->logFailure($e, $model);
        }
        try {
            $this->di['em']->remove($model);
            $this->di['em']->flush();
        } catch (\Throwable $e) {
            $this->logFailure($e, $model);
        }
    }

    /* ---------- the sync ---------- */

    /**
     * Records an event and tries to deliver it. Always returns true: the order action succeeds whatever the platform does.
     */
    private function dispatch(\Model_ClientOrder $order, string $event, string $state): bool
    {
        $model = null;

        try {
            $model = $this->findByOrder($order);
            if (!$model instanceof ServiceSitioweb) {
                return true;
            }
            $model->nextEvent($event, $state);
            $this->di['em']->flush();
            if ($this->isReady()) {
                $this->send($model);
            }
        } catch (\Throwable $e) {
            $this->logFailure($e, $model);
        }

        return true;
    }

    /** One delivery attempt of the model's pending event; stores the result. Never throws. */
    public function send(ServiceSitioweb $model): bool
    {
        $error = null;

        try {
            $this->midware()->sendEvent($model->getEventId(), $this->payload($model));
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $this->logFailure($e, $model);
        }

        try {
            $model->recordAttempt($error, time());
            $this->di['em']->flush();
        } catch (\Throwable $e) {
            $this->logFailure($e, $model);
        }

        return $error === null;
    }

    /** @return array<string, mixed> the minimum the platform needs */
    public function payload(ServiceSitioweb $model): array
    {
        return [
            'event' => $model->getLastEvent(),
            'event_id' => $model->getEventId(),
            'service_id' => $model->getId(),
            'client_id' => $model->getClientId(),
            'order_id' => $model->getOrderId(),
            'plan' => $model->getPlan(),
            'state' => $model->getState(),
        ];
    }

    /** Retries what the platform did not receive, with growing waits (2 minutes, 4, 8 … at most an hour). Returns how many were delivered. */
    public function retryPending(int $now): int
    {
        if (!$this->isReady()) {
            return 0;
        }
        $done = 0;
        foreach ($this->di['em']->getRepository(ServiceSitioweb::class)->findUnsynced(self::MAX_ATTEMPTS) as $model) {
            $wait = min(3600, 60 * 2 ** max(1, $model->getAttempts()));
            if ($model->getAttempts() > 0 && ($model->getLastAttemptAt() ?? 0) + $wait > $now) {
                continue;
            }
            $done += $this->send($model) ? 1 : 0;
        }

        return $done;
    }

    /** Hooked to the cron: never lets a failure reach it. */
    public static function onAfterAdminCronRun(\ClientFence\Event $event): void
    {
        try {
            $di = $event->getDi();
            $service = new self();
            $service->setDi($di);
            $service->retryPending(time());
        } catch (\Throwable $e) {
            error_log('servicesitioweb cron retry: ' . $e::class);
        }
    }

    /* ---------- editor link ---------- */

    /**
     * A one-use link to the site editor for the client's own active website. Throws an InformationException the client may read.
     */
    public function editorUrl(int $orderId, int $clientId): string
    {
        $order = $this->di['db']->findOne('ClientOrder', 'id = ? AND client_id = ?', [$orderId, $clientId]);
        if (!$order instanceof \Model_ClientOrder) {
            throw new \ClientFence\InformationException('Order not found');
        }
        $this->di['mod_service']('order')->assertOrderUsable($order);
        if ($order->status !== \Model_ClientOrder::STATUS_ACTIVE) {
            throw new \ClientFence\InformationException('Order is not activated');
        }
        $model = $this->findByOrder($order);
        if (!$model instanceof ServiceSitioweb || $model->getClientId() !== $clientId) {
            throw new \ClientFence\InformationException('Order not found');
        }
        if (!$this->isReady()) {
            throw new \ClientFence\InformationException('The site editor is not available right now. Please try again later.');
        }

        try {
            return $this->midware()->requestEditorUrl(bin2hex(random_bytes(16)), [
                'service_id' => $model->getId(),
                'client_id' => $clientId,
                'order_id' => $orderId,
                'ttl' => 60,
            ]);
        } catch (\Throwable $e) {
            $this->logFailure($e, $model);

            throw new \ClientFence\InformationException('The site editor is not available right now. Please try again later.');
        }
    }

    public function findByOrder(\Model_ClientOrder $order): ?ServiceSitioweb
    {
        $service = $this->di['mod_service']('order')->getOrderService($order);

        return $service instanceof ServiceSitioweb ? $service : null;
    }

    public function toApiArray(ServiceSitioweb $model): array
    {
        return [
            'id' => $model->getId(),
            'client_id' => $model->getClientId(),
            'order_id' => $model->getOrderId(),
            'plan' => $model->getPlan(),
            'state' => $model->getState(),
            'last_event' => $model->getLastEvent(),
            'sync_state' => $model->getSyncState(),
            'attempts' => $model->getAttempts(),
            'last_error' => $model->getLastError(),
            'created_at' => $model->getCreatedAt()?->format('Y-m-d H:i:s'),
            'updated_at' => $model->getUpdatedAt()?->format('Y-m-d H:i:s'),
        ];
    }

    private function midware(): Midware
    {
        $s = $this->settings();

        return new Midware($this->httpClient ?? $this->di['http_client'], $s['url'], $s['secret'], $s['timeout']);
    }

    private function planOf(\Model_ClientOrder $order): ?string
    {
        try {
            $product = $this->di['mod_service']('product')->findProductById((int) $order->product_id);

            return $product instanceof Product ? mb_substr((string) $product->getTitle(), 0, 255) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Logs the failure without the URL, the secret or the signature (Midware keeps them out of messages). */
    private function logFailure(\Throwable $e, ?ServiceSitioweb $model): void
    {
        try {
            $this->di['logger']->setChannel('servicesitioweb')->error('Site platform call failed', [
                'service_id' => $model?->getId(),
                'error' => $e::class . ': ' . mb_substr($e->getMessage(), 0, 200),
            ]);
        } catch (\Throwable) {
            error_log('servicesitioweb: ' . $e::class);
        }
    }
}

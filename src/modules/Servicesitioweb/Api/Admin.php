<?php

declare(strict_types=1);
/**
 * Copyright 2026 Datandes
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicesitioweb\Api;

use ClientFence\Mod\Servicesitioweb\Entity\ServiceSitioweb;
use ClientFence\Validation\Api\RequiredParams;

class Admin extends \ClientFence\Api\AbstractApi
{
    /** Websites whose last event the platform has not confirmed. */
    public function unsynced(): array
    {
        $this->checkPermissions('servicesitioweb', 'manage');
        $rows = $this->getDi()['em']->getRepository(ServiceSitioweb::class)->findBy(['syncState' => [ServiceSitioweb::SYNC_PENDING, ServiceSitioweb::SYNC_FAILED]], ['id' => 'ASC'], 100);

        return array_map($this->getService()->toApiArray(...), $rows);
    }

    /** Sends the website's pending event again now (same event id: the platform answers it once). */
    #[RequiredParams(['id' => 'Service ID is required'])]
    public function retry(array $data): bool
    {
        $this->checkPermissions('servicesitioweb', 'manage');
        $model = $this->getDi()['em']->getRepository(ServiceSitioweb::class)->find((int) $data['id']);
        if (!$model instanceof ServiceSitioweb) {
            throw new \ClientFence\InformationException('Service not found');
        }

        return $this->getService()->isReady() && $this->getService()->send($model);
    }
}

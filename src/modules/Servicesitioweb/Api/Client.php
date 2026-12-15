<?php

declare(strict_types=1);
/**
 * Copyright 2026 Datandes
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicesitioweb\Api;

use ClientFence\Validation\Api\RequiredParams;

class Client extends \ClientFence\Api\AbstractApi
{
    /**
     * A one-use link (60 seconds) that opens the site editor for the client's own website.
     *
     * @param array $data order_id (required)
     */
    #[RequiredParams(['order_id' => 'Order ID is required'])]
    public function editor_url(array $data): string
    {
        return $this->getService()->editorUrl((int) $data['order_id'], (int) $this->getIdentity()->id);
    }
}

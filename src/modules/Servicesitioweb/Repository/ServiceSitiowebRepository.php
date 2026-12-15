<?php

declare(strict_types=1);
/**
 * Copyright 2026 Datandes
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicesitioweb\Repository;

use ClientFence\Mod\Servicesitioweb\Entity\ServiceSitioweb;
use Doctrine\ORM\EntityRepository;

class ServiceSitiowebRepository extends EntityRepository
{
    /** @return list<ServiceSitioweb> events not yet received by the midware, oldest first */
    public function findUnsynced(int $maxAttempts, int $limit = 20): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.syncState IN (:states)')
            ->andWhere('s.attempts < :max')
            ->setParameter('states', [ServiceSitioweb::SYNC_PENDING, ServiceSitioweb::SYNC_FAILED])
            ->setParameter('max', $maxAttempts)
            ->orderBy('s.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}

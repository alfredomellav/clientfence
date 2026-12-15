<?php

declare(strict_types=1);

use ClientFence\Mod\Servicesitioweb\Entity\ServiceSitioweb;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;

test('maps the service_sitioweb table', function (): void {
    $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFence\\Tests\\DoctrineProxies');
    $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);

    $meta = $em->getClassMetadata(ServiceSitioweb::class);

    expect($meta->getTableName())->toBe('service_sitioweb')
        ->and($meta->getColumnNames())->toContain('client_id', 'order_id', 'sync_state', 'event_seq', 'created_at', 'updated_at');
});

test('a new event resets the delivery state; a failed attempt is recorded', function (): void {
    $s = new ServiceSitioweb();
    $s->nextEvent('activated', ServiceSitioweb::STATE_ACTIVE)->recordAttempt('x', 10);
    expect($s->getSyncState())->toBe('failed')->and($s->getAttempts())->toBe(1);

    $s->nextEvent('suspended', ServiceSitioweb::STATE_SUSPENDED);
    expect($s->getSyncState())->toBe('pending')->and($s->getAttempts())->toBe(0)->and($s->getEventSeq())->toBe(2);

    $s->recordAttempt(null, 11);
    expect($s->getSyncState())->toBe('synced');
});

<?php

declare(strict_types=1);

/**
 * Datandes: amounts in a currency without decimals (CLP) are whole: tax makes whole totals.
 */

use ClientFence\Mod\Invoice\Service;

test('CLP has no decimals, unknown codes keep two', function (): void {
    expect(Service::digits('CLP'))->toBe(0)
        ->and(Service::digits('clp'))->toBe(0)
        ->and(Service::digits('USD'))->toBe(2)
        ->and(Service::digits('EUR'))->toBe(2)
        ->and(Service::digits(''))->toBe(2)
        ->and(Service::digits(null))->toBe(2)
        ->and(Service::digits('XYZ'))->toBe(2);
});

test('tax on whole pesos makes a whole total', function (): void {
    // 150 with 19% included: net 126, tax 24.
    expect(Service::taxOf(126.0, 19, 0, 0))->toBe(24.0)
        // An invoice made before the change (net 126.05) still totals 150.
        ->and(126.05 + Service::taxOf(126.05, 19, 0, 0))->toBe(150.0)
        ->and(Service::taxOf(1000.0, 19, 0, 0))->toBe(190.0)
        ->and(Service::taxOf(0.0, 19, 0, 0))->toBe(0.0)
        ->and(Service::taxOf(100.0, 0, 0, 0))->toBe(0.0);
});

test('two-decimal currencies keep their cents', function (): void {
    expect(Service::taxOf(126.05, 19, 0))->toBe(23.95)
        ->and(Service::taxOf(126.05, 19, 0, 2))->toBe(23.95);
});

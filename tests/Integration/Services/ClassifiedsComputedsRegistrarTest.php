<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\Classifieds\Services\ClassifiedsComputedsRegistrar;
use UAMSWeb\Aether\Classifieds\Support\ClassifiedExpiry;

uses(MockeryPHPUnitIntegration::class);

/**
 * @covers \UAMSWeb\Aether\Classifieds\Services\ClassifiedsComputedsRegistrar
 *
 * @command vendor/bin/pest tests/Integration/Services/ClassifiedsComputedsRegistrarTest.php
 */
it('registers is_expired on classifieds, computed from the stored expiration date', function (): void {
    $captured = [];
    Collection::shouldReceive('computed')->andReturnUsing(
        function (mixed $collection, string $handle, callable $callback) use (&$captured): void {
            $captured[] = [$collection, $handle, $callback];
        }
    );

    app(ClassifiedsComputedsRegistrar::class)->register();

    expect($captured)->toHaveCount(1)
        ->and($captured[0][0])->toBe('classifieds')
        ->and($captured[0][1])->toBe('is_expired');

    $callback = $captured[0][2];

    $lapsed = Mockery::mock(Entry::class);
    $lapsed->shouldReceive('get')->with('expiration_date')->andReturn('2000-01-01');

    $current = Mockery::mock(Entry::class);
    $current->shouldReceive('get')->with('expiration_date')->andReturn('2999-12-31');

    // Each answer agrees with the shared expiry definition and the two differ.
    $expiry = app(ClassifiedExpiry::class);

    expect($callback($lapsed))->toBeTrue()
        ->and($expiry->isExpired('2000-01-01'))->toBeTrue()
        ->and($callback($current))->toBeFalse()
        ->and($expiry->isExpired('2999-12-31'))->toBeFalse();
});

<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Query\Builder;
use UAMSWeb\Aether\Classifieds\Scopes\LiveClassifieds;
use UAMSWeb\Aether\Classifieds\Support\ClassifiedExpiry;

uses(MockeryPHPUnitIntegration::class);

covers(LiveClassifieds::class);

/**
 * The board index keeps a listing through its `expiration_date`: a listing dated today still
 * shows, a listing dated before today does not, and a listing with no date is treated as live.
 *
 * The scope is applied to query doubles, so the constraint it adds is pinned without saving an
 * entry: one group, keeping a listing with no date or with a date on or after today.
 *
 * @command  vendor/bin/pest tests/Integration/Scopes/LiveClassifiedsTest.php
 */
beforeEach(function (): void {
    config(['statamic.system.display_timezone' => 'America/Chicago']);

    // 21:00 in Little Rock on 15 June, already the 16th in UTC.
    Carbon::setTestNow(Carbon::parse('2026-06-16 02:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('keeps a listing with no expiration date, or one dated today or later in the audience timezone', function (): void {
    // The group the scope adds must hold exactly these two alternatives
    $group = Mockery::mock(Builder::class);
    $group->shouldReceive('whereNull')->once()->with('expiration_date')->andReturnSelf();
    $group->shouldReceive('orWhereDate')->once()->with('expiration_date', '>=', '2026-06-15')->andReturnSelf();

    // The query must be given that group, and nothing else
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('where')->once()->with(Mockery::on(function (mixed $constraint) use ($group): bool {
        if (! $constraint instanceof Closure) {
            return false;
        }

        $constraint($group);

        return true;
    }))->andReturnSelf();

    new LiveClassifieds(new ClassifiedExpiry)->apply(mustBe(Builder::class, $query, 'query double'), []);
});

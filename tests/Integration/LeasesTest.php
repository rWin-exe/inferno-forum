<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\System\Leases;
use Time\Duration;

/**
 * Work that runs on one server at a time: one holder per name, until it
 * gives the lease back or the lease runs out.
 */
final class LeasesTest extends IntegrationTestCase
{
    public function testOneHolderAtATimeUntilItGivesBackOrRunsOut(): void
    {
        $leases = $this->app()->container->get(Leases::class);
        $first = $leases->acquire('job', 60);
        self::assertNotNull($first);
        self::assertNull($leases->acquire('job', 60), 'Held by the first.');
        self::assertNotNull($leases->acquire('other', 60), 'Each name on its own.');

        $leases->release('job', 'not-the-token');
        self::assertTrue($leases->isHeld('job'), 'Only the holder gives it back.');
        $leases->release('job', $first);
        self::assertFalse($leases->isHeld('job'));

        $second = $leases->acquire('job', 60);
        self::assertNotNull($second);
        $this->clock->advance(Duration::fromSeconds(60));
        self::assertFalse($leases->isHeld('job'), 'Ran out.');
        $third = $leases->acquire('job', 60);
        self::assertNotNull($third);
        self::assertNotSame($second, $third);
        // The one that ran out cannot give back what is someone else's by now.
        $leases->release('job', $second);
        self::assertTrue($leases->isHeld('job'));
    }
}

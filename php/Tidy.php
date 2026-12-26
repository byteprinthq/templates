<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** The tidying of the hour. It asks nodes and the store outside, so it is done in the queue, one at a time. */
final class Tidy implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    /** The worker of the panel stops everything after 60 seconds. */
    public int $timeout = 55;

    public int $uniqueFor = 600;

    public string $queue = 'standard';

    public function handle(): void
    {
        // What is not reached in this time comes the next hour.
        Clock::tidy(microtime(true) + 30);
    }
}

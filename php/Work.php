<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** One short step of a job; the next one follows by itself. */
final class Work implements ShouldQueue
{
    use Queueable;

    /** A step that runs twice sees by its number that it is not its turn any more. */
    public int $tries = 5;

    public int $timeout = 300;

    public function __construct(private readonly int $which, private readonly int $tick)
    {
        $this->onQueue('standard');
    }

    public function handle(Worker $worker): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        self::turn($this->which, $this->tick, $worker);
    }

    public static function turn(int $which, int $tick, Worker $worker): void
    {
        $lock = Cache::lock("tplx:work:$which", 320);
        if (! $lock->get()) {
            return;
        }
        try {
            $job = Job::query()->find($which);
            if ($job === null || $job->status !== 'running' || $job->tick !== $tick) {
                return;
            }
            $wait = $worker->run($job);
            $job->tick++;
            // Somebody may have pressed "stop" meanwhile: that column is not written over.
            $job->save();
        } finally {
            $lock->release();
        }
        if ($job->status === 'running') {
            self::next($job, $wait);
        }
    }

    public static function next(Job $job, int $seconds): void
    {
        dispatch(new self($job->id, $job->tick))->delay($seconds > 0 ? $seconds : null)->afterCommit();
    }
}

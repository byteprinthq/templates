<?php

declare(strict_types=1);

namespace Templates;

use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

/** The work of one kind of job. Every step can run again without harm: it looks at what is there and does only what is missing. */
abstract class Steps
{
    protected const int NEXT = 0;

    protected const int WAIT = 3;

    /** Seconds after which a step hands over to the next turn. */
    protected const int TURN = 20;

    /** Nobody is thrown out by force: that can damage a world. */
    private const int STOP = 180;

    protected float $until;

    public function __construct(protected Job $job)
    {
        $this->until = microtime(true) + self::TURN;
    }

    /** Asked before every turn: does the person still have the right to go on? */
    abstract public function allowed(): void;

    /** Seconds until the next turn. */
    public function go(): int
    {
        return $this->{$this->job->step}();
    }

    /** Puts everything back as it was. True when that is done, false when it needs another turn. */
    public function undo(): bool
    {
        return true;
    }

    /** The last thing before the job is written down as over. */
    public function over(): void {}

    protected function late(): bool
    {
        return microtime(true) >= $this->until;
    }

    protected function server(): Server
    {
        return $this->job->server() ?? throw new Refused('server_gone');
    }

    protected function forward(): int
    {
        $at = array_search($this->job->step, $this->job->steps, true);
        $next = $this->job->steps[(int) $at + 1] ?? null;
        if ($next === null) {
            $this->finish('done');

            return self::NEXT;
        }
        $this->job->step = $next;
        $this->job->percent = max($this->job->percent, (int) floor(((int) $at + 1) / count($this->job->steps) * 100));

        return self::NEXT;
    }

    /** Within the step that runs. */
    protected function percent(float $part): void
    {
        $at = (int) array_search($this->job->step, $this->job->steps, true);
        $this->job->percent = max($this->job->percent, min(99, (int) floor(($at + max(0, min(1, $part))) / count($this->job->steps) * 100)));
    }

    public function finish(string $status, ?string $note = null, ?string $detail = null): void
    {
        $this->job->status = $status;
        $this->job->note = $note;
        $this->job->detail = $detail === null ? null : mb_substr($detail, 0, 300);
        if ($status !== 'waiting') {
            $this->job->finished_at = now();
        }
        if ($status === 'done') {
            $this->job->percent = 100;
        }
        $this->over();
    }

    /** Something people should read at the end. */
    protected function tell(string $word, int|string $value = 1): void
    {
        $told = $this->job->has('told') ?? [];
        $told[$word] = $value;
        $this->job->remember(['told' => $told]);
    }

    protected function state(): string
    {
        return (string) (json_decode((string) json_encode(Daemon::server($this->server())->details()), true)['state'] ?? 'unknown');
    }

    protected function stop(): int
    {
        $state = $this->state();
        if ($state === 'offline') {
            return $this->forward();
        }
        if ($this->job->has('stopping') === null) {
            Guard::can($this->job->user() ?? throw new Refused('person_gone'), $this->server(), 'power') || throw new Refused('right_power');
            // Written down first: when the answer is lost, it still has to be started again at the end.
            $this->job->remember(['stopping' => time(), 'asked' => 0, 'ran' => true]);
            $this->job->save();
            app(SendsServerPower::class)->send($this->server(), 'stop');
            $this->job->remember(['asked' => time()]);
        } elseif (time() - $this->job->has('stopping') > self::STOP) {
            throw new Refused('not_stopping');
        } elseif (time() - $this->job->has('asked') > 25) {
            app(SendsServerPower::class)->send($this->server(), 'stop');
            $this->job->remember(['asked' => time()]);
        }

        return self::WAIT;
    }

    protected function start(): int
    {
        if (($this->job->has('ran') === true || $this->job->has('run') === true) && $this->state() === 'offline') {
            app(SendsServerPower::class)->send($this->server(), 'start');
        }

        return $this->forward();
    }
}

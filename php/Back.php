<?php

declare(strict_types=1);

namespace Templates;

use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** One press back: files, start settings and planned tasks of before the template was put on. */
final class Back extends Steps
{
    public const array STEPS = ['stop', 'files', 'set', 'start'];

    private ?Job $put = null;

    private function put(): Job
    {
        return $this->put ??= Job::query()->where('kept', true)->where('server_id', $this->job->server_id)->find($this->job->has('put')) ?? throw new Refused('no_way_back');
    }

    public function allowed(): void
    {
        $user = $this->job->user() ?? throw new Refused('person_gone');
        $undone = $this->job->has('undone') === true;
        try {
            Guard::let($user, $this->server(), 'put', ...($undone ? [] : self::needs($this->put())));
            $undone || self::may($this->put(), $this->server(), $user);
        } catch (Refused $no) {
            // The files may be back by now; then that is said.
            throw $this->job->step === 'set' ? new Refused('back_half', status: 403) : $no;
        }
        throw_if($this->server()->status !== null || $this->server()->transfer !== null, Refused::class, 'server_busy');
        if ($this->job->step === 'stop') {
            throw_if(Near::atWork($this->server(), true), Refused::class, 'server_busy');
            self::sameGame($this->put(), $this->server());
        }
    }

    /** The files of one game are never brought back onto another. Changed back, it can be taken back again. */
    public static function sameGame(Job $put, Server $server): void
    {
        $was = $put->has('egg');
        $was === null || $was === $server->egg_id || throw new Refused('egg_changed');
    }

    /** @return list<string> */
    public static function needs(Job $put): array
    {
        return [...($put->has('start') === true ? ['set'] : []), ...(array_filter((array) ($put->has('made') ?? [])) !== [] ? ['unplan'] : [])];
    }

    /**
     * Taking back gives nobody what they may not do by hand. A locked variable or the image that the putting on changed, and that this person
     * may not change, stops all of it: somebody who may has to press.
     */
    public static function may(Job $put, Server $server, User $user): void
    {
        $locked = self::held($put, $server, $user)['locked'];
        $locked === [] || throw new Refused('back_locked', implode(', ', array_filter($locked)), 403);
    }

    /**
     * What differs from before and cannot go back by this person's hand.
     *
     * @return array{locked: list<string>, variables: int, image: bool} "locked": names of what the putting on changed (empty for a hidden one);
     *                                                                   the others were changed by somebody since, or are not allowed any more, and stay
     */
    public static function held(Job $put, Server $server, User $user): array
    {
        $held = ['locked' => [], 'variables' => 0, 'image' => false];
        if (($before = $put->secrets()['before'] ?? null) === null) {
            return $held;
        }
        $now = Make::environment($server);
        foreach ($user->root_admin ? [] : $server->egg->variables as $variable) {
            /** @var EggVariable $variable */
            $name = $variable->env_variable;
            if (($variable->user_editable && $variable->user_viewable) || ! isset($before['environment'][$name]) || $before['environment'][$name] === ($now[$name] ?? null)) {
                continue;
            }
            if (($before['after']['environment'][$name] ?? $now[$name] ?? null) === ($now[$name] ?? null)) {
                $held['locked'][] = $variable->user_viewable ? $variable->name : '';
            } else {
                $held['variables']++;
            }
        }
        if ($before['image'] !== $server->image) {
            if (! in_array($before['image'], array_values((array) $server->egg->docker_images), true)) {
                $held['image'] = true;
            } elseif (! Guard::can($user, $server, 'image')) {
                if (($before['after']['image'] ?? $server->image) === $server->image) {
                    $held['locked'][] = 'Docker image';
                } else {
                    $held['image'] = true;
                }
            }
        }

        return $held;
    }

    protected function files(): int
    {
        if ($this->state() !== 'offline') {
            $this->job->remember(['stopping' => null]);
            $this->job->step = 'stop';

            return self::NEXT;
        }
        $put = $this->put();
        Put::restore($put, Put::FOLDER.'/'.$put->id, Put::places($put), fn (): bool => $this->late());
        $put->save();

        return $put->has('restoring') === null ? $this->forward() : self::NEXT;
    }

    protected function set(): int
    {
        if ($this->job->has('undone') !== true) {
            $put = $this->put();
            // With the rights of the one who asks now.
            $put->user_id = $this->job->user_id;
            $held = self::held($put, $this->server(), $this->job->user() ?? throw new Refused('person_gone'));
            $held['variables'] === 0 || $this->tell('locked_kept', $held['variables']);
            $held['image'] && $this->tell('image_kept');
            Put::unset($put, $this->server(), false);
            // Written down before the way back is thrown away, so that a break in between does not look for it again.
            $this->job->remember(['undone' => true]);
            $this->job->save();
        }
        $put = Job::query()->where('kept', true)->where('server_id', $this->job->server_id)->find($this->job->has('put'));
        if ($put !== null && ! Clock::forget($put)) {
            $tries = (int) ($this->job->has('tidying') ?? 0) + 1;
            $this->job->remember(['tidying' => $tries]);
            if ($tries < 20) {
                return self::WAIT * 3;
            }
            // Everything is back. The empty folder goes with the next hour in which the node answers.
            $put->forceFill(['status' => 'cancelled', 'finished_at' => now()->subYear()])->save();
        }
        Activity::event('server:templates.back')->subject($this->server())->log();

        return $this->forward();
    }
}

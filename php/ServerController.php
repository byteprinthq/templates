<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Servers\VariableValidatorService;

/** One server: a template of it, and templates onto it. */
final class ServerController
{
    public function page(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'view');
        $fit = Template::listed(Template::for($user)->whereJsonContains('eggs', $server->egg_id))->orderBy('name')->get();
        $kept = Job::query()->where('server_id', $server->id)->where('kept', true)->where('status', '!=', 'cancelled')->orderByDesc('id')->first();

        return new JsonResponse([
            'egg' => ['id' => $server->egg_id, 'name' => $server->egg->name],
            'templates' => $fit->map(fn (Template $one): array => $one->shown($user))->all(),
            // Those of the person this server could give a new version to.
            'mine' => Template::query()->where('user_id', $user->id)->orderBy('name')->get()->map(fn (Template $one): array => ['id' => $one->id, 'name' => $one->name, 'fits' => in_array($server->egg_id, $one->eggs, true)])->all(),
            'can' => [
                'make' => Guard::can($user, $server, 'make') && Guard::may($user, 'make') && Allowed::limit($server, 'make', true),
                'put' => Guard::can($user, $server, 'put') && Allowed::limit($server, 'put', true),
                'start' => Guard::can($user, $server, 'start'), 'tasks' => Guard::can($user, $server, 'tasks'), 'set' => Guard::can($user, $server, 'set'), 'plan' => Guard::can($user, $server, 'plan'),
                'databases' => Guard::can($user, $server, 'databases'), 'power' => Guard::can($user, $server, 'power'),
            ],
            'house' => Guard::may($user, 'make'),
            'room' => Template::room($user),
            'kept' => $kept === null ? null : ['id' => $kept->id, 'template' => $kept->has('title'), 'at' => $kept->finished_at?->getTimestamp(), 'until' => $kept->finished_at?->addDays(max(1, (int) Options::get('days')))->getTimestamp(), 'half' => $kept->status !== 'done', 'databases' => count((array) $kept->has('database_ids')),
                'why' => $why = self::whyNot($kept, $server, $user), 'can' => $why === null],
            ...$this->doing($server, $user),
        ]);
    }

    /** Why this person cannot take it back, in a sentence that says who can; null when they can. */
    private static function whyNot(Job $put, Server $server, User $user): ?string
    {
        try {
            Guard::let($user, $server, 'put', ...Back::needs($put));
            Back::may($put, $server, $user);
            Back::sameGame($put, $server);
        } catch (Refused $no) {
            return $no->getMessage();
        }

        return null;
    }

    public function now(Request $request, Server $server): JsonResponse
    {
        Guard::let($request->user(), $server, 'view');

        return new JsonResponse($this->doing($server, $request->user()));
    }

    /** @return array<string, mixed> */
    private function doing(Server $server, User $user): array
    {
        $job = Job::runningOn($server);
        $last = $job ?? Job::query()->where('server_id', $server->id)->whereIn('kind', ['make', 'put', 'back', 'new'])->where('finished_at', '>', now()->subMinutes(30))->orderByDesc('finished_at')->first();
        $look = Job::query()->where('server_id', $server->id)->where('user_id', $user->id)->where('kind', 'look')->where('status', 'waiting')->orderByDesc('id')->first();

        return ['job' => $last === null ? null : ['title' => $last->has('title')] + $last->shown() + ['mine' => $last->user_id === $user->id], 'look' => $look?->id];
    }

    /** One thing at a time on a server, also when two press at the same moment. */
    private function alone(Server $server, \Closure $do, bool $writing = false): Job
    {
        return Cache::lock("tplx:server:$server->id", 20)->block(5, function () use ($server, $do, $writing): Job {
            throw_if($server->fresh()?->status !== null || $server->transfer !== null, Refused::class, 'server_busy');
            throw_if(Job::runningOn($server) !== null, Refused::class, 'busy');
            throw_if(Near::atWork($server, $writing), Refused::class, 'server_busy');

            return $do();
        });
    }

    private function open(Server $server, string $what): void
    {
        throw_unless(Allowed::open($server) && Allowed::limit($server, $what, true), Refused::class, 'closed', null, 403);
    }

    /** Looks through the files. What it finds is for the person who asked, for some hours. */
    public function look(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'make');
        Guard::house($user, 'make');
        $this->open($server, 'make');
        $job = $this->alone($server, function () use ($server, $user): Job {
            foreach (Job::query()->where('server_id', $server->id)->where('user_id', $user->id)->where('kind', 'look')->where('status', 'waiting')->get() as $old) {
                Bring::forget($old);
            }

            return Job::begin('look', Look::STEPS, ['user_id' => $user->id, 'server_id' => $server->id, 'data' => ['egg' => $server->egg_id]]);
        });

        return new JsonResponse($job->shown(), 202);
    }

    private function mine(Request $request, Server $server, int $id): Job
    {
        return Job::query()->where('kind', 'look')->where('server_id', $server->id)->where('user_id', $request->user()->id)->find($id) ?? throw new Refused('look_gone', status: 404);
    }

    /** Everything that would go in, and everything that stays out. Never the value of a secret. */
    public function draft(Request $request, Server $server, int $job): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'make');
        $look = $this->mine($request, $server, $job);
        if ($look->status !== 'waiting') {
            return new JsonResponse(['job' => $look->shown()]);
        }
        $draft = Look::draft($look);
        $start = null;
        if (Guard::can($user, $server, 'start')) {
            $values = Make::environment($server);
            $ports = Look::ports($server);
            $start = [
                'image' => $server->image, 'command' => $server->startup !== $server->egg->startup,
                'variables' => $server->egg->variables->map(function (EggVariable $one) use ($values, $ports): array {
                    $value = $values[$one->env_variable] ?? '';
                    $secret = $one->user_viewable && $value !== '' && array_any(Secrets::find('start.env', "$one->env_variable=$value"), fn (array $find): bool => $find['kind'] === 'secret');
                    $port = $one->user_viewable && preg_match('/port/i', $one->env_variable) === 1 && isset($ports[(int) $value]);

                    return ['env' => $one->env_variable, 'name' => $one->name, 'hidden' => ! $one->user_viewable, 'secret' => $secret, 'port' => $port, 'value' => $secret || ! $one->user_viewable ? null : $value];
                })->values()->all(),
            ];
        }

        return new JsonResponse([
            'job' => $look->shown(), 'files' => $draft['files'], 'shut' => $draft['shut'], 'finds' => array_values($draft['finds']), 'unread' => $draft['unread'], 'program' => $draft['program'] ?? false,
            'in' => Sorts::IN, 'never' => Sorts::NEVER, 'most' => ['files' => (int) Options::get('files'), 'bytes' => (int) Options::get('largest_mb') * 1024 * 1024, 'room' => Template::room($user)],
            'start' => $start,
            'tasks' => Guard::can($user, $server, 'tasks') ? $server->schedules()->withCount('tasks')->orderBy('id')->get()->map(fn (Schedule $one): array => ['id' => $one->id, 'name' => $one->name, 'active' => $one->is_active, 'steps' => $one->tasks_count,
                'when' => "$one->cron_minute $one->cron_hour $one->cron_day_of_month $one->cron_month $one->cron_day_of_week"])->all() : null,
            'databases' => $server->databases()->count(),
            'game_version' => rescue(fn (): ?string => GameVersion::of($server, new Files($server), Make::environment($server)), null, false),
        ]);
    }

    public function make(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'make');
        Guard::house($user, 'make');
        $this->open($server, 'make');
        $wish = $request->validate([
            'look' => ['required', 'integer'], 'press' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'template' => ['nullable', 'integer'], 'name' => ['required_without:template', 'nullable', 'string', 'max:80'], 'note' => ['nullable', 'string', 'max:500'], 'version_note' => ['nullable', 'string', 'max:200'],
            'kinds' => ['present', 'array'], 'kinds.*' => ['boolean'], 'paths' => ['present', 'array', 'max:5000'], 'paths.*' => ['boolean'],
            'start' => ['required', 'boolean'], 'tasks' => ['present', 'array', 'max:100'], 'tasks.*' => ['integer'],
            'modes' => ['present', 'array', 'max:2000'], 'modes.*' => [Rule::in(['ask', 'random', 'empty', 'keep'])], 'released' => ['present', 'array', 'max:2000'], 'released.*' => ['string', 'max:20'],
        ]);
        if (($before = Job::query()->where('batch', "make-$wish[press]")->first()) !== null) {
            return new JsonResponse($before->user_id === $user->id ? $before->shown() : [], 202);
        }
        $wish['start'] && Guard::let($user, $server, 'start');
        $wish['tasks'] === [] || Guard::let($user, $server, 'tasks');
        $look = $this->mine($request, $server, $wish['look']);
        throw_if($look->status !== 'waiting', Refused::class, 'look_gone');
        $draft = Look::draft($look);
        $kinds = array_map(boolval(...), $wish['kinds']);
        $paths = array_map(boolval(...), $wish['paths']);
        $chosen = array_filter($draft['files'], fn (array $one): bool => Sorts::taken($one[0], $one[2], $kinds, $paths));
        $bytes = array_sum(array_column($chosen, 1));
        throw_if($chosen === [] && ! $wish['start'] && $wish['tasks'] === [], Refused::class, 'nothing');
        throw_if(count($chosen) > (int) Options::get('files'), Refused::class, 'many', (string) Options::get('files'));
        throw_if($bytes > (int) Options::get('largest_mb') * 1024 * 1024, Refused::class, 'large', (string) Options::get('largest_mb'));
        throw_if(Template::room($user) === 0, Refused::class, 'space');

        $job = $this->alone($server, fn (): Job => DB::transaction(function () use ($wish, $user, $server, $look, $kinds, $paths, $draft): Job {
            // What was looked at belongs to another game.
            $look->has('egg') === null || $look->has('egg') === $server->egg_id || throw new Refused('look_gone');
            $new = ! isset($wish['template']);
            if ($new) {
                Template::fits($user);
                $template = Template::query()->create(['user_id' => $user->id, 'name' => Bring::text($wish['name'] ?? '', 80) ?: $server->name, 'note' => Bring::text($wish['note'] ?? '', 500), 'eggs' => [$server->egg_id]]);
            } else {
                $template = Template::own($user, (int) $wish['template']);
                in_array($server->egg_id, $template->eggs, true) || throw new Refused('egg', $server->egg->name);
                $template = Template::query()->lockForUpdate()->findOrFail($template->id);
            }
            $version = $template->versions()->create(['number' => (int) $template->versions()->max('number') + 1, 'note' => Bring::text($wish['version_note'] ?? '', 200), 'status' => 'making', 'folder' => Make::newFolder(), 'store' => Store::now()->kind(), 'facts' => []]);
            $job = new Job(['kind' => 'make']);
            $job->keep(['salt' => $look->secrets()['salt'] ?? bin2hex(random_bytes(16))]);

            return Job::begin('make', Make::STEPS, ['user_id' => $user->id, 'server_id' => $server->id, 'template_id' => $template->id, 'version_id' => $version->id, 'batch' => "make-$wish[press]", 'secret' => $job->secret,
                'data' => ['egg' => $server->egg_id, 'look' => $look->id, 'title' => $template->name, 'new' => $new, 'kinds' => $kinds, 'paths' => $paths, 'start' => $wish['start'] ?: null, 'tasks' => $wish['tasks'], 'modes' => $wish['modes'], 'released' => $wish['released'], 'seen' => array_keys($draft['finds'])]]);
        }));

        return new JsonResponse($job->shown(), 202);
    }

    /** What putting it on would do to this server. Changes nothing. */
    public function check(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'put');
        $this->open($server, 'put');
        $version = $this->version($request, $server);
        $facts = $version->facts;
        $files = new Files($server);
        $folders = [];
        $list = Parts::files($version);
        $new = $over = $bytes = 0;
        $written = $blocked = [];
        $until = microtime(true) + 25;
        $early = false;
        foreach ($list as $one) {
            if (microtime(true) > $until) {
                $early = true;
                break;
            }
            // From the top down: a file or a link where the template has a folder would be in the way.
            $parts = explode('/', $one[0]);
            $at = '';
            $there = null;
            foreach ($parts as $deep => $name) {
                $folders[$at] ??= $files->in($at, true);
                $there = $folders[$at][$name] ?? null;
                $at = ltrim("$at/$name", '/');
                $last = $deep === count($parts) - 1;
                if ($there === null) {
                    break;
                }
                if ($there['link'] || ($last ? $there['folder'] : ! $there['folder'])) {
                    $blocked[$at] = true;
                    break;
                }
            }
            $bytes += $one[1];
            if ($there === null) {
                $new++;
            } else {
                $over++;
                count($written) < 200 && $written[] = $one[0];
            }
        }
        $beside = $early ? [] : Put::beside($files, array_column($list, 0));
        $now = Make::environment($server);
        $variables = [];
        $editable = $server->egg->variables->keyBy('env_variable');
        foreach ($facts['start']['variables'] ?? [] as $one) {
            $variable = $editable[$one['env']] ?? null;
            if ($variable === null || ! isset($one['value'])) {
                continue;
            }
            $holes = Holes::in((string) $one['value']);
            if ($holes === [] && $one['value'] === ($now[$one['env']] ?? '')) {
                continue;
            }
            $closed = ! $user->root_admin && ! ($variable->user_editable && $variable->user_viewable);
            $see = $user->root_admin || $variable->user_viewable;
            $secret = array_any($holes, fn (string $id): bool => $id[0] !== 'p');
            $variables[] = ['env' => $one['env'], 'name' => $variable->name, 'closed' => $closed, 'from' => $see && ! $secret ? ($now[$one['env']] ?? '') : null, 'to' => $secret || ! $see ? null : Holes::fill((string) $one['value'], ['port0' => (string) $server->allocation?->port])];
        }
        $have = $server->allocations()->count();
        $limit = (int) $server->database_limit;
        $here = rescue(fn (): ?string => GameVersion::of($server, $files, $now), null, false);
        $foreign = $version->template()->foreign || $version->template()->user_id !== $user->id;

        return new JsonResponse([
            'version' => $version->shown(), 'files' => ['new' => $new, 'over' => $over, 'bytes' => $bytes, 'written' => $written, 'early' => $early], 'blocked' => array_slice(array_keys($blocked), 0, 20), 'beside' => $beside,
            'variables' => $variables, 'image' => ($facts['start']['image'] ?? $server->image) !== $server->image && in_array($facts['start']['image'], array_values((array) $server->egg->docker_images), true) && Guard::can($user, $server, 'image') ? $facts['start']['image'] : null,
            'command' => ($facts['start']['command'] ?? null) !== null, 'tasks' => $facts['tasks'] ?? [], 'may_tasks' => Guard::plans($user, $server, $facts['tasks'] ?? []),
            'questions' => Values::questions($version), 'random' => count(array_filter($facts['holes'] ?? [], fn (array $one): bool => ($one['mode'] ?? '') === 'random')),
            'ports' => ['needs' => 1 + (int) ($facts['ports'] ?? 0), 'has' => $have],
            'databases' => ['needs' => (int) ($facts['databases'] ?? 0), 'free' => max(0, $limit - $server->databases()->count()), 'can' => Guard::can($user, $server, 'databases')],
            'game' => ['template' => $facts['game_version'] ?? null, 'server' => $here, 'compare' => GameVersion::compare($facts['game_version'] ?? null, $here)],
            'running' => rescue(fn (): bool => (json_decode((string) json_encode(\Pterodactyl\Facades\Daemon::server($server)->details()), true)['state'] ?? '') !== 'offline', false, false),
            'contains' => $facts['contains'] ?? [], 'foreign' => $foreign, 'scanner' => $foreign && Near::program($server, 'scan') !== null,
            'disk' => $server->disk, 'days' => max(1, (int) Options::get('days')),
        ]);
    }

    private function version(Request $request, Server $server): Version
    {
        $template = Template::open($request->user(), $request->integer('template'));
        $version = $request->filled('version') ? $template->versions()->where('status', 'ready')->find($request->integer('version')) : $template->newest();
        $version ?? throw new Refused('template', status: 404);
        in_array($server->egg_id, $template->eggs, true) || throw new Refused('egg', $server->egg->name);

        return $version;
    }

    public function put(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'put');
        $this->open($server, 'put');
        $wish = $request->validate([
            'template' => ['required', 'integer'], 'version' => ['required', 'integer'], 'press' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'files' => ['required', 'boolean'], 'start' => ['required', 'boolean'], 'tasks' => ['required', 'boolean'], 'databases' => ['required', 'boolean'], 'aside' => ['required', 'boolean'], 'stop' => ['required', 'boolean'], 'run' => ['required', 'boolean'],
            'values' => ['present', 'array', 'max:600'],
        ]);
        if (($before = Job::query()->where('batch', "put-$wish[press]")->first()) !== null) {
            return new JsonResponse($before->user_id === $user->id ? $before->shown() : [], 202);
        }
        $version = $this->version($request, $server);
        $facts = $version->facts;
        $wish['start'] = $wish['start'] && is_array($facts['start'] ?? null);
        $wish['tasks'] = $wish['tasks'] && ($facts['tasks'] ?? []) !== [];
        $wish['databases'] = $wish['databases'] && ($facts['databases'] ?? 0) > 0;
        throw_unless($wish['files'] || $wish['start'] || $wish['tasks'], Refused::class, 'nothing');
        Guard::let($user, $server, ...[...($wish['start'] ? ['set'] : []), ...($wish['tasks'] ? ['plan'] : []), ...($wish['databases'] ? ['databases'] : []), ...($wish['stop'] || $wish['run'] ? ['power'] : [])]);
        ! $wish['tasks'] || Guard::plans($user, $server, $facts['tasks']) || throw new Refused('right_plan', status: 403);
        $ports = array_keys(Look::ports($server));
        $job = $this->alone($server, function () use ($wish, $user, $server, $version, $facts, $ports): Job {
            if ($wish['databases']) {
                throw_if($server->databases()->count() + $facts['databases'] > (int) $server->database_limit, Refused::class, 'no_databases', (string) $facts['databases']);
            }
            if ($wish['files'] && ! $wish['stop']) {
                $state = json_decode((string) json_encode(\Pterodactyl\Facades\Daemon::server($server)->details()), true)['state'] ?? '';
                throw_if($state !== 'offline', Refused::class, 'running');
            }
            $values = Values::start($version, $wish['values'], $ports, $server->name);
            if ($wish['start']) {
                self::valid($server, $user, $facts['start']['variables'], $values);
            }
            $steps = array_values(array_filter(Put::STEPS, fn (string $step): bool => match ($step) {
                'databases' => $wish['databases'], 'send', 'fill', 'stop', 'swap' => $wish['files'] && $version->files > 0, 'scan' => $wish['files'] && $version->files > 0, default => true,
            }));
            $job = new Job(['kind' => 'put']);
            $job->keep(['values' => $values]);

            return Job::begin('put', $steps, ['user_id' => $user->id, 'server_id' => $server->id, 'template_id' => $version->template_id, 'version_id' => $version->id, 'batch' => "put-$wish[press]", 'secret' => $job->secret,
                'data' => array_filter(['title' => $version->template()->said($user->language)['name'], 'number' => $version->number, 'start' => $wish['start'], 'tasks' => $wish['tasks'], 'databases' => $wish['databases'], 'aside' => $wish['aside'], 'run' => $wish['run'], 'egg' => $server->egg_id])]);
        }, writing: true);

        return new JsonResponse($job->shown(), 202);
    }

    /** What the panel would refuse later is refused now, before anything is touched. @param list<array<string, mixed>> $variables @param array<string, string> $values */
    private static function valid(Server $server, User $user, array $variables, array $values): void
    {
        $now = Make::environment($server);
        $new = array_intersect_key(Values::environment(array_filter($variables, fn (array $one): bool => isset($one['value']) && ! array_any(Holes::in((string) $one['value']), fn (string $id): bool => str_starts_with($id, 'db'))), $values), $now) + $now;
        app(VariableValidatorService::class)->validate($server->egg, $new, $user->root_admin ? User::USER_LEVEL_ADMIN : User::USER_LEVEL_USER);
    }

    public function back(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'put');
        $job = $this->alone($server, function () use ($user, $server): Job {
            $put = Job::query()->where('server_id', $server->id)->where('kept', true)->where('status', '!=', 'cancelled')->orderByDesc('id')->first() ?? throw new Refused('no_way_back');
            Guard::let($user, $server, ...Back::needs($put));
            Back::may($put, $server, $user);
            Back::sameGame($put, $server);

            return Job::begin('back', Back::STEPS, ['user_id' => $user->id, 'server_id' => $server->id, 'data' => ['put' => $put->id, 'title' => $put->has('title')]]);
        }, writing: true);

        return new JsonResponse($job->shown(), 202);
    }

    public function cancel(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Guard::let($user, $server, 'view');
        $job = Job::runningOn($server) ?? throw new Refused('over');
        // One's own, or with the right for it.
        $job->user_id === $user->id || Guard::let($user, $server, in_array($job->kind, ['look', 'make'], true) ? 'make' : 'put');
        $job->cancellable() || throw new Refused('too_late');
        Job::query()->whereKey($job->id)->update(['cancel' => true]);

        return new JsonResponse($job->refresh()->shown());
    }
}

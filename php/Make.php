<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\User;

/** Makes a version of a template out of a server that was looked through. Only what the person saw goes in, and every text is searched once more. */
final class Make extends Steps
{
    public const array STEPS = ['read', 'pack'];

    public function allowed(): void
    {
        $user = $this->job->user() ?? throw new Refused('person_gone');
        Guard::let($user, $this->server(), 'make', ...($this->job->has('start') ? ['start'] : []), ...(($this->job->has('tasks') ?? []) !== [] ? ['tasks'] : []));
        Guard::house($user, 'make');
        // Somebody else began to move files, or another game came: what is read now would be a mix.
        throw_if(Near::atWork($this->server(), false), Refused::class, 'server_busy');
        $this->job->has('egg') === null || $this->job->has('egg') === $this->server()->egg_id || throw new Refused('look_gone');
        throw_if($this->server()->status !== null || $this->server()->transfer !== null, Refused::class, 'server_busy');
        throw_unless(Allowed::open($this->server()) && Allowed::limit($this->server(), 'make', true), Refused::class, 'closed');
        Template::own($user, (int) $this->job->template_id);
    }

    /** Is a file taken, by what the person chose? @param array<string, mixed> $wish */
    public static function takes(array $wish, string $path, string $kind): bool
    {
        return Sorts::taken($path, $kind, (array) ($wish['kinds'] ?? []), (array) ($wish['paths'] ?? []));
    }

    /** Collects the values that must not be in any file, whichever one they were found in. */
    protected function read(): int
    {
        $secrets = $this->job->secrets();
        $known = $secrets['known'] ?? $this->fromPanel($secrets['salt']);
        $files = new Files($this->server());
        $list = $this->files();
        $at = (int) ($this->job->has('at') ?? 0);
        $ports = Look::ports($this->server());
        $databases = Look::databases($this->server());
        for (; $at < count($list) && ! $this->late(); $at++) {
            [$path, $size, $kind] = $list[$at];
            if (! self::takes($this->job->data, $path, $kind) || ! Look::readable($path, $size)) {
                continue;
            }
            try {
                $text = $files->text($path, Secrets::LARGEST + 1000);
                foreach (Secrets::isText($text) ? Secrets::find($path, $text, $ports) : [] as $find) {
                    if ($find['kind'] !== 'secret') {
                        continue;
                    }
                    [$id, $what] = Look::name($find, $path, $secrets['salt'], $ports, $databases);
                    $known[$find['value']] = ['id' => $id, 'kind' => $what, 'key' => ($known[$find['value']]['key'] ?? '') ?: $find['key'], 'sure' => $find['sure'] || ($known[$find['value']]['sure'] ?? false)] + ($known[$find['value']] ?? []);
                }
            } catch (Refused) {
                // It cannot be looked through. When it is packed, it is left out.
            } catch (DaemonConnectionException $problem) {
                if (Files::away($problem)) {
                    throw $problem;
                }
            }
        }
        $this->job->keep(['known' => $known] + $secrets);
        $this->percent(count($list) === 0 ? 1 : $at / count($list));
        $this->job->remember(['at' => $at]);
        if ($at < count($list)) {
            return self::NEXT;
        }
        $this->job->remember(['at' => null]);

        return $this->forward();
    }

    protected function pack(): int
    {
        $version = Version::query()->findOrFail($this->job->version_id);
        $secrets = $this->job->secrets();
        $all = (array) $secrets['known'];
        $released = (array) ($this->job->has('released') ?? []);
        // Something that is a secret somewhere stays one everywhere, whatever was ticked.
        $free = array_filter($all, fn (array $one): bool => ! $one['sure'] && in_array($one['id'], $released, true));
        $known = array_filter(array_diff_key($all, $free), fn (array $one, string|int $value): bool => $one['kind'] === 'database' || ($one['hidden'] ?? false) || Secrets::telling((string) $value), ARRAY_FILTER_USE_BOTH);
        $words = array_map(fn (array $one): string => (string) $one['key'], $known);
        $files = new Files($this->server());
        $list = $this->files();
        $at = (int) ($this->job->has('at') ?? 0);
        $ports = Look::ports($this->server());
        $databases = Look::databases($this->server());
        $desk = Store::desk($this->job->id);
        $user = $this->job->user();
        $room = $user === null ? 0 : (Template::room($user) ?? PHP_INT_MAX);
        $parts = new Parts($desk, Store::at($version->store), $version->folder, $this->job->has('mark'), min($room, (int) Options::get('largest_mb') * 1024 * 1024));
        $holes = (array) ($this->job->has('holes') ?? []);
        $lost = (array) ($this->job->has('lost') ?? []);
        $contains = (array) ($this->job->has('contains') ?? []);
        $clean = $this->cleaner($secrets['salt'], $free, $ports, $databases, $words, $holes);

        for (; $at < count($list) && ! $this->late(); $at++) {
            [$path, $size, $kind, $run] = $list[$at];
            if (! self::takes($this->job->data, $path, $kind)) {
                continue;
            }
            $here = "$desk/file";
            try {
                $file = fopen($here, 'wb') ?: throw new Refused('disk');
                $much = 0;
                $files->pour($path, function (string $bytes) use ($file, &$much): void {
                    $much += strlen($bytes);
                    fwrite($file, $bytes) === strlen($bytes) || throw new Refused('disk');
                });
                fclose($file);
            } catch (DaemonConnectionException $problem) {
                if (Files::away($problem) || ($again = (int) ($this->job->has('again') ?? 0)) < 2 && $files->facts($path) !== null) {
                    $this->job->remember(['at' => $at, 'mark' => $parts->rest(), 'holes' => $holes, 'lost' => $lost, 'contains' => $contains]);
                    throw $problem;
                }
                $lost[] = [$path, 'gone'];

                continue;
            }
            $why = null;
            $text = null;
            if ($much <= Secrets::LARGEST) {
                $text = (string) file_get_contents($here);
                if (Secrets::isText($text)) {
                    try {
                        $text = $clean($path, $text);
                    } catch (Refused) {
                        $why = 'unclear';
                    }
                } else {
                    // Some programs of Windows write their settings in wide letters.
                    $wide = preg_match('/^(?:\xff\xfe|\xfe\xff)/', $text) === 1 ? (string) mb_convert_encoding($text, 'UTF-8', 'UTF-16') : null;
                    if (Secrets::inside($text, array_keys($known)) || ($wide !== null && array_any(Secrets::find($path, $wide), fn (array $find): bool => $find['kind'] === 'secret'))) {
                        $why = 'secret';
                    }
                    $text = null;
                }
            } elseif (self::holds($here, array_keys($known))) {
                $why = 'secret';
            }
            if ($why !== null) {
                $lost[] = [$path, $why];

                continue;
            }
            $text === null ? $parts->add($path, $here, $run === 1, false, $kind) : $parts->add($path, $text, $run === 1, str_contains($text, '{{tplx:'), $kind, true);
            if (($what = Sorts::runs($path)) !== null) {
                $contains[$what] = ($contains[$what] ?? 0) + 1;
            }
        }
        @unlink("$desk/file");
        $this->percent(count($list) === 0 ? 1 : $at / count($list));
        $done = $at >= count($list);
        $end = $done ? $parts->finish() : null;
        $this->job->remember(['at' => $at, 'mark' => $done ? null : $parts->rest(), 'holes' => $holes, 'lost' => $lost, 'contains' => $contains]);
        if (! $done) {
            return self::NEXT;
        }
        $facts = $this->facts($clean, $holes, $lost, $contains);
        $version->forceFill($end + ['facts' => $facts, 'status' => 'ready'])->save();
        $template = $version->template();
        if (! in_array($this->server()->egg_id, $template->eggs, true)) {
            $template->update(['eggs' => [...$template->eggs, $this->server()->egg_id]]);
        }
        $this->tell('files', $end['files']);
        count($lost) === 0 || $this->tell('lost', count($lost));
        Activity::event('server:templates.make')->subject($this->server())->property(['name' => $template->name, 'files' => $end['files']])->log();
        $this->finish('done');

        return self::NEXT;
    }

    /**
     * Something in, the same without secrets out. Every hole it makes is written down in $holes.
     *
     * @return \Closure(string, string): string
     */
    private function cleaner(string $salt, array $free, array $ports, array $databases, array $words, array &$holes): \Closure
    {
        $modes = (array) ($this->job->has('modes') ?? []);
        $seen = (array) ($this->job->has('seen') ?? []);

        return function (string $path, string $text) use ($salt, $free, $ports, $databases, $words, &$holes, $modes, $seen): string {
            // Marks of ours that stood there before would be filled with somebody's values.
            $text = str_replace('{{tplx:', '{{ tplx:', $text);
            $finds = Look::once(Secrets::both($path, $text, $ports, $words));

            return Secrets::change($text, $finds, function (array $find) use ($path, $salt, $free, $ports, $databases, &$holes, $modes, $seen): ?string {
                if (isset($free[$find['value']]) && ! $find['sure']) {
                    return null;
                }
                [$id, $kind] = Look::name($find, $path, $salt, $ports, $databases);
                $mode = $modes[$id] ?? null;
                if ($kind === 'field' && $mode !== 'ask') {
                    return null;
                }
                $holes[$id] ??= match ($kind) {
                    'port' => ['id' => $id, 'kind' => $kind, 'port' => $ports[(int) $find['value']], 'key' => $find['key'], 'places' => []],
                    'database' => ['id' => $id, 'kind' => $kind, 'database' => (int) substr($id, 2), 'part' => (string) preg_replace('/^db\d+/', '', $id), 'key' => $find['key'], 'places' => []],
                    'field' => ['id' => $id, 'kind' => $kind, 'mode' => 'ask', 'key' => $find['key'], 'default' => mb_substr($find['value'], 0, 2000), 'places' => []],
                    default => ['id' => $id, 'kind' => $kind, 'mode' => in_array($mode, ['ask', 'random', 'empty'], true) ? $mode : Look::mode($kind, $find['key']), 'key' => $find['key'], 'places' => [], ...(in_array($id, $seen, true) ? [] : ['late' => true]), 'side' => true],
                };
                // What only stands beside a password, a host or a login, may be the same on many servers.
                if ($find['sure']) {
                    unset($holes[$id]['side']);
                }
                if (count($holes[$id]['places']) < 12 && ! in_array($path, $holes[$id]['places'], true)) {
                    $holes[$id]['places'][] = $path;
                }

                return Holes::mark($id, $kind === 'port' ? 'n' : $find['as']);
            });
        };
    }

    /** Bytes of any length, looked through in pieces that lap over each other. @param list<string|int> $known */
    private static function holds(string $file, array $known): bool
    {
        $known = array_map(strval(...), $known);
        $open = fopen($file, 'rb') ?: throw new Refused('disk');
        $tail = '';
        try {
            while (! feof($open)) {
                $bytes = $tail.fread($open, 4_194_304);
                if (Secrets::inside($bytes, $known)) {
                    return true;
                }
                $tail = substr($bytes, -8192);
            }
        } finally {
            fclose($open);
        }

        return false;
    }

    /** Everything of a template that is no file. @param array<string, mixed> $holes @return array<string, mixed> */
    private function facts(\Closure $clean, array &$holes, array $lost, array $contains): array
    {
        $server = $this->server();
        $egg = $server->egg;
        $environment = self::environment($server);
        $variables = [];
        foreach ($this->job->has('start') ? $egg->variables : [] as $variable) {
            /** @var EggVariable $variable */
            $value = $environment[$variable->env_variable] ?? '';
            $one = ['env' => $variable->env_variable, 'name' => $variable->name];
            if (! $variable->user_viewable) {
                $variables[] = $one + ['hidden' => true];

                continue;
            }
            $ports = Look::ports($server);
            if (preg_match('/port/i', $variable->env_variable) === 1 && preg_match('/^\d+$/D', $value) === 1 && isset($ports[(int) $value])) {
                $id = 'port'.$ports[(int) $value];
                $holes[$id] ??= ['id' => $id, 'kind' => 'port', 'port' => $ports[(int) $value], 'key' => $variable->env_variable, 'places' => []];
                $variables[] = $one + ['value' => Holes::mark($id, 'n')];

                continue;
            }
            // Read like a line of an .env file, so that names and shapes count as in every file.
            $line = $variable->env_variable.'='.$value;
            $variables[] = $one + ['value' => $value === '' ? '' : (string) preg_replace('/:[dscyex]\}\}/', ':p}}', substr($clean('start.env', $line), strlen($variable->env_variable) + 1))];
        }
        $command = $server->startup !== $egg->startup && $this->job->has('start') ? $clean('start.txt', $server->startup) : null;
        $wanted = (array) ($this->job->has('tasks') ?? []);
        $tasks = [];
        foreach ($wanted === [] ? [] : $server->schedules()->whereIn('id', $wanted)->with('tasks')->get() as $schedule) {
            $tasks[] = [
                'name' => $clean('task.txt', $schedule->name), 'minute' => $schedule->cron_minute, 'hour' => $schedule->cron_hour, 'day_of_month' => $schedule->cron_day_of_month, 'month' => $schedule->cron_month, 'day_of_week' => $schedule->cron_day_of_week,
                'is_active' => $schedule->is_active, 'only_when_online' => $schedule->only_when_online,
                'tasks' => $schedule->tasks->sortBy('sequence_id')->values()->map(fn ($task): array => ['action' => $task->action, 'payload' => $clean('task.cfg', (string) $task->payload), 'time_offset' => $task->time_offset, 'continue_on_failure' => (bool) $task->continue_on_failure])->all(),
            ];
        }
        $draft = Look::draft(Job::query()->findOrNew($this->job->has('look')));
        $left = [];
        foreach ([...$draft['files'], ...array_map(fn (array $one): array => [$one[0], $one[1], $one[2]], $draft['shut'])] as [$path, $size, $kind]) {
            if (! self::takes($this->job->data, $path, $kind)) {
                $left[$kind] = ['files' => ($left[$kind]['files'] ?? 0) + 1, 'size' => ($left[$kind]['size'] ?? 0) + (int) $size];
            }
        }

        return [
            'format' => 1,
            'game_version' => GameVersion::of($server, new Files($server), $environment),
            'egg' => ['uuid' => $egg->uuid, 'name' => $egg->name, 'author' => (string) $egg->author],
            'start' => $this->job->has('start') ? ['image' => $server->image, 'command' => $command, 'variables' => $variables] : null,
            'limits' => ['memory' => $server->memory, 'disk' => $server->disk, 'cpu' => $server->cpu, 'swap' => $server->swap, 'io' => $server->io, 'databases' => (int) $server->database_limit, 'backups' => $server->backup_limit, 'ports' => $server->allocations()->count()],
            // How many further ports and databases are written in there.
            'ports' => max([0, ...array_column(array_filter($holes, fn (array $one): bool => $one['kind'] === 'port'), 'port')]),
            'databases' => max([0, ...array_map(fn (array $one): int => $one['database'] + 1, array_filter($holes, fn (array $one): bool => $one['kind'] === 'database'))]),
            'tasks' => $tasks,
            'holes' => array_values($holes),
            'left' => $left,
            'lost' => array_slice($lost, 0, 200),
            'contains' => $contains,
        ];
    }

    /** @return array<string, string> */
    public static function environment(Server $server): array
    {
        $own = ServerVariable::query()->where('server_id', $server->id)->pluck('variable_value', 'variable_id');

        return EggVariable::query()->where('egg_id', $server->egg_id)->get()->mapWithKeys(fn (EggVariable $one): array => [$one->env_variable => (string) ($own[$one->id] ?? $one->default_value)])->all();
    }

    /** What the panel itself knows as secret. @return array<string, array{id: string, kind: string, key: string, sure: bool}> */
    private function fromPanel(string $salt): array
    {
        $server = $this->server();
        $known = [];
        foreach (Look::databases($server) as $value => $of) {
            $known[$value] = ['id' => $of['id'], 'kind' => 'database', 'key' => $of['key'], 'sure' => true];
        }
        foreach (Secrets::find('start.env', implode("\n", array_map(fn (string $name, string $value): string => "$name=$value", array_keys($all = self::environment($server)), $all))) as $find) {
            if ($find['kind'] === 'secret') {
                $known[$find['value']] ??= ['id' => Look::name($find, '', $salt, [], [])[0], 'kind' => 'secret', 'key' => $find['key'], 'sure' => $find['sure']];
            }
        }

        foreach (self::unseen($server) as $value => $key) {
            $known[$value] = ['sure' => true, 'hidden' => true] + ($known[$value] ?? ['id' => Look::name(['kind' => 'secret', 'value' => (string) $value], '', $salt, [], [])[0], 'kind' => 'secret', 'key' => $key]);
        }

        return $known;
    }

    /**
     * Values of variables that people at this server may not see. They go into no file of a template, wherever they were written to.
     *
     * @return array<string, string> value => name of the variable
     */
    public static function unseen(Server $server): array
    {
        $now = self::environment($server);
        $all = [];
        foreach (EggVariable::query()->where('egg_id', $server->egg_id)->where('user_viewable', false)->get() as $variable) {
            $value = $now[$variable->env_variable] ?? '';
            // What the egg itself says is only hidden when it looks like something drawn: "server.jar" stands everywhere.
            if (strlen($value) >= 5 && ! Secrets::nothing($value) && ($value !== (string) $variable->default_value || preg_match('~^(?=.*\d)(?=.*[A-Za-z])[^\s./]{12,}$~D', $value) === 1)) {
                $all[$value] = $variable->env_variable;
            }
        }

        return $all;
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: int}> */
    private function files(): array
    {
        $look = Job::query()->find($this->job->has('look')) ?? throw new Refused('look_gone');
        $draft = Look::draft($look);
        throw_if($draft['files'] === [] && $draft['todo'] !== [], Refused::class, 'look_gone');

        return $draft['files'];
    }

    public function undo(): bool
    {
        DB::transaction(function (): void {
            $version = Version::query()->where('status', 'making')->find($this->job->version_id);
            if ($version !== null) {
                $template = $version->template();
                $version->erase();
                // The first one of a template that never came to be.
                if ($this->job->has('new') === true && ! $template->versions()->exists()) {
                    $template->erase();
                }
            }
        });

        return true;
    }

    public function over(): void
    {
        $this->job->secret = null;
        $this->job->remember(['holes' => null, 'mark' => null, 'paths' => null]);
        Store::clearDesk($this->job->id);
        if ($this->job->status === 'done') {
            $look = Job::query()->find($this->job->has('look'));
            $look === null || Bring::forget($look);
        }
    }

    public static function newFolder(): string
    {
        return bin2hex(random_bytes(16));
    }
}

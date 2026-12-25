<?php

declare(strict_types=1);

namespace Templates;

use GuzzleHttp\Psr7\AppendStream;
use GuzzleHttp\Psr7\Utils;
use Pterodactyl\Contracts\Databases\DeletesDatabases;
use Pterodactyl\Contracts\Databases\DeploysServerDatabases;
use Pterodactyl\Contracts\Schedules\CreatesSchedules;
use Pterodactyl\Contracts\Schedules\CreatesScheduleTasks;
use Pterodactyl\Contracts\Schedules\DeletesSchedules;
use Pterodactyl\Contracts\Servers\UpdatesServerDockerImage;
use Pterodactyl\Contracts\Servers\UpdatesServerStartup;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;

/** Puts a template on a server. The server is off only while files are moved; until then a break leaves everything as it was, and after it, too. */
class Put extends Steps
{
    /** Ours in the folder of a server. */
    public const string FOLDER = '.templates';

    public const array STEPS = ['databases', 'send', 'fill', 'scan', 'stop', 'swap', 'set', 'start'];

    /** So long a node may unpack one part. */
    private const int UNPACK = 1200;

    /** Folders whose programs all start by themselves: an older one beside a newer one of the same kind would break the server. */
    private const string BESIDE = '~^(?:plugins|mods|oxide/plugins|carbon/plugins|BepInEx/plugins|ServerPlugins|Mods)$~D';

    public function allowed(): void
    {
        $user = $this->job->user() ?? throw new Refused('person_gone');
        $wish = $this->job->data;
        // Another game since the press: what was chosen is not for it.
        in_array($this->job->step, ['databases', 'send', 'fill', 'scan', 'stop'], true) && ! in_array($this->server()->egg_id, $this->job->version()->template()->eggs, true)
            && throw new Refused('egg', $this->server()->egg->name);
        Guard::let($user, $this->server(), 'put', ...(($wish['start'] ?? false) ? ['set'] : []), ...(($wish['tasks'] ?? false) ? ['plan'] : []), ...(($wish['databases'] ?? false) ? ['databases'] : []));
        throw_unless(Allowed::open($this->server()) && Allowed::limit($this->server(), 'put', true), Refused::class, 'closed');
        // Somebody may have taken the template away from this person meanwhile.
        $this->job->version()->template()->usableBy($user) || throw new Refused('template');
        ($wish['tasks'] ?? false) === false || Guard::plans($user, $this->server(), $this->job->version()->facts['tasks'] ?? []) || throw new Refused('right_plan', status: 403);
        $this->free();
        // Only until the first file moves: breaking off in the middle of the other one's work would mix the two.
        throw_if(in_array($this->job->step, ['databases', 'send', 'fill', 'scan', 'stop'], true) && Near::atWork($this->server(), true), Refused::class, 'server_busy');
    }

    protected function free(): void
    {
        $server = $this->server();
        throw_if($server->status !== null || $server->transfer !== null, Refused::class, 'server_busy');
    }

    protected function home(): string
    {
        return self::FOLDER.'/'.$this->job->id;
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: int, 4: int, 5: string, 6: int}> without what this server does not take */
    private function list(): array
    {
        $gone = array_flip((array) ($this->job->has('hidden') ?? []));

        return array_values(array_filter(Parts::files($this->job->version()), fn (array $one): bool => ! isset($gone[$one[0]])));
    }

    /** New, empty databases, so that no two servers ever share one. */
    protected function databases(): int
    {
        $many = (int) ($this->job->version()->facts['databases'] ?? 0);
        if ($many > 0 && $this->job->has('databases') === true) {
            $ids = [];
            for ($n = 0; $n < $many; $n++) {
                // Named after this job, so that a step that runs twice finds the one it made.
                $name = "tpl{$this->job->id}_".($n + 1);
                $database = Database::query()->where('server_id', $this->job->server_id)->where('database', "s{$this->job->server_id}_$name")->first();
                $ids[] = ($database ?? app(DeploysServerDatabases::class)->deploy($this->server(), ['database' => $name, 'remote' => '%']))->id;
                $this->job->remember(['database_ids' => $ids]);
                $this->job->save();
            }
            $secrets = $this->job->secrets();
            $this->job->keep(['values' => Values::databases($ids) + ($secrets['values'] ?? [])] + $secrets);
            $this->tell('databases', $many);
        }

        return $this->forward();
    }

    /** Part by part: brought to the server and unpacked in a folder of ours. */
    protected function send(): int
    {
        $version = $this->job->version();
        $files = new Files($this->server());
        $sent = (int) ($this->job->has('sent') ?? 0);
        $into = $this->home().'/new';
        if (($since = $this->job->has('unpacking')) !== null) {
            $last = null;
            foreach (Parts::files($version) as $one) {
                $last = $one[6] === $sent + 1 ? $one : $last;
            }
            $there = $last === null ? null : $files->facts("$into/$last[0]");
            if (($there['size'] ?? -1) !== ($last[1] ?? 0)) {
                throw_if(time() - $since > self::UNPACK, Refused::class, 'unpack');

                return self::WAIT * 3;
            }
            $sent++;
            $this->job->remember(['sent' => $sent, 'unpacking' => null]);
        }
        while ($sent < $version->parts && ! $this->late()) {
            if ($sent === 0) {
                $files->folder($into);
            }
            $archive = $this->home().'/part.tar.gz';
            Store::at($version->store)->with($version->folder, ($sent + 1).'.tar.gz', function (string $part) use ($files, $archive): void {
                $files->send($archive, new AppendStream([Utils::streamFor(Utils::tryFopen($part, 'rb')), Utils::streamFor((string) gzencode(str_repeat("\0", 1024)))]), 240);
            });
            if (! $files->unpack($archive, $into, 40)) {
                $this->job->remember(['unpacking' => time()]);

                return self::WAIT;
            }
            $sent++;
            $this->job->remember(['sent' => $sent]);
            $this->job->save();
        }
        $this->percent($version->parts === 0 ? 1 : $sent / $version->parts);
        if ($sent < $version->parts) {
            return self::NEXT;
        }
        rescue(fn () => $files->remove($this->home().'/part.tar.gz'), report: false);
        // Is everything there? What the egg hides, the node has passed over.
        $folders = [];
        $hidden = [];
        foreach (Parts::files($version) as $one) {
            $folder = Files::parent($one[0]);
            $folders[$folder] ??= $files->in(rtrim("$into/$folder", '/'));
            $there = $folders[$folder][basename($one[0])] ?? null;
            if ($there === null) {
                $hidden[] = $one[0];
            } elseif ($there['size'] !== $one[1]) {
                throw new Refused('unpack', $one[0]);
            }
        }
        throw_if($hidden !== [] && count($hidden) === $version->files, Refused::class, 'unpack', $hidden[0] ?? null);
        if ($hidden !== []) {
            $this->job->remember(['hidden' => $hidden]);
            $this->tell('hidden', count($hidden));
        }

        return $this->forward();
    }

    /** What belongs to this one server goes into the files, while they still wait. */
    protected function fill(): int
    {
        $files = new Files($this->server());
        $values = $this->job->secrets()['values'] ?? [];
        $list = array_values(array_filter($this->list(), fn (array $one): bool => $one[4] === 1));
        $at = (int) ($this->job->has('filled') ?? 0);
        for (; $at < count($list) && ! $this->late(); $at++) {
            $path = $this->home().'/new/'.$list[$at][0];
            $text = $files->text($path, Secrets::LARGEST * 2);
            if (Holes::in($text) !== []) {
                $files->write($path, Holes::fill($text, $values));
            }
        }
        $this->percent($list === [] ? 1 : $at / count($list));
        $this->job->remember(['filled' => $at]);
        if ($at < count($list)) {
            return self::NEXT;
        }

        return $this->forward();
    }

    /** What somebody else made is looked at by the program on the node, before anything of it can run. */
    protected function scan(): int
    {
        $template = $this->job->version()->template();
        if (! $template->foreign && ($template->user_id === $this->job->user_id || $template->all)) {
            return $this->forward();
        }
        $program = Near::program($this->server(), 'scan');
        if ($program === null) {
            $this->tell('unscanned');

            return $this->forward();
        }
        if (($id = $this->job->has('scan')) === null) {
            try {
                $this->job->remember(['scan' => $program->scan($this->home().'/new'), 'scan_since' => time()]);
            } catch (\Node\Trouble $trouble) {
                if (in_array($trouble->reason, ['busy', 'updating', 'silent'], true) && time() - ($this->job->has('scan_wait') ?? time()) < 600) {
                    $this->job->remember(['scan_wait' => $this->job->has('scan_wait') ?? time()]);

                    return self::WAIT * 5;
                }
                // Not being able to look is not the same as having found nothing.
                $this->tell('unscanned');

                return $this->forward();
            }

            return self::WAIT;
        }
        $state = $program->job($id);
        if (in_array($state['status'], ['waiting', 'running'], true)) {
            throw_if(time() - $this->job->has('scan_since') > 3600, Refused::class, 'scan');

            return self::WAIT;
        }
        if ($state['status'] !== 'done') {
            $this->tell('unscanned');

            return $this->forward();
        }
        $found = $state['result']['found'] ?? [];
        foreach ($found as $one) {
            if ($one['sure'] ?? false) {
                throw new Refused('harmful', preg_replace('~^.*?/new/~', '', (string) $one['path']));
            }
        }
        $found === [] ? $this->tell('scanned') : $this->tell('odd', count($found));

        return $this->forward();
    }

    protected function swap(): int
    {
        // Nobody may have started it since.
        if ($this->state() !== 'offline') {
            $this->job->remember(['stopping' => null]);
            $this->job->step = 'stop';

            return self::NEXT;
        }
        $files = new Files($this->server());
        $swap = new Swap($files, $this->home());
        $paths = array_column($this->list(), 0);
        if ($this->job->has('places') === null) {
            // The template may be gone when somebody wants to go back.
            $this->job->remember(['places' => base64_encode((string) gzencode((string) json_encode($paths, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)))]);
            $this->job->save();
        }
        if ($this->job->has('aside') === true && $this->job->has('beside') === null) {
            $this->job->remember(['beside' => self::beside($files, $paths)]);
            $this->job->save();
        }
        if ($this->job->has('swapped') === null) {
            if (($beside = $this->job->has('beside') ?? []) !== []) {
                $swap->aside($beside);
                $this->tell('beside', count($beside));
            }
            $this->job->remember(['swapped' => 0]);
        }
        $at = (int) $this->job->has('swapped');
        while ($at < count($paths) && ! $this->late()) {
            // Written down first: the way back begins behind the ones that may have been moved.
            $this->job->remember(['swapped' => $at, 'swapping' => min(count($paths), $at + Swap::SOME)]);
            $this->job->save();
            $swap->forth(array_slice($paths, $at, Swap::SOME));
            $at = min(count($paths), $at + Swap::SOME);
        }
        $this->job->remember(['swapped' => $at]);
        $this->percent($paths === [] ? 1 : $at / count($paths));

        return $at < count($paths) ? self::NEXT : $this->forward();
    }

    /** @param list<string> $paths @return list<string> programs beside those of the template that are not in it */
    public static function beside(Files $files, array $paths): array
    {
        $mine = array_flip($paths);
        $all = [];
        foreach (array_unique(array_map(Files::parent(...), $paths)) as $folder) {
            if (preg_match(self::BESIDE, $folder) !== 1) {
                continue;
            }
            foreach ($files->in($folder) as $name => $one) {
                if (! $one['folder'] && ! isset($mine["$folder/$name"]) && preg_match('/\.(?:jar|dll|cs|phar)$/i', (string) $name) === 1) {
                    $all[] = "$folder/$name";
                }
            }
        }

        return array_slice($all, 0, 1000);
    }

    protected function set(): int
    {
        $server = $this->server();
        $user = $this->job->user() ?? throw new Refused('person_gone');
        $facts = $this->job->version()->facts;
        $secrets = $this->job->secrets();
        $values = $secrets['values'] ?? [];
        if ($this->job->has('start') === true && is_array($facts['start'] ?? null)) {
            $now = Make::environment($server);
            if (! isset($secrets['before'])) {
                $this->job->keep($secrets = ['before' => ['environment' => $now, 'image' => $server->image]] + $secrets);
                $this->job->save();
            }
            self::settings($server, $user, array_intersect_key(Values::environment($facts['start']['variables'], $values), $now) + $now, (string) $facts['start']['image']);
            // What it is now: taking it back returns what this changed, as long as nobody changed it again.
            $server->refresh();
            $this->job->keep($secrets = ['before' => $secrets['before'] + ['after' => ['environment' => Make::environment($server), 'image' => $server->image]]] + $secrets);
        }
        if ($this->job->has('tasks') === true) {
            $this->tasks($server, $facts['tasks'] ?? [], $values);
        }
        $files = new Files($server);
        if ($files->facts($this->home().'/new') !== null) {
            $files->remove($this->home().'/new');
        }

        return $this->forward();
    }

    /** Through the panel's own ways, as far as this person may. Nobody is the panel itself, which puts back what was. @param array<string, string> $environment */
    public static function settings(Server $server, ?User $user, array $environment, ?string $image): void
    {
        $all = $user === null || $user->root_admin;
        $level = $all ? User::USER_LEVEL_ADMIN : User::USER_LEVEL_USER;
        app(UpdatesServerStartup::class)->update($server, ['environment' => $environment, ...($all ? ['skip_scripts' => $server->skip_scripts] : [])], $level);
        if ($image !== null && $image !== $server->image && in_array($image, array_values((array) $server->egg->docker_images), true) && ($user === null || Guard::can($user, $server, 'image'))) {
            app(UpdatesServerDockerImage::class)->update($server->refresh(), $image);
        }
    }

    /** @param list<array<string, mixed>> $tasks @param array<string, string> $values */
    private function tasks(Server $server, array $tasks, array $values): void
    {
        $made = (array) ($this->job->has('made') ?? []);
        foreach ($tasks as $n => $one) {
            if (isset($made[$n])) {
                continue;
            }
            $cron = array_intersect_key($one, array_flip(['minute', 'hour', 'day_of_month', 'month', 'day_of_week']));
            $name = Holes::fill((string) $one['name'], $values);
            // The same task twice would do everything twice.
            if ($server->schedules()->where('name', $name)->where(array_combine(array_map(fn (string $key): string => "cron_$key", array_keys($cron)), array_values($cron)))->exists()) {
                $made[$n] = 0;

                continue;
            }
            // Off until it is whole.
            $schedule = app(CreatesSchedules::class)->create($server, ['name' => $name, 'is_active' => false, 'only_when_online' => (bool) $one['only_when_online']] + $cron);
            $made[$n] = $schedule->id;
            $this->job->remember(['made' => $made]);
            $this->job->save();
            foreach ($one['tasks'] as $task) {
                if ($task['action'] === Task::ACTION_BACKUP && $server->backup_limit === 0) {
                    $this->tell('no_backups');

                    continue;
                }
                app(CreatesScheduleTasks::class)->create($schedule, ['payload' => Holes::fill((string) $task['payload'], $values)] + $task);
            }
            if ($one['is_active'] && $schedule->tasks()->exists()) {
                $schedule->update(['is_active' => true]);
            }
        }
        $this->job->remember(['made' => $made]);
        ($new = count(array_filter($made))) === 0 || $this->tell('tasks', $new);
    }

    public function undo(): bool
    {
        $server = $this->job->server();
        if ($server === null) {
            return true;
        }
        self::restore($this->job, $this->home(), self::places($this->job), fn (): bool => $this->late());
        if ($this->job->has('restoring') !== null) {
            return false;
        }
        self::unset($this->job, $server, true);
        $files = new Files($server);
        if (isset($files->in(self::FOLDER)[(string) $this->job->id])) {
            $files->remove($this->home());
        }
        if ($this->job->has('ran') === true && $this->state() === 'offline') {
            app(\Pterodactyl\Contracts\Servers\SendsServerPower::class)->send($server, 'start');
        }

        return true;
    }

    /** @return list<string> */
    public static function places(Job $job): array
    {
        return $job->has('places') === null ? [] : (array) json_decode((string) gzdecode((string) base64_decode((string) $job->has('places'))), true);
    }

    /** The files of before stand in their places again. Goes on where it stopped: "restoring" is there until it is through. @param list<string> $paths */
    public static function restore(Job $job, string $home, array $paths, \Closure $late): void
    {
        if ($job->has('swapped') === null && $job->has('beside') === null) {
            return;
        }
        $swap = new Swap(new Files($job->server()), $home);
        $at = (int) ($job->has('restoring') ?? ($job->has('swapping') ?? 0));
        while ($at > 0 && ! $late()) {
            $from = max(0, $at - Swap::SOME);
            $swap->back(array_slice($paths, $from, $at - $from));
            $at = $from;
        }
        $job->remember(['restoring' => $at]);
        if ($at > 0) {
            return;
        }
        foreach (array_chunk((array) ($job->has('beside') ?? []), Swap::SOME) as $some) {
            $swap->return($some);
        }
        $job->remember(['restoring' => null, 'swapped' => null, 'swapping' => null, 'beside' => null]);
    }

    /** Start settings and planned tasks as they were. Databases only go when nobody can have used them. */
    public static function unset(Job $job, Server $server, bool $databases): void
    {
        $before = $job->secrets()['before'] ?? null;
        // Something that broke off is taken back whatever its person may do by now.
        $user = $databases ? null : $job->user();
        if ($before !== null) {
            $now = Make::environment($server);
            self::settings($server, $user, array_intersect_key($before['environment'], $now) + $now, $before['image']);
        }
        foreach (Schedule::query()->where('server_id', $server->id)->whereIn('id', array_filter((array) ($job->has('made') ?? [])))->get() as $schedule) {
            app(DeletesSchedules::class)->delete($schedule);
        }
        if ($databases) {
            foreach (Database::query()->where('server_id', $server->id)->whereIn('id', (array) ($job->has('database_ids') ?? []))->get() as $database) {
                app(DeletesDatabases::class)->delete($database);
            }
        }
        $job->remember(['made' => null]);
    }

    public function over(): void
    {
        $done = $this->job->status === 'done';
        $before = rescue(fn (): ?array => $this->job->secrets()['before'] ?? null, null, false);
        $this->job->secret = null;
        $this->job->kept = $done || $this->job->note === 'half';
        if ($this->job->kept && $before !== null) {
            $this->job->keep(['before' => $before]);
        }
        if ($done) {
            // Only the last one can be taken back: an older one would bring files from before that.
            foreach (Job::query()->where('server_id', $this->job->server_id)->where('kept', true)->where('id', '!=', $this->job->id)->get() as $older) {
                Clock::forget($older);
            }
            Activity::event('server:templates.put')->subject($this->server())->property('name', $this->job->version()->template()->name)->log();
        }
    }
}

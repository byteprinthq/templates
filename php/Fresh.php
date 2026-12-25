<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\DatabaseHost;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/** Makes a new server out of a template: made and installed by the panel, then the files, the start and the tasks. */
final class Fresh extends Put
{
    public const array STEPS = ['create', 'install', 'databases', 'send', 'fill', 'scan', 'stop', 'swap', 'set', 'start'];

    private const int INSTALL = 2 * 3600;

    /** The job whose server is being made at this moment. The panel's own transaction writes the server into it. */
    public static ?int $making = null;

    public function allowed(): void
    {
        $user = $this->job->user();
        $user?->root_admin || throw new Refused('admin', status: 403);
        $this->job->version();
        in_array($this->job->step, ['create', 'install'], true) || $this->free();
    }

    protected function create(): int
    {
        if ($this->job->server_id !== null) {
            return $this->known() ? $this->forward() : self::WAIT;
        }
        // One after the other: two at the same moment would both see the last free port.
        $lock = Cache::lock('tplx:creating', 60);
        if (! $lock->get()) {
            return self::WAIT;
        }
        try {
            $plan = self::plan($this->job);
            self::$making = $this->job->id;
            $server = app(CreatesServers::class)->create($plan);
        } finally {
            self::$making = null;
            $lock->release();
        }
        $this->job->server_id = $server->id;
        $this->values($server);

        return $this->forward();
    }

    /** Ports are known now, so everything that is drawn or asked for is, too. */
    private function values(Server $server): void
    {
        $secrets = $this->job->secrets();
        if (! isset($secrets['values'])) {
            $this->job->keep(['values' => Values::start($this->job->version(), (array) ($secrets['given'] ?? []), array_keys(Look::ports($server)), (string) $this->job->has('name'), $this->job->row + 1)] + $secrets);
        }
    }

    /** An earlier turn was cut off after the panel had written the server down. Does its node know it? */
    private function known(): bool
    {
        $server = $this->job->server();
        if ($server === null) {
            $this->job->server_id = null;

            return false;
        }
        try {
            Daemon::server($server)->details();
        } catch (DaemonConnectionException $trouble) {
            // The panel turns the node's own answer into another number; the one below it is right.
            if (! ($trouble->getPrevious() instanceof RequestException && $trouble->getPrevious()->response->status() === 404)) {
                throw $trouble;
            }
            // The node never heard of it, and nobody has used it.
            app(DeletesServers::class)->withForce()->delete($server);
            $this->job->server_id = null;

            return false;
        }
        $this->values($server);

        return true;
    }

    /**
     * What the panel is asked for. It checks all of it again.
     *
     * @return array<string, mixed>
     */
    public static function plan(Job $job): array
    {
        $facts = $job->version()->facts;
        $template = $job->version()->template();
        $egg = Egg::query()->with(['variables', 'tags'])->find($job->has('egg')) ?? throw new Refused('egg_gone');
        in_array($egg->id, $template->eggs, true) || throw new Refused('egg', $egg->name);
        $limits = $job->has('limits');
        $node = $job->has('node');
        $many = 1 + (int) ($facts['ports'] ?? 0);
        // Said now, not after a server stands there without its database.
        throw_if(($facts['databases'] ?? 0) > 0 && ! DatabaseHost::query()->exists(), Refused::class, 'no_database_host');
        $wish = $job->has('port');
        if ($node === null) {
            $nodes = Node::query()->viableFor($limits['memory'], $limits['disk'])->forEggTags($egg->tagSlugs())->forDeployTags([])->get()->where('maintenance_mode', false)->pluck('id');
        } else {
            $one = Node::query()->find($node) ?? throw new Refused('node_gone');
            throw_if($one->maintenance_mode, Refused::class, 'node_closed', $one->name);
            throw_unless($one->isViable($limits['memory'], $limits['disk']), Refused::class, 'node_full', $one->name);
            $nodes = collect([$one->id]);
        }
        $nodes->isEmpty() && throw new Refused('no_node');
        // Ports somebody chose for another server that is not made yet are not free for this one.
        $kept = Job::query()->where('kind', 'new')->where('status', 'running')->whereNull('server_id')->when($job->id !== null, fn ($jobs) => $jobs->where('id', '!=', $job->id))->get()->map(fn (Job $one): mixed => $one->has('port'))->filter()->values()->all();
        $ports = fn () => Allocation::query()->whereNull('server_id')->whereNotIn('id', $kept);
        // Free ports of one node, if it can be of one address.
        $free = null;
        $first = null;
        if ($wish !== null) {
            $first = Allocation::query()->whereNull('server_id')->whereIn('node_id', $nodes)->find($wish) ?? throw new Refused('port_taken');
            $free = $many === 1 ? collect() : $ports()->where('node_id', $first->node_id)->where('ip', $first->ip)->where('id', '!=', $first->id)->orderBy('port')->limit($many - 1)->pluck('id');
        } else {
            foreach ($ports()->whereIn('node_id', $nodes)->selectRaw('node_id, ip, count(*) as many')->groupBy('node_id', 'ip')->orderByDesc('many')->get() as $place) {
                if ((int) $place->many >= $many) {
                    $all = $ports()->where('node_id', $place->node_id)->where('ip', $place->ip)->orderBy('port')->limit($many)->get();
                    $first = $all->first();
                    $free = $all->slice(1)->pluck('id');
                    break;
                }
            }
        }
        throw_if($first === null || $free === null || $free->count() < $many - 1, Refused::class, 'no_ports', (string) $many);

        // Databases are made later. Until then their variables hold what the egg says.
        $numbers = [(int) $first->port, ...Allocation::query()->whereIn('id', $free)->orderBy('id')->pluck('port')->map(intval(...))->all()];
        $values = Values::start($job->version(), (array) ($job->secrets()['given'] ?? []), $numbers, (string) $job->has('name'), $job->row + 1);
        $environment = $egg->variables->pluck('default_value', 'env_variable')->all();
        foreach ($facts['start']['variables'] ?? [] as $one) {
            if (isset($one['value']) && array_key_exists($one['env'], $environment) && ! array_any(Holes::in((string) $one['value']), fn (string $id): bool => str_starts_with($id, 'db'))) {
                $environment[$one['env']] = Holes::fill((string) $one['value'], $values);
            }
        }
        $images = array_values((array) $egg->docker_images);
        $image = $facts['start']['image'] ?? null;
        $command = $job->has('command') === true ? ($facts['start']['command'] ?? null) : null;

        return [
            'name' => $job->has('name'), 'description' => '', 'owner_id' => $job->has('owner'), 'egg_id' => $egg->id, 'environment' => $environment,
            'image' => in_array($image, $images, true) ? $image : ($images[0] ?? throw new Refused('egg_gone')), 'startup' => $command === null ? (string) $egg->startup : Holes::fill((string) $command, $values),
            'allocation_id' => $first->id, 'allocation_additional' => $free->values()->all(),
            'memory' => $limits['memory'], 'swap' => $limits['swap'], 'disk' => $limits['disk'], 'io' => $limits['io'], 'cpu' => $limits['cpu'], 'oom_disabled' => false,
            'database_limit' => max($limits['databases'], (int) ($facts['databases'] ?? 0)), 'backup_limit' => $limits['backups'], 'allocation_limit' => max($limits['ports'], $many),
            'skip_scripts' => $job->has('install') === false, 'start_on_completion' => false,
        ];
    }

    /** The start command knows its secrets and databases only now. When the server was made, others were drawn for it. */
    protected function set(): int
    {
        $command = $this->job->has('command') === true ? ($this->job->version()->facts['start']['command'] ?? null) : null;
        if ($command !== null) {
            $server = $this->server();
            $server->forceFill(['startup' => Holes::fill((string) $command, $this->job->secrets()['values'] ?? [])])->save();
        }

        return parent::set();
    }

    protected function install(): int
    {
        $server = $this->server();
        if ($server->status === null) {
            return $this->forward();
        }
        throw_if(in_array($server->status, [Server::STATUS_INSTALL_FAILED, Server::STATUS_REINSTALL_FAILED], true), Refused::class, 'install_failed');
        $since = $this->job->has('install_since') ?? time();
        $this->job->remember(['install_since' => $since]);
        throw_if(time() - $since > self::INSTALL, Refused::class, 'install_slow');

        return self::WAIT + 2;
    }

    /** Nothing is thrown away: the server is there, and a person decides whether to go on or to remove it. */
    public function undo(): bool
    {
        return true;
    }

    public function over(): void
    {
        if ($this->job->status !== 'done') {
            return;
        }
        $this->job->secret = null;
        $this->job->remember(['places' => null]);
        $files = new Files($this->server());
        rescue(fn () => $files->remove(self::FOLDER), report: false);
        Activity::event('server:templates.new')->subject($this->server())->property('name', $this->job->version()->template()->name)->log();
    }

    /** Goes on at the step that failed. */
    public static function again(Job $job): void
    {
        if ($job->step === 'install' && ($server = $job->server()) !== null && $server->status === Server::STATUS_INSTALL_FAILED) {
            app(\Pterodactyl\Contracts\Servers\ReinstallsServers::class)->reinstall($server);
        }
        $job->remember(['again' => null, 'away' => null, 'starts' => null, 'undoing' => null, 'undo_tries' => null, 'install_since' => null, 'stopping' => null, 'unpacking' => null]);
        $job->forceFill(['status' => 'running', 'note' => null, 'detail' => null, 'finished_at' => null, 'tick' => $job->tick + 1])->save();
        Work::next($job, 0);
    }
}

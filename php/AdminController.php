<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Servers\VariableValidatorService;

/** The whole panel: the collection for everybody, new servers, and what people may do. The panel lets only administrators through. */
final class AdminController
{
    /** Servers at one press. */
    private const int MOST = 50;

    public function all(Request $request): JsonResponse
    {
        $user = $request->user();

        return new JsonResponse([
            'templates' => Template::listed(Template::query())->withSum('versions as taken', 'packed')->orderByDesc('all')->orderBy('name')->get()->map(fn (Template $one): array => [
                'plain' => ['name' => $one->name, 'note' => $one->note], 'words' => $one->words ?? (object) [], 'owner' => $one->owner?->username, 'taken' => (int) $one->taken, 'ports' => 1 + (int) ($one->latest->facts['ports'] ?? 0),
            ] + $one->shown($user))->all(),
            'eggs' => Egg::query()->orderBy('name')->get(['id', 'name'])->map(fn (Egg $one): array => ['id' => $one->id, 'name' => $one->name])->all(),
            'running' => Job::query()->where('kind', 'new')->where('status', 'running')->count(),
        ]);
    }

    public function change(Request $request, int $template): JsonResponse
    {
        $one = Template::query()->find($template) ?? throw new Refused('template', status: 404);
        $wish = $request->validate([
            'all' => ['required', 'boolean'], 'name' => ['required', 'string', 'max:80'], 'note' => ['present', 'nullable', 'string', 'max:500'], 'words' => ['present', 'array'], 'words.*' => ['array'],
            'eggs' => ['required', 'array', 'min:1', 'max:500'], 'eggs.*' => ['integer', 'exists:eggs,id'],
        ]);
        $one->update(['all' => $wish['all'], 'name' => Bring::text($wish['name'], 80) ?: throw new Refused('name'), 'note' => Bring::text($wish['note'] ?? '', 500), 'words' => Bring::words($wish['words']), 'eggs' => array_values(array_unique($wish['eggs']))]);

        return $this->all($request);
    }

    public function picture(Request $request, int $template): JsonResponse
    {
        $one = Template::query()->find($template) ?? throw new Refused('template', status: 404);
        $request->validate(['file' => ['required', 'file', 'max:6144']]);
        $one->update(['picture' => PictureController::keep((string) $request->file('file')->getContent())]);
        PictureController::tidy();

        return $this->all($request);
    }

    public function unpicture(Request $request, int $template): JsonResponse
    {
        (Template::query()->find($template) ?? throw new Refused('template', status: 404))->update(['picture' => null]);

        return $this->all($request);
    }

    public function options(): JsonResponse
    {
        $all = Options::all();
        $free = @disk_free_space(is_dir(Store::root()) ? Store::root() : base_path());
        $taken = Version::query()->selectRaw('store, sum(packed) as bytes, count(*) as many')->groupBy('store')->get()->mapWithKeys(fn ($one): array => [$one->store => ['bytes' => (int) $one->bytes, 'many' => (int) $one->many]]);
        $people = Template::query()->join('tplx_versions', 'tplx_versions.template_id', '=', 'tplx_templates.id')->join('users', 'users.id', '=', 'tplx_templates.user_id')
            ->selectRaw('users.username as name, sum(tplx_versions.packed) as bytes, count(distinct tplx_templates.id) as many')->groupBy('users.id', 'users.username')->orderByDesc('bytes')->limit(20)->get()
            ->map(fn ($one): array => ['name' => $one->name, 'bytes' => (int) $one->bytes, 'many' => (int) $one->many])->all();

        return new JsonResponse(['options' => $all, 'usual' => Store::usual(), 'secret' => Options::s3Secret() !== '', 'free' => $free === false ? null : (int) $free, 'taken' => $taken, 'people' => $people]);
    }

    public function save(Request $request): JsonResponse
    {
        $wish = $request->validate([
            'make' => ['required', 'boolean'], 'share' => ['required', 'boolean'], 'export' => ['required', 'boolean'], 'bring' => ['required', 'boolean'],
            'space_mb' => ['required', 'integer', 'min:0', 'max:100000000'], 'count' => ['required', 'integer', 'min:0', 'max:10000'], 'largest_mb' => ['required', 'integer', 'min:1', 'max:7000'], 'files' => ['required', 'integer', 'min:10', 'max:50000'],
            'days' => ['required', 'integer', 'min:1', 'max:90'], 'store' => ['required', Rule::in(['panel', 's3'])], 'folder' => ['present', 'nullable', 'string', 'max:180'],
            's3' => ['required', 'array'], 's3.address' => ['present', 'nullable', 'string', 'max:300'], 's3.bucket' => ['present', 'nullable', 'string', 'max:100', 'regex:~^[\w.\-]*$~'], 's3.region' => ['present', 'nullable', 'string', 'max:60', 'regex:~^[\w\-]*$~'],
            's3.key' => ['present', 'nullable', 'string', 'max:300'], 's3.in_path' => ['required', 'boolean'], 'secret' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $old = Options::all();
        $wish['folder'] = rtrim((string) $wish['folder'], '/');
        $wish['s3'] = array_map(fn (mixed $one): mixed => $one ?? '', array_intersect_key($wish['s3'], Options::START['s3']));
        if ($wish['s3']['address'] !== '' && preg_match('~^https?://[\w.\-]+(?::\d+)?(?:/.*)?$~D', $wish['s3']['address']) !== 1) {
            throw new Refused('address');
        }
        // What is stored already has to stay where it is found.
        if ($wish['folder'] !== $old['folder'] && Version::query()->where('store', 'panel')->exists()) {
            throw new Refused('folder_full');
        }
        if (array_diff_assoc(array_intersect_key($wish['s3'], ['address' => 1, 'bucket' => 1]), $old['s3']) !== [] && Version::query()->where('store', 's3')->exists()) {
            throw new Refused('s3_full');
        }
        $wish['folder'] === '' || Store::check($wish['folder']);
        $secret = $wish['secret'] ?? '';
        $before = Options::s3Secret();
        unset($wish['secret']);
        DB::transaction(function () use ($wish, $secret): void {
            Options::save($wish);
            $secret === '' || Options::keepS3Secret($secret);
            // Not taken over before it was tried.
            Store::now()->test();
        });

        return $this->options();
    }

    public function test(): JsonResponse
    {
        Store::now()->test();

        return new JsonResponse([]);
    }

    /** What there is to choose from for new servers. */
    public function choices(Request $request): JsonResponse
    {
        $template = Template::query()->find($request->integer('template')) ?? throw new Refused('template', status: 404);
        $version = $template->newest() ?? throw new Refused('template', status: 404);

        return new JsonResponse([
            'version' => $version->shown(), 'facts' => PeopleController::said($version), 'questions' => Values::questions($version),
            'eggs' => Egg::query()->whereIn('id', $template->eggs)->orderBy('name')->get(['id', 'name'])->map(fn (Egg $one): array => ['id' => $one->id, 'name' => $one->name])->all(),
            'nodes' => Node::query()->orderBy('name')->get()->map(fn (Node $one): array => ['id' => $one->id, 'name' => $one->name, 'closed' => (bool) $one->maintenance_mode, 'free' => Allocation::query()->where('node_id', $one->id)->whereNull('server_id')->count()])->all(),
            'most' => self::MOST,
        ]);
    }

    /** Free ports of a node, or people whose name begins like that. */
    public function people(Request $request): JsonResponse
    {
        if ($request->filled('node')) {
            return new JsonResponse(['ports' => Allocation::query()->where('node_id', $request->integer('node'))->whereNull('server_id')->orderBy('ip')->orderBy('port')->limit(500)->get()->map(fn (Allocation $one): array => ['id' => $one->id, 'name' => ($one->ip_alias ?: $one->ip).':'.$one->port])->all()]);
        }
        $word = addcslashes(mb_substr((string) $request->query('word', ''), 0, 100), '%_\\');

        return new JsonResponse(['people' => User::query()->where(fn ($any) => $any->where('username', 'like', "%$word%")->orWhere('email', 'like', "%$word%"))->orderBy('username')->limit(20)->get(['id', 'username', 'email'])->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username, 'email' => $one->email])->all()]);
    }

    /** @return array{0: Version, 1: array<string, mixed>, 2: list<Job>} jobs that are not stored yet */
    private function wish(Request $request): array
    {
        $wish = $request->validate([
            'template' => ['required', 'integer'], 'version' => ['required', 'integer'], 'press' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/'], 'egg' => ['required', 'integer'],
            'limits' => ['required', 'array'], 'limits.memory' => ['required', 'integer', 'min:0', 'max:10000000'], 'limits.disk' => ['required', 'integer', 'min:0', 'max:100000000'], 'limits.cpu' => ['required', 'integer', 'min:0', 'max:100000'], 'limits.swap' => ['required', 'integer', 'min:-1', 'max:10000000'],
            'limits.io' => ['required', 'integer', 'between:10,1000'], 'limits.databases' => ['required', 'integer', 'min:0', 'max:1000'], 'limits.backups' => ['required', 'integer', 'min:0', 'max:1000'], 'limits.ports' => ['required', 'integer', 'min:0', 'max:1000'],
            'tasks' => ['required', 'boolean'], 'command' => ['required', 'boolean'], 'install' => ['required', 'boolean'], 'run' => ['required', 'boolean'],
            'servers' => ['required', 'array', 'min:1', 'max:'.self::MOST], 'servers.*.name' => ['required', 'string', 'max:191'], 'servers.*.owner' => ['required', 'integer', 'exists:users,id'], 'servers.*.node' => ['nullable', 'integer'], 'servers.*.port' => ['nullable', 'integer', 'distinct'],
            'servers.*.values' => ['present', 'array', 'max:600'],
        ]);
        $template = Template::query()->find($wish['template']) ?? throw new Refused('template', status: 404);
        $version = $template->versions()->where('status', 'ready')->find($wish['version']) ?? throw new Refused('template', status: 404);
        $jobs = [];
        foreach (array_values($wish['servers']) as $row => $one) {
            $job = new Job(['kind' => 'new', 'user_id' => $request->user()->id, 'template_id' => $template->id, 'version_id' => $version->id, 'batch' => "new-$wish[press]", 'row' => $row, 'status' => 'running', 'step' => Fresh::STEPS[0],
                'steps' => array_values(array_filter(Fresh::STEPS, fn (string $step): bool => ! in_array($step, ['send', 'fill', 'scan', 'stop', 'swap'], true) || $version->files > 0)),
                'data' => ['title' => $template->name, 'name' => $one['name'], 'owner' => $one['owner'], 'node' => $one['node'] ?? null, 'port' => $one['port'] ?? null, 'egg' => $wish['egg'], 'limits' => $wish['limits'], 'start' => true, 'tasks' => $wish['tasks'], 'command' => $wish['command'], 'install' => $wish['install'], 'run' => $wish['run'], 'databases' => ($version->facts['databases'] ?? 0) > 0]]);
            $job->keep(['given' => array_map(Holes::value(...), array_filter($one['values'], fn (mixed $value): bool => $value !== null))]);
            $jobs[] = $job;
        }

        return [$version, $wish, $jobs];
    }

    /** Would the panel make them? Asked before anything is made, server by server and all together. */
    private function possible(Version $version, array $wish, array $jobs): void
    {
        $many = 1 + (int) ($version->facts['ports'] ?? 0);
        $by = [];
        $this->apart($version, $jobs);
        foreach ($jobs as $job) {
            $plan = Fresh::plan($job);
            app(VariableValidatorService::class)->validate(Egg::query()->with('variables')->findOrFail($plan['egg_id']), $plan['environment'], User::USER_LEVEL_ADMIN);
            $by[$job->has('node') ?? 0] = ($by[$job->has('node') ?? 0] ?? 0) + 1;
        }
        foreach ($by as $node => $count) {
            $free = Allocation::query()->whereNull('server_id')->when($node !== 0, fn ($ports) => $ports->where('node_id', $node))->count();
            throw_if($free < $count * $many, Refused::class, 'no_ports', (string) ($count * $many));
            if ($node !== 0) {
                $one = Node::query()->findOrFail($node);
                throw_unless($one->isViable($wish['limits']['memory'] * $count, $wish['limits']['disk'] * $count), Refused::class, 'node_full', $one->name);
            }
        }
    }

    /** Two servers never start with the same secret. @param list<Job> $jobs */
    private function apart(Version $version, array $jobs): void
    {
        foreach (Values::questions($version) as $hole) {
            if ($hole['kind'] !== 'secret' || ($hole['side'] ?? false)) {
                continue;
            }
            $given = array_filter(array_map(fn (Job $job): string => trim((string) ($job->secrets()['given'][$hole['id']] ?? '')), $jobs), fn (string $value): bool => $value !== '');
            throw_if(count($given) !== count(array_unique($given)), Refused::class, 'secret_twice', (string) $hole['key']);
        }
    }

    public function check(Request $request): JsonResponse
    {
        $this->possible(...$this->wish($request));

        return new JsonResponse([]);
    }

    public function create(Request $request): JsonResponse
    {
        [$version, $wish, $jobs] = $this->wish($request);
        if (! Job::query()->where('batch', "new-$wish[press]")->exists()) {
            $this->possible($version, $wish, $jobs);
            DB::transaction(function () use ($jobs): void {
                foreach ($jobs as $job) {
                    $job->save();
                    Work::next($job, 0);
                }
            });
        }

        return new JsonResponse(['batch' => "new-$wish[press]"], 202);
    }

    public function jobs(): JsonResponse
    {
        $jobs = Job::query()->where('kind', 'new')->where(fn ($any) => $any->where('status', '!=', 'done')->orWhere('finished_at', '>', now()->subDays(7)))->orderByDesc('id')->limit(200)->get();
        $names = User::query()->whereIn('id', $jobs->map(fn (Job $one): int => (int) $one->has('owner')))->pluck('username', 'id');

        return new JsonResponse(['jobs' => $jobs->map(function (Job $one) use ($names): array {
            $server = $one->server();

            return ['title' => $one->has('title'), 'name' => $server->name ?? $one->has('name'), 'owner' => $names[$one->has('owner')] ?? null, 'batch' => $one->batch, 'row' => $one->row,
                'server' => $server === null ? null : ['id' => $server->uuidShort, 'address' => $server->allocation === null ? null : ($server->allocation->ip_alias ?: $server->allocation->ip).':'.$server->allocation->port]] + $one->shown();
        })->all()]);
    }

    private function failed(int $id): Job
    {
        $job = Job::query()->where('kind', 'new')->find($id) ?? throw new Refused('look_gone', status: 404);
        throw_if($job->status !== 'failed', Refused::class, 'over');

        return $job;
    }

    /** Goes on where it stopped. */
    public function again(int $job): JsonResponse
    {
        Fresh::again($this->failed($job));

        return $this->jobs();
    }

    /** Takes a row that failed off the list, with the server that never became whole if that is wished. */
    public function dismiss(Request $request, int $job): JsonResponse
    {
        $one = $this->failed($job);
        $server = $one->server();
        if ($server !== null && $request->boolean('server')) {
            app(DeletesServers::class)->withForce(false)->delete($server);
        }
        $one->delete();

        return $this->jobs();
    }
}

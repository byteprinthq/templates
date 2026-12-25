<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A person and their templates, wherever they come from. */
final class PeopleController
{
    /** One piece of an upload. */
    private const int PIECE = 8 * 1024 * 1024;

    public function all(Request $request): JsonResponse
    {
        $user = $request->user();

        return new JsonResponse([
            'templates' => Template::listed(Template::for($user))->orderByDesc('id')->get()->map(fn (Template $one): array => $one->shown($user))->all(),
            'taken' => Template::taken($user->id), 'space' => $user->root_admin ? 0 : (int) Options::get('space_mb') * 1024 * 1024, 'count' => $user->root_admin ? 0 : (int) Options::get('count'),
            'can' => ['make' => Guard::may($user, 'make'), 'share' => Guard::may($user, 'share'), 'export' => Guard::may($user, 'export'), 'bring' => Guard::may($user, 'bring')],
            'largest' => (int) Options::get('largest_mb') * 1024 * 1024,
            'bring' => Job::query()->where('user_id', $user->id)->where('kind', 'bring')->where(fn ($any) => $any->where('status', 'running')->orWhere(fn ($asks) => $asks->where('status', 'waiting')->whereNotNull('version_id')))->orderByDesc('id')->value('id'),
            'eggs' => self::eggs($user),
            // Where a template can go from here.
            'servers' => $user->accessibleServers()->orderBy('servers.name')->limit(200)->get()->map(fn (Server $one): array => ['id' => $one->uuidShort, 'name' => $one->name, 'egg' => $one->egg_id])->values()->all(),
        ]);
    }

    /** What a person knows eggs by: their own servers. Administrators know all. @return list<array{id: int, name: string}> */
    private static function eggs(User $user): array
    {
        return Egg::query()->when(! $user->root_admin, fn ($eggs) => $eggs->whereIn('id', $user->accessibleServers()->pluck('egg_id')))->orderBy('name')->get(['id', 'name'])->map(fn (Egg $one): array => ['id' => $one->id, 'name' => $one->name])->all();
    }

    public function one(Request $request, int $template): JsonResponse
    {
        $user = $request->user();
        $one = Template::open($user, $template);
        $newest = $one->newest();

        return new JsonResponse([
            'template' => $one->shown($user), 'own' => $user->root_admin || $one->user_id === $user->id, 'name' => $one->name, 'note' => $one->note,
            'egg_names' => Egg::query()->whereIn('id', $one->eggs)->orderBy('name')->pluck('name')->all(),
            'versions' => $one->versions()->where('status', 'ready')->orderByDesc('number')->get()->map(fn (Version $version): array => $version->shown())->all(),
            'facts' => $newest === null ? null : self::said($newest),
            'export' => Guard::may($user, 'export') && ($user->root_admin || $one->user_id === $user->id),
        ]);
    }

    /** What a version holds beside its files. @return array<string, mixed> */
    public static function said(Version $version): array
    {
        $facts = $version->facts;

        return ['egg' => $facts['egg']['name'] ?? '', 'author' => $facts['egg']['author'] ?? '', 'game_version' => $facts['game_version'] ?? null, 'limits' => $facts['limits'] ?? null, 'start' => $facts['start'] ?? null, 'tasks' => $facts['tasks'] ?? [],
            'ports' => 1 + (int) ($facts['ports'] ?? 0), 'databases' => (int) ($facts['databases'] ?? 0), 'holes' => $facts['holes'] ?? [], 'left' => $facts['left'] ?? [], 'lost' => $facts['lost'] ?? [], 'contains' => $facts['contains'] ?? [], 'kept_out' => $facts['kept_out'] ?? []];
    }

    public function files(Request $request, int $template, int $version): JsonResponse
    {
        $one = Template::open($request->user(), $template)->versions()->where('status', 'ready')->find($version) ?? throw new Refused('template', status: 404);

        return new JsonResponse(['files' => array_map(fn (array $file): array => [$file[0], $file[1], $file[5], $file[4]], Parts::files($one))]);
    }

    public function change(Request $request, int $template): JsonResponse
    {
        $user = $request->user();
        $one = Template::own($user, $template);
        $wish = $request->validate(['name' => ['required', 'string', 'max:80'], 'note' => ['present', 'nullable', 'string', 'max:500'], 'eggs' => ['sometimes', 'array', 'min:1', 'max:200'], 'eggs.*' => ['integer']]);
        $one->name = Bring::text($wish['name'], 80) ?: throw new Refused('name');
        $one->note = Bring::text($wish['note'] ?? '', 500);
        if (isset($wish['eggs'])) {
            // Those that were there may stay, new ones have to be known to this person.
            $one->eggs = array_values(array_intersect(array_unique($wish['eggs']), [...$one->eggs, ...array_column(self::eggs($user), 'id')])) ?: throw new Refused('eggs');
        }
        $one->save();

        return $this->one($request, $template);
    }

    private static function idle(Template $template): void
    {
        throw_if(Job::query()->where('template_id', $template->id)->where('status', 'running')->exists(), Refused::class, 'in_use');
    }

    public function delete(Request $request, int $template): JsonResponse
    {
        $one = Template::own($request->user(), $template);
        self::idle($one);
        $one->erase();

        return new JsonResponse([]);
    }

    public function deleteVersion(Request $request, int $template, int $version): JsonResponse
    {
        $one = Template::own($request->user(), $template);
        self::idle($one);
        $which = $one->versions()->where('status', 'ready')->find($version) ?? throw new Refused('template', status: 404);
        throw_if($one->versions()->where('status', 'ready')->count() < 2, Refused::class, 'last_version');
        $which->erase();

        return $this->one($request, $template);
    }

    public function people(Request $request, int $template): JsonResponse
    {
        return new JsonResponse(['people' => Template::own($request->user(), $template)->people()->orderBy('id')->get()->map(fn (Person $one): array => ['id' => $one->id, 'address' => $one->address])->all()]);
    }

    /** With an account of this panel. The answer is the same whether there is one: nobody finds out here who has an account. */
    public function share(Request $request, int $template): JsonResponse
    {
        $user = $request->user();
        Guard::house($user, 'share');
        $one = Template::own($user, $template);
        $address = mb_strtolower(trim((string) $request->validate(['address' => ['required', 'string', 'min:2', 'max:191', 'regex:/^[^\s\x00-\x1f]+$/']])['address']));
        throw_unless(RateLimiter::attempt("tplx:share:$user->id", 40, fn (): bool => true, 3600), Refused::class, 'slowly', null, 429);
        throw_if($one->people()->count() >= 100, Refused::class, 'people', '100');
        $who = User::query()->where('email', $address)->orWhere('username', $address)->value('id');
        Person::query()->firstOrCreate(['template_id' => $one->id, 'address' => $address], ['user_id' => $who === $user->id ? null : $who, 'created_at' => now()]);

        return $this->people($request, $template);
    }

    public function unshare(Request $request, int $template, int $person): JsonResponse
    {
        Template::own($request->user(), $template)->people()->whereKey($person)->delete();

        return $this->people($request, $template);
    }

    /** One file with everything, for another panel. */
    public function export(Request $request, int $template, int $version): StreamedResponse
    {
        $user = $request->user();
        Guard::house($user, 'export');
        $one = Template::own($user, $template);
        $which = $one->versions()->where('status', 'ready')->find($version) ?? throw new Refused('template', status: 404);
        $front = Bring::front($which);
        $end = Bring::end();
        $store = Store::at($which->store);
        $size = $which->packed - $store->with($which->folder, 'list.gz', fn (string $file): int => (int) filesize($file));

        return new StreamedResponse(function () use ($front, $end, $which, $store): void {
            // Everything of gzip and tar can be put one behind the other, so nothing is packed again.
            set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            echo $front;
            for ($part = 1; $part <= $which->parts && ! connection_aborted(); $part++) {
                $store->with($which->folder, "$part.tar.gz", function (string $path): void {
                    $file = fopen($path, 'rb') ?: throw new Refused('store_lost');
                    while (! feof($file) && ! connection_aborted()) {
                        echo fread($file, 262_144);
                        flush();
                    }
                    fclose($file);
                });
            }
            echo $end;
        }, 200, ['Content-Type' => 'application/gzip', 'Content-Length' => (string) (strlen($front) + $size + strlen($end)), 'X-Accel-Buffering' => 'no', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store',
            'Content-Disposition' => 'attachment; filename="'.(Str::slug($one->name) ?: 'template')."-$which->number.template.tar.gz\""]);
    }

    // A template from another panel: piece by piece, checked, read by a person, taken or thrown away.

    public function bring(Request $request): JsonResponse
    {
        $user = $request->user();
        Guard::house($user, 'bring');
        throw_if(Job::query()->where('user_id', $user->id)->where('kind', 'bring')->where('status', 'running')->exists(), Refused::class, 'busy_bring');
        $size = (int) $request->validate(['size' => ['required', 'integer', 'min:20']])['size'];
        $most = (int) Options::get('largest_mb');
        throw_if($size > $most * 1024 * 1024, Refused::class, 'large', (string) $most);
        // One at a time: the one before that nobody decided about makes room.
        foreach (Job::query()->where('user_id', $user->id)->where('kind', 'bring')->where('status', 'waiting')->get() as $old) {
            Bring::forget($old);
        }
        Template::fits($user);
        throw_if(($room = Template::room($user)) !== null && $size > $room, Refused::class, 'space');
        throw_if(@disk_free_space(Store::desk('any')) < $size * 3, Refused::class, 'disk');
        $job = Job::query()->create(['kind' => 'bring', 'user_id' => $user->id, 'status' => 'waiting', 'step' => 'check', 'steps' => Bring::STEPS, 'data' => ['size' => $size]]);

        return new JsonResponse(['id' => $job->id, 'piece' => 4 * 1024 * 1024], 201);
    }

    private function mine(Request $request, int $id): Job
    {
        return Job::query()->where('kind', 'bring')->where('user_id', $request->user()->id)->find($id) ?? throw new Refused('look_gone', status: 404);
    }

    public function bytes(Request $request, int $job): JsonResponse
    {
        $one = $this->mine($request, $job);
        throw_if($one->status !== 'waiting' || $one->version_id !== null, Refused::class, 'look_gone');
        $file = Store::desk($one->id).'/upload';
        $bytes = $request->getContent();
        clearstatcache();
        $there = is_file($file) ? (int) filesize($file) : 0;
        // A piece that was sent twice because its answer was lost is not written twice.
        throw_if(strlen($bytes) > self::PIECE || $there + strlen($bytes) > $one->has('size') && $request->integer('at') === $there, Refused::class, 'large', (string) Options::get('largest_mb'));
        if ($request->integer('at') === $there) {
            file_put_contents($file, $bytes, FILE_APPEND | LOCK_EX) === strlen($bytes) || throw new Refused('disk');
            $there += strlen($bytes);
            $one->touch();
        }

        return new JsonResponse(['at' => $there]);
    }

    public function read(Request $request, int $job): JsonResponse
    {
        $one = $this->mine($request, $job);
        $file = Store::desk($one->id).'/upload';
        throw_if($one->status !== 'waiting' || $one->version_id !== null || ! is_file($file) || filesize($file) !== $one->has('size'), Refused::class, 'look_gone');
        if (Job::query()->whereKey($one->id)->where('status', 'waiting')->update(['status' => 'running']) === 1) {
            Work::next($one->refresh(), 0);
        }

        return new JsonResponse($one->shown(), 202);
    }

    public function brought(Request $request, int $job): JsonResponse
    {
        $one = $this->mine($request, $job);
        if ($one->status !== 'waiting' || $one->version_id === null) {
            return new JsonResponse(['job' => $one->shown()]);
        }
        $version = Version::query()->findOrFail($one->version_id);
        $template = $version->template();
        $files = Parts::files($version);
        $programs = array_values(array_filter($files, fn (array $file): bool => Sorts::runs($file[0]) !== null));

        return new JsonResponse(['job' => $one->shown(), 'name' => $template->name, 'note' => $template->note, 'eggs' => $template->eggs, 'version' => $version->shown(), 'facts' => self::said($version),
            'files' => array_map(fn (array $file): array => [$file[0], $file[1], $file[5], $file[4]], $files), 'programs' => array_map(fn (array $file): string => $file[0], array_slice($programs, 0, 500))]);
    }

    public function accept(Request $request, int $job): JsonResponse
    {
        $user = $request->user();
        Guard::house($user, 'bring');
        $one = $this->mine($request, $job);
        $wish = $request->validate(['name' => ['required', 'string', 'max:80'], 'eggs' => ['required', 'array', 'min:1', 'max:200'], 'eggs.*' => ['integer']]);
        $template = DB::transaction(function () use ($one, $wish, $user): Template {
            $version = Version::query()->where('status', 'making')->lockForUpdate()->find($one->version_id) ?? throw new Refused('look_gone');
            throw_if($one->status !== 'waiting', Refused::class, 'look_gone');
            $template = $version->template();
            $eggs = array_values(array_intersect(array_unique($wish['eggs']), [...$template->eggs, ...array_column(self::eggs($user), 'id')])) ?: throw new Refused('eggs');
            $template->update(['name' => Bring::text($wish['name'], 80) ?: throw new Refused('name'), 'eggs' => $eggs]);
            $version->update(['status' => 'ready']);
            $one->forceFill(['status' => 'done', 'finished_at' => now()])->save();

            return $template;
        });
        Store::clearDesk($one->id);

        return new JsonResponse(['template' => $template->id]);
    }

    public function refuse(Request $request, int $job): JsonResponse
    {
        $one = $this->mine($request, $job);
        if ($one->status === 'running') {
            // It ends at its next turn; the clock clears what is left.
            Job::query()->whereKey($one->id)->update(['cancel' => true]);
        } elseif ($one->status === 'waiting') {
            Bring::forget($one);
        }

        return new JsonResponse([]);
    }
}

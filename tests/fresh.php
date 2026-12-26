<?php

// New servers out of a template: one and many, never the same port or secret twice, broken off anywhere, and what is said before anything is made.
declare(strict_types=1);

require __DIR__.'/kit.php';

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\User;
use Templates\Job;
use Templates\Template;
use Templates\Version;
use Templates\Work;
use Templates\Worker;

const BASE = '/api/admin/extensions/templates';
const SOURCE = ['server.properties' => "motd=Hello\nserver-port=20000\nrcon.port=20001\nlevel-seed=42\nrcon.password=abc1234567\n", 'plugins/A.jar' => 'jar new', 'plugins/A/config.yml' => "token: abcDEF12345\n"];

/** All of them by turns, as several workers would, and the game installs itself. */
function grow(array $ids, string $installed = 'ok'): array
{
    for ($turn = 0; $turn < 200; $turn++) {
        $open = Job::query()->whereIn('id', $ids)->where('status', 'running')->get();
        if ($open->isEmpty()) {
            break;
        }
        foreach ($open as $job) {
            Cache::lock("tplx:work:$job->id")->forceRelease();
            Cache::lock('tplx:creating')->forceRelease();
            Work::turn($job->id, $job->tick, app(Worker::class));
            if (isset($job->refresh()->data['away'])) {
                $job->remember(['away' => $job->data['away'] - 400]);
                $job->save();
            }
        }
        Server::query()->where('status', Server::STATUS_INSTALLING)->update(['status' => $installed === 'ok' ? null : Server::STATUS_INSTALL_FAILED]);
    }
    DB::table('jobs')->delete();

    return Job::query()->whereIn('id', $ids)->orderBy('row')->get()->all();
}

/** @return array{User, Job} */
function ready(): array
{
    static $made;
    if ($made === null) {
        $admin = person(true);
        $from = server($admin, SOURCE, ports: 2);
        $job = make($admin, $from, ['modes' => (object) []]);
        is('made', 'done', $job->status);
        $made = [$admin, $job];
    }

    return $made;
}

function wish(Job $made, array $servers, array $with = []): array
{
    return $with + ['template' => $made->template_id, 'version' => $made->version_id, 'press' => press(), 'egg' => Template::query()->find($made->template_id)->eggs[0], 'limits' => ['memory' => 1024, 'disk' => 2000, 'cpu' => 100, 'swap' => 0, 'io' => 500, 'databases' => 0, 'backups' => 1, 'ports' => 2],
        'tasks' => true, 'command' => false, 'install' => true, 'run' => false, 'servers' => array_map(fn (array $one): array => $one + ['node' => null, 'port' => null, 'values' => (object) []], $servers)];
}

/** @return list<int> the jobs of a press */
function begin(User $admin, array $wish): array
{
    $batch = get($admin, 'POST', BASE.'/new', $wish)['batch'];
    DB::table('jobs')->delete();

    return Job::query()->where('batch', $batch)->orderBy('row')->pluck('id')->all();
}

function whole_server(Server $server): bool
{
    $now = files($server, true);
    $ports = Allocation::query()->where('server_id', $server->id)->orderBy('id')->pluck('port')->all();

    return count($ports) === 2 && str_contains($now['server.properties'] ?? '', "server-port=$ports[0]\n") && str_contains($now['server.properties'], "rcon.port=$ports[1]\n") && str_contains($now['server.properties'], 'level-seed=42')
        && ($now['plugins/A.jar'] ?? '') === 'jar new' && ($now['server.jar'] ?? '') === 'fresh jar' && ! str_contains(implode('', $now), '{{tplx') && ! array_any(array_keys($now), fn (string $path): bool => str_starts_with($path, '.templates')) && $server->status === null;
}

function secret(Server $server): string
{
    preg_match('/^rcon\.password=(.*)$/m', files($server)['server.properties'], $is);

    return $is[1];
}

test('several at one press', function (): void {
    [$admin, $made] = ready();
    $node = node(12);
    $ben = person();
    $third = Allocation::query()->where('node_id', $node->id)->orderBy('port')->first();
    $said = get($admin, 'GET', BASE."/new?template=$made->template_id");
    is('what is asked', true, count($said['questions']) >= 1);
    $servers = [];
    foreach (range(1, 5) as $n) {
        // The last one wants the port that the others would take first.
        $servers[] = ['name' => "Play $n", 'owner' => $ben->id, 'node' => $node->id, 'port' => $n === 5 ? $third->id : null];
    }
    $wish = wish($made, $servers);
    is('asked before', 200, ask($admin, 'POST', BASE.'/new/check', $wish)[0]);
    is('asked before, nothing made', 0, Job::query()->where('batch', "new-$wish[press]")->count());
    $ids = begin($admin, $wish);
    is('the same press twice', $ids, begin($admin, $wish));
    $jobs = grow($ids);
    is('all made', array_fill(0, 5, 'done'), array_map(fn (Job $one): string => $one->status, $jobs)) || print(json_encode(array_map(fn ($one) => [$one->step, $one->note, $one->detail], $jobs))."\n");
    $all = array_map(fn (Job $one): Server => Server::query()->find($one->server_id), $jobs);
    is('each is whole', array_fill(0, 5, true), array_map(whole_server(...), $all)) || print(json_encode(files($all[0], true))."\n");
    is('names and owners', [['Play 1', $ben->id], ['Play 5', $ben->id]], [[$all[0]->name, $all[0]->owner_id], [$all[4]->name, $all[4]->owner_id]]);
    is('the port that was chosen', $third->id, $all[4]->allocation_id);
    is('no port twice', 10, Allocation::query()->whereIn('server_id', array_map(fn ($one) => $one->id, $all))->distinct()->count('id'));
    is('nothing kept of what was typed', [null, null, null, null, null], array_map(fn (Job $one): mixed => $one->secret, $jobs));
    is('the list', 5, count(array_filter(get($admin, 'GET', BASE.'/jobs')['jobs'], fn ($one) => $one['batch'] === "new-$wish[press]")));
});

test('drawn secrets are never the same', function (): void {
    $admin = person(true);
    $from = server($admin, SOURCE, ports: 2);
    $look = run(get($admin, 'POST', at($from, '/look'))['id']);
    $found = get($admin, 'GET', at($from, "/look/$look->id"));
    $keys = array_column(array_filter($found['finds'], fn (array $one): bool => $one['kind'] === 'secret'), 'id');
    is('secrets found', true, count($keys) >= 2) || print(substr(json_encode($found), 0, 1500)."\n");
    $made = run(get($admin, 'POST', at($from, '/make'), ['look' => $look->id, 'press' => press(), 'name' => 'Drawn', 'kinds' => (object) [], 'paths' => (object) [], 'start' => true, 'tasks' => [], 'modes' => (object) array_fill_keys($keys, 'random'), 'released' => []])['id']);
    $node = node(12);
    $jobs = grow(begin($admin, wish($made, array_map(fn (int $n): array => ['name' => "Drawn $n", 'owner' => $admin->id, 'node' => $node->id], range(1, 4)))));
    $drawn = array_map(fn (Job $one): string => secret(Server::query()->find($one->server_id)), $jobs);
    is('four different ones', 4, count(array_unique($drawn)));
    is('long ones, not the old one', true, array_all($drawn, fn (string $one): bool => strlen($one) >= 16 && $one !== 'abc1234567'));
});

test('a value of its own for one server, {n} and {name}', function (): void {
    $admin = person(true);
    $from = server($admin, SOURCE, ports: 2);
    $look = run(get($admin, 'POST', at($from, '/look'))['id']);
    $finds = get($admin, 'GET', at($from, "/look/$look->id"))['finds'];
    $id = fn (string $key): string => array_values(array_filter($finds, fn (array $one): bool => $one['key'] === $key))[0]['id'];
    [$rcon, $motd] = [$id('rcon.password'), $id('motd')];
    $made = run(get($admin, 'POST', at($from, '/make'), ['look' => $look->id, 'press' => press(), 'name' => 'Asked', 'kinds' => (object) [], 'paths' => (object) [], 'start' => true, 'tasks' => [], 'modes' => (object) [$rcon => 'ask', $motd => 'ask'], 'released' => []])['id']);
    $node = node(12);
    $jobs = grow(begin($admin, wish($made, array_map(fn (string $name): array => ['name' => $name, 'owner' => $admin->id, 'node' => $node->id, 'values' => [$motd => 'Welcome to {name}, number {n}']], ['Red', 'Blue']))));
    is('names and numbers', ['Welcome to Red, number 1', 'Welcome to Blue, number 2'], array_map(fn (Job $one): string => preg_match('/^motd=(.*)$/m', files(Server::query()->find($one->server_id))['server.properties'], $is) ? $is[1] : '', $jobs));
    $jobs = grow(begin($admin, wish($made, [['name' => 'A', 'owner' => $admin->id, 'node' => $node->id, 'values' => [$rcon => 'first-one-1234']], ['name' => 'B', 'owner' => $admin->id, 'node' => $node->id, 'values' => [$rcon => 'second-one-1234']]])));
    is('each its own', ['first-one-1234', 'second-one-1234'], array_map(fn (Job $one): string => secret(Server::query()->find($one->server_id)), $jobs));
    // What could break out of its line.
    $jobs = grow(begin($admin, wish($made, [['name' => 'C', 'owner' => $admin->id, 'node' => $node->id, 'values' => [$rcon => 'x$1\\1{{SERVER_PORT}} "q"']]])));
    is('signs stay signs', 'done', $jobs[0]->status);
    [$code] = ask($admin, 'POST', BASE.'/new', wish($made, [['name' => 'D', 'owner' => $admin->id, 'node' => $node->id, 'values' => [$rcon => "x\nop=all"]]]));
    is('no second line', true, $code >= 400);
});

test('a secret in the start command is the same as in the files', function (): void {
    $admin = person(true);
    $from = server($admin, SOURCE, ports: 2);
    $from->forceFill(['startup' => 'java -jar {{SERVER_JARFILE}} -rconpassword=abc1234567'])->save();
    $look = run(get($admin, 'POST', at($from, '/look'))['id']);
    $finds = array_filter(get($admin, 'GET', at($from, "/look/$look->id"))['finds'], fn (array $one): bool => $one['kind'] === 'secret');
    $made = run(get($admin, 'POST', at($from, '/make'), ['look' => $look->id, 'press' => press(), 'name' => 'Command', 'kinds' => (object) [], 'paths' => (object) [], 'start' => true, 'tasks' => [], 'modes' => (object) array_fill_keys(array_column($finds, 'id'), 'random'), 'released' => []])['id']);
    is('not in the template', false, str_contains(whole(Version::query()->find($made->version_id)), 'abc1234567'));
    [$job] = grow(begin($admin, wish($made, [['name' => 'Command', 'owner' => $admin->id, 'node' => node(2)->id]], ['command' => true])));
    $server = Server::query()->find($job->server_id);
    is('the same in both', ['done', 'java -jar {{SERVER_JARFILE}} -rconpassword='.secret($server)], [$job->status, $server->startup]);
    [$job] = grow(begin($admin, wish($made, [['name' => 'Usual', 'owner' => $admin->id, 'node' => node(2)->id]])));
    is('only when it is wished', $server->egg->startup, Server::query()->find($job->server_id)->startup);
});

test('no secret for two servers', function (): void {
    $admin = person(true);
    $from = server($admin, SOURCE, ports: 2);
    $look = run(get($admin, 'POST', at($from, '/look'))['id']);
    $rcon = array_values(array_filter(get($admin, 'GET', at($from, "/look/$look->id"))['finds'], fn (array $one): bool => $one['key'] === 'rcon.password'))[0]['id'];
    $made = run(get($admin, 'POST', at($from, '/make'), ['look' => $look->id, 'press' => press(), 'name' => 'Apart', 'kinds' => (object) [], 'paths' => (object) [], 'start' => true, 'tasks' => [], 'modes' => (object) [$rcon => 'ask'], 'released' => []])['id']);
    $node = node(12);
    $two = fn (string $one, string $other): array => wish($made, array_map(fn (string $name, string $value): array => ['name' => $name, 'owner' => $admin->id, 'node' => $node->id, 'values' => [$rcon => $value]], ['A', 'B'], [$one, $other]));
    $before = Server::query()->count();
    foreach (['/new/check', '/new'] as $to) {
        [$status, $answer] = ask($admin, 'POST', BASE.$to, $two('same-one-12345', ' same-one-12345'));
        is("refused at $to", [422, 'secret_twice'], [$status, $answer['word'] ?? null]);
    }
    is('nothing was made', $before, Server::query()->count());
    is('two empty ones are none', 200, ask($admin, 'POST', BASE.'/new/check', $two('', ''))[0]);
    is('two different ones', 200, ask($admin, 'POST', BASE.'/new/check', $two('one-12345678', 'two-12345678'))[0]);
});

test('a host beside a password may be the same', function (): void {
    [$admin, $made] = ready();
    $version = Version::query()->find($made->version_id);
    $facts = $version->facts;
    $facts['holes'] = [...$facts['holes'], ['id' => 's0123456789ab', 'kind' => 'secret', 'mode' => 'ask', 'key' => 'host', 'places' => [], 'side' => true]];
    $version->update(['facts' => $facts]);
    $ask = fn (): int => ask($admin, 'POST', BASE.'/new/check', wish($made, array_map(fn (string $name): array => ['name' => $name, 'owner' => $admin->id, 'values' => ['s0123456789ab' => 'db.example.test']], ['A', 'B'])))[0];
    is('beside', 200, $ask());
    unset($facts['holes'][array_key_last($facts['holes'])]['side']);
    $version->update(['facts' => $facts]);
    is('a real one', 422, $ask());
});

test('said before anything is made', function (): void {
    [$admin, $made] = ready();
    $small = node(3);
    $one = fn (array $with = []): array => $with + ['name' => 'X', 'owner' => $admin->id, 'node' => $small->id];
    $before = Server::query()->count();
    $try = fn (array $wish): array => [($a = ask($admin, 'POST', BASE.'/new', $wish))[0], $a[1]['word'] ?? $a[1]['code'] ?? $a[1]['errors'][0]['code'] ?? null];
    is('one fits', 200, ask($admin, 'POST', BASE.'/new/check', wish($made, [$one()]))[0]);
    foreach ([
        'too few ports for two' => wish($made, [$one(), $one()]),
        'too big for the node' => wish($made, [$one()], ['limits' => ['memory' => 9_000_000, 'disk' => 2000, 'cpu' => 100, 'swap' => 0, 'io' => 500, 'databases' => 0, 'backups' => 1, 'ports' => 2]]),
        'a port of another node' => wish($made, [$one(['port' => Allocation::query()->where('node_id', node(2)->id)->value('id')])]),
        'a taken port' => wish($made, [$one(['port' => server($admin)->allocation_id, 'node' => null])]),
        'the same port twice' => wish($made, [$one(['port' => $port = Allocation::query()->where('node_id', $small->id)->value('id')]), $one(['port' => $port])]),
        'an egg it is not for' => wish($made, [$one()], ['egg' => egg('Vanilla Minecraft')->id]),
        'an owner who is not there' => wish($made, [$one(['owner' => 999999])]),
        'a node that is not there' => wish($made, [$one(['node' => 999999])]),
        'no name' => wish($made, [$one(['name' => ''])]),
        'too many' => wish($made, array_fill(0, 51, $one())),
        'none' => wish($made, []),
        'another template\'s version' => wish($made, [$one()], ['version' => $made->version_id + 100000]),
        'half a million of memory on what is left' => wish($made, [$one()], ['limits' => ['memory' => -5, 'disk' => 2000, 'cpu' => 100, 'swap' => 0, 'io' => 500, 'databases' => 0, 'backups' => 1, 'ports' => 2]]),
    ] as $what => $wish) {
        [$code] = $try($wish);
        is($what, true, $code >= 400 && $code < 500) || print("  $code\n");
    }
    $small->update(['maintenance_mode' => true]);
    is('a node in maintenance', true, $try(wish($made, [$one()]))[0] >= 400);
    is('nothing was made', $before + 1, Server::query()->count());
});

test('broken off at every request', function (): void {
    [$admin, $made] = ready();
    $times = 0;
    foreach (['before', 'after', 'die'] as $how) {
        for ($at = 1; $at < 40; $at++) {
            $node = node(2);
            $count = Server::query()->count();
            $ids = begin($admin, wish($made, [['name' => "Broken $how $at", 'owner' => $admin->id, 'node' => $node->id]]));
            [Wings::$break, Wings::$how, Wings::$count] = [$at, $how, 0];
            if ($how === 'die') {
                DB::disconnect();
                $child = pcntl_fork();
                if ($child === 0) {
                    grow($ids);
                    exec('true');
                    touch("/tmp/over-$ids[0]");
                    posix_kill(getmypid(), SIGKILL);
                }
                pcntl_waitpid($child, $status);
                DB::reconnect();
                $over = is_file("/tmp/over-$ids[0]");
            }
            if ($how === 'die') {
                Wings::$break = 0;
            }
            [$job] = grow($ids);
            $how === 'die' || $over = Wings::$count < $at;
            Wings::$break = 0;
            // The panel itself takes a server back that its node did not answer for: then "try again" makes it.
            if ($job->status === 'failed') {
                is("$how at $at: again", 200, ask($admin, 'POST', BASE."/jobs/$job->id/again")[0]);
                DB::table('jobs')->delete();
                [$job] = grow($ids);
            }
            $server = Server::query()->find($job->server_id);
            is("$how at $at", ['done', true, 1], [$job->status, $server !== null && whole_server($server), Server::query()->count() - $count]) || print("  $job->step $job->note $job->detail ".json_encode($server === null ? null : files($server, true))."\n");
            $times++;
            if ($over) {
                break;
            }
        }
    }
    echo "$times breaks\n";
});

test('the game does not install', function (): void {
    [$admin, $made] = ready();
    $node = node(2);
    $wish = wish($made, [['name' => 'Fails', 'owner' => $admin->id, 'node' => $node->id]]);
    [$job] = grow(begin($admin, $wish), 'no');
    is('said', ['failed', 'install', 'install_failed'], [$job->status, $job->step, $job->note]);
    is('the server is still there', true, Server::query()->whereKey($job->server_id)->exists());
    is('again', 200, ask($admin, 'POST', BASE."/jobs/$job->id/again")[0]);
    Server::query()->whereKey($job->server_id)->update(['status' => null]);
    [$job] = grow([$job->id]);
    is('done after again', ['done', true], [$job->status, whole_server(Server::query()->find($job->server_id))]);
    is('done cannot be tried again', true, ask($admin, 'POST', BASE."/jobs/$job->id/again")[0] >= 400);
    is('done cannot be thrown away', true, ask($admin, 'DELETE', BASE."/jobs/$job->id?server=1")[0] >= 400);
    is('its server stays', true, Server::query()->whereKey($job->server_id)->exists());

    [$job] = grow(begin($admin, wish($made, [['name' => 'Goes', 'owner' => $admin->id, 'node' => node(2)->id]])), 'no');
    is('off the list, with its server', 200, ask($admin, 'DELETE', BASE."/jobs/$job->id", ['server' => true])[0]);
    is('both are gone', [false, false], [Server::query()->whereKey($job->server_id)->exists(), Job::query()->whereKey($job->id)->exists()]);
    [$job] = grow(begin($admin, wish($made, [['name' => 'Stays', 'owner' => $admin->id, 'node' => node(2)->id]])), 'no');
    is('off the list only', 200, ask($admin, 'DELETE', BASE."/jobs/$job->id")[0]);
    is('the server stays', true, Server::query()->whereKey($job->server_id)->exists());
});

test('no longer an administrator', function (): void {
    [, $made] = ready();
    Template::query()->whereKey($made->template_id)->update(['all' => true]);
    $admin = person(true);
    $count = Server::query()->count();
    $ids = begin($admin, wish($made, [['name' => 'Never', 'owner' => $admin->id, 'node' => node(2)->id]]));
    $admin->update(['root_admin' => false]);
    [$job] = grow($ids);
    is('nothing made', ['failed', 'admin', $count], [$job->status, $job->note, Server::query()->count()]);
});

test('the template goes meanwhile', function (): void {
    [$admin, ] = ready();
    $made = make($admin, server($admin, SOURCE, ports: 2));
    $ids = begin($admin, wish($made, [['name' => 'Never', 'owner' => $admin->id, 'node' => node(2)->id]]));
    [$code] = ask($admin, 'DELETE', "/api/client/extensions/templates/$made->template_id");
    is('it is in use', true, $code >= 400) || print("  $code\n");
    [$job] = grow($ids);
    is('and done', 'done', $job->status);
});

test('a template with a database, and the panel has no database host', function (): void {
    $admin = person(true);
    $from = server($admin, ['server.properties' => "server-port=20000\n", 'plugins/A/config.yml' => "database: s1_shop\nusername: u1_abcdefgh\ndb_password: Zq7dbpw9xKw4mPd\n"]);
    $host = Pterodactyl\Models\DatabaseHost::query()->create(['name' => 'h'.random_int(1, 999999), 'host' => '127.0.0.9', 'port' => 3306, 'username' => 'x', 'password' => encrypt('y'), 'node_id' => null]);
    Pterodactyl\Models\Database::query()->create(['server_id' => $from->id, 'database_host_id' => $host->id, 'database' => 's1_shop', 'username' => 'u1_abcdefgh', 'remote' => '%', 'password' => encrypt('Zq7dbpw9xKw4mPd'), 'max_connections' => 0]);
    $made = make($admin, $from, ['modes' => (object) []]);
    is('made', ['done', 1], [$made->status, Version::query()->find($made->version_id)->facts['databases']]);
    Pterodactyl\Models\Database::query()->where('database_host_id', $host->id)->delete();
    $host->delete();
    $wish = wish($made, [['name' => 'D', 'owner' => $admin->id, 'node' => node(4)->id, 'port' => null, 'values' => (object) []]]);
    $before = Server::query()->count();
    foreach (['/new/check', '/new'] as $where) {
        [$code, $said] = ask($admin, 'POST', BASE.$where, $wish);
        is('said before '.$where, [true, 'no_database_host'], [$code >= 400 && $code < 500, $said['word'] ?? null]);
    }
    is('nothing was made', $before, Server::query()->count());
});

// Every job of the schedule asks first: with nothing set up none of them runs.
$schedule = new Illuminate\Console\Scheduling\Schedule();
app(Pterodactyl\Services\Extensions\ExtensionConsoleRegistry::class)->schedule($schedule);
$job = fn (string $name) => collect($schedule->events())->first(fn ($event): bool => $event->description === $name);
$asks = fn (): array => [$job('templates:clock')->filtersPass(app()), $job('templates:tidy')->filtersPass(app())];
DB::beginTransaction();
Job::query()->delete();
Version::query()->delete();
Template::query()->delete();
DB::table('tplx_pictures')->delete();
$folders = Illuminate\Support\Facades\File::isDirectory($work = Templates\Store::usual().'/work') ? Illuminate\Support\Facades\File::directories($work) : [];
foreach ($folders as $folder) {
    Illuminate\Support\Facades\File::deleteDirectory($folder);
}
is('nothing set up, no job runs', [false, false], $asks());
DB::rollBack();
is('templates are there, the hour tidies', true, $asks()[1]);
is('not at the full hour with all the others', false, str_starts_with($job('templates:tidy')->expression, '0 '));
// The tidying asks nodes and the store outside: the planner only hands it to the queue, one at a time.
Illuminate\Support\Facades\Bus::fake();
app(Illuminate\Bus\UniqueLock::class, ['cache' => app('cache.store')])->release(new Templates\Tidy());
$job('templates:tidy')->run(app());
$job('templates:tidy')->run(app());
is('handed to the queue, once', 1, Illuminate\Support\Facades\Bus::dispatched(Templates\Tidy::class)->count());
is('one at a time, and it ends before the worker stops it', [true, true], [new Templates\Tidy() instanceof Illuminate\Contracts\Queue\ShouldBeUnique, (new Templates\Tidy())->timeout < 60]);
app(Illuminate\Bus\UniqueLock::class, ['cache' => app('cache.store')])->release(new Templates\Tidy());

done();

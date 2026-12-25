<?php

// Every address, asked by everybody: the owner, a helper with each right alone and with all but one, a stranger, an administrator, a key for programs.
declare(strict_types=1);

require __DIR__.'/kit.php';

use Pterodactyl\Models\Backup;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Templates\Guard;
use Templates\Job;
use Templates\Options;
use Templates\Person;
use Templates\Template;
use Templates\Work;
use Templates\Worker;

const HOME = '/api/client/extensions/templates';
const ADMIN = '/api/admin/extensions/templates';
const MAKE = ['ext.templates.view', 'ext.templates.make', 'file.read', 'file.read-content'];
const PUT = ['ext.templates.view', 'ext.templates.put', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete'];
const ALL = [...MAKE, 'ext.templates.put', 'file.create', 'file.update', 'file.delete', 'startup.read', 'startup.update', 'startup.docker-image', 'schedule.read', 'schedule.create', 'schedule.update', 'schedule.delete', 'database.read', 'database.create', 'control.stop', 'control.start'];

/** What a server's addresses need. The body is made anew each time; "look" and "template" are filled in. @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: list<string>}> */
function doors(): array
{
    $put = fn (array $with = []): array => $with + ['template' => 'template', 'version' => 'version', 'press' => 'press', 'files' => true, 'start' => false, 'tasks' => false, 'databases' => false, 'aside' => false, 'stop' => false, 'run' => false, 'values' => (object) []];
    $make = fn (array $with = []): array => $with + ['look' => 'look', 'press' => 'press', 'name' => 'X', 'kinds' => (object) [], 'paths' => (object) [], 'start' => false, 'tasks' => [], 'modes' => (object) [], 'released' => []];

    return [
        ['GET', '', [], ['ext.templates.view']],
        ['GET', '/now', [], ['ext.templates.view']],
        ['POST', '/look', [], MAKE],
        ['GET', '/look/{look}', [], MAKE],
        ['POST', '/make', $make(), MAKE],
        ['POST', '/make', $make(['start' => true]), [...MAKE, 'startup.read']],
        ['POST', '/make', $make(['tasks' => ['task']]), [...MAKE, 'schedule.read']],
        ['POST', '/check', ['template' => 'template'], PUT],
        ['POST', '/put', $put(), PUT],
        ['POST', '/put', $put(['start' => true]), [...PUT, 'startup.read', 'startup.update']],
        ['POST', '/put', $put(['tasks' => true]), [...PUT, 'schedule.read', 'schedule.create', 'schedule.update']],
        ['POST', '/put', $put(['stop' => true]), [...PUT, 'control.stop', 'control.start']],
        ['POST', '/put', $put(['run' => true]), [...PUT, 'control.stop', 'control.start']],
    ];
}

/** @return array{User, Server, Job, int} owner, server, a template for everybody, a schedule */
function world(): array
{
    $anna = person();
    $one = server($anna, ['a.yml' => 'a: 1']);
    $schedule = Schedule::query()->create(['server_id' => $one->id, 'name' => 'S', 'cron_minute' => '1', 'cron_hour' => '*', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '*', 'is_active' => true, 'only_when_online' => true]);
    $made = make($anna, $one, ['tasks' => [$schedule->id]]);
    Template::query()->whereKey($made->template_id)->update(['all' => true]);

    return [$anna, $one, $made, $schedule->id];
}

/** Asks one address as somebody and says the number; whatever it began is thrown away. */
function knock(User $who, Server $server, array $door, Job $made, int $task): int
{
    Job::query()->where('server_id', $server->id)->delete();
    $look = Job::query()->create(['kind' => 'look', 'server_id' => $server->id, 'user_id' => $who->id, 'status' => 'waiting', 'step' => 'read', 'steps' => ['list', 'read'], 'data' => []]);
    file_put_contents(Templates\Store::desk($look->id).'/look.json', json_encode(['todo' => [], 'files' => [['a.yml', 4, 'settings', 0]], 'shut' => [], 'worlds' => [], 'finds' => [], 'read' => 1, 'unread' => []]));
    $body = json_decode(str_replace(['"template":"template"', '"version":"version"', '"press"', '"look":"look"', '"task"'], ["\"template\":$made->template_id", "\"version\":$made->version_id", '"press"', "\"look\":$look->id", (string) $task], (string) json_encode($door[2])), true);
    if (isset($body['press'])) {
        $body['press'] = press();
    }
    [$code, $answer] = ask($who, $door[0], at($server, str_replace('{look}', (string) $look->id, $door[1])), $body);
    if ($code >= 500) {
        echo json_encode($answer), "\n";
    }
    Job::query()->where('server_id', $server->id)->delete();
    Templates\Store::clearDesk($look->id);

    return $code;
}

test('the addresses of a server', function (): void {
    [$anna, $one, $made, $task] = world();
    [$admin, $stranger] = [person(true), person()];
    $asked = 0;
    foreach (doors() as $door) {
        $name = "$door[0] $door[1] ".implode(' ', array_keys(array_filter($door[2], fn ($value) => $value === true || is_array($value) && $value !== [])));
        is("$name: owner", true, knock($anna, $one, $door, $made, $task) < 300);
        is("$name: administrator", true, knock($admin, $one, $door, $made, $task) < 300);
        is("$name: stranger", 404, knock($stranger, $one, $door, $made, $task));
        is("$name: nobody", 401, ask(null, $door[0], at($one, str_replace('{look}', '1', $door[1])))[0]);
        is("$name: with just what it needs", true, knock(helper($one, $door[3]), $one, $door, $made, $task) < 300);
        is("$name: with every other right", 403, knock(helper($one, ['websocket.connect', 'user.read', ...array_values(array_diff(ALL, [$door[3][count($door[3]) - 1]]))]), $one, $door, $made, $task));
        foreach (count($door[3]) > 1 ? $door[3] : [] as $missing) {
            is("$name: without $missing", 403, knock(helper($one, array_values(array_diff(ALL, [$missing]))), $one, $door, $made, $task));
            $asked++;
        }
        foreach (array_diff(ALL, count($door[3]) === 1 ? $door[3] : []) as $single) {
            is("$name: only $single", 403, knock(helper($one, [$single]), $one, $door, $made, $task));
            $asked++;
        }
    }
    echo "$asked single rights\n";
});

test('back and stop', function (): void {
    [$anna, $one, $made] = world();
    $two = server($anna, ['a.yml' => 'old']);
    put($anna, $two, $made);
    $back = fn (array $without): int => ask(helper($two, array_values(array_diff(ALL, $without))), 'POST', at($two, '/back'))[0];
    foreach ([...PUT, 'startup.update', 'schedule.delete'] as $right) {
        is("back without $right", 403, $back([$right]));
    }
    is('back with the rights', 202, $back([]));
    is('stop by somebody who only looks', 403, ask(helper($two, ['ext.templates.view']), 'POST', at($two, '/cancel'))[0]);
    is('stop by a stranger', 404, ask(person(), 'POST', at($two, '/cancel'))[0]);
    is('stop by somebody who may put on', true, in_array(ask(helper($two, PUT), 'POST', at($two, '/cancel'))[0], [200, 422], true));
});

test('templates of others', function (): void {
    [$anna, $one, $made] = world();
    Template::query()->whereKey($made->template_id)->update(['all' => false]);
    [$ben, $eve, $admin] = [person(), person(), person(true)];
    $id = $made->template_id;
    $v = $made->version_id;
    $change = ['name' => 'Y', 'note' => '', 'eggs' => [egg()->id]];
    $read = [['GET', "/$id"], ['GET', "/$id/versions/$v/files"]];
    $write = [['GET', "/$id/people"], ['PUT', "/$id", $change], ['POST', "/$id/people", ['address' => 'x@example.test']], ['DELETE', "/$id/people/1"], ['DELETE', "/$id/versions/$v"], ['GET', "/$id/versions/$v/export"], ['DELETE', "/$id"]];
    $to = fn (User $who, array $door): int => ask($who, $door[0], HOME.$door[1], $door[2] ?? [])[0];
    foreach ([...$read, ...$write] as $door) {
        is("$door[0] $door[1]: a stranger learns nothing", 404, $to($eve, $door));
        is("$door[0] $door[1]: nobody", 401, ask(null, $door[0], HOME.$door[1])[0]);
    }
    is('not in the list of a stranger', false, in_array($id, array_column(get($eve, 'GET', HOME)['templates'], 'id'), true));
    $said = get($anna, 'POST', HOME."/$id/people", ['address' => strtoupper($ben->email)]);
    $nobody = get($anna, 'POST', HOME."/$id/people", ['address' => 'nobody@example.test']);
    is('nobody learns who has an account', [array_keys($said['people'][0]), array_keys($nobody['people'][1])], [['id', 'address'], ['id', 'address']]);
    foreach ($read as $door) {
        is("$door[0] $door[1]: shared with", 200, $to($ben, $door));
    }
    foreach ($write as $door) {
        is("$door[0] $door[1]: shared with, but not theirs", 403, $to($ben, $door));
    }
    is('it goes onto their own server', 202, ask($ben, 'POST', at($bens = server($ben, []), '/put'), ['template' => $id, 'version' => $v, 'press' => press(), 'files' => true, 'start' => false, 'tasks' => false, 'databases' => false, 'aside' => false, 'stop' => false, 'run' => false, 'values' => (object) []])[0]);
    Job::query()->where('server_id', $bens->id)->delete();
    $person = Person::query()->where('user_id', $ben->id)->value('id');
    get($anna, 'DELETE', HOME."/$id/people/$person");
    is('no longer shared', 404, $to($ben, $read[0]));
    $other = make($eve, server($eve, ['b' => 'x']));
    is('a version of another template', 404, ask($eve, 'GET', HOME."/$other->template_id/versions/$v/files")[0]);
    is('the people of another template', $before = Person::query()->count(), (function () use ($eve, $other) {
        ask($eve, 'DELETE', HOME."/$other->template_id/people/".Person::query()->value('id'));

        return Person::query()->count();
    })());
    is('the owner', [200, 200, 200], [$to($anna, $read[0]), $to($anna, $read[1]), $to($anna, $write[1])]);
    is('an administrator', [200, 200], [$to($admin, $read[0]), $to($admin, $write[1])]);
    is('an egg nobody here knows', 422, ask($anna, 'PUT', HOME."/$id", ['eggs' => [egg('Vanilla Minecraft')->id]] + $change)[0]);
    is('the only version', 'last_version', ask($anna, 'DELETE', HOME."/$id/versions/$v")[1]['word']);
    $busy = Job::query()->create(['kind' => 'put', 'user_id' => $anna->id, 'server_id' => $one->id, 'template_id' => $id, 'version_id' => $v, 'status' => 'running', 'step' => 'send', 'steps' => ['send'], 'data' => []]);
    is('one in use', 'in_use', ask($anna, 'DELETE', HOME."/$id")[1]['word']);
    $busy->delete();
    foreach (['share' => $write[2], 'export' => $write[5]] as $what => $door) {
        Options::save([$what => false]);
        is("$what is switched off", 403, $to($anna, $door));
        Options::save([$what => true]);
    }
    Options::save(['make' => false]);
    is('making is switched off', [403, 202], [ask($anna, 'POST', at($one, '/look'))[0], ask($admin, 'POST', at($one, '/look'))[0]]);
    Options::save(['make' => true]);
    get($anna, 'DELETE', HOME."/$id");
    is('deleted', [404, []], [$to($anna, $read[0]), glob(Templates\Store::root()."/$id/*")]);
});

test('administrators only', function (): void {
    [$anna, , $made] = world();
    $admin = person(true);
    $id = $made->template_id;
    $doors = [['GET', '/'], ['GET', '/options'], ['GET', "/new?template=$id"], ['GET', '/people?word=a'], ['GET', '/jobs'], ['PUT', '/options'], ['POST', '/test'], ['PUT', "/$id"], ['POST', "/$id/picture"], ['DELETE', "/$id/picture"], ['POST', '/new/check'], ['POST', '/new'], ['POST', '/jobs/1/again'], ['DELETE', '/jobs/1']];
    $key = $admin->createToken('templates test', null);
    $bearer = ['AUTHORIZATION' => "Bearer {$key->accessToken->identifier}{$key->plainTextToken}"];
    foreach ($doors as $n => [$method, $path]) {
        is("$method $path: somebody", 403, ask($anna, $method, ADMIN.$path)[0]);
        is("$method $path: nobody", 401, ask(null, $method, ADMIN.$path)[0]);
        $code = ask(null, $method, ADMIN.$path, [], $bearer)[0];
        is("$method $path: a key for programs", true, $n < 5 ? $code !== 500 : in_array($code, [401, 403], true)) || print("  $code\n");
    }
    is('an administrator reads', [200, 200, 200, 200, 200], array_map(fn ($door) => ask($admin, $door[0], ADMIN.$door[1])[0], array_slice($doors, 0, 5)));
    // A key of a person reaches what the person reaches.
    $own = $anna->createToken('templates test', null);
    $mine = ['AUTHORIZATION' => "Bearer {$own->accessToken->identifier}{$own->plainTextToken}"];
    is('a key of a person', [200, 404, 403], [ask(null, 'GET', HOME, [], $mine)[0], ask(null, 'GET', HOME.'/999999', [], $mine)[0], ask(null, 'GET', ADMIN.'/', [], $mine)[0]]);
    $secret = 's3-Secret-000111';
    [$code, $answer] = ask($admin, 'PUT', ADMIN.'/options', ['s3' => ['address' => 'https://s3.example.test', 'bucket' => 'b', 'region' => 'r', 'key' => 'k', 'in_path' => true], 'secret' => $secret] + Options::START);
    is('the settings are kept', 200, $code) || print(json_encode($answer)."\n");
    is('the secret key is never said', false, str_contains((string) json_encode([$answer, ask($admin, 'GET', ADMIN.'/options')[1]]), $secret));
    is('nor lies there openly', false, str_contains((string) json_encode(Illuminate\Support\Facades\DB::table('tplx_options')->get()), $secret));
    foreach (['/etc', '/app/public', '/app', 'relative', '/tmp/../etc', '/app/public/x'] as $folder) {
        is("the folder $folder", 422, ask($admin, 'PUT', ADMIN.'/options', ['folder' => $folder] + Options::START)[0]);
    }
});

test('the right is gone before the work begins', function (): void {
    [$anna, $one] = world();
    $two = server($anna, ['a.yml' => 'old']);
    $made = make($anna, $one);
    foreach (['put' => ['template' => $made->template_id, 'version' => $made->version_id, 'press' => 'x', 'files' => true, 'start' => false, 'tasks' => false, 'databases' => false, 'aside' => false, 'stop' => true, 'run' => false, 'values' => (object) []], 'look' => []] as $what => $body) {
        Template::query()->whereKey($made->template_id)->update(['all' => true]);
        $helper = helper($two, ALL);
        $id = get($helper, 'POST', at($two, "/$what"), isset($body['press']) ? ['press' => press()] + $body : $body)['id'];
        Subuser::query()->where('user_id', $helper->id)->delete();
        $job = run($id);
        is("$what stops", ['failed', true, ['a.yml' => 'old']], [$job->status, str_starts_with((string) $job->note, 'right_'), files($two, true)]);
    }
    // The template itself is no longer shared.
    $ben = person();
    $bens = server($ben, []);
    $id = get($ben, 'POST', at($bens, '/put'), ['press' => press()] + ['template' => $made->template_id, 'version' => $made->version_id, 'files' => true, 'start' => false, 'tasks' => false, 'databases' => false, 'aside' => false, 'stop' => false, 'run' => false, 'values' => (object) []])['id'];
    Template::query()->whereKey($made->template_id)->update(['all' => false]);
    $job = run($id);
    is('a template that is no longer theirs', ['failed', 'template', []], [$job->status, $job->note, files($bens, true)]);
});

test('a task of a template needs the right for what it does', function (): void {
    $anna = person();
    $one = server($anna, ['a.yml' => 'a: 1']);
    $schedule = Schedule::query()->create(['server_id' => $one->id, 'name' => 'Nightly', 'cron_minute' => '1', 'cron_hour' => '*', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '*', 'is_active' => true, 'only_when_online' => true]);
    foreach ([['command', 'op somebody'], ['power', 'restart'], ['backup', '']] as $n => [$action, $payload]) {
        Pterodactyl\Models\Task::query()->create(['schedule_id' => $schedule->id, 'sequence_id' => $n + 1, 'action' => $action, 'payload' => $payload, 'time_offset' => 0]);
    }
    $made = make($anna, $one, ['tasks' => [$schedule->id]]);
    $two = server($anna, ['a.yml' => 'old']);
    $needs = [...PUT, 'schedule.read', 'schedule.create', 'schedule.update', 'control.console', 'control.restart', 'backup.create'];
    $wish = fn (): array => ['template' => $made->template_id, 'version' => $made->version_id, 'press' => press(), 'files' => false, 'start' => false, 'tasks' => true, 'databases' => false, 'aside' => false, 'stop' => false, 'run' => false, 'values' => (object) []];
    Template::query()->whereKey($made->template_id)->update(['all' => true]);
    foreach (['schedule.update', 'control.console', 'control.restart', 'backup.create'] as $missing) {
        $helper = helper($two, array_values(array_diff($needs, [$missing])));
        is("tasks without $missing", [403, false], [ask($helper, 'POST', at($two, '/put'), $wish())[0], get($helper, 'POST', at($two, '/check'), ['template' => $made->template_id])['may_tasks']]);
    }
    is('no task was made', 0, $two->schedules()->count());
    $helper = helper($two, $needs);
    is('with every right for them', true, get($helper, 'POST', at($two, '/check'), ['template' => $made->template_id])['may_tasks']);
    $id = get($helper, 'POST', at($two, '/put'), $wish())['id'];
    Subuser::query()->where('user_id', $helper->id)->where('server_id', $two->id)->update(['permissions' => json_encode(array_values(array_diff($needs, ['control.console'])))]);
    $job = run($id);
    is('the right is gone before the work begins', ['failed', 'right_plan', 0], [$job->status, $job->note, $two->schedules()->count()]);
    is('and with it all is made', ['done', 3], [run(get(helper($two, $needs), 'POST', at($two, '/put'), $wish())['id'])->status, $two->schedules()->first()->tasks()->count()]);
});

test('suspended, or closed by Plans, before the work begins', function (): void {
    [$anna] = world();
    $two = server($anna, ['a.yml' => 'a: 1']);
    foreach (['look' => fn (): int => get($anna, 'POST', at($two, '/look'))['id'], 'make' => function () use ($anna, $two): int {
        $look = run(get($anna, 'POST', at($two, '/look'))['id']);

        return get($anna, 'POST', at($two, '/make'), ['look' => $look->id, 'press' => press(), 'name' => 'X', 'kinds' => (object) [], 'paths' => (object) [], 'start' => false, 'tasks' => [], 'modes' => (object) [], 'released' => []])['id'];
    }] as $what => $begin) {
        $id = $begin();
        Server::query()->whereKey($two->id)->update(['status' => 'suspended']);
        $job = run($id);
        is("$what of a suspended server", ['failed', 'server_busy'], [$job->status, $job->note]);
        Server::query()->whereKey($two->id)->update(['status' => null]);
    }
});

/** A template whose start differs from a new server: a build number and another image. @return array{User, Job, Egg, string, string} owner, template, egg, image of a new server, image of the template */
function other_start(): array
{
    $anna = person();
    $one = server($anna, ['a.yml' => 'a: 1']);
    [$new, $other] = array_values($one->egg->docker_images);
    $one->update(['image' => $other]);
    ServerVariable::query()->where('server_id', $one->id)->where('variable_id', $one->egg->variables->firstWhere('env_variable', 'BUILD_NUMBER')->id)->update(['variable_value' => '123']);
    $made = make($anna, $one);
    Template::query()->whereKey($made->template_id)->update(['all' => true]);

    return [$anna, $made, $one->egg, $new, $other];
}

test('taking back gives nobody what they may not do by hand', function (): void {
    [$anna, $made, $egg, $new, $other] = other_start();
    $admin = person(true);
    $build = $egg->variables->firstWhere('env_variable', 'BUILD_NUMBER');
    $lock = fn (bool $locked) => EggVariable::query()->whereKey($build->id)->update(['user_editable' => ! $locked]);
    $rights = [...PUT, 'startup.read', 'startup.update', 'startup.docker-image'];
    $value = fn (Server $server): array => [(string) ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $build->id)->value('variable_value'), $server->refresh()->image];
    $back = fn (User $who, Server $server): array => ask($who, 'POST', at($server, '/back'));
    $wish = ['start' => true];
    $on = function (User $by) use ($anna, $made, $wish): Server {
        $two = server($anna, ['a.yml' => 'old']);
        put($by, $two, $made, $wish)->status === 'done' || throw new RuntimeException('not put on');

        return $two;
    };

    // An administrator puts on what only an administrator may set.
    $lock(true);
    $two = $on($admin);
    is('it was set', ['123', $other], $value($two));
    foreach (['a helper without the image' => helper($two, [...PUT, 'startup.read', 'startup.update']), 'a helper with it' => helper($two, $rights), 'the owner' => $anna] as $who => $person) {
        [$code, $answer] = $back($person, $two);
        is("$who cannot take it back", [403, 'back_locked'], [$code, $answer['word'] ?? null]);
        is("$who: nothing changed", [['123', $other], 'a: 1'], [$value($two), files($two)['a.yml']]);
        is("$who: no button, and why", [false, true], [get($person, 'GET', at($two))['kept']['can'], str_contains((string) get($person, 'GET', at($two))['kept']['why'], $build->name)]);
    }
    is('an administrator can', ['done', ['latest', $new]], [run(get($admin, 'POST', at($two, '/back'))['id'])->status, $value($two)]);
    $lock(false);

    // Somebody with the image right puts on; somebody without it takes back.
    $two = $on($anna);
    $without = helper($two, [...PUT, 'startup.read', 'startup.update']);
    [$code, $answer] = $back($without, $two);
    is('the image needs its right', [403, 'back_locked', ['123', $other]], [$code, $answer['word'] ?? null, $value($two)]);
    is('with the right it goes', ['done', ['latest', $new]], [run(get(helper($two, $rights), 'POST', at($two, '/back'))['id'])->status, $value($two)]);

    // Locked between putting on and taking back, and again between the press and the work.
    $two = $on($anna);
    $helper = helper($two, $rights);
    $lock(true);
    is('locked meanwhile', 403, $back($helper, $two)[0]);
    $lock(false);
    $id = get($helper, 'POST', at($two, '/back'))['id'];
    $lock(true);
    $job = run($id);
    is('locked before the work begins', ['failed', 'back_locked', ['123', $other], 'a: 1'], [$job->status, $job->note, $value($two), files($two)['a.yml']]);

    // What somebody changed after the put, and this person may not: left, and said.
    ServerVariable::query()->where('server_id', $two->id)->where('variable_id', $build->id)->update(['variable_value' => '456']);
    $job = run(get($helper, 'POST', at($two, '/back'))['id']);
    is('left and said', ['done', ['456', $new], 1], [$job->status, $value($two), $job->has('told')['locked_kept'] ?? 0]);
    $lock(false);

    // The image of before is not allowed for this game any more.
    $two = $on($anna);
    $images = $egg->docker_images;
    Egg::query()->whereKey($egg->id)->update(['docker_images' => json_encode(array_diff($images, [$new]))]);
    $job = run(get($anna, 'POST', at($two, '/back'))['id']);
    is('the old image is gone', ['done', ['latest', $other], 1], [$job->status, $value($two), $job->has('told')['image_kept'] ?? 0]);
    Egg::query()->whereKey($egg->id)->update(['docker_images' => json_encode($images)]);
});

/** A table as a neighbour extension has it, when this panel has not got that extension. Returns what takes it away again. */
function neighbour(string $table, string $by, mixed $of): Closure
{
    $made = ! Schema::hasTable($table);
    $made && Schema::create($table, function (Blueprint $columns) use ($by): void {
        $columns->increments('id');
        $columns->string($by, 40);
        $columns->string('status', 12);
        $columns->timestamp('updated_at')->nullable();
    });
    $id = DB::table($table)->insertGetId([$by => $of, 'status' => 'running', 'updated_at' => now()]);

    return function () use ($table, $id, $made): void {
        $made ? Schema::dropIfExists($table) : DB::table($table)->where('id', $id)->delete();
    };
}

test('a neighbour at work on the files: nothing is begun, and nothing moved', function (): void {
    $anna = person();
    $one = server($anna, ['a.yml' => 'new', 'b.yml' => 'b']);
    $made = make($anna, $one, ['modes' => (object) []]);
    $two = server($anna, ['a.yml' => 'old']);
    $wish = ['template' => $made->template_id, 'version' => $made->version_id, 'press' => press(), 'files' => true, 'start' => true, 'tasks' => false, 'databases' => false, 'aside' => false, 'stop' => true, 'run' => false, 'values' => (object) []];
    $word = fn (array $answer): ?string => $answer[1]['word'] ?? null;
    foreach (['eggsx_changes' => 'server_id', 'savex_jobs' => 'server_id', 'versions_changes' => 'server_id', 'worldx_jobs' => 'server_id', 'rusttools_wipes' => 'server_id', 'impo_imports' => 'server_id', 'market_changes' => 'server_id', 'bakplus_runs' => 'uuid'] as $table => $by) {
        $gone = neighbour($table, $by, $by === 'uuid' ? $two->uuid : $two->id);
        is("put while $table", 'server_busy', $word(ask($anna, 'POST', at($two, '/put'), ['press' => press()] + $wish)));
        is("look while $table", 'server_busy', $word(ask($anna, 'POST', at($two, '/look'))));
        $gone();
    }
    $backup = Backup::factory()->create(['server_id' => $two->id, 'completed_at' => null, 'is_successful' => false]);
    is('put while a backup is made', 'server_busy', $word(ask($anna, 'POST', at($two, '/put'), ['press' => press()] + $wish)));
    is('looking only reads', 200, ask($anna, 'POST', at($two, '/look'))[0] < 300 ? 200 : 0);
    Job::query()->where('server_id', $two->id)->delete();
    $backup->delete();

    // Begun after the press and before the first file moves.
    $job = get($anna, 'POST', at($two, '/put'), ['press' => press()] + $wish)['id'];
    $gone = neighbour('eggsx_changes', 'server_id', $two->id);
    $done = run($job);
    $gone();
    is('the job says so and nothing moved', ['failed', 'server_busy', 'old', false], [$done->status, $done->note, files($two)['a.yml'] ?? null, isset(files($two)['b.yml'])]);
});

test('the game of the server changed meanwhile: nothing of the old one is put or brought back', function (): void {
    [$anna, $made] = other_start();
    $egg = egg('Vanilla Minecraft');
    $two = server($anna, ['a.yml' => 'old']);
    $wish = ['template' => $made->template_id, 'version' => $made->version_id, 'press' => press(), 'files' => true, 'start' => false, 'tasks' => false, 'databases' => false, 'aside' => false, 'stop' => true, 'run' => false, 'values' => (object) []];
    $job = get($anna, 'POST', at($two, '/put'), $wish)['id'];
    $was = $two->egg_id;
    $two->update(['egg_id' => $egg->id]);
    $done = run($job);
    is('not put', ['failed', 'egg'], [$done->status, $done->note]);

    $two->update(['egg_id' => $was]);
    $done = put($anna, $two, $made, ['start' => false, 'tasks' => false]);
    is('put', 'done', $done->status);
    $two->update(['egg_id' => $egg->id]);
    [$code, $said] = ask($anna, 'POST', at($two, '/back'));
    is('not brought back onto another game', [422, 'egg_changed'], [$code, $said['word'] ?? null]);
    $two->update(['egg_id' => $was]);
    is('back on its game it can', 'done', run(get($anna, 'POST', at($two, '/back'))['id'])->status);

    // Looked at as one game, made as another.
    $look = run(get($anna, 'POST', at($two, '/look'))['id']);
    $two->update(['egg_id' => $egg->id]);
    [, $said] = ask($anna, 'POST', at($two, '/make'), ['look' => $look->id, 'press' => press(), 'name' => 'Other', 'kinds' => (object) [], 'paths' => (object) [], 'start' => true, 'tasks' => [], 'modes' => (object) [], 'released' => []]);
    is('not made from another game', 'look_gone', $said['word'] ?? null);
});

done();

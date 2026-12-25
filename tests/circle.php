<?php

// A server becomes a template, the template goes onto another server, and back. With everything a server has.
declare(strict_types=1);

require __DIR__.'/kit.php';
use Pterodactyl\Models\EggVariable;

use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\Task;
use Templates\Job;
use Templates\Template;
use Templates\Version;

/** Made up. No two are the same, so that each can be looked for. */
const SECRETS = ['rcon' => 'rC0n-pw-771', 'velocity' => 'veloCity8842x', 'token' => 'tok3n_AAbb99zz', 'mysql' => 'mySql!pw#55aa', 'hook' => 'https://chat.example.com/api/webhooks/123456789012/abcdefGHIJKLmnop1234', 'env' => 'env-S3cret-0099', 'task' => 'taskPass-4411x'];

function files_of_a_server(): array
{
    return [
        'server.properties' => "motd=Welcome to one\nlevel-seed=4242\nserver-port=20000\nquery.port=20001\nenable-rcon=true\nrcon.password=".SECRETS['rcon']."\nmax-players=20\n",
        'config/paper-global.yml' => "proxies:\n  velocity:\n    enabled: true\n    secret: ".SECRETS['velocity']."\n",
        'plugins/A.jar' => "PK\3\4\0\0".str_repeat("\0\1\2", 5000),
        'plugins/A/config.yml' => "token: '".SECRETS['token']."'\nmysql:\n  host: db.example.com\n  username: mainuser1\n  password: \"".SECRETS['mysql']."\"\nurl: ".SECRETS['hook']."\nlimit: 5\n",
        'plugins/A/readme.txt' => 'The admin once wrote '.SECRETS['token'].' here',
        'plugins/A/blob.bin' => "\0\0\0".SECRETS['velocity']."\0\0",
        'plugins/A/ein sehr langer Ordnername/'.str_repeat('tief/', 25).'ü.yml' => "a: 1\n",
        'plugins/Essentials/userdata/x.yml' => 'ip: 203.0.113.9',
        'eula.txt' => 'eula=true', 'empty.txt' => '', 'start.sh' => "#!/bin/sh\necho hi\n",
        'world/level.dat' => 'level', 'world/region/r.0.0.mca' => random_bytes(3000), 'world/playerdata/a.dat' => 'p', 'logs/latest.log' => 'x '.SECRETS['rcon'],
        'ops.json' => '[{"name":"somebody"}]', 'cache/x' => 'c', 'server.key' => 'k', '.saves/1/x' => 's', 'node_modules/a/index.js' => 'x', 'version_history.json' => '{"currentVersion":"1.21.4-1-main@abc (MC: 1.21.4)"}',
    ];
}

test('there and back', function (): void {
    $anna = person();
    $one = server($anna, files_of_a_server(), ports: 2);
    chmod(Wings::ROOT."/$one->uuid/start.sh", 0755);
    symlink('/etc/passwd', Wings::ROOT."/$one->uuid/plugins/link.yml");
    $variable = $one->egg->variables->firstWhere('user_editable', true);
    ServerVariable::query()->where('server_id', $one->id)->where('variable_id', $variable->id)->update(['variable_value' => $variable->env_variable === 'SERVER_JARFILE' ? 'custom.jar' : '1.21.4']);
    $schedule = Schedule::query()->create(['server_id' => $one->id, 'name' => 'Say it', 'cron_minute' => '*/5', 'cron_hour' => '*', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '*', 'is_active' => true, 'only_when_online' => true]);
    Task::query()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'login password '.SECRETS['task'], 'time_offset' => 0]);
    Task::query()->create(['schedule_id' => $schedule->id, 'sequence_id' => 2, 'action' => 'command', 'payload' => 'say hi', 'time_offset' => 3]);

    $look = run(get($anna, 'POST', at($one, '/look'))['id']);
    is('the look waits for a person', 'waiting', $look->status);
    $draft = get($anna, 'GET', at($one, "/look/$look->id"));
    foreach (SECRETS as $name => $value) {
        is("the preview does not hold $name", false, str_contains((string) json_encode($draft, JSON_UNESCAPED_SLASHES), $value));
    }
    $kinds = array_column($draft['files'], 2, 0);
    is('kinds', ['settings', 'plugins', 'players', 'world', 'logs', 'keys', 'players'], array_map(fn ($path) => $kinds[$path], ['server.properties', 'plugins/A.jar', 'plugins/Essentials/userdata/x.yml', 'world/region/r.0.0.mca', 'logs/latest.log', 'server.key', 'ops.json']));
    is('not looked into', ['.saves' => 'ours', 'node_modules' => 'packages', 'plugins/link.yml' => 'links'], (function ($all) {
        ksort($all);

        return $all;
    })(array_column($draft['shut'], 2, 0)));
    $finds = array_column($draft['finds'], null, 'key');
    is('secrets with their place', ['rcon.password', 6, 'random', 'ask', 1], [$finds['rcon.password']['key'], $finds['rcon.password']['places'][0][1], $finds['rcon.password']['mode'], $finds['token']['mode'], count($finds['token']['places'])]);
    is('the port', ['port', 1], [$finds['query.port']['kind'], count($finds['query.port']['places'])]);
    is('the version of the game', '1.21.4', $draft['game_version']);

    $motd = $finds['motd']['id'];
    $press = press();
    $wish = ['look' => $look->id, 'press' => $press, 'name' => "My  <b>server</b>\u{202E}", 'note' => 'n', 'kinds' => (object) [], 'paths' => ['plugins/A/readme.txt' => true, 'empty.txt' => false], 'start' => true, 'tasks' => [$schedule->id], 'modes' => [$motd => 'ask'], 'released' => []];
    $first = get($anna, 'POST', at($one, '/make'), $wish);
    is('the same press twice is one job', $first['id'], get($anna, 'POST', at($one, '/make'), $wish)['id']);
    $made = run($first['id']);
    is('made', ['done', null], [$made->status, $made->note]);
    $version = Version::query()->findOrFail($made->version_id);
    $in = packed($version);
    is('what is in it', ['config/paper-global.yml', 'plugins/A.jar', 'plugins/A/config.yml', 'plugins/A/ein sehr langer Ordnername/'.str_repeat('tief/', 25).'ü.yml', 'plugins/A/readme.txt', 'server.properties', 'start.sh'], array_keys($in));
    is('a program byte for byte', true, $in['plugins/A.jar'] === files_of_a_server()['plugins/A.jar']);
    is('the count', [7, array_sum(array_map(strlen(...), $in))], [$version->files, $version->bytes]);
    is('bytes that hold a secret stay out and are named', [['plugins/A/blob.bin', 'secret']], $version->facts['lost']);
    $all = whole($version);
    foreach (SECRETS as $name => $value) {
        is("$name is nowhere in the template", false, str_contains($all, $value) || str_contains($all, addcslashes($value, '/')));
    }
    is('nor the machine and the name for the database', [false, false], [str_contains($all, 'db.example.com'), str_contains($all, 'mainuser1')]);
    is('nor a secret in the row of the job', [null, false], [$made->secret, str_contains((string) json_encode($made->data), 'pw')]);
    is('what is no secret is still there', [true, true], [str_contains($in['plugins/A/config.yml'], 'limit: 5'), str_contains($in['server.properties'], "max-players=20\n")]);
    is('the name is plain', 'My  <b>server</b>', Template::query()->find($made->template_id)->name);
    is('what stayed out is said', [3, 1], [$version->facts['left']['players']['files'] ?? 0, $version->facts['left']['logs']['files'] ?? 0]);

    // Onto another server, which has something of its own.
    $two = server($anna, ['server.properties' => "motd=Old\n", 'plugins/Old.jar' => 'old', 'plugins/A/config.yml' => 'mine: 1', 'other.txt' => 'stays'], ports: 2);
    Pterodactyl\Models\Allocation::query()->where('server_id', $two->id)->orderBy('id')->get()->each(fn ($port, $n) => $port->update(['port' => 31000 + $n]));
    $two->refresh();
    state($two, 'running');
    $before = files($two);
    $check = get($anna, 'POST', at($two, '/check'), ['template' => $made->template_id]);
    is('the preview counts', [5, 2, ['plugins/Old.jar'], true], [$check['files']['new'], $check['files']['over'], $check['beside'], $check['running']]);
    is('nothing was changed by looking', $before, files($two));
    $asked = array_column($check['questions'], 'id', 'key');
    getenv('ONLY') && print(json_encode($check['questions'])."\n");
    is('what is asked for', true, isset($asked['token'], $asked['motd'], $asked['password'], $asked['secret']) && ! isset($asked['rcon.password']));
    is('and what the question holds', false, str_contains((string) json_encode($check), SECRETS['token']));
    $new = ['new"tok\'en: #1', "It's {name} number {n}"];
    is('not while it runs without a word', [422, 'running'], (function ($answer) {
        return [$answer[0], $answer[1]['word'] ?? null];
    })(ask($anna, 'POST', at($two, '/put'), ['template' => $made->template_id, 'version' => $made->version_id, 'press' => press(), 'files' => true, 'start' => true, 'tasks' => true, 'databases' => false, 'aside' => true, 'stop' => false, 'run' => false, 'values' => (object) []])));
    $put = put($anna, $two, $made, ['aside' => true, 'values' => [$asked['token'] => $new[0], $asked['motd'] => $new[1]]]);
    is('put', ['done', null, true], [$put->status, $put->note, $put->kept]);
    $now = files($two);
    is('nobody has agreed to the EULA for this server', false, isset($now['eula.txt']));
    is('its own files stay, a program beside goes aside', [true, false], [isset($now['other.txt']), isset($now['plugins/Old.jar'])]);
    is('the port is the one of this server', true, str_contains($now['server.properties'], "query.port=31001\n") && str_contains($now['server.properties'], "server-port=31000\n"));
    is('the name was filled in', true, str_contains($now['server.properties'], "motd=It's $two->name number 1\n"));
    is('the password was drawn', 1, preg_match('/rcon\.password=[0-9a-f]{32}\n/', $now['server.properties']));
    is('a value stays a value in yaml', true, str_contains($now['plugins/A/config.yml'], "token: 'new\"tok''en: #1'"));
    is('and in a text', true, str_contains($now['plugins/A/readme.txt'], $new[0]));
    is('no mark is left', false, str_contains(implode('', $now), '{{tplx'));
    is('may be run', 0100, fileperms(Wings::ROOT."/$two->uuid/start.sh") & 0100);
    is('the start settings', true, ServerVariable::query()->where('server_id', $two->id)->where('variable_id', $variable->id)->value('variable_value') === ServerVariable::query()->where('server_id', $one->id)->where('variable_id', $variable->id)->value('variable_value'));
    $tasks = Schedule::query()->where('server_id', $two->id)->with('tasks')->get();
    is('the planned task', [1, true, '*/5', 2, 'login password '], [$tasks->count(), $tasks[0]->is_active, $tasks[0]->cron_minute, $tasks[0]->tasks->count(), $tasks[0]->tasks->sortBy('sequence_id')->first()->payload]);
    is('it runs again', 'running', state($two));
    is('nothing secret stays in the job', false, str_contains((string) Job::query()->find($put->id)->secret.json_encode($put->data), 'new\\"tok'));

    is('the way back is offered', $put->id, get($anna, 'GET', at($two))['kept']['id']);
    $back = run(get($anna, 'POST', at($two, '/back'))['id']);
    is('back', ['done', null], [$back->status, $back->note]);
    is('every file is the old one', $before, files($two));
    is('nothing of ours is left', $before, files($two, true));
    is('no task', 0, Schedule::query()->where('server_id', $two->id)->count());
    is('the old setting', (string) $variable->default_value, (string) ServerVariable::query()->where('server_id', $two->id)->where('variable_id', $variable->id)->value('variable_value'));
    is('only once', [422, 'no_way_back'], (fn ($answer) => [$answer[0], $answer[1]['word']])(ask($anna, 'POST', at($two, '/back'))));
});

test('a variable the person may not see never travels, a database under another name stays', function (): void {
    $owner = person();
    $value = 'Zq7hidden9xKw4mPd';
    $server = server($owner, ['server.properties' => "motd=$value\nserver-port=20000\n", 'plugins/A/config.yml' => "serial: $value\n", 'start.sh' => "#!/bin/sh\necho $value\n", 'eula.txt' => "eula=true\n", 'database' => "SQLite format 3\0".str_repeat("\0", 90).'Zq7accounts9xKw4mPd', 'plugins/A/store' => "SQLite format 3\0Zq7accounts9xKw4mPd"]);
    $variable = $server->egg->variables->firstWhere('env_variable', 'DL_PATH');
    EggVariable::query()->whereKey($variable->id)->update(['user_viewable' => false, 'user_editable' => false]);
    ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $variable->id)->update(['variable_value' => $value]);
    $made = make(helper($server, ['ext.templates.view', 'ext.templates.make', 'file.read', 'file.read-content', 'startup.read']), $server);
    is('made', 'done', $made->status);
    $version = Version::query()->findOrFail($made->version_id);
    $all = whole($version);
    is('the hidden value is nowhere', false, str_contains($all, 'Zq7hidden'));
    is('no database went in', false, str_contains($all, 'Zq7accounts'));
    is('nor the eula', false, str_contains($all, 'eula=true'));
    is('its files', ['plugins/A/config.yml', 'server.properties', 'start.sh'], array_column(Templates\Parts::files($version), 0));
    EggVariable::query()->whereKey($variable->id)->update(['user_viewable' => true, 'user_editable' => true]);
});

test('a new version keeps the old one', function (): void {
    $anna = person();
    $one = server($anna, ['a.yml' => "a: 1\n"]);
    $first = make($anna, $one);
    file_put_contents(Wings::ROOT."/$one->uuid/a.yml", "a: 2\n");
    $second = make($anna, $one, ['template' => $first->template_id, 'name' => null]);
    is('two versions of one template', [$first->template_id, 2], [$second->template_id, Template::query()->find($first->template_id)->versions()->count()]);
    $two = server($anna, []);
    put($anna, $two, $first);
    is('the older one can still be put on', "a: 1\n", files($two)['a.yml']);
    put($anna, $two, $second);
    is('then the newer one', "a: 2\n", files($two)['a.yml']);
    run(get($anna, 'POST', at($two, '/back'))['id']);
    is('back leads to the state before the last one', "a: 1\n", files($two)['a.yml']);
    is('only the last way back is kept', false, get($anna, 'GET', at($two))['kept'] !== null);
});

test('what was called no secret', function (): void {
    $anna = person();
    $one = server($anna, ['plugins/B/c.yml' => "database: shopname\npassword: hunter22x\nsession_key: visible\ntoken: geheimes1\n"]);
    $look = run(get($anna, 'POST', at($one, '/look'))['id']);
    $finds = array_column(get($anna, 'GET', at($one, "/look/$look->id"))['finds'], null, 'key');
    $made = make($anna, $one, ['released' => [$finds['database']['id'], $finds['token']['id'], $finds['session_key']['id']]]);
    $text = packed(Version::query()->find($made->version_id))['plugins/B/c.yml'];
    is('a password stays a secret whatever is ticked', [false, false], [str_contains($text, 'geheimes1'), str_contains($text, 'hunter22x')]);
});

test('the program starts beside something the egg hides', function (): void {
    $anna = person();
    $one = server($anna, ['a.yml' => 'a: 1', 'b.yml' => 'b: 1']);
    $made = make($anna, $one);
    $two = server($anna, []);
    Wings::$hidden = ['b.yml'];
    $put = put($anna, $two, $made);
    is('the rest goes on, and it is said', ['done', ['a.yml'], 1], [$put->status, array_keys(files($two)), $put->data['told']['hidden'] ?? 0]);
});

test('several parts, a big file', function (): void {
    $anna = person();
    $files = ['big.bin' => random_bytes(60_000_000)];
    for ($i = 0; $i < 1700; $i++) {
        $files["many/$i.txt"] = "file $i";
    }
    $one = server($anna, $files);
    $made = make($anna, $one);
    is('made', ['done', null], [$made->status, $made->note]);
    is('in parts', true, Version::query()->find($made->version_id)->parts >= 2);
    $two = server($anna, []);
    is('put', 'done', put($anna, $two, $made)->status);
    is('the same', true, files($two) == $files);
});

done();

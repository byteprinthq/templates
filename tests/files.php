<?php

// One file out, one file in, and every trick a file from outside can try.
declare(strict_types=1);

require __DIR__.'/kit.php';

use Illuminate\Http\Request;
use Pterodactyl\Models\User;
use Templates\Bring;
use Templates\Job;
use Templates\Options;
use Templates\PeopleController;
use Templates\Tar;
use Templates\Template;
use Templates\Version;

const HOME = '/api/client/extensions/templates';

function download(User $user, Job $made): string
{
    $request = Request::create('https://panel.example.test/x');
    $request->setUserResolver(fn () => $user);
    $answer = app(PeopleController::class)->export($request, $made->template_id, $made->version_id);
    // The page empties every buffer before it sends, so it is sent by a process of its own.
    $file = tempnam('/tmp', 'out');
    $child = pcntl_fork();
    if ($child === 0) {
        // What is written from here on goes into the file.
        fclose(STDOUT);
        $to = fopen($file, 'wb');
        $answer->sendContent();
        posix_kill(getmypid(), SIGKILL);
    }
    pcntl_waitpid($child, $status);
    Illuminate\Support\Facades\DB::reconnect();
    $all = (string) file_get_contents($file);
    unlink($file);
    $GLOBALS['length'] = (int) $answer->headers->get('Content-Length');
    $GLOBALS['named'] = (string) $answer->headers->get('Content-Disposition');

    return $all;
}

/** Sends a file in pieces and has it read. */
function bring(User $user, string $bytes, int $piece = 4_000_000): Job
{
    $id = get($user, 'POST', HOME.'/bring', ['size' => strlen($bytes)])['id'];
    for ($at = 0; $at < strlen($bytes); $at += $piece) {
        [$code, $answer] = ask($user, 'PUT', HOME."/bring/$id/bytes?at=$at", [], ['CONTENT_TYPE' => 'application/octet-stream'], substr($bytes, $at, $piece));
        $code === 200 || throw new RuntimeException('piece: '.json_encode($answer));
    }
    get($user, 'POST', HOME."/bring/$id/read");

    return run($id);
}

/** A file as this extension writes it, with something changed. @param array<string, string> $files */
function forged(array $files, ?callable $head = null, ?string $body = null, string $behind = '', string $raw = ''): string
{
    $all = ['format' => 1, 'name' => 'Forged', 'note' => '', 'words' => null, 'facts' => ['egg' => ['uuid' => egg()->uuid, 'name' => 'Paper', 'author' => egg()->author], 'holes' => [], 'tasks' => [], 'start' => null],
        'files' => array_map(fn ($path, $text) => [(string) $path, strlen($text), hash('sha256', $text)], array_keys($files), $files)];
    $all = $head === null ? $all : $head($all);
    $text = json_encode($all, JSON_UNESCAPED_SLASHES);
    $body ??= implode('', array_map(fn ($path, $bytes) => entry((string) $path, $bytes), array_keys($files), $files));

    return gzencode(Tar::head('template.json', strlen($text)).$text.Tar::rest(strlen($text)).$body.str_repeat("\0", 1024).$behind).$raw;
}

function entry(string $path, string $bytes, string $kind = '0', ?int $size = null, string $link = ''): string
{
    $head = str_pad(substr($path, 0, 100), 100, "\0")."0000644\0"."0000000\0"."0000000\0".sprintf('%011o', $size ?? strlen($bytes))."\0"."00000000000\0".'        '.$kind.str_pad($link, 100, "\0")."ustar\0"."00".str_repeat("\0", 64)."0000000\0"."0000000\0".str_repeat("\0", 167);

    return substr_replace($head, sprintf('%06o', array_sum(array_map(ord(...), str_split($head))))."\0 ", 148, 8).$bytes.Tar::rest(strlen($bytes));
}

test('out and in again', function (): void {
    [$anna, $ben] = [person(), person()];
    $files = ['a.yml' => "token: abcDEF12345\nx: 1\n", 'plugins/P.jar' => random_bytes(70_000), 'start.sh' => "echo 1\n", str_repeat('long/', 30).'x.txt' => 'deep', 'world/level.dat' => 'w'];
    $one = server($anna, $files);
    chmod(Wings::ROOT."/$one->uuid/start.sh", 0755);
    $made = make($anna, $one, ['name' => 'Survival "X"/..']);
    $out = download($anna, $made);
    is('as long as it said', $GLOBALS['length'], strlen($out));
    is('its name', 1, preg_match('/^attachment; filename="survival-x-1\.template\.tar\.gz"$/', $GLOBALS['named']));
    file_put_contents('/tmp/out.tar.gz', $out);
    exec('tar -tzf /tmp/out.tar.gz 2>&1', $list, $code);
    is('every tool can read it', [0, 'template.json', 5], [$code, $list[0], count($list)]);
    is('without the secret', false, str_contains((string) gzdecode_all($out), 'abcDEF12345'));

    $job = bring($ben, $out, 1000);
    is('it waits for a person', ['waiting', null], [$job->status, $job->note]);
    is('not in the list yet', [], array_filter(get($ben, 'GET', HOME)['templates'], fn ($one) => $one['mine']));
    is('and cannot be put on', 404, ask($ben, 'POST', at(server($ben, []), '/check'), ['template' => $job->template_id])[0]);
    $look = get($ben, 'GET', HOME."/bring/$job->id");
    is('what is said about it', [4, ['plugins/P.jar', 'start.sh'], [egg()->id], ['a.yml']], [count($look['files']), $look['programs'], $look['eggs'], $look['facts']['holes'][0]['places']]);
    is('others do not see it', 404, ask($anna, 'GET', HOME."/bring/$job->id")[0]);
    is('an egg this person does not know is not taken', 422, ask($ben, 'POST', HOME."/bring/$job->id", ['name' => 'Y', 'eggs' => [egg('Vanilla Minecraft')->id]])[0]);
    get($ben, 'POST', HOME."/bring/$job->id", ['name' => 'Y', 'eggs' => [egg()->id]]);
    $two = server($ben, []);
    $put = put($ben, $two, Job::query()->find($job->id), ['values' => [$look['facts']['holes'][0]['id'] => 'mine']]);
    $now = files($two);
    is('the same files', ['done', true, "token: mine\nx: 1\n", 'deep', false], [$put->status, $now['plugins/P.jar'] === $files['plugins/P.jar'], $now['a.yml'], $now[str_repeat('long/', 30).'x.txt'], isset($now['world/level.dat'])]);
    is('nobody looked for harmful things, and that is said', 1, $put->data['told']['unscanned'] ?? 0);
    is('out once more and in once more', 'waiting', bring($ben, download($ben, Job::query()->find($job->id)))->status);
});

function gzdecode_all(string $bytes): string
{
    file_put_contents('/tmp/all.gz', $bytes);

    return (string) shell_exec('gzip -dc /tmp/all.gz');
}

test('tricks', function (): void {
    $eve = person();
    $good = ['a.txt' => 'hello', 'b/c.txt' => 'x'];
    is('the forger can write a good one', 'waiting', bring($eve, forged($good))->status);
    $say = function (string $what, string $word, string $bytes) use ($eve): void {
        $job = bring($eve, $bytes);
        is($what, ['failed', $word, null], [$job->status, $job->note, $job->template_id]);
    };
    $with = fn (string $path): string => forged([$path => 'x']);
    foreach (['../x', '/etc/x', 'a/../../x', 'a//b', './x', 'a\\..\\x', "a\u{202E}b", 'a/', ''] as $path) {
        $say('name '.json_encode($path), 'path', $with($path));
    }
    $lie = fn (string $path, string $body): string => forged(['a.txt' => 'hello'], null, entry('a.txt', 'hello').$body);
    $say('a name that is not in its list', 'extra', $lie('', entry('c.txt', 'x')));
    $say('a way out that is not in its list', 'path', $lie('', entry('../c.txt', 'x')));
    foreach (['1' => 'hard link', '2' => 'link', '3' => 'device', '4' => 'device', '6' => 'pipe', 'L' => 'long name of another tool', 'g' => 'settings for all'] as $kind => $name) {
        $say($name, 'link', $lie('', entry('a.txt', '', (string) $kind, 0, '/etc/passwd')));
    }
    $say('changed bytes', 'sum', forged($good, null, entry('a.txt', 'hellO').entry('b/c.txt', 'x')));
    $say('another size', 'sum', forged($good, null, entry('a.txt', 'hello!').entry('b/c.txt', 'x')));
    $say('one is missing', 'missing', forged($good, null, entry('a.txt', 'hello')));
    $say('twice', 'twice', forged($good, null, entry('a.txt', 'hello').entry('a.txt', 'hello').entry('b/c.txt', 'x')));
    $say('twice in the list', 'twice', forged($good, fn ($all) => ['files' => [...$all['files'], $all['files'][0]]] + $all));
    $say('one name in two spellings', 'twice', forged(['a.txt' => '1', 'A.TXT' => '2']));
    $say('a file that is a folder', 'twice', forged(['a' => '1', 'a/b' => '2']));
    $say('a folder that is a file', 'twice', forged(['a/b' => '2', 'a' => '1']));
    $say('something hidden behind the end', 'archive', forged($good, null, null, entry('evil.sh', 'x')));
    $say('no archive', 'archive', random_bytes(5000));
    $say('text', 'archive', str_repeat('hello ', 100));
    $say('an archive of something else', 'no_template', gzencode(entry('readme.txt', 'x').str_repeat("\0", 1024)));
    $say('cut off', 'archive', substr(gzencode(random_bytes(100).entry('a', 'x')), 0, 80));
    $say('from the future', 'newer_file', forged($good, fn ($all) => ['format' => 2] + $all));
    $say('no words we know', 'no_template', forged($good, fn ($all) => ['facts' => 5] + $all));
    $say('a list of nonsense', 'no_template', forged($good, fn ($all) => ['files' => [['a.txt', '5', 'x']]] + $all));
    $say('less than nothing', 'no_template', forged($good, fn ($all) => ['files' => [['a.txt', -5, hash('sha256', '')]]] + $all));
    $say('a hole with a name of its own', 'no_template', forged($good, fn ($all) => ['facts' => ['holes' => [['id' => 's1"onload', 'kind' => 'secret']]] + $all['facts']] + $all));
    $say('a hole that lies about its kind', 'no_template', forged($good, fn ($all) => ['facts' => ['holes' => [['id' => 'db0pass', 'kind' => 'field', 'mode' => 'ask']]] + $all['facts']] + $all));
    $say('a planned task with a trick', 'no_template', forged($good, fn ($all) => ['facts' => ['tasks' => [['name' => 'x', 'minute' => '* * * * * rm', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*']]] + $all['facts']] + $all));

    // Far bigger than it is.
    Options::save(['largest_mb' => 20]);
    ini_set('memory_limit', '900M');
    $zeros = str_repeat("\0", 60 << 20);
    $say('a bomb that says so', 'large', forged(['a.bin' => $zeros]));
    $say('a bomb that lies', 'sum', forged(['a.bin' => 'x'], null, entry('a.bin', $zeros)));
    $say('a bomb behind the end', 'bomb', forged($good, null, null, '', str_repeat(gzencode($zeros), 5)));
    unset($zeros);
    Options::save(['files' => 10]);
    $say('too many', 'many', forged(array_fill_keys(range(100, 120), 'x')));
    Options::save(Options::START);

    $job = bring($eve, forged(['.templates/1/new/x' => 'x', 'keys/id_rsa' => 'x', 'ok.txt' => 'x', '.ssh/authorized_keys' => 'x']));
    is('keys and our own folder stay out', ['waiting', ['ok.txt']], [$job->status, array_keys(packed(Version::query()->find($job->version_id)))]);
    $job = bring($eve, forged($good, fn ($all) => ['name' => "<script>\u{202E}\0x", 'words' => ['ar' => ['name' => 'اسم', 'text' => 5], 'xx' => ['name' => 'no']], 'facts' => ['limits' => ['memory' => 'x', 'io' => 99999], 'left' => ['keys' => 'x', '<b>' => []], 'contains' => ['nothing' => 1], 'game_version' => '<b>', 'more' => 'x', 'start' => ['variables' => [['env' => 'A B', 'value' => 'x'], ['env' => 'OK', 'value' => 'v']], 'image' => ['x'], 'command' => 7]] + $all['facts']] + $all));
    $template = Template::query()->find($job->template_id);
    $facts = Version::query()->find($job->version_id)->facts;
    is('only what is known is kept', ['<script> x', ['ar' => ['name' => 'اسم', 'text' => '']], 1000, null, [], false, ['OK']], [$template->name, $template->words, $facts['limits']['io'], $facts['game_version'], $facts['left'], isset($facts['more']), array_column($facts['start']['variables'] ?? [], 'env')]);
    is('what it holds is counted here', [], $facts['contains']);
    $id = $job->id;
    get($eve, 'DELETE', HOME."/bring/$id");
    is('thrown away', [false, false], [Job::query()->whereKey($id)->exists(), Template::query()->whereKey($template->id)->exists()]);
    is('and nothing is left', 0, Template::query()->where('user_id', $eve->id)->count());
});

test('a head made to fill the memory of the worker', function (): void {
    $ben = person();
    $bytes = forged(['a' => 'x'], fn (array $all): array => ['facts' => $all['facts'] + ['x' => array_fill(0, 200_000, ['a' => 1])]] + $all);
    $before = memory_get_peak_usage();
    $job = bring($ben, $bytes);
    is('refused before it is read into memory', ['failed', 'no_template', true], [$job->status, $job->note, memory_get_peak_usage() - $before < 40_000_000]);
});

test('pieces', function (): void {
    $eve = person();
    $bytes = forged(['a.txt' => 'hello']);
    $id = get($eve, 'POST', HOME.'/bring', ['size' => strlen($bytes)])['id'];
    $send = fn (int $at, string $piece) => ask($eve, 'PUT', HOME."/bring/$id/bytes?at=$at", [], ['CONTENT_TYPE' => 'application/octet-stream'], $piece);
    is('not read before it is whole', 422, ask($eve, 'POST', HOME."/bring/$id/read")[0]);
    is('the first', 50, $send(0, substr($bytes, 0, 50))[1]['at']);
    is('the same one twice', 50, $send(0, substr($bytes, 0, 50))[1]['at']);
    is('a hole in between is not written', 50, $send(90, substr($bytes, 90))[1]['at']);
    is('more than was said', 422, $send(50, substr($bytes, 50).'more')[0]);
    is('the rest', strlen($bytes), $send(50, substr($bytes, 50))[1]['at']);
    is('somebody else', 404, ask(person(), 'PUT', HOME."/bring/$id/bytes?at=0", [], ['CONTENT_TYPE' => 'application/octet-stream'], 'x')[0]);
    get($eve, 'POST', HOME."/bring/$id/read");
    is('read', 'waiting', run($id)->status);
    is('nothing more can be sent', 422, $send(strlen($bytes), '')[0]);
    Options::save(['bring' => false]);
    is('closed by the owner', 403, ask($eve, 'POST', HOME.'/bring', ['size' => 100])[0]);
    is('also for one that lies there', 403, ask($eve, 'POST', HOME."/bring/$id", ['name' => 'x', 'eggs' => [egg()->id]])[0]);
    Options::save(['bring' => true, 'largest_mb' => 1]);
    is('too large', 'large', ask($eve, 'POST', HOME.'/bring', ['size' => 2_000_000])[1]['word']);
    Options::save(['largest_mb' => 1024, 'count' => 1]);
    get($eve, 'DELETE', HOME."/bring/$id");
    make($eve, server($eve, ['a' => 'x']));
    is('no more than allowed', 'count', ask($eve, 'POST', HOME.'/bring', ['size' => 2_000_000])[1]['word']);
});

done();

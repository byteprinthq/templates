<?php

// For the other files here: the panel of place.sh, a machine (Wings) that only pretends but has real files, and work that can break off anywhere.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Templates\Job;
use Templates\Options;
use Templates\Template;
use Templates\Version;
use Templates\Work;
use Templates\Worker;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->instance('request', Request::create('https://panel.example.test/'));
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});
str_starts_with((string) config('app.url'), 'https://panel.example.test') || exit("setup: only in the panel of tests/place.sh\n");

/** What the pretended machine does. Its servers are folders below /tmp/wings. */
final class Wings
{
    public const string ROOT = '/tmp/wings';

    /** At which request that changes something it breaks, and how: "before" (nothing was done), "after" (done, the answer is lost), "die" (this process is killed after it was done). */
    public static int $break = 0;

    public static string $how = 'before';

    public static int $count = 0;

    /** @var list<string> */
    public static array $asked = [];

    /** @var list<string> names the egg hides */
    public static array $hidden = [];

    public static bool $away = false;

    public static ?Closure $on = null;

    public static function answer($request)
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (self::$away) {
            throw new ConnectionException('Nobody is there');
        }
        $change = $request->method() !== 'GET';
        if ($change) {
            self::$count++;
            self::$asked[] = $request->method().' '.basename($path);
            if (self::$count === self::$break && self::$how === 'before') {
                throw new ConnectionException('Nobody is there');
            }
        }
        $answer = self::does($request, $path, $query);
        if ($change && self::$count === self::$break) {
            if (self::$how === 'die') {
                posix_kill(getmypid(), SIGKILL);
            }
            throw new ConnectionException('The answer is lost');
        }

        return $answer;
    }

    private static function does($request, string $path, array $query)
    {
        $body = str_ends_with($path, '/write') ? [] : ($request->data() ?: []);
        if ($path === '/api/servers' && $request->method() === 'POST') {
            File::ensureDirectoryExists(self::ROOT.'/'.$body['uuid']);
            file_put_contents(self::ROOT.'/'.$body['uuid'].'.state', 'offline');
            file_put_contents(self::ROOT.'/'.$body['uuid'].'/server.jar', 'fresh jar');

            return Http::response('', 202);
        }
        preg_match('~^/api/servers/([0-9a-f-]{36})(/.*)?$~', $path, $is) === 1 || throw new RuntimeException("Not pretended: $path");
        $root = self::ROOT.'/'.$is[1];
        if (! is_dir($root)) {
            return Http::response(['error' => 'not found'], 404);
        }
        $at = fn (string $name): string => $root.'/'.self::inside($name);
        $no = fn (string $why, int $code = 400) => Http::response(['error' => $why], $code);
        switch ($request->method().' '.($is[2] ?? '')) {
            case 'GET ':
                return Http::response(['state' => trim((string) @file_get_contents("$root.state")) ?: 'offline', 'is_suspended' => false, 'utilization' => ['memory_bytes' => 0, 'cpu_absolute' => 0, 'disk_bytes' => 0, 'uptime' => 0]]);
            case 'DELETE ':
                File::deleteDirectory($root);

                return Http::response('', 204);
            case 'POST /power':
                file_put_contents("$root.state", $body['action'] === 'start' ? 'running' : 'offline');

                return Http::response('', 202);
            case 'POST /sync': case 'POST /install': case 'POST /reinstall': case 'POST /ws/deny':
                return Http::response('', 204);
            case 'GET /files/list-directory':
                $folder = $at($query['directory'] ?? '/');
                if (! is_dir($folder)) {
                    return $no('gone', 500);
                }
                $all = [];
                foreach (scandir($folder) as $name) {
                    if ($name === '.' || $name === '..' || in_array($name, self::$hidden, true)) {
                        continue;
                    }
                    $file = "$folder/$name";
                    $all[] = ['name' => $name, 'created' => date(DATE_ATOM), 'modified' => date(DATE_ATOM, (int) @filemtime($file)), 'mode' => '-rw-r--r--', 'mode_bits' => is_link($file) ? '777' : substr(sprintf('%o', fileperms($file)), -3),
                        'size' => is_dir($file) ? 4096 : (int) @filesize($file), 'directory' => is_dir($file), 'file' => ! is_dir($file), 'symlink' => is_link($file), 'mime' => 'x'];
                }

                return Http::response($all);
            case 'GET /files/contents':
                $file = $at($query['file']);

                return is_file($file) && ! is_link($file) ? Http::response((string) file_get_contents($file), 200, ['Content-Length' => (string) filesize($file)]) : $no('gone', 404);
            case 'POST /files/write':
                $file = $at($query['file']);
                File::ensureDirectoryExists(dirname($file));
                file_put_contents($file, $request->body());

                return Http::response('', 204);
            case 'POST /files/create-directory':
                File::ensureDirectoryExists($at($body['path'].'/'.$body['name']));

                return Http::response('', 204);
            case 'POST /files/delete':
                foreach ($body['files'] as $name) {
                    $file = $at($body['root'].'/'.$name);
                    is_dir($file) && ! is_link($file) ? File::deleteDirectory($file) : @unlink($file);
                }

                return Http::response('', 204);
            case 'PUT /files/rename':
                foreach ($body['files'] as $pair) {
                    [$from, $to] = [$at($body['root'].'/'.$pair['from']), $at($body['root'].'/'.$pair['to'])];
                    if (file_exists($to)) {
                        return $no('Cannot move or rename file, destination already exists.');
                    }
                    file_exists($from) && is_dir(dirname($to)) && rename($from, $to);
                }

                return Http::response('', 204);
            case 'POST /files/decompress':
                $file = $at($body['root'].'/'.$body['file']);
                exec('tar -xzf '.escapeshellarg($file).' -C '.escapeshellarg($at($body['root'])).' 2>&1', $said, $code);
                foreach (self::$hidden as $name) {
                    exec('find '.escapeshellarg($at($body['root'])).' -name '.escapeshellarg($name).' -delete');
                }

                return $code === 0 ? Http::response('', 204) : $no(implode(' ', $said));
        }
        throw new RuntimeException("Not pretended: {$request->method()} $path");
    }

    private static function inside(string $name): string
    {
        $all = [];
        foreach (explode('/', $name) as $part) {
            $part === '..' ? array_pop($all) : ($part === '' || $part === '.' ? null : $all[] = $part);
        }

        return implode('/', $all);
    }
}
Http::swap((new Factory)->preventStrayRequests()->fake(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'node.example.test' ? Wings::answer($request) : throw new RuntimeException('Asked somebody outside: '.$request->url())));

$asked = $wrong = 0;
function is(string $what, mixed $want, mixed $got): bool
{
    $GLOBALS['asked']++;
    if ($want === $got) {
        return true;
    }
    $GLOBALS['wrong']++;
    echo "WRONG $what: wanted ", substr((string) json_encode($want, JSON_UNESCAPED_SLASHES), 0, 900), ', got ', substr((string) json_encode($got, JSON_UNESCAPED_SLASHES), 0, 900), "\n";

    return false;
}

function test(string $name, callable $work): void
{
    if (getenv('ONLY') && ! str_contains($name, getenv('ONLY'))) {
        return;
    }
    [Wings::$break, Wings::$count, Wings::$asked, Wings::$hidden, Wings::$away, Wings::$on] = [0, 0, [], [], false, null];
    DB::table('jobs')->delete();
    Options::save(Options::START);
    try {
        $work();
    } catch (Throwable $trouble) {
        $GLOBALS['wrong']++;
        echo "WRONG $name: ", $trouble::class, ' ', $trouble->getMessage(), ' at ', basename($trouble->getFile()), ':', $trouble->getLine(), "\n", implode("\n", array_slice(explode("\n", $trouble->getTraceAsString()), 0, 7)), "\n";
    }
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

/** @return array{int, mixed} */
function ask(?User $user, string $method, string $url, array $body = [], array $headers = [], ?string $raw = null): array
{
    global $app, $kernel;
    $app->forgetScopedInstances();
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTPS' => 'on'];
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }
    $request = Request::create("https://panel.example.test$url", $method, $method === 'GET' ? $body : [], server: $server, content: $raw ?? ($method === 'GET' ? null : json_encode($body)));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $user === null || $app['auth']->guard('web')->setUser($user->fresh());
    $response = $kernel->handle($request);
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? (string) $response->getContent()];
}

/** Like ask(), and it has to go well. */
function get(User $user, string $method, string $url, array $body = []): mixed
{
    [$code, $answer] = ask($user, $method, $url, $body);
    $code < 300 || throw new RuntimeException("$method $url: $code ".substr((string) json_encode($answer), 0, 500));

    return $answer;
}

function person(bool $admin = false): User
{
    return User::factory()->create(['root_admin' => $admin, 'username' => 'p'.bin2hex(random_bytes(5))]);
}

function node(int $ports = 5, int $memory = 1_000_000): Node
{
    static $location;
    $location ??= Location::query()->first() ?? Location::factory()->create();
    $node = Node::factory()->create(['location_id' => $location->id, 'fqdn' => 'node.example.test', 'scheme' => 'https', 'memory' => $memory, 'disk' => 10_000_000, 'memory_overallocate' => 0, 'disk_overallocate' => 0, 'public' => true, 'maintenance_mode' => false]);
    for ($i = 0; $i < $ports; $i++) {
        Allocation::query()->forceCreate(['node_id' => $node->id, 'ip' => '192.0.2.'.($node->id % 250 + 1), 'port' => 20_000 + $i]);
    }

    return $node;
}

function egg(string $name = 'Paper'): Egg
{
    return Egg::query()->where('name', $name)->firstOrFail();
}

/** A server with files. @param array<string, string> $files */
function server(User $owner, array $files = [], ?Egg $egg = null, int $ports = 1, array $with = []): Server
{
    $egg ??= egg();
    $node = node(6);
    $all = Allocation::query()->where('node_id', $node->id)->orderBy('id')->limit($ports)->get();
    $server = Server::factory()->create($with + ['owner_id' => $owner->id, 'node_id' => $node->id, 'allocation_id' => $all[0]->id, 'egg_id' => $egg->id, 'nest_id' => $egg->nest_id, 'startup' => $egg->startup, 'image' => array_values($egg->docker_images)[0], 'status' => null, 'database_limit' => 2, 'backup_limit' => 2, 'disk' => 5000]);
    Allocation::query()->whereIn('id', $all->pluck('id'))->update(['server_id' => $server->id]);
    foreach ($egg->variables as $variable) {
        ServerVariable::query()->create(['server_id' => $server->id, 'variable_id' => $variable->id, 'variable_value' => (string) $variable->default_value]);
    }
    File::ensureDirectoryExists(Wings::ROOT."/$server->uuid");
    foreach ($files as $path => $text) {
        File::ensureDirectoryExists(dirname(Wings::ROOT."/$server->uuid/$path"));
        file_put_contents(Wings::ROOT."/$server->uuid/$path", $text);
    }

    return $server->refresh();
}

/** @param list<string> $rights */
function helper(Server $server, array $rights): User
{
    $user = person();
    Subuser::query()->create(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => $rights]);

    return $user;
}

/** Everything in a server, without our own folder. @return array<string, string> */
function files(Server $server, bool $ours = false): array
{
    $root = Wings::ROOT."/$server->uuid";
    $all = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        if ($ours || ! str_starts_with($path, '.templates')) {
            $all[$path] = (string) file_get_contents($file->getPathname());
        }
    }
    ksort($all);

    return $all;
}

function state(Server $server, ?string $new = null): string
{
    $file = Wings::ROOT."/$server->uuid.state";
    $new === null || file_put_contents($file, $new);

    return trim((string) @file_get_contents($file)) ?: 'offline';
}

/** Does all turns of a job without waiting. */
function run(int $id, int $most = 400): Job
{
    for ($turn = 0; $turn < $most; $turn++) {
        $job = Job::query()->findOrFail($id);
        if ($job->status !== 'running') {
            break;
        }
        Cache::lock("tplx:work:$id")->forceRelease();
        Work::turn($id, $job->tick, app(Worker::class));
        // "The node was away for so long" is not waited for.
        if (isset($job->refresh()->data['away'])) {
            $job->remember(['away' => $job->data['away'] - 400]);
            $job->save();
        }
    }
    DB::table('jobs')->delete();

    return Job::query()->findOrFail($id);
}

function press(): string
{
    return bin2hex(random_bytes(16));
}

function at(Server $server, string $rest = ''): string
{
    return "/api/client/servers/$server->uuidShort/extensions/templates$rest";
}

/** Looks and makes. @param array<string, mixed> $with */
function make(User $user, Server $server, array $with = []): Job
{
    $look = run(get($user, 'POST', at($server, '/look'))['id']);
    $look->status === 'waiting' || throw new RuntimeException("look: $look->status $look->note $look->detail");

    return run(get($user, 'POST', at($server, '/make'), $with + ['look' => $look->id, 'press' => press(), 'name' => 'Mine', 'kinds' => (object) [], 'paths' => (object) [], 'start' => true, 'tasks' => [], 'modes' => (object) [], 'released' => []])['id']);
}

/** @param array<string, mixed> $with */
function put(User $user, Server $server, Job $made, array $with = []): Job
{
    return run(get($user, 'POST', at($server, '/put'), $with + ['template' => $made->template_id, 'version' => $made->version_id, 'press' => press(), 'files' => true, 'start' => true, 'tasks' => true, 'databases' => false, 'aside' => false, 'stop' => true, 'run' => false, 'values' => (object) []])['id']);
}

/** Every byte a template holds, unpacked, and its facts: for looking whether something slipped in. */
function whole(Version $version): string
{
    $all = json_encode($version->facts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    foreach (glob(Templates\Store::root()."/$version->folder/*") as $file) {
        $all .= basename($file)."\n".gzdecode((string) file_get_contents($file));
    }

    return $all;
}

/** @return array<string, string> the files of a template */
function packed(Version $version): array
{
    $all = [];
    for ($part = 1; $part <= $version->parts; $part++) {
        Templates\Tar::read(Templates\Store::root()."/$version->folder/$part.tar.gz", PHP_INT_MAX, function (string $path) use (&$all): Closure {
            $all[$path] = '';

            return function (string $bytes) use (&$all, $path): void {
                $all[$path] .= $bytes;
            };
        });
    }
    ksort($all);

    return $all;
}

function done(): never
{
    echo "{$GLOBALS['asked']} asked, {$GLOBALS['wrong']} wrong\n";
    exit($GLOBALS['wrong'] === 0 ? 0 : 1);
}

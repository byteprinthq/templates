<?php

declare(strict_types=1);

namespace Templates;

use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionActionDecorators;

/** Looks through a server and writes down what a template of it would hold: every file with its kind, and every place with a secret. Changes nothing. */
final class Look extends Steps
{
    public const array STEPS = ['list', 'read'];

    /** So many files are looked at, whatever the owner allows for one template. */
    private const int MOST = 60_000;

    public function allowed(): void
    {
        Guard::let($this->job->user() ?? throw new Refused('person_gone'), $this->server(), 'make');
        throw_unless(Allowed::open($this->server()) && Allowed::limit($this->server(), 'make', true), Refused::class, 'closed');
        // It may have been suspended while this waited.
        throw_if($this->server()->status !== null || $this->server()->transfer !== null, Refused::class, 'server_busy');
    }

    /** @return array<string, mixed> */
    public static function draft(Job $job): array
    {
        $file = Store::desk($job->id).'/look.json';

        return is_file($file) ? (array) json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : ['todo' => [''], 'files' => [], 'shut' => [], 'worlds' => [], 'finds' => [], 'read' => 0, 'unread' => []];
    }

    /** @param array<string, mixed> $draft */
    private function write(array $draft): void
    {
        $file = Store::desk($this->job->id).'/look.json';
        file_put_contents("$file.new", json_encode($draft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) || throw new Refused('disk');
        rename("$file.new", $file);
    }

    protected function list(): int
    {
        $draft = self::draft($this->job);
        $files = new Files($this->server());
        $kept = [];
        // Through the closed folders of every extension, like the panel's own list, but read the light way.
        $light = new class($files, $kept) implements ListsDirectories
        {
            /** @param array<string, array<string, mixed>> $kept */
            public function __construct(private readonly Files $files, private array &$kept) {}

            public function list(Server $server, string $directory = '/'): array
            {
                $this->kept = $this->files->in(trim($directory, '/'), true);

                return array_map(fn (string|int $name, array $one): array => ['name' => (string) $name, 'size' => $one['size'], 'directory' => $one['folder'], 'file' => ! $one['folder'], 'symlink' => $one['link']], array_keys($this->kept), $this->kept);
            }
        };
        $list = app(ExtensionActionDecorators::class)->decorate(ListsDirectories::class, $light);
        while ($draft['todo'] !== [] && ! $this->late()) {
            $folder = (string) array_shift($draft['todo']);
            $names = array_column($list->list($this->server(), "/$folder"), 'name');
            if (isset($kept['level.dat'])) {
                $draft['worlds'][] = $folder;
            }
            foreach ($names as $name) {
                $one = $kept[$name] ?? null;
                $path = ltrim("$folder/$name", '/');
                if ($one === null) {
                    continue;
                }
                if ($one['link'] || ! Tar::safe($path)) {
                    $draft['shut'][] = [$path, 0, 'links'];
                } elseif (Sorts::ours($path)) {
                    $draft['shut'][] = [$path, $one['folder'] ? null : $one['size'], 'ours'];
                } elseif ($one['folder'] && Sorts::shut($path)) {
                    $draft['shut'][] = [$path, Near::size($this->server(), $path), 'packages'];
                } elseif ($one['folder']) {
                    $draft['todo'][] = $path;
                } else {
                    $draft['files'][] = [$path, $one['size'], '', $one['run'] ? 1 : 0];
                }
            }
            throw_if(count($draft['files']) > self::MOST, Refused::class, 'crowded', (string) self::MOST);
        }
        if ($draft['todo'] === []) {
            // The worlds are known now.
            $worlds = array_values(array_filter($draft['worlds'], fn (string $one): bool => $one !== ''));
            $largest = (int) Options::get('largest_mb') * 1024 * 1024;
            foreach ($draft['files'] as &$file) {
                $file[2] = $file[1] > $largest ? 'big' : Sorts::of($file[0], $worlds);
            }
            unset($file);
            usort($draft['files'], fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $draft['program'] = Near::program($this->server(), 'sizes') !== null;
        }
        $this->write($draft);
        $this->percent(min(0.9, count($draft['files']) / 5000));

        return $draft['todo'] === [] ? $this->forward() : self::NEXT;
    }

    protected function read(): int
    {
        $draft = self::draft($this->job);
        $files = new Files($this->server());
        $ports = self::ports($this->server());
        $known = array_map(fn (array $of): string => $of['key'], self::databases($this->server())) + Make::unseen($this->server());
        $salt = $this->salt();
        $count = count($draft['files']);
        while ($draft['read'] < $count && ! $this->late()) {
            [$path, $size, $kind] = $draft['files'][$draft['read']];
            // What stays out unless somebody asks for it is read only when it is packed. What is found then is left out as well, and said.
            // A database under a name that does not say so is one all the same.
            if (in_array($kind, Sorts::IN, true) && pathinfo($path, PATHINFO_EXTENSION) === '' && $size >= 16 && rescue(fn (): bool => $files->head($path, 16) === "SQLite format 3\0", false, false)) {
                $draft['files'][$draft['read']][2] = $kind = 'data';
            }
            if (in_array($kind, Sorts::IN, true) && self::readable($path, $size)) {
                try {
                    $text = $files->text($path, Secrets::LARGEST + 1000);
                    if (Secrets::isText($text)) {
                        $finds = Secrets::both($path, $text, $ports, $known);
                        foreach (self::once($finds) as $find) {
                            $this->note($draft, $path, $text, $find, $salt, $ports);
                        }
                    }
                } catch (Refused) {
                    $draft['unread'][] = $path;
                } catch (\Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException $problem) {
                    if (Files::away($problem)) {
                        throw $problem;
                    }
                    $draft['unread'][] = $path;
                }
            }
            $draft['read']++;
        }
        $this->write($draft);
        $this->percent($count === 0 ? 1 : $draft['read'] / $count);
        if ($draft['read'] < $count) {
            return self::NEXT;
        }
        $this->finish('waiting');

        return self::NEXT;
    }

    /** @param array<string, mixed> $draft @param array<string, mixed> $find @param array<int, int> $ports */
    private function note(array &$draft, string $path, string $text, array $find, string $salt, array $ports): void
    {
        $databases = self::databases($this->server());
        [$id, $kind] = self::name($find, $path, $salt, $ports, $databases);
        $entry = $draft['finds'][$id] ?? ['id' => $id, 'kind' => $kind, 'key' => $find['key'], 'sure' => false, 'places' => [], 'more' => 0, 'mode' => self::mode($kind, $find['key'])];
        $entry['sure'] = $entry['sure'] || $find['sure'];
        $entry['key'] = $entry['key'] ?: $find['key'];
        if ($kind === 'field') {
            $entry['value'] = mb_substr($find['value'], 0, 300);
        }
        $place = [$path, substr_count($text, "\n", 0, $find['at']) + 1];
        if (count($entry['places']) < 12) {
            $entry['places'][] = $place;
        } else {
            $entry['more']++;
        }
        $draft['finds'][$id] = $entry;
    }

    /** @param list<array<string, mixed>> $finds @return list<array<string, mixed>> no place twice */
    public static function once(array $finds): array
    {
        $all = [];
        foreach ($finds as $find) {
            if (! array_any($all, fn (array $other): bool => $find['at'] < $other['at'] + $other['len'] && $other['at'] < $find['at'] + $find['len'])) {
                $all[] = $find;
            }
        }

        return $all;
    }

    /** What is asked for anew, and what can simply be drawn, because only this one server knows it. */
    public static function mode(string $kind, string $key): string
    {
        // Minecraft writes a new one of the form it wants where there is none, and does not start with one of another form.
        if ($kind === 'secret' && $key === 'management-server-secret') {
            return 'empty';
        }

        return $kind !== 'secret' ? $kind : (preg_match('/rcon|telnet|session|cookie|jwt|salt|encryption|signing/i', $key) === 1 ? 'random' : 'ask');
    }

    /** The same value is the same hole, wherever it stands. @param array<string, mixed> $find @param array<int, int> $ports @param array<string, array{id: string, key: string}> $databases @return array{0: string, 1: string} */
    public static function name(array $find, string $path, string $salt, array $ports, array $databases): array
    {
        return match (true) {
            $find['kind'] === 'port' => ['port'.$ports[(int) $find['value']], 'port'],
            isset($databases[$find['value']]) => [$databases[$find['value']]['id'], 'database'],
            $find['kind'] === 'field' => ['f'.substr(hash_hmac('sha256', "$path\n$find[key]", $salt), 0, 12), 'field'],
            default => ['s'.substr(hash_hmac('sha256', $find['value'], $salt), 0, 12), 'secret'],
        };
    }

    public static function readable(string $path, int $size): bool
    {
        return $size > 0 && $size <= Secrets::LARGEST && preg_match('~\.(?:jar|zip|gz|tgz|xz|7z|rar|png|jpe?g|gif|webp|ico|ogg|mp3|wav|mp4|webm|ttf|otf|woff2?|exe|dll|so|class|pyc|dat|mca|mcr|nbt|schem|schematic|db|sqlite3?|pak|bin|o|a|wasm|bsp|vpk|uasset|umap)$~i', $path) !== 1;
    }

    private function salt(): string
    {
        $salt = $this->job->secrets()['salt'] ?? null;
        if ($salt === null) {
            $this->job->keep(['salt' => $salt = bin2hex(random_bytes(16))]);
        }

        return $salt;
    }

    /** @return array<int, int> number of the port => 0 for the first one of the server, 1 for the next */
    public static function ports(Server $server): array
    {
        $others = $server->allocations()->where('id', '!=', $server->allocation_id)->orderBy('id')->pluck('port')->all();

        return array_flip(array_values(array_unique([(int) $server->allocation?->port, ...array_map(intval(...), $others)])));
    }

    /** What belongs to the panel's own databases of this server. @return array<string, array{id: string, key: string}> value => what */
    public static function databases(Server $server): array
    {
        static $last = [0, 0, []];
        if ($last[0] === $server->id && time() - $last[1] < 30) {
            return $last[2];
        }
        $all = [];
        foreach ($server->databases()->with('host')->orderBy('id')->get()->values() as $n => $database) {
            /** @var Database $database */
            foreach (['name' => $database->database, 'user' => $database->username, 'pass' => rescue(fn () => decrypt($database->password), '', false)] as $part => $value) {
                if (strlen((string) $value) >= 4) {
                    $all[(string) $value] = ['id' => "db$n$part", 'key' => "database.$part"];
                }
            }
        }
        $last = [$server->id, time(), $all];

        return $all;
    }
}

<?php

declare(strict_types=1);

namespace Templates;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;
use Throwable;

/** The files of one server, through its node. Paths start at the folder of the server, without a slash in front. */
final class Files
{
    /** Names per request to the node. */
    private const int SOME = 200;

    /** A folder with more entries, or with a longer answer about them, is not listed: the panel would run out of memory. */
    private const int ENTRIES = 50_000;

    private const int ANSWER = 24_000_000;

    /** More files than this below one place are not handled. */
    private const int BELOW = 100_000;

    private readonly FilesClient $files;

    /** @var array<string, true> folders that were seen */
    private array $known = [];

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
    }

    /** @return array<string, array{size: int, changed: int, folder: bool, link: bool, run: bool}> name => facts, without links unless they are asked for; empty when the folder is not there */
    public function in(string $folder, bool $links = false): array
    {
        if ($folder !== '' && ! $this->there($folder)) {
            return [];
        }
        try {
            $answer = $this->listing($folder);
        } catch (DaemonConnectionException $problem) {
            if (self::away($problem)) {
                throw $problem;
            }
            if (in_array($problem->getStatusCode(), [400, 404], true)) {
                return [];
            }
            // Wings answers a folder that is not there with a plain 500. Whether it is there, the folder above says.
            if ($folder !== '' && ! ($this->in(self::parent($folder))[basename($folder)]['folder'] ?? false)) {
                return [];
            }
            throw $problem;
        }
        $all = [];
        $seen = 0;
        // One entry after the other: all of them at once need many times the memory of the answer. Inside a name a quote is always
        // written as \", so `},{"` only stands between two entries.
        $end = strrpos($answer, '}');
        for ($start = strpos($answer, '{'); $start !== false && $end !== false; $start = $next === false ? false : $next + 2) {
            $next = strpos($answer, '},{"', $start);
            $file = json_decode(substr($answer, $start, ($next === false ? $end : $next) - $start + 1), true, 8);
            if (! is_array($file) || ! is_string($file['name'] ?? null)) {
                throw new Refused('node');
            }
            throw_if(++$seen > self::ENTRIES, Refused::class, 'crowded');
            $link = (bool) ($file['symlink'] ?? false);
            if (! $link || $links) {
                $all[$file['name']] = ['size' => (int) ($file['size'] ?? 0), 'changed' => (int) strtotime((string) ($file['modified'] ?? '')), 'folder' => ! $link && ($file['directory'] ?? false), 'link' => $link,
                    'run' => (octdec(preg_replace('/\D/', '', (string) ($file['mode_bits'] ?? '')) ?: '0') & 0100) !== 0];
            }
            if (! $link && ($file['directory'] ?? false)) {
                $this->known[ltrim("$folder/$file[name]", '/')] = true;
            }
        }

        return $all;
    }

    /** The answer of the node as it is. The panel's own way checks every entry and dies at about 11,000 of them. */
    private function listing(string $folder): string
    {
        $body = $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/list-directory", ['query' => ['directory' => '/'.$folder], 'stream' => true])->toPsrResponse()->getBody();
        $all = '';
        try {
            while (! $body->eof()) {
                $all .= $body->read(262_144);
                throw_if(strlen($all) > self::ANSWER, Refused::class, 'crowded');
            }
        } finally {
            $body->close();
        }

        return $all;
    }

    /** The node could not be reached, as opposed to having answered with a no. */
    public static function away(Throwable $problem): bool
    {
        for ($deep = $problem; $deep !== null; $deep = $deep->getPrevious()) {
            if ($deep instanceof ConnectionException || $deep instanceof ConnectException) {
                return true;
            }
        }

        return $problem instanceof DaemonConnectionException && in_array($problem->getStatusCode(), [502, 503, 504], true);
    }

    /** Asked before a folder is looked into: Wings writes an error into its log for each one that is not there. */
    private function there(string $folder): bool
    {
        return isset($this->known[$folder]) || ($this->in(self::parent($folder))[basename($folder)]['folder'] ?? false);
    }

    /** @return array{size: int, changed: int, folder: bool}|null */
    public function facts(string $path): ?array
    {
        return $this->in(self::parent($path))[basename($path)] ?? null;
    }

    /** Which of these are there. Each folder is asked once. @param list<string> $paths @return array<string, bool> */
    public function are(array $paths): array
    {
        $known = [];
        $all = [];
        foreach ($paths as $path) {
            $folder = self::parent($path);
            $all[$path] = isset(($known[$folder] ??= $this->in($folder))[basename($path)]);
        }

        return $all;
    }

    public function text(string $path, int $largest = 4_000_000): string
    {
        return $this->files->getContent('/'.$path, $largest);
    }

    /** The first bytes of a file. The rest is never fetched. */
    public function head(string $path, int $bytes): string
    {
        $body = $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => '/'.$path], 'stream' => true])->toPsrResponse()->getBody();
        $all = '';
        while (strlen($all) < $bytes && ! $body->eof() && ($more = $body->read($bytes - strlen($all))) !== '') {
            $all .= $more;
        }
        $body->close();

        return $all;
    }

    /** Hands a file over piece by piece, without keeping it. */
    public function pour(string $path, Closure $take, int $seconds = 240): void
    {
        $body = $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => '/'.$path], 'stream' => true, 'timeout' => $seconds])->toPsrResponse()->getBody();
        $until = time() + $seconds;
        try {
            while (! $body->eof()) {
                if (($more = $body->read(262_144)) !== '') {
                    $take($more);
                }
                throw_if(time() > $until, Refused::class, 'slow');
            }
        } finally {
            $body->close();
        }
    }

    /** Something bigger, as it comes. */
    public function send(string $path, \Psr\Http\Message\StreamInterface $body, int $seconds): void
    {
        try {
            $this->node()->request('POST', "/api/servers/{$this->server->uuid}/files/write", ['query' => ['file' => "/$path"], 'body' => $body, 'timeout' => $seconds]);
        } finally {
            $body->close();
        }
    }

    public function write(string $path, string $content): void
    {
        $this->files->putContent('/'.$path, $content);
    }

    public function folder(string $path): void
    {
        if ($path !== '') {
            $this->files->createDirectory($path, '/');
            $this->known[$path] = true;
        }
    }

    /**
     * Moves files and folders. What is moved already is left alone, so it can run again after a break. Nothing is ever written over.
     *
     * @param  list<array{0: string, 1: string}>  $pairs  from, to
     */
    public function move(array $pairs): void
    {
        $known = [];
        $list = function (string $folder) use (&$known): array {
            return $known[$folder] ??= $this->in($folder);
        };
        $todo = [];
        foreach ($pairs as [$from, $to]) {
            $here = isset($list(self::parent($from))[basename($from)]);
            $there = isset($list(self::parent($to))[basename($to)]);
            if ($here && $there) {
                throw new Refused('exists', $to);
            }
            if (! $here && ! $there) {
                throw new Refused('lost', $from);
            }
            if ($here) {
                $todo[] = [$from, $to];
            }
        }
        foreach (array_unique(array_map(fn (array $pair): string => self::parent($pair[1]), $todo)) as $folder) {
            $this->folder($folder);
        }
        foreach (array_chunk($todo, self::SOME) as $some) {
            $this->files->renameFiles('/', array_map(fn (array $pair): array => ['from' => $pair[0], 'to' => $pair[1]], $some));
        }
        // The node says nothing about a file it could not move.
        $known = [];
        foreach ($todo as [$from, $to]) {
            if (! isset($list(self::parent($to))[basename($to)])) {
                throw new Refused('lost', $from);
            }
        }
    }

    /**
     * Puts new files in the place of old ones by moving only: nothing is written over, so a full disk or a break in the middle never leaves half a file.
     * Can run again after a break.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $files  the place, where the old one goes, where the new one waits
     */
    public function swap(array $files): void
    {
        $is = $this->are(array_merge([], ...$files));
        $this->move(array_values(array_map(fn (array $one): array => [$one[0], $one[1]], array_filter($files, fn (array $one): bool => $is[$one[0]] && ! $is[$one[1]] && $is[$one[2]]))));
        $this->move(array_values(array_map(fn (array $one): array => [$one[2], $one[0]], array_filter($files, fn (array $one): bool => $is[$one[2]]))));
    }

    public function remove(string ...$paths): void
    {
        foreach (array_chunk(array_values($paths), self::SOME) as $some) {
            $this->files->deleteFiles('/', $some);
        }
    }

    /** True when it is unpacked, false when the node still works on it. */
    public function unpack(string $archive, string $into, int $seconds): bool
    {
        return $this->patient(function () use ($archive, $into, $seconds): string {
            $this->node()->request('POST', "/api/servers/{$this->server->uuid}/files/decompress", ['json' => ['root' => '/'.$into, 'file' => str_repeat('../', substr_count($into, '/') + 1).$archive], 'timeout' => $seconds]);

            return 'done';
        }) !== null;
    }

    /** The node goes on by itself when nobody waits any longer. A connection that ended early is therefore no failure, an answer is. */
    private function patient(Closure $ask): ?string
    {
        try {
            return $ask();
        } catch (DaemonConnectionException $problem) {
            for ($deep = $problem; $deep !== null; $deep = $deep->getPrevious()) {
                if (str_contains($deep->getMessage(), 'cURL error 28')) {
                    return null;
                }
            }
            throw $problem;
        }
    }

    /** The disk of the server or of the node is full. */
    public static function full(\Throwable $problem): bool
    {
        for ($deep = $problem; $deep !== null; $deep = $deep->getPrevious()) {
            if (preg_match('/disk space|not enough space|no space left/i', $deep->getMessage())) {
                return true;
            }
        }

        return false;
    }

    public static function parent(string $path): string
    {
        $cut = strrpos($path, '/');

        return $cut === false ? '' : substr($path, 0, $cut);
    }

    /** A node that does not answer is no failure of ours: the panel would show the extension as broken. Everything else is reported. */
    public static function note(Throwable $problem): void
    {
        $problem instanceof DaemonConnectionException ? Log::warning('templates: the node did not answer. '.$problem->getMessage()) : report($problem);
    }

    private function node(): DaemonConnection
    {
        return DaemonConnection::forNode($this->server->node);
    }
}

<?php

declare(strict_types=1);

namespace Templates;

/**
 * Writes the files of a template into small archives. After a break it goes on where the last turn ended: every turn writes a member of gzip of
 * its own, and what lies behind the last written mark is cut off.
 */
final class Parts
{
    /** A part is closed when it holds this much. A bigger file is a part of its own. */
    private const int BYTES = 48 * 1024 * 1024;

    private const int FILES = 1500;

    /** @var resource|null */
    private $zip = null;

    /** @var resource|null */
    private $list = null;

    /** @param array{part?: int, at?: int, raw?: int, in?: int, list?: int, files?: int, bytes?: int, packed?: int}|null $mark */
    public function __construct(private readonly string $desk, private readonly Store $store, private readonly string $folder, private ?array $mark, private readonly int $most)
    {
        $this->mark = ($mark ?? []) + ['part' => 1, 'at' => 0, 'raw' => 0, 'in' => 0, 'list' => 0, 'files' => 0, 'bytes' => 0, 'packed' => 0];
        $this->list = $this->cut("$desk/list", $this->mark['list']);
    }

    /** @return resource */
    private function cut(string $file, int $at)
    {
        $open = fopen($file, 'cb') ?: throw new Refused('disk');
        ftruncate($open, $at) && fseek($open, 0, SEEK_END) === 0 || throw new Refused('disk');

        return $open;
    }

    /** @param string $from a file on this machine, or with $here the content itself */
    public function add(string $path, string $from, bool $run, bool $holes, string $kind, bool $here = false): void
    {
        $size = $here ? strlen($from) : (int) filesize($from);
        if ($this->zip === null) {
            fclose($this->cut($this->file(), $this->mark['at']));
            $this->zip = gzopen($this->file(), 'ab6') ?: throw new Refused('disk');
        }
        $this->write(Tar::head($path, $size, $run));
        if ($here) {
            $this->write($from);
            $sum = hash('sha256', $from);
        } else {
            $hash = hash_init('sha256');
            $file = fopen($from, 'rb') ?: throw new Refused('disk');
            $left = $size;
            while ($left > 0 && ($bytes = fread($file, 262_144)) !== false && $bytes !== '') {
                hash_update($hash, $bytes);
                $this->write($bytes);
                $left -= strlen($bytes);
            }
            fclose($file);
            throw_if($left !== 0, Refused::class, 'disk');
            $sum = hash_final($hash);
        }
        $this->write(Tar::rest($size));
        $line = json_encode([$path, $size, $sum, $run ? 1 : 0, $holes ? 1 : 0, $kind, $this->mark['part']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        fwrite($this->list, $line) === strlen($line) || throw new Refused('disk');
        $this->mark['list'] += strlen($line);
        $this->mark['raw'] += $size;
        $this->mark['in']++;
        $this->mark['files']++;
        $this->mark['bytes'] += $size;
        if ($this->mark['raw'] >= self::BYTES || $this->mark['in'] >= self::FILES) {
            $this->close();
        }
    }

    private function write(string $bytes): void
    {
        $bytes === '' || gzwrite($this->zip, $bytes) === strlen($bytes) || throw new Refused('disk');
    }

    private function file(): string
    {
        return "$this->desk/{$this->mark['part']}.tar.gz";
    }

    /** The end of a turn. @return array<string, int> where to go on */
    public function rest(): array
    {
        if ($this->zip !== null) {
            gzclose($this->zip) || throw new Refused('disk');
            $this->zip = null;
            clearstatcache();
            $this->mark['at'] = (int) filesize($this->file());
        }
        fflush($this->list) || throw new Refused('disk');
        throw_if($this->mark['packed'] + $this->mark['at'] > $this->most, Refused::class, 'space');

        return $this->mark;
    }

    /** A part is whole: it goes to its place. */
    private function close(): void
    {
        $this->rest();
        if ($this->mark['in'] === 0) {
            return;
        }
        $this->store->put($this->file(), $this->folder, "{$this->mark['part']}.tar.gz");
        @unlink($this->file());
        $this->mark['packed'] += $this->mark['at'];
        $this->mark['part']++;
        $this->mark['at'] = $this->mark['raw'] = $this->mark['in'] = 0;
    }

    /** All of it is in. @return array{files: int, bytes: int, packed: int, parts: int} */
    public function finish(): array
    {
        $this->close();
        $list = "$this->desk/list.gz";
        file_put_contents($list, gzencode((string) file_get_contents("$this->desk/list"), 6)) || throw new Refused('disk');
        $this->store->put($list, $this->folder, 'list.gz');

        return ['files' => $this->mark['files'], 'bytes' => $this->mark['bytes'], 'packed' => $this->mark['packed'] + (int) filesize($list), 'parts' => $this->mark['part'] - 1];
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: int, 4: int, 5: string, 6: int}> path, size, sum, may be run, has holes, kind, part */
    public static function files(Version $version): array
    {
        return Store::at($version->store)->with($version->folder, 'list.gz', fn (string $file): array => array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_filter(explode("\n", (string) gzdecode((string) file_get_contents($file))))));
    }
}

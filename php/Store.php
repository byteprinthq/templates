<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Where the files of templates lie: a folder of the panel's machine, or a storage that speaks S3. */
final readonly class Store
{
    private function __construct(private string $kind) {}

    public static function at(string $kind): self
    {
        return new self($kind === 's3' ? 's3' : 'panel');
    }

    /** Where new ones go. */
    public static function now(): self
    {
        return self::at((string) Options::get('store'));
    }

    public function kind(): string
    {
        return $this->kind;
    }

    /** The folder on the panel's machine. In a panel out of the official image only a few folders outlive an update; "var" is one of them. */
    public static function root(): string
    {
        $chosen = (string) Options::get('folder');

        return $chosen !== '' ? rtrim($chosen, '/') : self::usual();
    }

    public static function usual(): string
    {
        return is_dir(base_path('var')) && is_writable(base_path('var')) ? base_path('var/templates') : storage_path('app/templates');
    }

    /** For work that is not finished. Always on this machine. */
    public static function desk(int|string $job): string
    {
        $folder = self::usual()."/work/$job";
        File::ensureDirectoryExists($folder, 0700);

        return $folder;
    }

    public static function clearDesk(int|string $job): void
    {
        File::deleteDirectory(self::usual()."/work/$job");
    }

    /** Can this folder be used? Never one the browser can reach, never the panel itself. */
    public static function check(string $folder): void
    {
        $folder = rtrim($folder, '/');
        if (preg_match('~^/[A-Za-z0-9._\-/]{2,180}$~D', $folder) !== 1 || str_contains("$folder/", '/../') || str_contains("$folder/", '/./')) {
            throw new Refused('folder');
        }
        try {
            File::ensureDirectoryExists($folder, 0700);
        } catch (Throwable) {
            throw new Refused('folder_closed');
        }
        // As it really is, behind every link.
        $real = (string) realpath($folder);
        foreach ([public_path(), base_path('app'), base_path('config'), base_path('vendor'), base_path('extensions'), base_path('bootstrap'), '/etc', '/bin', '/usr', '/proc', '/sys', '/dev'] as $no) {
            $no = (string) realpath($no);
            throw_if($no !== '' && str_starts_with("$real/", "$no/"), Refused::class, 'folder');
        }
        throw_if($real === realpath(base_path()) || ! is_writable($real), Refused::class, 'folder_closed');
    }

    /** Writes a small file, reads it again and takes it away. */
    public function test(): void
    {
        $here = (string) tempnam(sys_get_temp_dir(), 'tplx');
        $word = Str::random(32);
        file_put_contents($here, $word);
        $name = 'test-'.Str::random(16);
        try {
            $this->put($here, $name, 'word');
            $back = $this->with($name, 'word', fn (string $path): string => (string) file_get_contents($path));
            $this->clear($name);
        } catch (Throwable $trouble) {
            if ($trouble instanceof Refused) {
                throw $trouble;
            }
            throw new Refused('store', mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($trouble->getMessage()))), 0, 200));
        } finally {
            @unlink($here);
        }
        throw_if($back !== $word, Refused::class, 'store');
    }

    public function put(string $from, string $folder, string $name): void
    {
        if ($this->kind === 's3') {
            $file = fopen($from, 'rb') ?: throw new Refused('disk');
            try {
                $this->disk()->writeStream("$folder/$name", $file);
            } finally {
                is_resource($file) && fclose($file);
            }

            return;
        }
        $to = self::root()."/$folder";
        File::ensureDirectoryExists($to, 0700);
        // A name that is there is whole: written beside it first.
        if (! @copy($from, "$to/.$name") || filesize("$to/.$name") !== filesize($from) || ! rename("$to/.$name", "$to/$name")) {
            @unlink("$to/.$name");
            throw new Refused('disk');
        }
    }

    /**
     * Lends a file under a path on this machine.
     *
     * @template T
     *
     * @param  callable(string): T  $do
     * @return T
     */
    public function with(string $folder, string $name, callable $do): mixed
    {
        if ($this->kind !== 's3') {
            $path = self::root()."/$folder/$name";
            is_file($path) || throw new Refused('store_lost');

            return $do($path);
        }
        $from = $this->disk()->readStream("$folder/$name") ?? throw new Refused('store_lost');
        $here = (string) tempnam(sys_get_temp_dir(), 'tplx');
        try {
            $to = fopen($here, 'wb') ?: throw new Refused('disk');
            $done = stream_copy_to_stream($from, $to);
            fclose($to);
            throw_if($done === false, Refused::class, 'disk');

            return $do($here);
        } finally {
            is_resource($from) && fclose($from);
            @unlink($here);
        }
    }

    public function clear(string $folder): void
    {
        preg_match('/^[A-Za-z0-9-]{16,40}$/D', $folder) === 1 || throw new Refused('store');
        $this->kind === 's3' ? $this->disk()->deleteDirectory($folder) : File::deleteDirectory(self::root()."/$folder");
    }

    private function disk(): Filesystem
    {
        $at = Options::get('s3');

        return Storage::build([
            'driver' => 's3', 'key' => $at['key'], 'secret' => Options::s3Secret(), 'region' => $at['region'] ?: 'us-east-1', 'bucket' => $at['bucket'], 'endpoint' => $at['address'],
            'use_path_style_endpoint' => (bool) $at['in_path'], 'throw' => true, 'root' => 'templates',
            // Services other than Amazon know nothing of the newer checks.
            'request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required', 'http' => ['connect_timeout' => 10, 'timeout' => 200],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Templates;

use Closure;

/**
 * The little of tar that is needed. Written are plain files only. Read are plain files and folders only: a link, a device or a name that leads
 * somewhere else ends the reading at once.
 */
final class Tar
{
    /** Bytes read at once. */
    private const int BITE = 262_144;

    /** The head of a file, in front of its bytes. */
    public static function head(string $path, int $size, bool $run = false): string
    {
        $extra = '';
        $name = $path;
        if (strlen($path) > 99) {
            $line = "path=$path\n";
            $length = strlen($line) + 3;
            while (strlen((string) $length) + 1 + strlen($line) !== $length) {
                $length = strlen((string) $length) + 1 + strlen($line);
            }
            $extra = self::block('PaxHeaders/path', $length, 'x', false).self::pad("$length $line");
            $name = substr($path, 0, 99);
        }

        return $extra.self::block($name, $size, '0', $run);
    }

    /** What fills the last block of a file. */
    public static function rest(int $size): string
    {
        return str_repeat("\0", (512 - $size % 512) % 512);
    }

    private static function pad(string $bytes): string
    {
        return $bytes.self::rest(strlen($bytes));
    }

    private static function block(string $name, int $size, string $kind, bool $run): string
    {
        // Sizes of 8 GB and more would need another way of writing them. No template is that big.
        $head = str_pad($name, 100, "\0").($run ? '0000755' : '0000644')."\0"."0000000\0"."0000000\0".sprintf('%011o', $size)."\0"."00000000000\0"
            .'        '.$kind.str_repeat("\0", 100)."ustar\0"."00".str_repeat("\0", 32 + 32)."0000000\0"."0000000\0".str_repeat("\0", 155 + 12);

        return substr_replace($head, sprintf('%06o', array_sum(array_map(ord(...), str_split($head))))."\0 ", 148, 8);
    }

    /**
     * Reads a tar.gz from its beginning to its end. $each gets the path, the size and whether it may be run, and gives back what takes the bytes,
     * or null to pass over them. It has to ask for limits itself: `$most` only stops what never ends.
     *
     * @param  Closure(string, int, bool): (Closure(string): void)|null  $each
     */
    public static function read(string $file, int $most, Closure $each): void
    {
        $zip = @gzopen($file, 'rb') ?: throw new Refused('archive');
        $seen = 0;
        $take = function (int $bytes) use ($zip, &$seen, $most): string {
            $all = '';
            while (strlen($all) < $bytes) {
                $more = @gzread($zip, min(self::BITE, $bytes - strlen($all)));
                if ($more === false || $more === '') {
                    return $all;
                }
                $all .= $more;
                $seen += strlen($more);
                throw_if($seen > $most, Refused::class, 'bomb');
            }

            return $all;
        };
        try {
            $long = null;
            while (true) {
                $head = $take(512);
                if ($head === '' || trim($head, "\0") === '') {
                    // The end has to be the end: nothing hides behind it.
                    while (($more = $take(self::BITE)) !== '') {
                        throw_if(trim($more, "\0") !== '', Refused::class, 'archive');
                    }

                    return;
                }
                throw_if(strlen($head) !== 512, Refused::class, 'archive');
                $sum = octdec(trim(substr($head, 148, 8), "\0 ") ?: '0');
                throw_if($sum !== array_sum(array_map(ord(...), str_split(substr_replace($head, '        ', 148, 8)))), Refused::class, 'archive');
                $digits = trim(substr($head, 124, 12), "\0 ");
                throw_if(preg_match('/^[0-7]{1,11}$/D', $digits) !== 1, Refused::class, 'archive');
                $size = (int) octdec($digits);
                $kind = $head[156];
                $name = rtrim(substr($head, 0, 100), "\0");
                if (substr($head, 257, 6) === "ustar\0" && ($front = rtrim(substr($head, 345, 155), "\0")) !== '') {
                    $name = "$front/$name";
                }
                if ($kind === 'x') {
                    throw_if($size > 8192 || $long !== null, Refused::class, 'archive');
                    $text = $take($size + strlen(self::rest($size)));
                    $long = self::path(substr($text, 0, $size));

                    continue;
                }
                // Links of every kind, devices, pipes, and whatever else there may be.
                throw_if(! in_array($kind, ['0', "\0", '5'], true), Refused::class, 'link', self::plain($name));
                $name = $long ?? $name;
                $long = null;
                $name = $kind === '5' ? rtrim($name, '/') : $name;
                self::safe($name) || throw new Refused('path', self::plain($name));
                if ($kind === '5') {
                    throw_if($size !== 0, Refused::class, 'archive');

                    continue;
                }
                $to = $each($name, $size, (octdec(trim(substr($head, 100, 8), "\0 ") ?: '0') & 0100) !== 0);
                for ($left = $size; $left > 0;) {
                    $bytes = $take(min(self::BITE, $left));
                    throw_if($bytes === '', Refused::class, 'archive');
                    $to === null || $to($bytes);
                    $left -= strlen($bytes);
                }
                throw_if(strlen($take($pad = strlen(self::rest($size)))) !== $pad, Refused::class, 'archive');
            }
        } finally {
            gzclose($zip);
        }
    }

    /** The one word of a long head that is known: the path. Everything else that could change what is read is refused. */
    private static function path(string $text): ?string
    {
        $path = null;
        while ($text !== '') {
            throw_if(preg_match('/^(\d{1,5}) ([^=\n]+)=/', $text, $is) !== 1 || (int) $is[1] > strlen($text) || $text[max(0, (int) $is[1] - 1)] !== "\n", Refused::class, 'archive');
            $value = substr($text, strlen($is[0]), (int) $is[1] - strlen($is[0]) - 1);
            if ($is[2] === 'path') {
                $path = $value;
            }
            throw_if(in_array($is[2], ['size', 'linkpath'], true) || str_starts_with($is[2], 'GNU.sparse'), Refused::class, 'archive');
            $text = substr($text, (int) $is[1]);
        }

        return $path;
    }

    /** Stays below the folder it is put into, on every machine and in every tool. */
    public static function safe(string $path): bool
    {
        if ($path === '' || strlen($path) > 1000 || ! mb_check_encoding($path, 'UTF-8') || preg_match('/[\x00-\x1f\x7f\\\\]|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $path) !== 0) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || strlen($part) > 255) {
                return false;
            }
        }

        return true;
    }

    /** A name out of a foreign file, as it may stand in a sentence. */
    public static function plain(string $name): string
    {
        return mb_strimwidth((string) preg_replace('/[^\p{L}\p{N}\p{P}\p{S} ]/u', '?', mb_scrub($name, 'UTF-8')), 0, 120, '...');
    }
}

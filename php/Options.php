<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** What the owner has set. In a table of our own: a worker of the queue keeps the panel's settings for its whole life. */
final class Options
{
    public const array START = [
        // Who besides administrators may do it. Rights at a server are asked for as well.
        'make' => true, 'share' => true, 'export' => true, 'bring' => true,
        // For each person. Administrators have no limit.
        'space_mb' => 2048, 'count' => 20,
        // For each template.
        'largest_mb' => 1024, 'files' => 20_000,
        // How long the way back stays in a server.
        'days' => 7,
        'store' => 'panel', 'folder' => '',
        's3' => ['address' => '', 'bucket' => '', 'region' => 'us-east-1', 'key' => '', 'in_path' => true],
    ];

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $all = self::row(1) + self::START;
        $all['s3'] += self::START['s3'];

        return $all;
    }

    public static function get(string $name): mixed
    {
        return self::all()[$name];
    }

    /** @param array<string, mixed> $new */
    public static function save(array $new): void
    {
        self::write(1, array_intersect_key($new, self::START) + self::all());
    }

    public static function s3Secret(): string
    {
        try {
            $kept = self::row(2)['s3'] ?? null;

            return $kept === null ? '' : Crypt::decryptString($kept);
        } catch (DecryptException) {
            // The key of the panel was changed. The owner has to enter it again.
            return '';
        }
    }

    public static function keepS3Secret(#[\SensitiveParameter] string $secret): void
    {
        self::write(2, ['s3' => Crypt::encryptString($secret)]);
    }

    /** @return array<string, mixed> */
    private static function row(int $id): array
    {
        return (array) json_decode((string) DB::table('tplx_options')->where('id', $id)->value('data'), true);
    }

    /** @param array<string, mixed> $data */
    private static function write(int $id, array $data): void
    {
        DB::table('tplx_options')->updateOrInsert(['id' => $id], ['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }
}

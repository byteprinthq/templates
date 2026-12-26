<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Node\Program;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/** The program of the extension Node beside Wings, when it is there. Everything here works without it, some of it knows more with it. */
final class Near
{
    public static function program(Server $server, string $for): ?Program
    {
        try {
            if (! class_exists(Program::class) || ! app(ExtensionRepository::class)->enabled()->has('node')) {
                return null;
            }
            $program = Program::of($server);

            return $program->whyNot($for) === null ? $program : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Jobs of our other extensions that move files of a server: what their tables call one that runs. A table is read with the columns
     * `server_id`, `status` and `updated_at` unless it is said here otherwise: then the server, the state and the time it last moved.
     */
    public const array OTHERS = [
        'eggsx_changes' => [], 'versions_changes' => [], 'worldx_jobs' => [], 'savex_jobs' => [], 'rusttools_wipes' => [], 'impo_imports' => [],
        'market_changes' => ['states' => ['running', 'undoing']],
        'bakplus_runs' => ['server' => 'uuid'],
        'factorio_changes' => ['state' => 'state', 'time' => 'beat', 'unix' => true],
    ];

    /**
     * Whether somebody else is at work on the files of a server. Then nothing is begun: two that move files at once can leave a mix of both.
     * A backup of the panel only reads, so it matters to whoever writes ($writing). So does a question that could not be answered.
     */
    public static function atWork(Server $server, bool $writing): bool
    {
        foreach (self::OTHERS as $table => $how) {
            try {
                if (self::busy($server, $table, $how)) {
                    return true;
                }
            } catch (Throwable $problem) {
                // A lock, a time limit, a lost line: nobody knows. Whoever is about to write waits, whoever only reads goes on.
                report($problem);
                if ($writing) {
                    return true;
                }
            }
        }

        return $writing && Backup::query()->where('server_id', $server->id)->whereNull('completed_at')->where('created_at', '>', now()->subHours(6))->exists();
    }

    /** @param array{server?: string, state?: string, states?: list<string>, time?: string, unix?: bool} $how */
    private static function busy(Server $server, string $table, array $how): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }
        $column = $how['server'] ?? 'server_id';
        $state = $how['state'] ?? 'status';
        $time = $how['time'] ?? 'updated_at';
        // A version of that extension with a table we do not know: it cannot be asked, which is said once a day.
        if (! Schema::hasColumns($table, [$column, $state, $time])) {
            if (Cache::add("tplx:unknown:$table", true, 86400)) {
                Log::warning("templates: the table $table is not as expected, so work of that extension is not seen");
            }

            return false;
        }
        // One that never ended does not count for ever.
        $since = now()->subHours(3);

        return DB::table($table)->where($column, $column === 'uuid' ? $server->uuid : $server->id)->whereIn($state, $how['states'] ?? ['running'])
            ->where($time, '>', ($how['unix'] ?? false) ? $since->getTimestamp() : $since)->exists();
    }

    /** Bytes below a folder nobody lists, null when nobody knows. */
    public static function size(Server $server, string $folder): ?int
    {
        try {
            return self::program($server, 'sizes')?->sizes($folder, 1, 8)['size'] ?? null;
        } catch (Throwable) {
            return null;
        }
    }
}

<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Support\Facades\DB;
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

    /** Jobs of our other extensions that move files of a server: their tables, and what they call one that runs. */
    private const array OTHERS = [
        'eggsx_changes' => ['running'], 'versions_changes' => ['running'], 'worldx_jobs' => ['running'], 'savex_jobs' => ['running'], 'rusttools_wipes' => ['running'],
        'impo_imports' => ['running'], 'market_changes' => ['running', 'undoing'], 'bakplus_runs' => ['running'],
    ];

    /**
     * Whether somebody else is at work on the files of a server. Then nothing is begun: two that move files at once can leave a mix of both.
     * A backup of the panel only reads, so it matters to whoever writes ($writing).
     */
    public static function atWork(Server $server, bool $writing): bool
    {
        foreach (self::OTHERS as $table => $states) {
            // One that never ended does not count for ever.
            if (Schema::hasTable($table) && DB::table($table)->where($table === 'bakplus_runs' ? ['uuid' => $server->uuid] : ['server_id' => $server->id])
                ->whereIn('status', $states)->where('updated_at', '>', now()->subHours(3))->exists()) {
                return true;
            }
        }

        return $writing && Backup::query()->where('server_id', $server->id)->whereNull('completed_at')->where('created_at', '>', now()->subHours(6))->exists();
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

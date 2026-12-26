<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Pterodactyl\Models\Server;
use Throwable;

/** What goes on by itself. */
final class Clock
{
    /** One small question before the minute: is anything at work? */
    public static function waits(): bool
    {
        try {
            return Job::query()->where('status', 'running')->exists();
        } catch (QueryException) {
            return false;
        }
    }

    /** The same before the hour: is there anything that could be old? */
    public static function stale(): bool
    {
        try {
            return Job::query()->exists() || Template::query()->exists() || DB::table('tplx_pictures')->exists()
                || (File::isDirectory($root = Store::usual().'/work') && File::directories($root) !== []);
        } catch (QueryException) {
            return false;
        }
    }

    /** Every minute: a job whose step got lost, because the worker was started anew, goes on. */
    public static function tick(): void
    {
        foreach (Job::query()->where('status', 'running')->where('updated_at', '<', now()->subSeconds(150))->limit(50)->get() as $job) {
            $lock = Cache::lock("tplx:work:$job->id", 5);
            if ($lock->get()) {
                $lock->release();
                $job->touch();
                Work::next($job, 0);
            }
        }
    }

    /** Every hour: what nobody waits for any more goes. */
    public static function tidy(?float $until = null): void
    {
        // Asked before everything that may go to a node or to the store outside.
        $late = static fn (): bool => $until !== null && microtime(true) > $until;
        $away = [];
        foreach (Job::query()->whereIn('kind', ['look', 'bring'])->where('status', 'waiting')->where('updated_at', '<', now()->subHours(6))->get() as $job) {
            if ($late()) {
                return;
            }
            Bring::forget($job);
        }
        $days = max(1, (int) Options::get('days'));
        foreach (Job::query()->where('kept', true)->where('finished_at', '<', now()->subDays($days))->get() as $job) {
            if ($late()) {
                return;
            }
            // A node that did not answer is left out for the rest of this run.
            $server = $job->server();
            $node = $server?->node_id;
            if ($node !== null && isset($away[$node])) {
                continue;
            }
            // Not the node, when the server itself is being installed or moved.
            if (! self::forget($job) && $node !== null && $server->status === null && $server->transfer === null) {
                $away[$node] = true;
            }
        }
        // Folders of work that is over. Those of uploads have no number.
        $busy = Job::query()->whereIn('status', ['running', 'waiting'])->pluck('id')->map(strval(...))->all();
        foreach (File::isDirectory($root = Store::usual().'/work') ? File::directories($root) : [] as $folder) {
            if (! in_array(basename($folder), $busy, true) && filemtime($folder) < time() - 6 * 3600) {
                File::deleteDirectory($folder);
            }
        }
        // Versions that were begun and whose job is gone.
        foreach (Version::query()->where('status', 'making')->where('updated_at', '<', now()->subHours(6))->get() as $version) {
            if (! Job::query()->where('version_id', $version->id)->where('status', 'running')->exists()) {
                if ($late()) {
                    return;
                }
                $template = $version->template();
                $version->erase();
                $template->versions()->exists() || $template->erase();
            }
        }
        PictureController::tidy();
        Job::query()->whereNotIn('status', ['running', 'waiting'])->where('kept', false)->where('finished_at', '<', now()->subDays(60))->delete();
    }

    /** The way back of a put ends: the old files go. */
    public static function forget(Job $job): bool
    {
        $server = $job->server();
        if ($server instanceof Server) {
            if ($server->status !== null || $server->transfer !== null) {
                return false;
            }
            try {
                $files = new Files($server);
                if (isset($files->in(Put::FOLDER)[(string) $job->id])) {
                    $files->remove(Put::FOLDER.'/'.$job->id);
                }
                if ($files->in(Put::FOLDER) === [] && $files->facts(Put::FOLDER) !== null) {
                    $files->remove(Put::FOLDER);
                }
            } catch (Throwable) {
                // Its node does not answer. The next hour comes.
                return false;
            }
        }
        $job->kept = false;
        $job->secret = null;
        $job->remember(['places' => null]);
        $job->save();

        return true;
    }
}

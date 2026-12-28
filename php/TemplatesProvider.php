<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

final class TemplatesProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // What the activity log says. The panel reads its own words from files, so ours are files beside them.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-templates::settings.$key");
        $this->registerPermissions($say('rights'), array_combine(Guard::RIGHTS, array_map(fn (string $right): string => $say("right_$right"), Guard::RIGHTS)));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->registerRootRoutes($this->extensionPath('routes', 'pictures.php'), 'template-pictures');
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->call(Clock::tick(...))->everyMinute()->when(Clock::waits(...))->name('templates:clock')->withoutOverlapping(5);
            // A minute of its own, so that the work of the hour does not all start at once.
            // It asks nodes and the store outside: the planner only asks our tables and hands the work to the queue.
            $schedule->call(static function (): void {
                Tidy::dispatch();
            })->hourlyAt(crc32($this->id()) % 60)->when(Clock::stale(...))->name('templates:tidy')->withoutOverlapping(30);
        });

        // Inside the panel's own transaction: a job knows its server from the moment it exists.
        Server::created(static function (Server $server): void {
            if (Fresh::$making !== null) {
                Job::query()->whereKey(Fresh::$making)->update(['server_id' => $server->id]);
            }
        });
        Server::deleted(static function (Server $server): void {
            Job::query()->where('server_id', $server->id)->where('kind', 'new')->update(['server_id' => null]);
            Job::query()->where('server_id', $server->id)->delete();
        });
        User::deleted(static function (User $user): void {
            // What everybody uses stays with the panel. The rest was theirs.
            Template::query()->where('user_id', $user->id)->where('all', true)->update(['user_id' => null]);
            Template::query()->where('user_id', $user->id)->get()->each(fn (Template $one) => $one->erase());
            Person::query()->where('user_id', $user->id)->delete();
        });
        // When the panel says it is removed, the files are gone already. What clears up is read before.
        Event::listen(static function (ExtensionRemoving $event): void {
            if ($event->manifest->id === 'templates') {
                foreach (glob(__DIR__.'/*.php') ?: [] as $file) {
                    class_exists(__NAMESPACE__.'\\'.basename($file, '.php'));
                }
            }
        });
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier !== 'templates') {
                return;
            }
            rescue(static fn () => Version::query()->get()->each(fn (Version $one) => rescue(static fn () => Store::at($one->store)->clear($one->folder))));
            \Illuminate\Support\Facades\File::deleteDirectory(Store::usual());
            Schema::disableForeignKeyConstraints();
            foreach (['pictures', 'jobs', 'people', 'versions', 'templates', 'options'] as $table) {
                Schema::dropIfExists("tplx_$table");
            }
            Schema::enableForeignKeyConstraints();
            DB::table('migrations')->where('migration', '2026_12_24_120000_create_tplx_tables')->delete();
        });
    }
}

<?php

declare(strict_types=1);

namespace Templates;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;

/** What a person needs: a right of this extension, and the panel's own rights for what is then done with the server. */
final class Guard
{
    public const array RIGHTS = ['view', 'make', 'put'];

    private const array NEEDS = [
        'view' => ['ext.templates.view'],
        'make' => ['ext.templates.view', 'ext.templates.make', 'file.read', 'file.read-content'],
        // Parts of a template that are left out without the right.
        'start' => ['startup.read'],
        'tasks' => ['schedule.read'],
        'put' => ['ext.templates.view', 'ext.templates.put', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete'],
        'set' => ['startup.read', 'startup.update'],
        'image' => ['startup.docker-image'],
        'plan' => ['schedule.read', 'schedule.create', 'schedule.update'],
        'unplan' => ['schedule.delete'],
        'databases' => ['database.read', 'database.create'],
        'power' => ['control.stop', 'control.start'],
    ];

    public static function can(User $user, Server $server, string $what): bool
    {
        return array_all(self::NEEDS[$what], fn (string $right): bool => $user->can($right, $server));
    }

    public static function let(User $user, Server $server, string ...$all): void
    {
        foreach ($all as $what) {
            self::can($user, $server, $what) || throw new Refused("right_$what", status: 403);
        }
    }

    /**
     * May this person plan these tasks? As the panel itself asks: a task that types a command needs the console, one that starts or stops the
     * server or makes a backup needs that right.
     *
     * @param  list<array<string, mixed>>  $tasks
     */
    public static function plans(User $user, Server $server, array $tasks): bool
    {
        return self::can($user, $server, 'plan') && array_all($tasks, fn (array $one): bool => array_all((array) $one['tasks'], function (array $task) use ($user, $server): bool {
            $right = Task::permissionForAction((string) $task['action'], (string) $task['payload']);

            return $right === null || $user->can($right->value, $server);
        }));
    }

    /** What the owner of the panel allows everybody. */
    public static function may(User $user, string $what): bool
    {
        return $user->root_admin || Options::get($what);
    }

    public static function house(User $user, string $what): void
    {
        self::may($user, $what) || throw new Refused("house_$what", status: 403);
    }
}

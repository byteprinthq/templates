<?php

// Broken off at every single request to the node, in four ways: afterwards it is done, or everything is as it was. Never something in between.
declare(strict_types=1);

require __DIR__.'/kit.php';

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;
use Templates\Job;
use Templates\Template;
use Templates\Version;
use Templates\Work;
use Templates\Worker;

const FROM = ['server.properties' => "motd=New\nserver-port=20000\nrcon.password=abc1234567\n", 'plugins/A.jar' => 'jar new', 'plugins/A/config.yml' => "token: abcDEF12345\n", 'deep/er/x.yml' => 'x: 1'];
const ON = ['server.properties' => "motd=Old\n", 'plugins/B.jar' => 'jar old', 'plugins/A/config.yml' => 'old: 1', 'stays.txt' => 'stays'];

/** Turns until it is over, with work that dies in a process of its own when that is wanted. */
function through(int $id, string $how, int $at): Job
{
    [Wings::$break, Wings::$how, Wings::$count] = [$at, $how, 0];
    if ($how === 'die') {
        DB::disconnect();
        $child = pcntl_fork();
        if ($child === 0) {
            run($id);
            posix_kill(getmypid(), SIGKILL);
        }
        pcntl_waitpid($child, $status);
        DB::reconnect();
        Wings::$break = 0;
    }

    return run($id);
}

/** @return array{User, Server, Job} */
function ready(): array
{
    $anna = person();
    $one = server($anna, FROM);
    $schedule = Schedule::query()->create(['server_id' => $one->id, 'name' => 'S', 'cron_minute' => '1', 'cron_hour' => '*', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '*', 'is_active' => true, 'only_when_online' => true]);
    Task::query()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'say hi', 'time_offset' => 0]);
    $made = make($anna, $one, ['tasks' => [$schedule->id]]);
    is('made', 'done', $made->status);

    return [$anna, $one, $made];
}

/** One put that is not run yet. */
function begin(User $user, Server $server, Job $made): int
{
    $id = get($user, 'POST', at($server, '/put'), ['template' => $made->template_id, 'version' => $made->version_id, 'press' => press(), 'files' => true, 'start' => true, 'tasks' => true, 'databases' => false, 'aside' => true, 'stop' => true, 'run' => false, 'values' => (object) []])['id'];
    DB::table('jobs')->delete();

    return $id;
}

function right(Server $server): bool
{
    $now = files($server);

    return str_starts_with($now['server.properties'] ?? '', "motd=New\n") && ($now['plugins/A.jar'] ?? '') === 'jar new' && ($now['deep/er/x.yml'] ?? '') === 'x: 1' && ($now['stays.txt'] ?? '') === 'stays' && ! isset($now['plugins/B.jar'])
        && ! str_contains(implode('', $now), '{{tplx') && Schedule::query()->where('server_id', $server->id)->count() === 1;
}

test('put and back', function (): void {
    [$anna, , $made] = ready();
    $count = 0;
    foreach (['before', 'after', 'die'] as $how) {
        for ($at = 1; $at < 60; $at++) {
            $two = server($anna, ON);
            state($two, 'running');
            $before = files($two);
            $job = through(begin($anna, $two, $made), $how, $at);
            $over = Wings::$count < $at && $how !== 'die' || $how === 'die' && $at > 30;
            Wings::$break = 0;
            is("put, $how at $at", ['done', true], [$job->status, right($two)]) || print("  $job->note $job->detail\n");
            is("put, $how at $at: runs", 'running', state($two));
            $back = run(get($anna, 'POST', at($two, '/back'))['id']);
            is("back after $how at $at", ['done', true, 0], [$back->status, $before === files($two, true), Schedule::query()->where('server_id', $two->id)->count()]);
            $count++;
            if ($over) {
                break;
            }
        }
        for ($at = 1; $at < 40; $at++) {
            $two = server($anna, ON);
            $before = files($two);
            run(begin($anna, $two, $made));
            $id = get($anna, 'POST', at($two, '/back'))['id'];
            DB::table('jobs')->delete();
            $job = through($id, $how, $at);
            $over = Wings::$count < $at && $how !== 'die' || $how === 'die' && $at > 12;
            Wings::$break = 0;
            is("back, $how at $at", ['done', true, 0], [$job->status, $before === files($two, true), Schedule::query()->where('server_id', $two->id)->count()]) || print("  $job->note $job->detail\n");
            $count++;
            if ($over) {
                break;
            }
        }
    }
    echo "$count breaks\n";
});

test('stopped, or without the right any more, at every turn', function (): void {
    [$anna, , $made] = ready();
    Template::query()->find($made->template_id)->update(['all' => true]);
    foreach (['stop', 'right', 'gone'] as $what) {
        for ($turn = 0; $turn < 14; $turn++) {
            $two = server($anna, ON);
            state($two, 'running');
            $helper = helper($two, ['ext.templates.view', 'ext.templates.put', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'startup.read', 'startup.update', 'schedule.read', 'schedule.create', 'schedule.update', 'schedule.delete', 'control.stop', 'control.start', 'control.console', 'control.restart', 'backup.create']);
            $before = files($two);
            $id = begin($helper, $two, $made);
            for ($n = 0; $n < $turn; $n++) {
                $job = Job::query()->find($id);
                Cache::lock("tplx:work:$id")->forceRelease();
                $job->status === 'running' && Work::turn($id, $job->tick, app(Worker::class));
            }
            $was = Job::query()->find($id);
            if ($what === 'stop') {
                ask($helper, 'POST', at($two, '/cancel'));
            } elseif ($what === 'right') {
                Subuser::query()->where('user_id', $helper->id)->update(['permissions' => json_encode(['ext.templates.view'])]);
            } else {
                $helper->delete();
            }
            $job = run($id);
            $same = $before === files($two, true) && Schedule::query()->where('server_id', $two->id)->count() === 0;
            is("$what in turn $turn ($was->step $was->status)", true, $job->status === 'done' ? right($two) && ($was->status === 'done' || $what === 'stop' || in_array($was->step, ['start'], true)) : $same && state($two) === 'running') || print("  $job->status $job->note $job->detail ".json_encode(array_keys(files($two, true)))."\n");
        }
    }
});

test('the node stays away', function (): void {
    [$anna, , $made] = ready();
    for ($at = 1; $at < 22; $at += 2) {
        $two = server($anna, ON);
        $before = files($two);
        $id = begin($anna, $two, $made);
        Wings::$count = 0;
        Wings::$break = $at;
        Wings::$how = 'before';
        // From there on nobody answers for hours, then the node is back.
        for ($n = 0; $n < 45; $n++) {
            $job = Job::query()->find($id);
            Wings::$away = Wings::$away || Wings::$count >= $at;
            Cache::lock("tplx:work:$id")->forceRelease();
            if ($job->status === 'running') {
                Work::turn($id, $job->tick, app(Worker::class));
                if (isset($job->refresh()->data['away'])) {
                    $job->remember(['away' => $job->data['away'] - 400]);
                    $job->save();
                }
            }
        }
        [Wings::$away, Wings::$break] = [false, 0];
        $job = run($id);
        is("away from $at", true, $job->status === 'done' ? right($two) : $before === files($two, true)) || print("  $job->status $job->note\n");
    }
});

test('making a template', function (): void {
    $anna = person();
    $one = server($anna, FROM);
    foreach (['cancel', 'right'] as $what) {
        for ($turn = 0; $turn < 3; $turn++) {
            $helper = helper($one, ['ext.templates.view', 'ext.templates.make', 'file.read', 'file.read-content', 'startup.read']);
            $look = run(get($helper, 'POST', at($one, '/look'))['id']);
            $id = get($helper, 'POST', at($one, '/make'), ['look' => $look->id, 'press' => press(), 'name' => 'X', 'kinds' => (object) [], 'paths' => (object) [], 'start' => true, 'tasks' => [], 'modes' => (object) [], 'released' => []])['id'];
            for ($n = 0; $n < $turn; $n++) {
                $job = Job::query()->find($id);
                Cache::lock("tplx:work:$id")->forceRelease();
                $job->status === 'running' && Work::turn($id, $job->tick, app(Worker::class));
            }
            $what === 'cancel' ? ask($helper, 'POST', at($one, '/cancel')) : Subuser::query()->where('user_id', $helper->id)->delete();
            $job = run($id);
            $left = Template::query()->where('user_id', $helper->id)->count();
            is("$what in turn $turn", $job->status === 'done' ? 1 : 0, $left);
            $turn === 0 && is("$what at once ends it", false, $job->status === 'done');
        }
    }
    $folders = Version::query()->pluck('folder')->all();
    is('nothing is left in the storage', [], array_values(array_diff(array_map(basename(...), glob(Templates\Store::root().'/*', GLOB_ONLYDIR)), [...$folders, 'work'])));
});

done();

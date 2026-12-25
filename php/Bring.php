<?php

declare(strict_types=1);

namespace Templates;

use Closure;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Task;

/**
 * Takes in a template of another panel. Nothing of the file is trusted: every name, size and sum is checked, everything is written anew, and what
 * the file says about itself is rebuilt from the few words that are known. It is not used before a person has read what is in it.
 */
final class Bring extends Steps
{
    public const array STEPS = ['check'];

    private const int HEAD = 12_000_000;

    public function allowed(): void
    {
        Guard::house($this->job->user() ?? throw new Refused('person_gone'), 'bring');
    }

    protected function check(): int
    {
        $user = $this->job->user();
        Template::fits($user);
        $desk = Store::desk($this->job->id);
        $file = "$desk/upload";
        is_file($file) || throw new Refused('look_gone');
        $this->undo(); // An earlier turn that was cut off.
        $most = (int) Options::get('largest_mb') * 1024 * 1024;
        $version = DB::transaction(function () use ($user): Version {
            $template = Template::query()->create(['user_id' => $user->id, 'name' => 'template', 'foreign' => true]);

            return Version::query()->create(['template_id' => $template->id, 'number' => 1, 'status' => 'making', 'folder' => Make::newFolder(), 'store' => Store::now()->kind(), 'facts' => []]);
        });
        $this->job->forceFill(['template_id' => $version->template_id, 'version_id' => $version->id])->save();
        $parts = new Parts($desk, Store::at($version->store), $version->folder, null, min(Template::room($user) ?? PHP_INT_MAX, $most));
        $head = null;
        $all = '';
        $seen = $names = $contains = $left = [];
        $beat = time();
        $now = null;
        $end = function () use (&$now, &$seen, &$contains, &$left, $parts): void {
            if ($now === null) {
                return;
            }
            [$path, $size, $sum, $to, $hash, $run] = $now;
            $now = null;
            fclose($to);
            hash_equals($sum, hash_final($hash)) || throw new Refused('sum', Tar::plain($path));
            $seen[$path] = true;
            $kind = Sorts::of($path);
            if (in_array($kind, Sorts::NEVER, true)) {
                $left[] = [$path, $kind];

                return;
            }
            $holes = $size <= Secrets::LARGEST * 2 && Holes::in((string) file_get_contents($this->desk().'/one')) !== [];
            $parts->add($path, $this->desk().'/one', $run, $holes, $kind);
            if (($what = Sorts::runs($path)) !== null) {
                $contains[$what] = ($contains[$what] ?? 0) + 1;
            }
        };
        Tar::read($file, $most + self::HEAD + 200_000_000, function (string $path, int $size, bool $run) use (&$head, &$all, &$now, &$names, &$beat, $end, $desk): Closure {
            if ($head === null) {
                if ($all === '') {
                    ($path === 'template.json' && $size > 0 && $size <= self::HEAD) || throw new Refused('no_template');

                    return function (string $bytes) use (&$all): void {
                        $all .= $bytes;
                    };
                }
                $head = self::head($all);
                $all = '-';
            }
            $end();
            $one = $head['files'][$path] ?? throw new Refused('extra', Tar::plain($path));
            // Two names that are one on another machine, a file where others have a folder, the same file twice.
            $small = mb_strtolower($path);
            isset($names[$small]) && throw new Refused('twice', Tar::plain($path));
            for ($above = Files::parent($small); $above !== ''; $above = Files::parent($above)) {
                ($names[$above] ?? '') === 'file' && throw new Refused('twice', Tar::plain($path));
                $names[$above] = 'folder';
            }
            $names[$small] = 'file';
            $one[0] === $size || throw new Refused('sum', Tar::plain($path));
            if (time() - $beat > 20) {
                $beat = time();
                $this->job->touch();
            }
            $to = fopen("$desk/one", 'wb') ?: throw new Refused('disk');
            $hash = hash_init('sha256');
            $now = [$path, $size, $one[1], $to, $hash, $run];

            return function (string $bytes) use ($to, $hash): void {
                hash_update($hash, $bytes);
                fwrite($to, $bytes) === strlen($bytes) || throw new Refused('disk');
            };
        });
        if ($head === null) {
            $all === '' && throw new Refused('no_template');
            $head = self::head($all);
        }
        $end();
        count($seen) === count($head['files']) || throw new Refused('missing', Tar::plain((string) array_key_first(array_diff_key($head['files'], $seen))));
        @unlink("$desk/one");
        @unlink($file);
        $facts = $head['facts'];
        $facts['contains'] = $contains;
        $facts['kept_out'] = array_slice($left, 0, 100);
        $version->forceFill($parts->finish() + ['facts' => $facts])->save();
        $eggs = self::eggs($facts['egg']);
        Template::query()->whereKey($version->template_id)->update(['name' => $head['name'], 'note' => $head['note'], 'words' => $head['words'] === null ? null : json_encode($head['words']), 'eggs' => json_encode($eggs)]);
        $this->finish('waiting');

        return self::NEXT;
    }

    private function desk(): string
    {
        return Store::desk($this->job->id);
    }

    /** The eggs of this panel that are the same: by their own number, else by name and author. @param array{uuid: string, name: string, author: string} $of @return list<int> */
    public static function eggs(array $of): array
    {
        $same = Egg::query()->where('uuid', $of['uuid'])->pluck('id')->all();

        return $same !== [] ? $same : ($of['author'] === '' ? [] : Egg::query()->where('name', $of['name'])->where('author', $of['author'])->pluck('id')->all());
    }

    /** What stands in front of the files of a template. @return resource|string */
    public static function front(Version $version): string
    {
        $template = $version->template();
        $facts = $version->facts;
        unset($facts['lost'], $facts['kept_out']);
        $text = (string) json_encode(['format' => 1, 'made_with' => 'Templates for Pterodactyl by Zrzur, https://zrzur.com/', 'name' => $template->name, 'note' => $template->note, 'words' => $template->words, 'facts' => $facts,
            'files' => array_map(fn (array $one): array => array_slice($one, 0, 3), Parts::files($version))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return (string) gzencode(Tar::head('template.json', strlen($text)).$text.Tar::rest(strlen($text)), 6);
    }

    public static function end(): string
    {
        return (string) gzencode(str_repeat("\0", 1024));
    }

    /**
     * @return array{name: string, note: string, words: array<string, array{name: string, text: string}>|null, facts: array<string, mixed>, files: array<string, array{0: int, 1: string}>}
     */
    public static function head(string $text): array
    {
        // A worker of the queue has 128 MB. A head of millions of tiny entries would take all of it: counted before it is read.
        $most = (int) Options::get('files');
        (substr_count($text, '[') + substr_count($text, '{') <= $most + 20_000 && substr_count($text, ',') <= 5 * $most + 50_000) || throw new Refused('no_template');
        $all = json_decode($text, true, 12);
        (is_array($all) && ($all['format'] ?? null) === 1 && is_array($all['facts'] ?? null) && is_array($all['files'] ?? null)) || throw new Refused(is_array($all) && is_int($all['format'] ?? null) && $all['format'] > 1 ? 'newer_file' : 'no_template');
        count($all['files']) <= (int) Options::get('files') || throw new Refused('many', (string) Options::get('files'));
        $files = [];
        foreach ($all['files'] as $one) {
            (is_array($one) && is_string($one[0] ?? null) && is_int($one[1] ?? null) && $one[1] >= 0 && is_string($one[2] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $one[2]) === 1) || throw new Refused('no_template');
            Tar::safe($one[0]) || throw new Refused('path', Tar::plain($one[0]));
            isset($files[$one[0]]) && throw new Refused('twice', Tar::plain($one[0]));
            $files[$one[0]] = [$one[1], $one[2]];
        }
        array_sum(array_column($files, 0)) <= (int) Options::get('largest_mb') * 1024 * 1024 || throw new Refused('large', (string) Options::get('largest_mb'));

        return ['name' => self::text($all['name'] ?? '', 80) ?: 'Template', 'note' => self::text($all['note'] ?? '', 500), 'words' => self::words($all['words'] ?? null), 'facts' => self::facts($all['facts']), 'files' => $files];
    }

    public static function text(mixed $text, int $most): string
    {
        return is_string($text) ? mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', mb_scrub($text, 'UTF-8'))), 0, $most) : '';
    }

    /** @return array<string, array{name: string, text: string}>|null */
    public static function words(mixed $words): ?array
    {
        $all = [];
        foreach (['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh'] as $language) {
            $one = is_array($words) ? ($words[$language] ?? null) : null;
            $name = self::text($one['name'] ?? '', 80);
            $text = self::text($one['text'] ?? '', 500);
            if ($name !== '' || $text !== '') {
                $all[$language] = ['name' => $name, 'text' => $text];
            }
        }

        return $all === [] ? null : $all;
    }

    /** Only what is known, and only in the form it has to have. @param array<string, mixed> $from @return array<string, mixed> */
    private static function facts(array $from): array
    {
        $number = fn (mixed $value, int $least, int $most): int => is_int($value) ? max($least, min($most, $value)) : max($least, 0);
        $list = fn (mixed $value, int $most): array => is_array($value) ? array_slice(array_values(array_filter($value, is_array(...))), 0, $most) : [];
        $holes = [];
        foreach ($list($from['holes'] ?? null, 500) as $one) {
            $id = $one['id'] ?? '';
            $kind = $one['kind'] ?? '';
            if (! is_string($id) || preg_match('/^(?:s[0-9a-f]{12}|f[0-9a-f]{12}|port\d{1,2}|db\d{1,2}(?:name|user|pass))$/D', $id) !== 1 || ($kind !== match ($id[0]) {
                's' => 'secret', 'f' => 'field', 'p' => 'port', default => 'database'
            })) {
                throw new Refused('no_template');
            }
            $hole = ['id' => $id, 'kind' => $kind, 'key' => self::text($one['key'] ?? '', 80), 'places' => array_values(array_filter(array_map(fn (mixed $path): string => self::text($path, 300), array_slice((array) ($one['places'] ?? []), 0, 12))))];
            $holes[$id] = $hole + match ($kind) {
                'port' => ['port' => (int) substr($id, 4)],
                'database' => ['database' => (int) substr($id, 2), 'part' => (string) preg_replace('/^db\d+/', '', $id)],
                'field' => ['mode' => 'ask', 'default' => self::text($one['default'] ?? '', 2000)],
                default => ['mode' => in_array($one['mode'] ?? null, ['ask', 'random', 'empty'], true) ? $one['mode'] : 'ask', ...(($one['side'] ?? false) === true ? ['side' => true] : [])],
            };
        }
        $variables = [];
        foreach ($list($from['start']['variables'] ?? null, 200) as $one) {
            if (is_string($one['env'] ?? null) && preg_match('/^\w{1,191}$/D', $one['env']) === 1 && is_string($one['value'] ?? null)) {
                $variables[] = ['env' => $one['env'], 'name' => self::text($one['name'] ?? '', 191), 'value' => self::text($one['value'], 4000)];
            }
        }
        $image = $from['start']['image'] ?? null;
        $command = $from['start']['command'] ?? null;
        $tasks = [];
        foreach ($list($from['tasks'] ?? null, 50) as $one) {
            $task = ['name' => self::text($one['name'] ?? '', 191) ?: 'Task', 'is_active' => ($one['is_active'] ?? false) === true, 'only_when_online' => ($one['only_when_online'] ?? false) === true, 'tasks' => []];
            foreach (['minute', 'hour', 'day_of_month', 'month', 'day_of_week'] as $part) {
                (is_string($one[$part] ?? null) && preg_match('~^[\d*,/\-#A-Za-z]{1,60}$~D', $one[$part]) === 1) || throw new Refused('no_template');
                $task[$part] = $one[$part];
            }
            foreach ($list($one['tasks'] ?? null, 20) as $step) {
                if (in_array($step['action'] ?? null, [Task::ACTION_COMMAND, Task::ACTION_POWER, Task::ACTION_BACKUP], true)) {
                    $task['tasks'][] = ['action' => $step['action'], 'payload' => self::text($step['payload'] ?? '', 2000), 'time_offset' => $number($step['time_offset'] ?? 0, 0, 900), 'continue_on_failure' => ($step['continue_on_failure'] ?? false) === true];
                }
            }
            $tasks[] = $task;
        }
        $limits = is_array($from['limits'] ?? null) ? $from['limits'] : [];
        $left = [];
        foreach (is_array($from['left'] ?? null) ? $from['left'] : [] as $kind => $one) {
            if (in_array($kind, [...Sorts::IN, ...Sorts::OUT, ...Sorts::NEVER], true) && is_array($one)) {
                $left[$kind] = ['files' => $number($one['files'] ?? 0, 0, PHP_INT_MAX), 'size' => $number($one['size'] ?? 0, 0, PHP_INT_MAX)];
            }
        }
        $version = $from['game_version'] ?? null;

        return [
            'format' => 1,
            'game_version' => is_string($version) && preg_match('/^\d[\w.\-]{0,30}$/D', $version) === 1 ? $version : null,
            'egg' => ['uuid' => is_string($from['egg']['uuid'] ?? null) && preg_match('/^[0-9a-f-]{36}$/D', $from['egg']['uuid']) === 1 ? $from['egg']['uuid'] : '', 'name' => self::text($from['egg']['name'] ?? '', 191), 'author' => self::text($from['egg']['author'] ?? '', 191)],
            'start' => is_array($from['start'] ?? null) ? ['image' => is_string($image) && preg_match('/^~?[\w.\/\-:@ ]{1,191}$/D', $image) === 1 ? $image : '', 'command' => is_string($command) ? self::text($command, 4000) : null, 'variables' => $variables] : null,
            'limits' => ['memory' => $number($limits['memory'] ?? 0, 0, 10_000_000), 'disk' => $number($limits['disk'] ?? 0, 0, 100_000_000), 'cpu' => $number($limits['cpu'] ?? 0, 0, 100_000), 'swap' => $number($limits['swap'] ?? 0, -1, 10_000_000), 'io' => $number($limits['io'] ?? 500, 10, 1000),
                'databases' => $number($limits['databases'] ?? 0, 0, 100), 'backups' => $number($limits['backups'] ?? 0, 0, 1000), 'ports' => $number($limits['ports'] ?? 1, 1, 100)],
            // Counted, not believed.
            'ports' => max([0, ...array_column(array_filter($holes, fn (array $one): bool => $one['kind'] === 'port'), 'port')]),
            'databases' => max([0, ...array_map(fn (array $one): int => $one['database'] + 1, array_filter($holes, fn (array $one): bool => $one['kind'] === 'database'))]),
            'tasks' => $tasks,
            'holes' => array_values($holes),
            'left' => $left,
        ];
    }

    public function undo(): bool
    {
        $version = Version::query()->where('status', 'making')->find($this->job->version_id);
        if ($version !== null) {
            $version->template()->erase();
            $this->job->forceFill(['template_id' => null, 'version_id' => null]);
        }

        return true;
    }

    public function over(): void
    {
        $this->job->status === 'waiting' || Store::clearDesk($this->job->id);
    }

    /** What somebody looked at, or brought, and did not go on with. */
    public static function forget(Job $job): void
    {
        if ($job->kind === 'bring') {
            (new self($job))->undo();
        }
        Store::clearDesk($job->id);
        $job->delete();
    }
}

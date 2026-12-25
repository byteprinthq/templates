<?php

declare(strict_types=1);

namespace Templates;

use Pterodactyl\Models\Database;

/** What goes into the holes of a template for one server. */
final class Values
{
    /** What a person is asked for. @return list<array<string, mixed>> */
    public static function questions(Version $version, bool $databases = true): array
    {
        return array_values(array_filter($version->facts['holes'] ?? [], fn (array $hole): bool => in_array($hole['kind'], ['secret', 'field'], true) && ($hole['mode'] ?? 'ask') === 'ask' || ($hole['kind'] === 'database' && ! $databases)));
    }

    /**
     * @param  array<string, mixed>  $given  by hole
     * @param  list<int>  $ports  of the server, the first one first
     * @return array<string, string>
     */
    public static function start(Version $version, array $given, array $ports, string $name = '', int $number = 1): array
    {
        $values = [];
        foreach ($version->facts['holes'] ?? [] as $hole) {
            $id = (string) $hole['id'];
            $own = isset($given[$id]) ? Holes::value($given[$id]) : null;
            $values[$id] = match ($hole['kind']) {
                'port' => (string) ($ports[$hole['port']] ?? throw new Refused('ports', (string) max(1, 1 + (int) ($version->facts['ports'] ?? 0) - count($ports)))),
                // Only a name of one server or a number of one: {n} and {name} help when there are many.
                'field' => strtr($own ?? (string) ($hole['default'] ?? ''), ['{n}' => (string) $number, '{name}' => $name]),
                'database' => $own ?? '',
                default => match ($hole['mode'] ?? 'ask') {
                    'random' => Holes::draw(),
                    'empty' => '',
                    default => $own ?? '',
                },
            };
        }

        return $values;
    }

    /** @param list<int> $ids of databases, the first one first @return array<string, string> */
    public static function databases(array $ids): array
    {
        $values = [];
        foreach ($ids as $n => $id) {
            $database = Database::query()->with('host')->find($id) ?? throw new Refused('database_gone');
            $values += ["db{$n}name" => $database->database, "db{$n}user" => $database->username, "db{$n}pass" => (string) decrypt($database->password)];
        }

        return $values;
    }

    /** @param list<array<string, mixed>> $variables @param array<string, string> $values @return array<string, string> */
    public static function environment(array $variables, array $values): array
    {
        $all = [];
        foreach ($variables as $one) {
            if (isset($one['value'])) {
                $all[(string) $one['env']] = Holes::fill((string) $one['value'], $values);
            }
        }

        return $all;
    }
}

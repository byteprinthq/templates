<?php

declare(strict_types=1);

namespace Templates;

use Pterodactyl\Models\Server;

/** The version of the game on a server, as far as its files or its start settings say it. */
final class GameVersion
{
    /** @param array<string, string|null> $environment */
    public static function of(Server $server, Files $files, array $environment): ?string
    {
        // Paper and its relatives write it down at every start.
        $said = rescue(fn (): ?string => $files->facts('version_history.json') === null ? null : self::history($files->text('version_history.json', 65_536)), null, false);

        // The game itself unpacks into a folder named after its version. The last one used is the one that runs.
        $said ??= rescue(fn (): ?string => self::folder($files->in('versions')), null, false);

        return $said ?? self::variable($environment);
    }

    /** @param array<string, array{changed: int, folder: bool}> $all the folder "versions" */
    public static function folder(array $all): ?string
    {
        $all = array_filter($all, fn (array $one, int|string $name): bool => $one['folder'] && preg_match('/^\d+(?:\.\d+){1,3}[\w.\-]{0,20}$/D', (string) $name) === 1, ARRAY_FILTER_USE_BOTH);
        uasort($all, fn (array $a, array $b): int => $b['changed'] <=> $a['changed']);

        return $all === [] ? null : (string) array_key_first($all);
    }

    public static function history(string $text): ?string
    {
        return preg_match('/\(MC: ([0-9][\w.\-]{1,20})\)/', (string) (json_decode($text, true)['currentVersion'] ?? ''), $is) === 1
            || preg_match('/^([0-9][0-9.]{2,12})-/', (string) (json_decode($text, true)['currentVersion'] ?? ''), $is) === 1 ? $is[1] : null;
    }

    /** @param array<string, string|null> $environment */
    public static function variable(array $environment): ?string
    {
        foreach (['MINECRAFT_VERSION', 'MC_VERSION', 'VANILLA_VERSION', 'GAME_VERSION', 'SERVER_VERSION', 'TERRARIA_VERSION', 'FACTORIO_VERSION', 'VERSION'] as $name) {
            if (preg_match('/^v?(\d+(?:\.\d+){1,3}[\w.\-]{0,20})$/D', trim((string) ($environment[$name] ?? '')), $is) === 1) {
                return $is[1];
            }
        }

        return null;
    }

    /** -1 when the template is older than the server, 1 when it is newer, 0 for the same, null when one of them is not known. */
    public static function compare(?string $template, ?string $server): ?int
    {
        return $template === null || $server === null ? null : version_compare($template, $server);
    }
}

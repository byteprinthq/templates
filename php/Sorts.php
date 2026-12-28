<?php

declare(strict_types=1);

namespace Templates;

/** What kind a file is, by its place and its name. The person decides kind by kind and may differ for single folders and files. */
final class Sorts
{
    /** Taken unless somebody says otherwise. */
    public const array IN = ['settings', 'plugins', 'program', 'other'];

    /** Left out unless somebody says otherwise. */
    public const array OUT = ['world', 'players', 'data', 'logs', 'again', 'packages', 'archives'];

    /** Never taken. */
    public const array NEVER = ['keys', 'eula', 'ours', 'links', 'many', 'big'];

    /** Agreeing to Minecraft's EULA is for the person who runs a server; the panel asks them at the first start. */
    private const string EULA = '~^(?:[^/]+/)?eula\.txt$~iD';

    /** Folders that are not even looked into: what is in them is made or fetched anew, and there can be a hundred thousand files. */
    private const string SHUT = '~^(?:.*/)?(?:node_modules|\.git|\.venv|venv|__pycache__|\.npm|\.yarn|\.pnpm-store|\.cache|\.local|\.steam|steamapps|Steam|steamcmd)$~D';

    /** Folders of Bloxent's extensions in a server. Each has its own rights and its own page. */
    private const string OURS = '~^\.(?:templates|trash|saves|worlds|market|games|backups-plus|versions|eggs|importer|bloxent|byteprint|scanner|config|files|seasons|zomboid|cfxtools|rusttools|arktools|zomboidtools|appsx|network|terraria|palworld|planner|factorio)(?:[-/]|$)~';

    private const string KEYS = '~(?:^|/)(?:\.ssh|\.gnupg|\.aws|\.docker|\.kube|\.config/gcloud|\.wwebjs_auth|(?:auth_info|auth_state|baileys_auth)[^/]*)(?:/|$)|(?:^|/)(?:creds\.json|acme\.json|\.htpasswd)$|\.session(?:-journal)?$|(?:^|/)(?:id_(?:rsa|dsa|ecdsa|ed25519)[^/]*|[^/]+\.(?:pem|key|p12|pfx|jks|keystore|ppk|asc|kdbx)|\.netrc|\.pgpass|\.my\.cnf|\.git-credentials|\.bash_history|\.zsh_history|\.sh_history|\.node_repl_history|\.python_history|authorized_keys|known_hosts)$~iD';

    private const string PLAYERS = '~(?:^|/)(?:playerdata|userdata|players?|stats|advancements|usercache|PlayerData|SavedArksPlayers|users|accounts|auths)(?:/)|(?:^|/)(?:users|accounts|auths|usermap|bans|banned_(?:users?|ip)|admins(?:_simple)?)\.(?:json|ya?ml|csv|cfg|ini|txt|dat)$|(?:^|/)[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(?:ya?ml|json|dat|toml)$|(?:^|/)(?:usercache|usernamecache|whitelist|white-list|allowlist|ops|permissions|banned-(?:players|ips)|known_players|playerlist)\.(?:json|txt|dat)$~i';

    private const string LOGS = '~(?:^|/)(?:logs?|crash-reports|crashes|debug|dumps)/|\.(?:log|dmp|mdmp|hprof)(?:\.[0-9]+|\.gz)?$|(?:^|/)(?:hs_err_pid|core\.)\d+|(?:^|/)(?:nohup\.out|screenlog\.\d+)$|(?:^|/)(?:console|output_log|latest_log|server_?log)(?:[_\-]+\d[\w\-]*)?\.txt$~i';

    /** The server makes or fetches these by itself when it starts. bStats writes down who the server is: two must not be the same one. */
    private const string AGAIN = '~^plugins/PluginMetrics/|(?:^|/)bStats/|(?:^|/)server-id\.json$|(?:^|/)(?:cache|caches|tmp|temp|\.tmp|\.paper-remapped|\.fabric|\.mixin\.out)/|^(?:libraries|versions|bundler)/|(?:^|/)(?:session\.lock|\.DS_Store|Thumbs\.db|\.console_history|version_history\.json)$|\.(?:pid|lck|sock|swp)$~i';

    private const string ARCHIVES = '~(?:^|/)backups?/|\.(?:zip|tar|tgz|gz|bz2|xz|zst|7z|rar|mcworld|bak|old)$~i';

    private const string DATA = '~(?:^|/)sessions/|\.(?:db|sqlite3?|db3|sqlitedb|s3db|sl3|fdb|nedb|lmdb|accdb|mv\.db|h2\.db|mdb|ldb|rdb|aof)(?:-(?:wal|shm|journal))?$~i';

    private const string PLUGINS = '~^(?:plugins|mods|coremods|resourcepacks|datapacks|behavior_packs|resource_packs|extensions|addons|resources|oxide|carbon|BepInEx|Mods|tshock|ServerPlugins|serverfiles/Mods|[^/]+/addons)/~';

    private const string SETTINGS = '~(?:\.(?:ya?ml|json5?|jsonc|properties|toml|ini|conf|cfg|config|env|xml|txt|lst|hocon|secret|local|example)|(?:^|/)\.env[^/]*|(?:^|/)\.npmrc)$~i';

    public static function shut(string $folder): bool
    {
        return preg_match(self::SHUT, $folder) === 1;
    }

    public static function ours(string $path): bool
    {
        return preg_match(self::OURS, $path) === 1;
    }

    /** @param list<string> $worlds folders that hold a world */
    public static function of(string $path, array $worlds = []): string
    {
        return match (true) {
            self::ours($path) => 'ours',
            preg_match(self::EULA, $path) === 1 => 'eula',
            preg_match(self::KEYS, $path) === 1 => 'keys',
            preg_match(self::PLAYERS, $path) === 1 => 'players',
            preg_match(self::LOGS, $path) === 1 => 'logs',
            array_any($worlds, fn (string $world): bool => $path === $world || str_starts_with($path, "$world/")) => 'world',
            preg_match('~^(?:[^/]+/)?(?:worlds?|world_[^/]+|saves?|savegames?|Saved)/~i', $path) === 1, preg_match('~\.(?:wld|wld\.bak|sav|fwl|sav\.bak)$~i', $path) === 1 => 'world',
            preg_match(self::AGAIN, $path) === 1 => 'again',
            preg_match(self::DATA, $path) === 1 => 'data',
            // Plugins ship archives of their own, so only those outside count as somebody's copies.
            preg_match(self::ARCHIVES, $path) === 1 && preg_match(self::PLUGINS, $path) !== 1 => 'archives',
            preg_match(self::PLUGINS, $path) === 1 => 'plugins',
            preg_match(self::SETTINGS, $path) === 1 => 'settings',
            preg_match('~\.(?:jar|js|mjs|cjs|ts|tsx|jsx|py|php|rb|lua|go|sh|bat|cmd|ps1|exe|dll|so(?:\.\d+)*|bin|phar|x86_64|cs|wasm|sma|amxx|smx|sp)$~i', $path) === 1, preg_match('~^(?:package(?:-lock)?\.json|requirements\.txt|Dockerfile|Makefile)$~', $path) === 1 => 'program',
            default => 'other',
        };
    }

    /** Something a machine carries out. Named when a file from outside brings it. */
    public static function runs(string $path): ?string
    {
        return match (true) {
            preg_match('~\.(?:sh|bash|bat|cmd|ps1|vbs)$~i', $path) === 1 => 'scripts',
            preg_match('~\.(?:exe|dll|so(?:\.\d+)*|bin|x86_64|elf|jar|phar|wasm|smx|amxx|pyc|class)$~i', $path) === 1 => 'programs',
            preg_match('~\.(?:m?js|cjs|ts|py|php|rb|lua|cs|pl|sp|sma|groovy|sk)$~i', $path) === 1 => 'source',
            default => null,
        };
    }

    /**
     * Is a file taken? The nearest word counts: about itself, a folder above it, then its kind.
     *
     * @param  array<string, bool>  $kinds
     * @param  array<string, bool>  $paths
     */
    public static function taken(string $path, string $kind, array $kinds, array $paths): bool
    {
        if (in_array($kind, self::NEVER, true)) {
            return false;
        }
        for ($at = $path; $at !== ''; $at = Files::parent($at)) {
            if (isset($paths[$at])) {
                return $paths[$at];
            }
        }

        return $kinds[$kind] ?? in_array($kind, self::IN, true);
    }
}

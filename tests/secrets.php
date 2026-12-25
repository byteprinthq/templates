<?php

// What must not travel is found, and what is none is left alone. Needs no panel: php tests/secrets.php
declare(strict_types=1);

namespace {
    $asked = $wrong = 0;
    function throw_if(mixed $is, mixed $what = null, mixed ...$with): mixed
    {
        if ($is) {
            throw is_string($what) && class_exists($what) ? new $what(...$with) : new RuntimeException((string) $what);
        }

        return $is;
    }
    function trans(string $key): string
    {
        return $key;
    }
    function request(): object
    {
        return new class
        {
            public function user(): null
            {
                return null;
            }
        };
    }
    spl_autoload_register(function (string $class): void {
        foreach ([__DIR__.'/../php/', '/app/extensions/templates/php/'] as $root) {
            if (is_file($file = $root.basename(str_replace('\\', '/', $class)).'.php')) {
                require_once $file;

                return;
            }
        }
    });
    function is(string $what, mixed $want, mixed $got): void
    {
        $GLOBALS['asked']++;
        if ($want !== $got) {
            $GLOBALS['wrong']++;
            echo "WRONG $what:\n  wanted ", json_encode($want), "\n  got    ", json_encode($got), "\n";
        }
    }
    /** The values that are found, in their order. */
    function found(string $path, string $text, string $kind = 'secret', array $ports = []): array
    {
        return array_values(array_map(fn ($one) => $one['value'], array_filter(Templates\Secrets::find($path, $text, $ports), fn ($one) => $one['kind'] === $kind)));
    }
    /** The text with "[]" where a secret was. */
    function without(string $path, string $text): string
    {
        return Templates\Secrets::change($text, Templates\Secrets::find($path, $text), fn ($one) => $one['kind'] === 'secret' ? '[]' : null);
    }

    // Made up, all of them, and put together here so that no scanner takes them for real ones.
    $bot = 'MTE4'.str_repeat('Ab3', 7).'.GhYt12.'.str_repeat('xY9_', 7);
    $git = 'gh'.'p_'.str_repeat('a1B2', 9);
    $key = '-----BEGIN '."PRIVATE KEY-----\n".str_repeat("MIIEvQIBADANBgkqhkiG9w0BAQEFAASC\n", 4).'-----END '.'PRIVATE KEY-----';

    is('server.properties', "motd=Hi\nenable-rcon=true\nrcon.password=[]\nrcon.port=25575\nlevel-seed=\nresource-pack-sha1=\n", without('server.properties', "motd=Hi\nenable-rcon=true\nrcon.password=hunter two\nrcon.port=25575\nlevel-seed=\nresource-pack-sha1=\n"));
    is('an empty one is none', [], found('server.properties', "rcon.password=\nmanagement-server-secret=\n"));
    is('the new secret of the management server', ['q8Zr21kd'], found('server.properties', "management-server-secret=q8Zr21kd\nmanagement-server-enabled=false\n"));
    is('paper-global', "proxies:\n  velocity:\n    enabled: true\n    online-mode: true\n    secret: []\n", without('config/paper-global.yml', "proxies:\n  velocity:\n    enabled: true\n    online-mode: true\n    secret: aB3dE5fG7h\n"));
    is('velocity.toml names a file', [], found('velocity.toml', "forwarding-secret-file = \"forwarding.secret\"\nplayer-info-forwarding-mode = \"modern\"\n"));
    is('yaml with a note behind it', ['p4ss word'], found('plugins/A/config.yml', "password: p4ss word # keep it\n"));
    is('yaml in quotes', "a:\n  password: '[]'\n  token: \"[]\"\n", without('plugins/A/config.yml', "a:\n  password: 'it''s'\n  token: \"q\\\"x\"\n"));
    is('a list under a name', "tokens:\n  - []\n  - \"[]\"\nnext: 1\n", without('plugins/A/config.yml', "tokens:\n  - abcDEF1\n  - \"xyz 9\"\nnext: 1\n"));
    is('a list on one line', "api-keys: [\"[]\", []]\n", without('plugins/A/config.yml', "api-keys: [\"abc1\", def2]\n"));
    is('names under a name', "webhooks:\n  staff: []\n  enabled: true\n  wait: 5\n", without('plugins/A/config.yml', "webhooks:\n  staff: https://example.com/x\n  enabled: true\n  wait: 5\n"));
    is('a block', "private-key: |\n  []\n  []\nb: 1\n", without('plugins/A/config.yml', "private-key: |\n  abc\n  def\nb: 1\n"));
    is('json on one line', '{"port":25565,"token":"[]","x":{"apiKey":"[]"},"maxTokens":4096}', without('config.json', '{"port":25565,"token":"abc","x":{"apiKey":"d\"e"},"maxTokens":4096}'));
    is('a number in json', "{\n  \"password\": [],\n  \"b\": 1\n}", without('config.json', "{\n  \"password\": 12345,\n  \"b\": 1\n}"));
    is('.env', "BOT_TOKEN=[]\nDATABASE_URL=\"[]\"\nPORT=3000\nexport SESSION_SECRET=[]\n#OLD=1\n", without('.env', "BOT_TOKEN=abc.def\nDATABASE_URL=\"mysql://a:b@db/x\"\nPORT=3000\nexport SESSION_SECRET=zzz\n#OLD=1\n"));
    is('a program', "const token = '[]';\nclient.login(\"[]\");\nconst a = process.env.TOKEN;\nif (password === input) {}\n", without('index.js', "const token = 'abc';\nclient.login(\"def\");\nconst a = process.env.TOKEN;\nif (password === input) {}\n"));
    is('php', ['geheim1'], found('config.php', "<?php\ndefine('DB_PASSWORD', 'geheim1');\ndefine('DB_NAME', 'x');"));
    is('a shape without a name', [$bot], found('notes.txt', "remember $bot please"));
    is('a shape in a comment of a program', [$git], found('a.js', "// $git\n"));
    is('a key', [$key], found('a.txt', "x\n$key\ny"));
    is('a login in an address', ['admin:s3cret'], found('config.yml', "mirror: https://admin:s3cret@example.com/x\n"));
    is('a webhook', 1, count(found('config.yml', 'url: https://chat.example.com/api/webhooks/123456789/abcdefghijklmnopqrstuv')));
    is('a web token', 1, count(found('x.txt', 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0In0.abcdefghijk')));
    is('cfg of a game', "hostname \"My server\"\nrcon_password \"[]\"\nsv_password \"\"\nsv_setsteamaccount []\n", without('csgo/cfg/server.cfg', "hostname \"My server\"\nrcon_password \"abc def\"\nsv_password \"\"\nsv_setsteamaccount ABCDEF0123\n"));
    is('cfx', ['cfxkey1', 'mysql://u:p@h/d'], found('server.cfg', "sv_licenseKey \"cfxkey1\"\nset mysql_connection_string \"mysql://u:p@h/d\"\nset steam_webApiKey \"\"\n"));
    is('a start line', ['geheim'], found('start.sh', "./server -batchmode +rcon.password geheim +server.port 28015\n"));
    is('xml', '<a><adminPassword>[]</adminPassword><property name="TelnetPassword" value="[]"/><property name="ServerPort" value="26900"/></a>', without('serverconfig.xml', '<a><adminPassword>a&amp;b</adminPassword><property name="TelnetPassword" value="x1"/><property name="ServerPort" value="26900"/></a>'));
    is('palworld', 'OptionSettings=(ServerName="A",AdminPassword="[]",ServerPassword="[]",PublicPort=8211)', without('PalWorldSettings.ini', 'OptionSettings=(ServerName="A",AdminPassword="abc",ServerPassword="d e",PublicPort=8211)'));
    is('the machine beside a password', ['db.example.com:3306', 'lp_main', 'lucky', 'geheim9'], found('plugins/LuckPerms/config.yml', "data:\n  address: db.example.com:3306\n  database: lp_main\n  username: lucky\n  password: 'geheim9'\n  pool-settings:\n    maximum-pool-size: 10\n"));
    is('the usual words beside a password are none', ['geheim9'], found('plugins/X/config.yml', "mysql:\n  host: localhost\n  user: root\n  password: geheim9\n"));

    foreach (['password-min-length: 6', 'password-message: "Wrong password"', 'require-password: true', 'token-expiration: 3600', 'compass: north', 'passengers: 4', 'bypass: abc', 'basalt: stone', 'monkey: banana', 'keys: 3', 'key: value', 'max-tokens: 4096', 'secret-room: false', 'token: ${TOKEN}', 'password: "%password%"', 'token: "your-token-here"', 'api-key: CHANGE_ME', 'hotkey: F5'] as $line) {
        is("no secret: $line", [], found('plugins/A/config.yml', $line."\n"));
    }
    is('sentences for people', [], found('plugins/AuthMe/messages/messages_en.yml', "password:\n  wrong: '&cWrong password!'\n  password_error: \"&cPasswords do not match\"\nwrong_password: '&cNo'\n"));
    is('a sentence in a text', [], found('readme.txt', "password reset is done by mail\nThe token economy is fine\n"));
    is('chat of a wiki', [], found('docs/a.md', "Press the key to open.\n"));

    is('ports', "server-port=25565\nquery.port=[]\n", Templates\Secrets::change($t = "server-port=25565\nquery.port=25570\n", Templates\Secrets::find('server.properties', $t, [25570 => 1]), fn ($one) => $one['kind'] === 'port' ? '[]' : null));
    is('a port behind an address', ['19132'], found('plugins/Geyser/config.yml', "bedrock:\n  address: 0.0.0.0\n  bind: 0.0.0.0:19132\n  other: 19132\n", 'port', [19132 => 1]));
    is('names of the server', ['Hi there', '-42'], found('server.properties', "motd=Hi there\nlevel-seed=-42\n", 'field'));

    // Known values, in every form a file may have them.
    $known = ['g3h/eim"xyz' => 'a'];
    foreach (['g3h/eim"xyz', '"g3h\/eim\"xyz"', '"g3h/eim\"xyz"', 'g3h%2Feim%22xyz', 'g3h/eim&quot;xyz'] as $form) {
        is("known as $form", 1, count(Templates\Secrets::known('a.txt', "x $form y", $known)));
    }
    is('weak values are not looked for everywhere', [false, false, false, true], array_map(Templates\Secrets::telling(...), ['minecraft', 'abc', '12345678', 'aB3dE5fG7h']));
    is('in bytes', [true, true, true, false], [Templates\Secrets::inside("\0\1$git\0", []), Templates\Secrets::inside("\0aB3dE5fG7h\0", ['aB3dE5fG7h']), Templates\Secrets::inside(mb_convert_encoding('x aB3dE5fG7h', 'UTF-16LE'), ['aB3dE5fG7h']), Templates\Secrets::inside(random_bytes(200_000), ['aB3dE5fG7h'])]);

    // Whatever somebody writes stays a value.
    $evil = "a\"b'c\\d: \$(id) `id` #\n- x: {y}<z>&";
    $fill = fn (string $as) => Templates\Holes::fill(Templates\Holes::mark('s1', $as), ['s1' => $evil]);
    is('into json', 'a"b\'c\\d: $(id) `id` #- x: {y}<z>&', json_decode('"'.$fill('d').'"'));
    is('into yaml', 'a"b\'c\\d: $(id) `id` #- x: {y}<z>&', json_decode($fill('y')));
    is('into yaml, simply', 'geheim', Templates\Holes::fill('{{tplx:s1:y}}', ['s1' => 'geheim']));
    is('yaml keeps a word a word', ['"true"', '"123"', '""'], array_map(fn ($v) => Templates\Holes::fill('{{tplx:s1:y}}', ['s1' => $v]), ['true', '123', '']));
    is('into xml', 'a"b\'c\\d: $(id) `id` #- x: {y}<z>&', html_entity_decode($fill('x'), ENT_QUOTES | ENT_XML1));
    is('into .env', false, str_contains(substr($fill('e'), 1, -1), "'"));
    is('a port is a number', ['0', '25565'], [Templates\Holes::fill('{{tplx:p:n}}', ['p' => '1; rm']), Templates\Holes::fill('{{tplx:p:n}}', ['p' => '25565'])]);
    is('an unknown hole is empty', 'a--b', Templates\Holes::fill('a-{{tplx:zz:p}}-b', []));

    // Found by the second tester: what travelled although it must not.
    $x = 'Zq7aB9xKw4mPd';
    is('.env names that are keys', [$x, $x, $x, $x, $x, $x, $x], found('.env', "MNEMONIC=$x\nSESSION_STRING=$x\nTG_API_HASH=$x\nOPENWEATHER_KEY=$x\nSTRIPE_KEY=$x\nADMIN_AUTH=$x\nSEED_PHRASE=$x\n"));
    is('.npmrc', [$x.'1', $x.'2', $x.'3', $x.'4'], found('.npmrc', "//registry.npmjs.org/:_authToken={$x}1\n_auth={$x}2\n//npm.example.com/:_password=\"{$x}3\"\n//h.example.com/a/:_auth={$x}4\nregistry=https://registry.npmjs.org/\nalways-auth=true\n"));
    is('a token alone in front of the @', ['aB3dE5fG7hAAAAbbbb1234'], found('.gitconfig', "[remote \"o\"]\n url = https://aB3dE5fG7hAAAAbbbb1234@github.com/a/b.git\n"));
    is('a name in front of the @ is none', [], found('.gitconfig', "url = ssh://git@github.com/a/b.git\nurl = https://my-very-long-user-name-here@example.com/x\n"));
    foreach (['forwarding.secret', 'token.txt', 'bot.token', 'secrets/api_key', 'plugins/A/secret.key.txt', 'apikey'] as $file) {
        is("a file that is nothing but a secret: $file", [$x], found($file, "$x\n"));
    }
    is('a text about tokens is none', [], found('token.txt', "Tokens are given out at spawn.\n"));
    is('a rank named secret is none', [], found('plugins/A/secret.yml', "enabled: true\n"));
    is('the tokens of TShock', [$x.'r', $x.'s'], found('tshock/config.json', "{\"Settings\":{\"ApplicationRestTokens\":{\"{$x}r\":{\"Username\":\"a\",\"UserGroupName\":\"b\"},\"{$x}s\":{\"Username\":\"c\"}},\"RestApiPort\":7878}}"));
    foreach (['session.session' => 'keys', 'data/x.session-journal' => 'keys', 'auth_info_baileys/creds.json' => 'keys', 'auth_info/pre-key-1.json' => 'keys', '.wwebjs_auth/a' => 'keys', 'session/creds.json' => 'keys', '.htpasswd' => 'keys', '.kube/config' => 'keys', 'acme.json' => 'keys',
        'sessions/abc.json' => 'data', 'ts3server.sqlitedb' => 'data', 'users.s3db' => 'data', 'a.sl3' => 'data', 'a.fdb' => 'data', 'a.nedb' => 'data',
        'nohup.out' => 'logs', 'output_log.txt' => 'logs', '7DaysToDieServer_Data/output_log__2026-01-01__10-00-00.txt' => 'logs', 'screenlog.0' => 'logs', 'console.txt' => 'logs',
        'plugins/LuckPerms/yaml-storage/users/069a79f4-44e9-4726-a5be-fca90e38aaf5.yml' => 'players', 'plugins/CMI/069a79f4-44e9-4726-a5be-fca90e38aaf5.yml' => 'players', 'plugins/AuthMe/auths.yml' => 'players', 'plugins/Essentials/usermap.csv' => 'players', 'plugins/S/accounts.yml' => 'players',
        'server/rust/cfg/users.cfg' => 'players', 'server/rust/cfg/bans.cfg' => 'players', 'csgo/cfg/banned_user.cfg' => 'players', 'addons/sourcemod/configs/admins_simple.ini' => 'players',
        'config/bStats/config.txt' => 'again', 'factorio/server-id.json' => 'again', '.games/x' => 'ours', 'eula.txt' => 'eula', 'plugins/A/eula.txt' => 'plugins', 'cfg/admins_help.md' => 'other', 'console_commands.yml' => 'settings', 'plugins/A/users.md' => 'plugins'] as $path => $kind) {
        is("kind of $path", $kind, Templates\Sorts::of($path));
    }
    is('the eula never travels', false, Templates\Sorts::taken('eula.txt', 'eula', ['eula' => true], ['eula.txt' => true]));

    foreach (['a/b.txt' => true, '../a' => false, 'a/../b' => false, '/a' => false, 'a//b' => false, 'a\\b' => false, "a\nb" => false, 'a/.' => false, '' => false, 'plugins/ünï/ß.yml' => true, "a\u{202E}b" => false, str_repeat('a', 256) => false, "\xff" => false] as $path => $good) {
        is('path '.json_encode($path, JSON_INVALID_UTF8_SUBSTITUTE), $good, Templates\Tar::safe((string) $path));
    }
    foreach (['server.properties' => 'settings', 'plugins/A.jar' => 'plugins', 'plugins/bStats/config.yml' => 'again', 'plugins/A/config.yml' => 'plugins', 'plugins/Essentials/userdata/x.yml' => 'players', 'world/region/r.0.0.mca' => 'world', 'world/playerdata/a.dat' => 'players', 'logs/latest.log' => 'logs', 'cache/a.jar' => 'again',
        'libraries/a/b.jar' => 'again', 'ops.json' => 'players', 'server.jar' => 'program', '.ssh/id_rsa' => 'keys', 'tls/server.key' => 'keys', '.saves/x' => 'ours', 'plugins/LuckPerms/luckperms-h2.mv.db' => 'data', 'old.zip' => 'archives', 'plugins/A/res.zip' => 'plugins', '.env' => 'settings', 'index.js' => 'program', 'eula.txt' => 'eula'] as $path => $kind) {
        is("kind of $path", $kind, Templates\Sorts::of($path));
    }
    is('versions', ['1.21.4', '1.21.11', '1.20.1', null], [Templates\GameVersion::history('{"currentVersion":"git-Paper-497 (MC: 1.21.4)"}'), Templates\GameVersion::history('{"currentVersion":"1.21.11-65-main@abc (MC: 1.21.11)"}'), Templates\GameVersion::variable(['MINECRAFT_VERSION' => '1.20.1']), Templates\GameVersion::variable(['MINECRAFT_VERSION' => 'latest'])]);
    is('versions by folder', ['26.1', null], [Templates\GameVersion::folder(['1.21.11' => ['changed' => 5, 'folder' => true], '26.1' => ['changed' => 9, 'folder' => true], 'x' => ['changed' => 99, 'folder' => true], '9.9' => ['changed' => 99, 'folder' => false]]), Templates\GameVersion::folder([])]);
    is('minecraft makes its own', 'empty', Templates\Look::mode('secret', 'management-server-secret'));
    is('older and newer', [-1, 1, 0, null], [Templates\GameVersion::compare('1.9', '1.21'), Templates\GameVersion::compare('1.21.11', '1.21.4'), Templates\GameVersion::compare('1.21', '1.21'), Templates\GameVersion::compare(null, '1')]);

    echo "$asked asked, $wrong wrong\n";
    exit($wrong === 0 ? 0 : 1);
}

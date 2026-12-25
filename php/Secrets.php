<?php

declare(strict_types=1);

namespace Templates;

/**
 * Finds what must not travel in a template: passwords, tokens, keys, access to databases. By the name in front of a value, by the shape of the
 * value, and by values that are known from elsewhere. And, beside them, what every server wants to have for itself: its ports and its name.
 *
 * Each find is a stretch of the text. `as` says how something new has to be written there: d inside "", s inside '', c inside '' of a program,
 * y bare in YAML, e bare in an .env file, x in XML, p plainly.
 *
 * @phpstan-type Find array{at: int, len: int, value: string, key: string, kind: string, sure: bool, as: string}
 */
final class Secrets
{
    /** Bigger texts are looked through like programs: for shapes and known values, and they stay out if there is one. */
    public const int LARGEST = 2_000_000;

    private const string NAMES = 'pass(?:word|wd|phrase|wort)|(?<![a-z])pass(?![a-z])|(?-i:[a-z0-9]Pass(?![a-z]))|passw(?![a-z])|(?<![a-z])pwd|(?-i:Pwd)|secret|token|(?:api|private|access|auth|encryption|signing|session|server|master|license|licence|cd|app|login|secret|admin|rest|query)[_.\-]?keys?(?![a-z])|cookie[_.\-]?key|webhook|credential|(?<![a-z])dsn(?![a-z])|connection[_.\-]?(?:string|ur[il])|(?:mongo(?:db)?|database|db|redis|mysql|postgres(?:ql)?|amqp)[_.\-]?ur[il]|(?<![a-z])jwt|(?<![a-z])salt(?![a-z])|steam[_.\-]?(?:web[_.\-]?)?api|setsteamaccount|(?<![a-z])rcon[_.\-]?pw|(?<![a-z])pin[_.\-]?code|mnemonic|seed[_.\-]?phrase|session[_.\-]?string|(?<![a-z])api[_.\-]?hash|(?<![a-z])_auth(?![a-z])';

    /** "password-length: 6" is no password. */
    private const string AROUND = '(?:file|path|dir|directory|folder|length|size|count|enabled?|disabled?|types?|timeout|expir\w*|expiration|ttl|min|max|minimum|maximum|messages?|msg|hint|label|placeholder|policy|required|require|algorithm|mode|attempts|tries|regex|pattern|name|prefix|command|usage|limit|delay|interval|permission|title|text|description|format|header|scope|color|colour|cost|price|amount|per[_.\-]\w+|days|hours|minutes|seconds|field|column|table|env|version|protected|protection|reset|change|check|confirm\w*|wrong|incorrect|invalid|success|usage|rounds)';

    /** Nothing in there, or only a place for something. */
    private const string EMPTY = '~^(?:|true|false|null|none|nil|undefined|yes|no|on|off|default|disabled|enabled|optional|required|[*x.<>_\-]+|change[_ \-]?(?:me|this)\W*|your[_ \-].*|(?:put|enter|insert|paste)[_ \-].*|<[^>]*>|\$\{[^}]*\}|\$[A-Z_]+|%[\w.\-]+%|\{\{[^}]*\}\}|\{[\w.]+\}|env\([^)]*\)|process\.env\..*|os\.environ.*)$~iD';

    /** What gives itself away, wherever it stands. */
    private const array SHAPES = [
        '~(?<![\w\-])[MNO][A-Za-z\d_\-]{22,28}\.[A-Za-z\d_\-]{6,7}\.[A-Za-z\d_\-]{27,45}(?![\w\-])~',
        '~(?<!\d)\d{8,10}:AA[A-Za-z\d_\-]{32,34}(?![\w\-])~',
        '~(?<![A-Za-z0-9])(?:gh[pousr]_[A-Za-z0-9]{30,255}|github_pat_\w{30,255}|glpat-[\w\-]{18,64}|sk-[A-Za-z0-9_\-]{24,200}|xox[abposr]-[\w\-]{10,200}|AKIA[0-9A-Z]{16}|ASIA[0-9A-Z]{16}|AIza[\w\-]{35}|[sr]k_(?:live|test)_\w{16,200}|whsec_\w{16,100}|ptl[acr]_\w{30,80}|npm_\w{30,60}|cfxk_\w{12,80}|hf_\w{30,60}|dop_v1_\w{40,80}|SG\.[\w\-]{16,40}\.[\w\-]{30,60})~',
        '~(?<![\w\-])eyJ[A-Za-z0-9_\-]{8,2000}\.eyJ[A-Za-z0-9_\-]{8,8000}\.[A-Za-z0-9_\-]{8,2000}~',
        '~https?://[^\s"\'<>|]{3,200}/(?:api/)?webhooks?/[^\s"\'<>|)\]]{16,300}~i',
        '~-----BEGIN [A-Z ]{0,30}PRIVATE KEY(?: BLOCK)?-----.{16,20000}?-----END [A-Z ]{0,30}PRIVATE KEY(?: BLOCK)?-----~s',
    ];

    /** scheme://name:password@machine: the part before the @. */
    private const string LOGIN = '~(?<=://)([^\s/:@"\'<>]{0,100}:[^\s/@"\'<>]{1,200})(?=@[\w.\-\[])~';

    /** A token alone in front of the @ of an address: long, with digits and letters. A name of a person is not taken for one. */
    private const string ALONE = '~(?<=://)(?=[^\s/@:"\']{0,255}\d)(?=[^\s/@:"\']{0,255}[A-Za-z])[A-Za-z0-9_\-]{20,255}(?=@[\w.\-\[])~';

    /** Files that are nothing but one secret: Velocity's forwarding.secret, token.txt, bot.token. */
    private const string WHOLE = '~(?:^|/)(?:(?:[\w\-]*[._\-])?(?:token|secret|api[_\-]?key|password|passwd)(?:\.key)?(?:\.txt)?|[\w\-]+\.(?:token|secret))$~i';

    private const string FIELDS = '~^(?:motd|level-seed|server[_\-.]?name|server[_\-.]?title|(?:sv_)?hostname|serverhostname|server[_\-.]?description|sessionname)$~iD';

    /** @return list<Find> @throws Refused when the text cannot be looked through; then it is not taken */
    public static function find(string $path, string $text, array $ports = []): array
    {
        $end = self::ending($path);
        $code = in_array($end, ['js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'py', 'php', 'rb', 'lua', 'go', 'sh', 'bash', 'java', 'kt', 'groovy', 'cs', 'pl', 'gradle', 'bat', 'ps1', 'sk', 'sp'], true);
        $raw = match ($end) {
            'json', 'jsonc', 'json5' => 'd', 'xml' => 'x', default => 'p',
        };
        $all = [];
        $add = function (int $at, string $as, string $value, string $key, string $kind, bool $sure, ?int $length = null) use (&$all): void {
            $all[] = ['at' => $at, 'len' => $length ?? strlen($value), 'value' => $value, 'key' => $key, 'kind' => $kind, 'sure' => $sure, 'as' => $as];
        };
        $talk = preg_match('~(?:^|/)(?:lang|langs|languages?|locales?|messages?|translations?|i18n)(?:[/_.\-]|$)|messages?[^/]*\.\w+$~i', $path) === 1;
        // In a file of settings for the environment, "SOMETHING_KEY" is a key.
        $env = self::isEnv($path);
        $judge = function (string $key, string $value, bool $own) use ($talk, $env): bool {
            if (self::nothing($value) || ! (self::named($key) || ($env && preg_match('/(?:^|_)(?:key|auth|cookie)$/iD', $key) === 1))) {
                return false;
            }
            // In files with sentences for people a "password" is a word.
            if ($talk && preg_match('/\s|&[0-9a-f]|§|:$/i', $value) === 1) {
                return false;
            }

            return $own || preg_match('/^-?\d{1,6}(?:\.\d+)?$/D', $value) !== 1 || preg_match('/(?:password|passwd|pwd|passw|pin[_.\-]?code|pass)$/iD', $key) === 1;
        };

        foreach (self::SHAPES as $shape) {
            foreach (self::all($shape, $text) as $one) {
                $add($one[0][1], $raw, $one[0][0], self::keyBefore($text, $one[0][1]), 'secret', true);
            }
        }
        foreach (self::all(self::LOGIN, $text) as $one) {
            $add($one[1][1], $raw, $one[1][0], self::keyBefore($text, $one[1][1]), 'secret', true);
        }

        foreach (self::all(self::ALONE, $text) as $one) {
            $add($one[0][1], $raw, $one[0][0], 'token', 'secret', true);
        }
        if (preg_match(self::WHOLE, $path) === 1 && preg_match('~^\s*(?<v>\S{6,1000})\s*$~D', $text, $one, PREG_OFFSET_CAPTURE) === 1 && ! self::nothing($one['v'][0])) {
            $add($one['v'][1], 'p', $one['v'][0], basename($path), 'secret', true);
        }
        // npm writes the address of the registry in front of the name.
        if (preg_match('~(?:^|/)\.(?:npmrc|yarnrc)$~i', $path) === 1) {
            foreach (self::all('~^[ \t]*(?://[^\s=]*:)?(?<k>_authToken|_auth|_password)[ \t]*=[ \t]*["\']?(?<v>[^"\'\s$]+)~mi', $text) as $one) {
                $add($one['v'][1], 'p', $one['v'][0], $one['k'][0], 'secret', true);
            }
        }
        // TShock: the tokens of its REST API are the names of the entries.
        if (preg_match('~"ApplicationRestTokens"\s*:\s*\{(?<all>(?:[^{}]|\{[^{}]*\})*)\}~', $text, $block, PREG_OFFSET_CAPTURE) === 1) {
            foreach (self::all('~"(?<v>[^"\\\\\r\n]{4,200})"\s*:\s*\{[^{}]*\}~', $block['all'][0]) as $one) {
                $add($block['all'][1] + $one['v'][1], 'd', $one['v'][0], 'ApplicationRestTokens', 'secret', true);
            }
        }

        // name = "value", "name": "value", name => 'value', ["name"] = "value"
        foreach (self::all('~(?<k>[\w.\-]{1,80})["\']?\]?[ \t]*(?:=>|:=|[:=])[ \t]*(?:[a-z]{0,2})(?<q>["\'`])(?<v>(?:\\\\.|\'\'|(?!\k<q>)[^\\\\\r\n])*+)\k<q>~i', $text) as $one) {
            [$value, $at] = $one['v'];
            $as = $one['q'][0] === '"' ? 'd' : ($code ? 'c' : 's');
            $plain = $as === 'd' ? (json_decode('"'.$value.'"') ?? $value) : ($as === 's' ? str_replace("''", "'", $value) : $value);
            $plain = is_string($plain) ? $plain : $value;
            if ($judge($one['k'][0], $plain, true)) {
                $add($at, $as, $plain, $one['k'][0], 'secret', self::plainly($one['k'][0]), strlen($value));
            } elseif (! $code && $value !== '' && self::field($path, $one['k'][0])) {
                $add($at, $as, $plain, $one['k'][0], 'field', true, strlen($value));
            }
        }
        foreach (self::all('~(?:define\(\s*["\'](?<k>\w{1,80})["\']\s*,|(?<l>\.login)\()\s*(?<q>["\'`])(?<v>(?:\\\\.|(?!\k<q>)[^\\\\\r\n])++)\k<q>~i', $code ? $text : '') as $one) {
            $key = $one['k'][0] ?? '';
            if ($key === '' ? preg_match(self::EMPTY, $one['v'][0]) !== 1 : $judge($key, $one['v'][0], true)) {
                $add($one['v'][1], $one['q'][0] === '"' ? 'd' : 'c', $one['v'][0], $key === '' ? 'login' : $key, 'secret', true);
            }
        }
        // <name>value</name> and name="..." value="..."
        if (str_contains($text, '<')) {
            foreach (self::all('~<(?<k>[\w.\-]{1,80})(?:\s[^<>]{0,300})?>(?<v>[^<>]{1,2000})</\k<k>>~', $text) as $one) {
                $value = trim($one['v'][0]);
                if ($judge($one['k'][0], html_entity_decode($value), false)) {
                    $add($one['v'][1] + (int) strpos($one['v'][0], $value), 'x', html_entity_decode($value), $one['k'][0], 'secret', self::plainly($one['k'][0]), strlen($value));
                }
            }
            foreach (self::all('~\b(?:name|key|id)\s*=\s*"(?<k>[\w.\-]{1,80})"\s+value\s*=\s*"(?<v>[^"\r\n]{0,2000})"~i', $text) as $one) {
                if ($judge($one['k'][0], html_entity_decode($one['v'][0]), false)) {
                    $add($one['v'][1], 'x', html_entity_decode($one['v'][0]), $one['k'][0], 'secret', self::plainly($one['k'][0]), strlen($one['v'][0]));
                } elseif ($one['v'][0] !== '' && self::field($path, $one['k'][0])) {
                    $add($one['v'][1], 'x', html_entity_decode($one['v'][0]), $one['k'][0], 'field', true, strlen($one['v'][0]));
                }
            }
        }
        if (! $code || in_array($end, ['sh', 'bash', 'bat'], true)) {
            $as = in_array($end, ['yml', 'yaml'], true) ? 'y' : (self::isEnv($path) || $end === 'sh' ? 'e' : $raw);
            $properties = $end === 'properties';
            // name: value, name = value, to the end of the line
            foreach (self::all('~^(?<i>[ \t]*(?:-[ \t]+)?)(?:export[ \t]+|set[ \t]+)?["\']?(?<k>[\w.\-]{1,80})["\']?[ \t]*(?:=>|[:=])[ \t]*(?<v>[^\s"\'`\[{|>&*!][^\r\n]{0,4000})?(?<e>[\[|>][^\r\n]{0,4000})?[ \t]*$~m', $text) as $one) {
                $key = $one['k'][0];
                $value = isset($one['v']) && $one['v'][1] >= 0 ? $one['v'][0] : '';
                if (! $properties) {
                    $value = (string) preg_replace('/[ \t]+(?:#|\/\/|;).*$/', '', $value);
                }
                $value = rtrim(in_array($end, ['json', 'jsonc', 'json5'], true) ? rtrim($value, ", \t") : $value);
                if ($value !== '') {
                    if ($judge($key, $value, false)) {
                        $add($one['v'][1], $as, $value, $key, 'secret', self::plainly($key));
                    } elseif (self::field($path, $key)) {
                        $add($one['v'][1], $as, $value, $key, 'field', true);
                    }

                    continue;
                }
                if (self::named($key)) {
                    foreach (self::below($text, $one[0][1] + strlen($one[0][0]), $one, $as, preg_match('/(?:passwords|secrets|tokens|keys|credentials|webhooks|users)$/iD', $key) === 1) as [$at, $much, $how, $value]) {
                        if (preg_match(self::EMPTY, $value) !== 1) {
                            $add($at, $how, $value, $key, 'secret', self::plainly($key), $much);
                        }
                    }
                }
            }
            // rcon_password "value", set mysql_connection_string "value"
            foreach (self::all('~^[ \t]*(?:\+|sets?r?[ \t]+)?(?<k>[\w.]{2,80})[ \t]+(?<q>"?)(?<v>[^"\s][^"\r\n]{0,2000}?)\k<q>[ \t]*(?:(?://|\#).*)?$~mi', in_array($end, ['cfg', 'conf', 'txt', 'ini', 'rc', ''], true) ? $text : '') as $one) {
                if (preg_match('/^[:=]/', $one['v'][0]) === 1) {
                    continue;
                }
                // "password reset is done by mail": bare words after each other are a sentence.
                if ($judge($one['k'][0], $one['v'][0], false) && ($one['q'][0] === '"' || ! str_contains($one['v'][0], ' '))) {
                    $add($one['v'][1], $one['q'][0] === '"' ? 'd' : 'p', $one['v'][0], $one['k'][0], 'secret', self::plainly($one['k'][0]));
                } elseif (self::field($path, $one['k'][0])) {
                    $add($one['v'][1], $one['q'][0] === '"' ? 'd' : 'p', $one['v'][0], $one['k'][0], 'field', true);
                }
            }
            // On the line that starts something: --password=value, -rcon.password "value", +sv_setsteamaccount value
            foreach (self::all('~(?<=[\s"\'])(?:--?|\+)(?<k>[\w.\-]{2,80})(?:=|[ \t]+(?![+\-]))(?<q>["\']?)(?<v>[^"\'\s][^"\'\r\n\s]{0,500})\k<q>~', " $text") as $one) {
                if ($judge($one['k'][0], $one['v'][0], false)) {
                    $add($one['v'][1] - 1, 'p', $one['v'][0], $one['k'][0], 'secret', true);
                }
            }
            // A command of a planned task or of the start: "login password value"
            foreach ($path === 'task.cfg' ? self::all('~(?<![\w.\-])(?<k>[\w.\-]{2,80})[ \t]+(?=(?<v>(?=\S*\d)\S{5,500}|\S{8,500})(?:\s|$))~', $text) : [] as $one) {
                if ($judge($one['k'][0], $one['v'][0], false) && (self::telling($one['v'][0]) || preg_match('/\d/', $one['v'][0]) === 1)) {
                    $add($one['v'][1], 'p', $one['v'][0], $one['k'][0], 'secret', true);
                }
            }
            self::doors($text, $all, $add, $as);
        }
        if ($ports !== []) {
            foreach (self::all('~(?<k>[\w.\-]{0,60}(?:port|bind|address|listen|listener|host|addr)[\w\-]{0,20})["\']?[ \t]*(?:=>|[:=]|[ \t])[ \t]*["\']?(?:[\w.\-\[\]*]{0,80}:)?(?<v>\d{2,5})(?![\d.:])~i', $code ? '' : $text) as $one) {
                if (isset($ports[(int) $one['v'][0]])) {
                    $add($one['v'][1], 'n', $one['v'][0], $one['k'][0], 'port', true);
                }
            }
        }

        return self::apart($all);
    }

    /** Nothing in there, or only a place for something. */
    public static function nothing(string $value): bool
    {
        return preg_match(self::EMPTY, trim($value)) === 1;
    }

    /** By name and shape, and the known values. A name of a server that holds a known value is no place to fill in: the value has to go. @param array<string, string> $known @param array<int, int> $ports @return list<Find> */
    public static function both(string $path, string $text, array $ports, array $known): array
    {
        $there = self::known($path, $text, $known);
        $finds = array_filter(self::find($path, $text, $ports), fn (array $find): bool => $find['kind'] !== 'field'
            || ! array_any($there, fn (array $other): bool => $find['at'] < $other['at'] + $other['len'] && $other['at'] < $find['at'] + $find['len']));

        return [...array_values($finds), ...$there];
    }

    /** Does this name stand in front of a secret? */
    public static function named(string $key): bool
    {
        return self::is('~'.self::NAMES.'~i', $key) && ! self::is('~(?:^|[_.\-]|(?-i:(?<=[a-z])(?=[A-Z])))'.self::AROUND.'$~iD', $key)
            && ! self::is('~^(?:enable|use|allow|require|has|is|show|hide|check|min|max|force|needs?|generate|validate)[_.\-]?(?=[A-Z_.\-])~', $key);
    }

    /** Names that leave no doubt. The others can be called "no secret" by the person who makes the template. */
    private static function plainly(string $key): bool
    {
        return self::is('~(?:pass(?:word|wd|phrase|wort)|secret|token|api[_.\-]?key|private[_.\-]?key)s?$~iD', $key);
    }

    /** Known values in a text, wherever they stand. @param array<string, string> $known value => what it belongs to @return list<Find> */
    public static function known(string $path, string $text, array $known): array
    {
        $as = match (self::ending($path)) {
            'json', 'jsonc', 'json5' => 'd', 'xml' => 'x', default => 'p',
        };
        $all = [];
        foreach ($known as $value => $of) {
            $value = (string) $value;
            foreach (array_unique([$value, substr((string) json_encode($value), 1, -1), substr((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1), rawurlencode($value), htmlspecialchars($value)]) as $form) {
                for ($at = 0; $form !== '' && ($at = strpos($text, $form, $at)) !== false; $at += strlen($form)) {
                    $all[] = ['at' => $at, 'len' => strlen($form), 'value' => $value, 'key' => $of, 'kind' => 'known', 'sure' => true, 'as' => $as];
                }
            }
        }

        return self::apart($all);
    }

    /** Strong enough to be looked for everywhere. "minecraft" would be found in every second file. */
    public static function telling(string $value): bool
    {
        return strlen($value) >= 8 && preg_match('/^(?:[a-z]+|[A-Z]+|[A-Z][a-z]+|\d+|[\d.:]+)$/D', $value) !== 1 && preg_match(self::EMPTY, $value) !== 1;
    }

    /** Is there anything of that in bytes that are no text? @param list<string> $known */
    public static function inside(string $bytes, array $known): bool
    {
        foreach ($known as $value) {
            if (str_contains($bytes, (string) $value) || str_contains($bytes, (string) mb_convert_encoding((string) $value, 'UTF-16LE', 'UTF-8'))) {
                return true;
            }
        }

        // Only those that hardly happen by chance.
        return self::is(self::SHAPES[2], $bytes) || self::is(self::SHAPES[0], $bytes) || self::is('~-----BEGIN [A-Z ]{0,30}PRIVATE KEY(?: BLOCK)?-----\s+[A-Za-z0-9+/=:\-, \r\n]{100}~', $bytes);
    }

    /** Puts something else in the place of finds, the last one first. @param list<Find> $finds @param callable(Find): ?string $with null leaves it */
    public static function change(string $text, array $finds, callable $with): string
    {
        foreach (array_reverse(self::apart($finds)) as $find) {
            if (($new = $with($find)) !== null) {
                $text = substr_replace($text, $new, $find['at'], $find['len']);
            }
        }

        return $text;
    }

    public static function isEnv(string $path): bool
    {
        return preg_match('~(?:^|/)\.env[^/]*$|\.env$~i', $path) === 1;
    }

    public static function isText(string $bytes): bool
    {
        return ! str_contains(substr($bytes, 0, 65_536), "\0");
    }

    private static function field(string $path, string $key): bool
    {
        return substr_count($path, '/') <= 4 && self::is(self::FIELDS, $key) && Sorts::of($path) !== 'program';
    }

    /**
     * What stands below "tokens:" or in its brackets.
     *
     * @param  array<string|int, array{0: string, 1: int}>  $line
     * @return list<array{0: int, 1: int, 2: string, 3: string}> where, how long, how written, what
     */
    private static function below(string $text, int $after, array $line, string $as, bool $named): array
    {
        $found = [];
        $open = isset($line['e']) && $line['e'][1] >= 0 ? $line['e'] : null;
        if ($open !== null && $open[0][0] === '[') {
            $close = strpos($text, ']', $open[1]);
            $inside = substr($text, $open[1] + 1, min(20_000, ($close === false ? strlen($text) : $close) - $open[1] - 1));
            foreach (self::all('~(?<q>["\'])(?<v>(?:\\\\.|(?!\k<q>)[^\\\\])*+)\k<q>|(?<b>[^\s,"\'\[\]]+)~', $inside) as $one) {
                $bare = isset($one['b']) && $one['b'][1] >= 0;
                $value = $bare ? $one['b'] : $one['v'];
                $found[] = [$open[1] + 1 + $value[1], strlen($value[0]), $bare ? $as : ($one['q'][0] === '"' ? 'd' : 's'), $value[0]];
            }

            return $found;
        }
        $deep = strlen($line['i'][0]);
        $block = $open !== null;
        $at = $after;
        while (preg_match('~\G\r?\n(?<i>[ \t]*)(?<t>[^\r\n]*)~', $text, $is, PREG_OFFSET_CAPTURE, $at) === 1) {
            $at = $is[0][1] + strlen($is[0][0]);
            [$rest, $from] = $is['t'];
            if (trim($rest) === '' || $rest[0] === '#') {
                if ($at >= strlen($text)) {
                    break;
                }

                continue;
            }
            $much = strlen($is['i'][0]);
            $item = str_starts_with($rest, '- ');
            if ($much < $deep || ($much === $deep && ! $item)) {
                break;
            }
            if ($block) {
                $found[] = [$from, strlen(rtrim($rest)), 'p', rtrim($rest)];

                continue;
            }
            if (preg_match('~^(?:-[ \t]+)(?<q>["\']?)(?<v>[^"\'\s][^"\'\r\n]*?)\k<q>[ \t]*$~', $rest, $one, PREG_OFFSET_CAPTURE) === 1 && preg_match('~^[\w.\-]+:\s~', $one['v'][0]) !== 1) {
                $found[] = [$from + $one['v'][1], strlen($one['v'][0]), $one['q'][0] === '"' ? 'd' : ($one['q'][0] === "'" ? 's' : $as), $one['v'][0]];
            } elseif ($named && preg_match('~^["\']?[\w.\-@]+["\']?[ \t]*:[ \t]+(?<q>["\']?)(?<v>[^"\'\s][^"\'\r\n]*?)\k<q>[ \t]*$~', $rest, $one, PREG_OFFSET_CAPTURE) === 1 && preg_match('/^(?:-?[\d.]+|true|false)$/iD', $one['v'][0]) !== 1) {
                $found[] = [$from + $one['v'][1], strlen($one['v'][0]), $one['q'][0] === '"' ? 'd' : ($one['q'][0] === "'" ? 's' : $as), $one['v'][0]];
            }
        }

        return $found;
    }

    /** Beside a password stand the machine and the name it is for. @param list<Find> $all */
    private static function doors(string $text, array $all, callable $add, string $as): void
    {
        foreach ($all as $find) {
            if ($find['kind'] !== 'secret' || ! self::is('~pass|pwd~i', $find['key']) || self::is('~rcon|admin|server|join|game~i', $find['key'])) {
                continue;
            }
            $start = strrpos(substr($text, 0, $find['at']), "\n");
            $start = $start === false ? 0 : $start + 1;
            $deep = strspn($text, " \t", $start);
            $from = $start;
            for ($n = 0; $n < 8 && $from > 0; $n++) {
                $before = strrpos(substr($text, 0, $from - 1), "\n");
                $before = $before === false ? 0 : $before + 1;
                $much = strspn($text, " \t", $before);
                if (trim(substr($text, $before, $from - $before)) !== '' && $much < $deep) {
                    break;
                }
                $from = $before;
            }
            $lines = implode("\n", array_slice(explode("\n", substr($text, $from, 6000)), 0, 17));
            $indent = $deep === 0 ? '' : '[ \t]{'.$deep.'}';
            foreach (self::all('~^'.$indent.'["\']?(?<k>(?:[\w.\-]*[_.\-])?(?:user(?:name)?|login|host(?:name)?|address|database|db(?:[_.\-]?name)?|schema|server))["\']?[ \t]*[:=][ \t]*(?<q>["\']?)(?<v>[^"\'\s,][^"\'\r\n]{0,200}?)\k<q>[ \t]*,?[ \t]*\r?$~mi', $lines) as $one) {
                $value = $one['v'][0];
                if (preg_match('~^(?:localhost|127\.0\.0\.1|0\.0\.0\.0|root|sa|admin|minecraft|true|false|\d+|mysql|sqlite|h2|mariadb|postgresql|mongodb)(?::\d+)?$~iD', $value) !== 1 && preg_match(self::EMPTY, $value) !== 1) {
                    $add($from + $one['v'][1], $one['q'][0] === '"' ? 'd' : ($one['q'][0] === "'" ? 's' : $as), $value, $one['k'][0], 'secret', false);
                }
            }
        }
    }

    /** What a value without a name belongs to, for people. */
    private static function keyBefore(string $text, int $at): string
    {
        $start = max(0, $at - 160);
        $line = substr($text, $start, $at - $start);
        $line = substr($line, (int) strrpos("\n$line", "\n"));

        return preg_match('~([\w.\-]{2,60})["\']?\]?\s*(?:=>|[:=(,])\s*[^:=]*$~', $line, $is) === 1 ? $is[1] : '';
    }

    /** No find lies in another; the longer one stays, a secret before anything else. @param list<Find> $all @return list<Find> */
    private static function apart(array $all): array
    {
        usort($all, fn (array $a, array $b): int => [$a['kind'] === 'port' || $a['kind'] === 'field' ? 1 : 0, $b['len']] <=> [$b['kind'] === 'port' || $b['kind'] === 'field' ? 1 : 0, $a['len']]);
        $taken = [];
        foreach ($all as $find) {
            if ($find['len'] > 0 && ! array_any($taken, fn (array $other): bool => $find['at'] < $other['at'] + $other['len'] && $other['at'] < $find['at'] + $find['len'])) {
                $taken[] = $find;
            }
        }
        usort($taken, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $taken;
    }

    private static function ending(string $path): string
    {
        return self::isEnv($path) ? 'env' : strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private static function is(string $pattern, string $text): bool
    {
        $is = preg_match($pattern, $text);
        throw_if($is === false, Refused::class, 'unclear');

        return $is === 1;
    }

    /** @return list<array<string|int, array{0: string, 1: int}>> */
    private static function all(string $pattern, string $text): array
    {
        if ($text === '') {
            return [];
        }
        throw_if(preg_match_all($pattern, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false, Refused::class, 'unclear');

        return $all;
    }
}

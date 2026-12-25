<?php

declare(strict_types=1);

namespace Templates;

/**
 * Places in a template where something of one server belongs: {{tplx:<which>:<how>}} in a file, the start or a planned task. What stands there
 * is asked for, drawn, or known when the template is put on a server.
 */
final class Holes
{
    private const string MARK = '~\{\{tplx:([a-z0-9]{1,16}):([dscyexpn])\}\}~';

    public static function mark(string $id, string $as): string
    {
        return '{{tplx:'.$id.':'.$as.'}}';
    }

    /** @return list<string> */
    public static function in(string $text): array
    {
        return preg_match_all(self::MARK, $text, $all) > 0 ? array_values(array_unique($all[1])) : [];
    }

    /** @param array<string, string> $values */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback(self::MARK, fn (array $is): string => self::written((string) ($values[$is[1]] ?? ''), $is[2]), $text);
    }

    /** As a value has to be written at this place, so that it can never become more than a value. */
    private static function written(string $value, string $as): string
    {
        $value = (string) preg_replace('/[\x00-\x1f\x7f]/', '', $value);
        $quoted = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return match ($as) {
            'd' => substr($quoted, 1, -1),
            's' => str_replace("'", "''", $value),
            'c' => str_replace(['\\', "'", '`', '${'], ['\\\\', "\\'", '\\`', '\\${'], $value),
            'y' => preg_match('~^[A-Za-z_/][\w./@\-]*$~D', $value) === 1 && preg_match('~^(?:true|false|null|yes|no|on|off|y|n)$~iD', $value) !== 1 ? $value : $quoted,
            // In double quotes a shell would still carry out $( ) and ` `.
            'e' => preg_match('~^[\w./:@%+,=\-]*$~D', $value) === 1 ? $value : "'".str_replace("'", '', $value)."'",
            'x' => htmlspecialchars($value, ENT_QUOTES | ENT_XML1),
            'n' => preg_match('/^\d{1,5}$/D', $value) === 1 ? $value : '0',
            default => $value,
        };
    }

    /** What a person wrote for a server, checked. */
    public static function value(mixed $value): string
    {
        if (! is_scalar($value) || strlen($value = (string) $value) > 2000 || ! mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value) === 1 || str_contains($value, '{{tplx:')) {
            throw new Refused('value');
        }

        return $value;
    }

    /** Something new that nobody else has. */
    public static function draw(): string
    {
        return bin2hex(random_bytes(16));
    }
}

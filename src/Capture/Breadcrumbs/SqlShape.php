<?php

declare(strict_types=1);

namespace RunResq\Sensor\Capture\Breadcrumbs;

/**
 * A SQL statement as a SHAPE: every literal replaced by `?`, so no value an end user typed can be in it. Pure and bounded: the input is cut BEFORE any regex runs (a
 * hostile 100 KB statement costs the same as a 4 KB one), and the result holds none of the characters the hub refuses (a quote, a backslash, a control character, a run of four digits): a digit run is
 * replaced even inside an identifier, a double quote around an identifier is dropped. A statement that cannot be reduced is no shape at all (empty string).
 */
final class SqlShape
{
    public const INPUT_MAX_BYTES = 4_000;

    public const MAX_BYTES = 200;

    /**
     * @param  string  $driver  decides what a backslash, a `#` and a double quote are. Only `mysql` and `mariadb` read a backslash as an escape and `#` as a comment; a double quote is a name on pgsql and sqlsrv (when it is
     *                          name-shaped and not where a value stands), a value everywhere else.
     */
    public static function of(string $sql, string $driver = 'pgsql'): string
    {
        $s = substr($sql, 0, self::INPUT_MAX_BYTES);

        return self::shape(self::plain($s, $driver) ?? self::read($s, $driver));
    }

    private static function shape(string $s): string
    {
        $steps = [
            '~\b0x[0-9a-f]+~i' => '?',
            '~\d+~' => '?',
            '~\bIN\s*\(\s*(?:\?\s*,\s*)*\?\s*\)~i' => 'IN (?)',
            '~[\\\\\x00-\x1f\x7f\']+~' => ' ',
            '~\s+~' => ' ',
        ];
        foreach ($steps as $pattern => $replacement) {
            $s = preg_replace($pattern, $replacement, $s);
            if ($s === null) {
                return '';
            }
        }

        return mb_strcut(trim($s), 0, self::MAX_BYTES, 'UTF-8');
    }

    /**
     * The quick way, on every query of the application: what {@see self::read()} would return, where nothing in the statement can be misread. It holds no `'`, `\`, `#`, `$` or comment, its backticks pair up, and a double
     * quote only closes a name (on pgsql and sqlsrv) where no value can stand. Null where the statement has to be read.
     */
    private static function plain(string $sql, string $driver): ?string
    {
        if (strpbrk($sql, '\'\\#$') !== false || str_contains($sql, '--') || str_contains($sql, '/*') || substr_count($sql, '`') % 2 !== 0) {
            return null;
        }
        if (! str_contains($sql, '"')) {
            return $sql;
        }
        if (($driver !== 'pgsql' && $driver !== 'sqlsrv') || str_contains($sql, '""') || str_contains($sql, '`')) {
            return null;
        }
        $rest = preg_replace('~"[A-Za-z_]\w*+"~', '', $sql);
        // Null or a quote left over: something else than names. Then a name after a comparison or in an `in` or `values` list, unless a column follows or goes before it.
        if ($rest === null || str_contains($rest, '"') || preg_match('~(?:[=<>]|\bi?like)\s*+"\w++"(?!\.)|\b(?:in|values)\s*+\([^()]*?(?<!\.)"\w++"(?!\.)~i', $sql) !== 0) {
            return null;
        }

        return str_replace('"', '', $sql);
    }

    /** Does a value stand here: after a comparison or `like`, or in an open `in (` or `values (` list? Looks only at the end of what was read. */
    private static function valueStandsAfter(string $out): bool
    {
        for ($end = strlen($out); $end > 0 && ctype_space($out[$end - 1]); $end--) {
        }
        if (preg_match('~(?:[=<>]|\bi?like)\z~i', substr($out, max(0, $end - 6), min($end, 6))) === 1) {
            return true;
        }
        $open = strrpos($out, '(');
        $close = strrpos($out, ')');

        return $open !== false && ($close === false || $close < $open) && preg_match('~\b(?:in|values)\s*+\z~i', substr($out, max(0, $open - 16), min($open, 16))) === 1;
    }

    /**
     * The statement with its comments out and its quoted texts replaced, read one token at a time. Where it cannot be read cleanly to its end (a text or a comment with no end, or one that two kinds of database
     * would end in different places), only what stands before the first quoted text is kept: an earlier quote may have been paired wrongly.
     */
    private static function read(string $sql, string $driver): string
    {
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        $token = '~\G(?:'.implode('|', [
            '(?<comment>/\*(?:(?!/\*|\*/).)*+\*/|'.($mysql ? '--(?=[ \t\r\n]|\z)[^\n]*+|#[^\n]*+' : '--[^\n]*+').')',
            // For a database without the escape, a backslash before a quote is read both ways: such a text matches nothing here, and so is not read.
            '(?<single>\''.($mysql ? '(?>[^\'\\\\]++|\\\\.|\'\')*+' : '(?>[^\'\\\\]++|\'\'|\\\\\\\\|\\\\(?![\'\\\\]))*+').'\')',
            '(?<double>"'.($mysql ? '(?>[^"\\\\]++|\\\\.|"")*+' : '(?>[^"\\\\]++|""|\\\\\\\\|\\\\(?!["\\\\]))*+').'")',
            '(?<tick>`(?>[^`]++|``)*+`)',
            '(?<dollar>\$(?<tag>(?:[A-Za-z_]\w*+)?)\$'.($driver === 'pgsql' ? '.*?' : '[^\'"`]*?').'\$\k<tag>\$)',
            '(?<unread>[\'"`]|/\*|--|\$(?:[A-Za-z_]\w*+)?\$|'.($mysql ? '(?!)' : ($driver === 'pgsql' ? '#(?![>\-])' : '#')).')',
            '(?<plain>[^\'"`/#$\-]++|.)',
        ]).')~s';
        $out = '';
        $firstValue = null;
        for ($at = 0, $length = strlen($sql); $at < $length; $at += strlen($m[0])) {
            if (preg_match($token, $sql, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1 || $m['unread'] !== null || ($mysql && preg_match('~\A/\*!.*[\'"`]~s', $m[0]) === 1)) {
                return substr($out, 0, $firstValue ?? strlen($out)).'?';
            }
            $value = $m['single'] !== null || $m['dollar'] !== null;
            if ($m['double'] !== null) {
                $value = ! in_array($driver, ['pgsql', 'sqlsrv'], true) || preg_match('~\A"[A-Za-z_]\w*+"\z~', $m[0]) !== 1
                    // A name where a value stands, `= "x"` or in a list after `in` or `values`, is hidden unless it is part of a column: `"t"."id"`.
                    || (($sql[$at - 1] ?? '') !== '.' && ($sql[$at + strlen($m[0])] ?? '') !== '.' && self::valueStandsAfter($out));
            }
            if ($value) {
                $firstValue ??= strlen($out);
                $out .= '?';
            } elseif ($m['double'] !== null) {
                $out .= substr($m[0], 1, -1);
            } else {
                $out .= $m['comment'] !== null ? ' ' : $m[0];
            }
        }

        return $out;
    }
}

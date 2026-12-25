<?php

declare(strict_types=1);

namespace Ldb\Sql;

/**
 * T-SQL variables live until the end of their batch, so statements sharing one must be sent together:
 * finds the neighbouring statements of a ";"-split SQL Server script that belong into one batch.
 */
final class TsqlVariables
{
    /** A literal, quoted name or comment, or (as "name") a word or variable. */
    private const TOKEN = '/\'(?:[^\']++|\'\')*+\'|"(?:[^"]++|"")*+"|\[(?:[^\]]++|\]\])*+\]|--[^\n]*+'
        . '|(?<comment>\/\*(?:[^*\/]++|(?&comment)|\*(?!\/)|\/(?!\*))*+\*\/)'
        . '|(?<name>[@\w#$\x80-\xFF]++)/s';

    /** These must be the first statement of a batch, so nothing can be put in front of them. */
    private const BATCH_START = '/^(?:CREATE|ALTER)(?: OR ALTER)? (?:PROC|PROCEDURE|FUNCTION|TRIGGER|VIEW|SCHEMA|DEFAULT|RULE)$/';

    /** Whether the statement declares a variable that later statements may use. */
    public static function declares(string $sql): bool
    {
        if (stripos($sql, 'DECLARE') === false || self::startsBatch($sql)) {
            return false;
        }
        $words = self::words($sql);
        return in_array('DECLARE', $words, true) && self::variables($words) !== [];
    }

    /** Whether the statement has to be the first one of its batch (CREATE PROCEDURE, CREATE VIEW, …). */
    public static function startsBatch(string $sql): bool
    {
        if (!preg_match('/\b(?:CREATE|ALTER)\b/i', $sql)) {
            return false;
        }
        $words = self::words($sql, 4);
        $length = array_slice($words, 1, 2) === ['OR', 'ALTER'] ? 4 : 2;
        return preg_match(self::BATCH_START, implode(' ', array_slice($words, 0, $length))) === 1;
    }

    /**
     * Groups of statements to send as one batch: from a declaration to the last use of its variables,
     * including an ELSE that a ";" separates from its IF.
     * @param string[] $statements
     * @return list<array{0:int,1:int}> first and last index of every group, in order and without gaps
     */
    public static function groups(array $statements): array
    {
        $groups = [];
        $declared = []; // variable => index of the statement declaring it
        foreach ($statements as $i => $sql) {
            $words = [];
            if (self::startsBatch($sql)) {
                $declared = [];
            } elseif ($declared !== [] || preg_match('/DECLARE|ELSE/i', $sql)) {
                $words = self::words($sql);
            }
            $variables = self::variables($words);
            $first = min(array_merge([$i], array_values(array_intersect_key($declared, $variables))));
            if ($i > 0 && ($words[0] ?? '') === 'ELSE') {
                $first = min($first, $i - 1);
            }
            while ($groups !== [] && $groups[count($groups) - 1][1] >= $first) {
                $first = min($first, array_pop($groups)[0]);
            }
            $groups[] = [$first, $i];
            if (in_array('DECLARE', $words, true)) {
                $declared += array_fill_keys(array_keys($variables), $i);
            }
        }
        return $groups;
    }

    /** @return array<string,true> local variables (@x, not @@x) among the words */
    private static function variables(array $words): array
    {
        $variables = [];
        foreach ($words as $word) {
            if ($word[0] === '@' && ($word[1] ?? '@') !== '@') {
                $variables[$word] = true;
            }
        }
        return $variables;
    }

    /** @return string[] upper-cased words and variables outside literals, quoted names and comments */
    private static function words(string $sql, int $limit = PHP_INT_MAX): array
    {
        $words = [];
        $offset = 0;
        while (count($words) < $limit && preg_match(self::TOKEN, $sql, $m, PREG_OFFSET_CAPTURE, $offset)) {
            if (isset($m['name']) && $m['name'][1] >= 0) {
                $words[] = strtoupper($m['name'][0]);
            }
            $offset = $m[0][1] + strlen($m[0][0]);
        }
        return $words;
    }
}

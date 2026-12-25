<?php

declare(strict_types=1);

namespace Ldb\Routine;

use Ldb\Http\ApiException;
use PDO;

/**
 * SQL Server: procedures, scalar / inline / multi-statement table-valued functions and DML
 * triggers. Definitions come from OBJECT_DEFINITION (header parsed for defaults / options).
 * Edits use CREATE OR ALTER (SQL Server 2016 SP1+) or ALTER (both keep permissions); renames
 * and type changes are DROP + CREATE in one transaction. No events.
 */
final class SqlSrvRoutineEditor extends RoutineEditor
{
    protected const QUOTED = parent::QUOTED . '|\[(*COMMIT)(?:[^\]]++|\]\])*+\]';
    private const MAX_NAME = 128;
    /** *Info properties the form does not show. */
    private const KEPT = ['options', 'for_replication', 'order'];

    protected function detectServer(): array
    {
        $pdo = $this->requireDb()->pdo();
        $v = (string) $pdo->query("SELECT CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(64))")->fetchColumn();
        return ['version' => $v];
    }

    /** CREATE OR ALTER exists from 13.0.4001 (2016 SP1). */
    public function canCreateOrAlter(): bool
    {
        return version_compare((string) ($this->server['version'] ?? '0'), '13.0.4001', '>=');
    }

    private static function q(string $name): string
    {
        if ($name === '' || strpos($name, "\0") !== false) {
            throw ApiException::badRequest('Invalid identifier');
        }
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    private static function lit(string $s): string
    {
        return "N'" . str_replace("'", "''", $s) . "'";
    }

    private function schema(): string
    {
        $s = $this->db !== null ? $this->db->currentSchema() : ($this->server['schema'] ?? null);
        return $s !== null && $s !== '' ? (string) $s : 'dbo';
    }

    private function qualified(string $name): string
    {
        return self::q($this->schema()) . '.' . self::q($name);
    }

    private static function paramName($value): string
    {
        $n = trim(self::str($value));
        if ($n !== '' && $n[0] !== '@') {
            $n = '@' . $n;
        }
        if (!preg_match('/^@[A-Za-z_\x80-\xFF][A-Za-z0-9_@$#\x80-\xFF]{0,127}$/', $n)) {
            throw ApiException::badRequest('Invalid parameter name: ' . $n);
        }
        return $n;
    }

    /** Full type from sys.parameters / sys.columns facts. */
    private static function typeOf(string $type, int $maxLength, int $precision, int $scale): string
    {
        $t = strtolower($type);
        if (in_array($t, ['varchar', 'char', 'varbinary', 'binary'], true)) {
            return $t . '(' . ($maxLength === -1 ? 'max' : (string) $maxLength) . ')';
        }
        if (in_array($t, ['nvarchar', 'nchar'], true)) {
            return $t . '(' . ($maxLength === -1 ? 'max' : (string) intdiv($maxLength, 2)) . ')';
        }
        if (in_array($t, ['decimal', 'numeric'], true)) {
            return $t . '(' . $precision . ',' . $scale . ')';
        }
        if (in_array($t, ['datetime2', 'time', 'datetimeoffset'], true)) {
            return $t . '(' . $scale . ')';
        }
        return $t;
    }

    /** Name of a user-defined type; dbo is found without the schema. */
    private static function userType(string $schema, string $name): string
    {
        $quote = static fn(string $s): string => preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $s) ? $s : '"' . str_replace('"', '""', $s) . '"';
        return ($schema === 'dbo' ? '' : $quote($schema) . '.') . $quote($name);
    }

    // ------------------------------------------------------------------ definition parsing

    /**
     * Split a CREATE PROCEDURE/FUNCTION/TRIGGER text into header parts and body.
     * @return array{params:string,returns:?string,options:string,body:string,head:string}|null
     */
    public static function parseDefinition(string $def): ?array
    {
        $tok = self::scan($def, true);
        $n = count($tok);
        $k = 0;
        while ($k < $n && !($tok[$k][0] === 'w' && in_array($tok[$k][1], ['PROCEDURE', 'PROC', 'FUNCTION', 'TRIGGER'], true))) {
            $k++;
        }
        if ($k >= $n) {
            return null;
        }
        $kind = $tok[$k][1];
        $k++;
        // name: part(.part)*
        while ($k < $n && ($tok[$k][0] === 'w' || $tok[$k][0] === 'q')) {
            $k++;
            if ($k < $n && $tok[$k][0] === 'p' && $tok[$k][1] === '.') {
                $k++;
                continue;
            }
            break;
        }
        $as = self::findBodyStart($tok, $k);
        if ($as === null) {
            return null;
        }
        if ($kind === 'FUNCTION') {
            $header = self::functionHeader($def, $tok, $k, $as);
        } elseif ($kind === 'TRIGGER') {
            $header = self::triggerHeader($def, $tok, $k, $as);
        } else {
            $header = self::procedureHeader($def, $tok, $k, $as);
        }
        if ($header === null) {
            return null;
        }
        $body = ltrim(substr($def, $tok[$as][3]), " \t");
        return $header + ['body' => (string) preg_replace('/^\r?\n/', '', $body), 'head' => trim(substr($def, 0, $tok[$as][2]))];
    }

    /** Index of the first top-level AS that ends the header (not the one of EXECUTE AS or "@p AS type"). */
    private static function findBodyStart(array $tok, int $from): ?int
    {
        for ($i = $from; $i < count($tok); $i++) {
            if (!self::isTopLevelWord($tok[$i], ['AS'])) {
                continue;
            }
            $prev = $tok[$i - 1] ?? null;
            if ($prev !== null && $prev[0] === 'w' && ($prev[1] === 'EXECUTE' || $prev[1] === 'EXEC' || $prev[1][0] === '@')) {
                continue;
            }
            return $i;
        }
        return null;
    }

    /**
     * (parameters) RETURNS type [WITH options], up to the AS at token $as.
     * @return array{params:string,returns:?string,options:string}|null null when the parentheses do not match
     */
    private static function functionHeader(string $def, array $tok, int $k, int $as): ?array
    {
        $params = '';
        if ($tok[$k][1] === '(') {
            $close = $k + 1;
            while ($close < $as && !($tok[$close][0] === 'p' && $tok[$close][1] === ')' && $tok[$close][4] === 0)) {
                $close++;
            }
            if ($close === $as) {
                return null;
            }
            $params = self::between($def, $tok[$k], $tok[$close]);
            $k = $close + 1;
        }
        $returns = self::findWord($tok, ['RETURNS'], $k, $as);
        $with = $returns !== null ? self::findWord($tok, ['WITH'], $returns, $as) : null;
        return [
            'params' => $params,
            'returns' => $returns !== null ? self::between($def, $tok[$returns], $tok[$with ?? $as]) : null,
            'options' => $with !== null ? self::between($def, $tok[$with], $tok[$as]) : '',
        ];
    }

    /**
     * ON table [WITH options] {FOR | AFTER | INSTEAD OF} events [NOT FOR REPLICATION], up to the AS at token $as.
     * @return array{params:string,returns:null,options:string}
     */
    private static function triggerHeader(string $def, array $tok, int $k, int $as): array
    {
        $with = self::findWord($tok, ['WITH'], $k, $as);
        $timing = self::findWord($tok, ['FOR', 'AFTER', 'INSTEAD'], $k, $as);
        $start = $tok[$k][2] ?? 0;
        return [
            'params' => trim(substr($def, $start, $tok[$as][2] - $start)),
            'returns' => null,
            'options' => $with !== null && $timing !== null && $with < $timing ? self::between($def, $tok[$with], $tok[$timing]) : '',
        ];
    }

    /**
     * [(]parameters[)] [WITH options | FOR REPLICATION], up to the AS at token $as.
     * @return array{params:string,returns:null,options:string}
     */
    private static function procedureHeader(string $def, array $tok, int $k, int $as): array
    {
        $with = self::findWord($tok, ['WITH', 'FOR'], $k, $as);
        $params = trim(substr($def, $tok[$k][2], $tok[$with ?? $as][2] - $tok[$k][2]));
        if ($params !== '' && $params[0] === '(' && substr($params, -1) === ')') {
            $params = trim(substr($params, 1, -1));
        }
        $options = '';
        if ($with !== null) {
            $options = $tok[$with][1] === 'WITH' ? self::between($def, $tok[$with], $tok[$as]) : trim(substr($def, $tok[$with][2], $tok[$as][2] - $tok[$with][2]));
        }
        return ['params' => $params, 'returns' => null, 'options' => $options];
    }

    /** Index of the first of $words outside parentheses in [$from, $to), or null. */
    private static function findWord(array $tok, array $words, int $from, int $to): ?int
    {
        for ($i = $from; $i < $to; $i++) {
            if (self::isTopLevelWord($tok[$i], $words)) {
                return $i;
            }
        }
        return null;
    }

    private static function isTopLevelWord(array $token, array $words): bool
    {
        return $token[0] === 'w' && $token[4] === 0 && in_array($token[1], $words, true);
    }

    /** Text between two tokens. */
    private static function between(string $def, array $after, array $before): string
    {
        return trim(substr($def, $after[3], $before[2] - $after[3]));
    }

    /**
     * WITH options of a definition: EXECUTE AS, whether it is FOR REPLICATION, and the others as written.
     * @return array{execute_as:?string,for_replication:bool,options:string[]}
     */
    private static function parseOptions(string $sql): array
    {
        $sql = self::withoutComments($sql);
        $withoutReplication = (string) preg_replace('/\bFOR\s+REPLICATION\s*$/i', '', $sql);
        $out = ['execute_as' => null, 'for_replication' => $withoutReplication !== $sql, 'options' => []];
        foreach (self::splitTopLevel($withoutReplication) as $option) {
            if (preg_match("/^EXEC(?:UTE)?\\s+AS\\s+(?:(CALLER|SELF|OWNER)|N?'((?:[^']|'')*)')$/i", $option, $m)) {
                $out['execute_as'] = isset($m[2]) ? str_replace("''", "'", $m[2]) : strtoupper($m[1]);
            } elseif ($option !== '') {
                $out['options'][] = strtoupper((string) preg_replace('/\s+/', ' ', $option));
            }
        }
        return $out;
    }

    /** @param string[] $flags options with their own field @return string[] the options without one, checked */
    private static function otherOptions(array $def, array $flags): array
    {
        $out = [];
        foreach ((array) ($def['options'] ?? []) as $option) {
            $option = strtoupper(trim(self::str($option)));
            if (!preg_match('/^[A-Z_]+(?: [A-Z_]+)*(?: ?= ?(?:ON|OFF))?$/', $option)) {
                throw ApiException::badRequest('Invalid option: ' . $option);
            }
            if (!in_array($option, $flags, true)) {
                $out[] = $option;
            }
        }
        return $out;
    }

    /** @return string[] EXECUTE AS option, none for the default CALLER */
    private static function executeAsOption(array $def): array
    {
        $executeAs = self::optStr($def['execute_as'] ?? null);
        if ($executeAs === null || strtoupper($executeAs) === 'CALLER') {
            return [];
        }
        $isKeyword = in_array(strtoupper($executeAs), ['SELF', 'OWNER'], true);
        return ['EXECUTE AS ' . ($isKeyword ? strtoupper($executeAs) : self::lit(trim($executeAs, "'")))];
    }

    /** @return array<string,array{default:?string,readonly:bool}> keyed by lower-case @name */
    private static function parseParams(string $params): array
    {
        $out = [];
        foreach (self::splitTopLevel(self::withoutComments($params)) as $p) {
            if (preg_match('/^(@[^\s=]+)\s+(?:AS\s+)?(.+?)(?:\s*=\s*(.+?))?(?:\s+(?:OUT|OUTPUT))?(?:\s+(READONLY))?\s*$/is', $p, $m)) {
                $out[strtolower($m[1])] = ['default' => isset($m[3]) && $m[3] !== '' ? trim($m[3]) : null, 'readonly' => !empty($m[4])];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ routines: read

    public function routineInfo(string $name, ?string $type = null, ?string $signature = null): array
    {
        $pdo = $this->requireDb()->pdo();
        $stmt = $pdo->prepare("SELECT o.object_id, o.name, o.type, OBJECT_DEFINITION(o.object_id) AS def,
                CAST(ep.value AS nvarchar(4000)) AS comment, USER_NAME(OBJECTPROPERTY(o.object_id, 'OwnerId')) AS owner
            FROM sys.objects o JOIN sys.schemas s ON s.schema_id = o.schema_id
            LEFT JOIN sys.extended_properties ep ON ep.major_id = o.object_id AND ep.minor_id = 0 AND ep.class = 1 AND ep.name = 'MS_Description'
            WHERE s.name = ? AND o.name = ? AND o.type IN ('P', 'FN', 'IF', 'TF')");
        $stmt->execute([$this->schema(), $name]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$r) {
            throw ApiException::notFound('Routine "' . $name . '" not found');
        }
        $otype = trim((string) $r['type']);
        $isProc = $otype === 'P';
        if ($type !== null && $type !== '' && ($isProc ? 'PROCEDURE' : 'FUNCTION') !== strtoupper($type)) {
            throw ApiException::notFound('Routine "' . $name . '" not found');
        }
        $def = $r['def'];
        $parsed = $def !== null ? self::parseDefinition((string) $def) : null;
        $defaults = $parsed !== null ? self::parseParams($parsed['params']) : [];
        $stmt = $pdo->prepare('SELECT p.parameter_id, p.name, TYPE_NAME(p.user_type_id) AS type, p.max_length, p.precision, p.scale,
                p.is_output, p.is_readonly, p.is_cursor_ref, CASE WHEN ty.is_user_defined = 1 THEN SCHEMA_NAME(ty.schema_id) END AS type_schema
            FROM sys.parameters p LEFT JOIN sys.types ty ON ty.user_type_id = p.user_type_id WHERE p.object_id = ? ORDER BY p.parameter_id');
        $stmt->execute([(int) $r['object_id']]);
        $params = [];
        $returns = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $full = $p['type_schema'] !== null ? self::userType((string) $p['type_schema'], (string) $p['type'])
                : self::typeOf((string) $p['type'], (int) $p['max_length'], (int) $p['precision'], (int) $p['scale']);
            if ($p['is_cursor_ref']) {
                $full = 'cursor VARYING';
            }
            if ((int) $p['parameter_id'] === 0) {
                $returns = $full;
                continue;
            }
            $key = strtolower((string) $p['name']);
            $params[] = [
                'mode' => $p['is_output'] ? 'OUT' : 'IN',
                'name' => (string) $p['name'],
                'type' => $full . (!empty($p['is_readonly']) ? ' READONLY' : ''),
                'default' => $defaults[$key]['default'] ?? null,
            ];
        }
        if (!$isProc && $otype !== 'FN') {
            $returns = $parsed['returns'] ?? 'TABLE';
        }
        $options = self::parseOptions((string) ($parsed['options'] ?? ''));
        return [
            'kind' => 'routine',
            'name' => (string) $r['name'],
            'type' => $isProc ? 'PROCEDURE' : 'FUNCTION',
            'function_kind' => ['P' => null, 'FN' => 'scalar', 'IF' => 'inline', 'TF' => 'multi'][$otype] ?? null,
            'parameters' => $params,
            'returns' => $returns,
            'body' => $parsed['body'] ?? null,
            'execute_as' => $options['execute_as'],
            'schemabinding' => in_array('SCHEMABINDING', $options['options'], true),
            'recompile' => in_array('RECOMPILE', $options['options'], true),
            'options' => array_values(array_diff($options['options'], ['SCHEMABINDING', 'RECOMPILE'])),
            'for_replication' => $options['for_replication'],
            'definer' => (string) $r['owner'],
            'comment' => (string) ($r['comment'] ?? ''),
            'encrypted' => $def === null,
            'sql' => $def === null ? null : rtrim((string) $def),
        ];
    }

    // ------------------------------------------------------------------ routines: build

    public function createRoutineSql(array $def, string $verb = 'CREATE', ?string $asName = null): string
    {
        $type = self::choice($def['type'] ?? '', ['PROCEDURE', 'FUNCTION'], 'routine type');
        $name = $asName ?? self::name($def['name'] ?? '', 'routine name', self::MAX_NAME);
        $params = [];
        $seen = [];
        foreach (array_values((array) ($def['parameters'] ?? [])) as $i => $p) {
            if (!is_array($p)) {
                throw ApiException::badRequest('Invalid parameter #' . ($i + 1));
            }
            $pname = self::paramName($p['name'] ?? '');
            if (isset($seen[strtolower($pname)])) {
                throw ApiException::badRequest('Duplicate parameter name: ' . $pname);
            }
            $seen[strtolower($pname)] = true;
            $mode = self::choice($p['mode'] ?? 'IN', $type === 'FUNCTION' ? ['IN'] : ['IN', 'OUT', 'INOUT'], 'parameter mode', 'IN');
            $sql = $pname . ' ' . self::type($p['type'] ?? '', 'type of parameter ' . $pname);
            $default = self::optStr($p['default'] ?? null);
            if ($default !== null) {
                $sql .= ' = ' . self::fragment($default, 'default of parameter ' . $pname);
            }
            if ($mode !== 'IN') {
                $sql .= ' OUTPUT';
            }
            $params[] = $sql;
        }
        $options = self::otherOptions($def, ['SCHEMABINDING', 'RECOMPILE']);
        if (!empty($def['schemabinding'])) {
            $options[] = 'SCHEMABINDING';
        }
        if ($type === 'PROCEDURE' && !empty($def['recompile'])) {
            $options[] = 'RECOMPILE';
        }
        $options = array_merge($options, self::executeAsOption($def));
        $sql = $verb . ' ' . $type . ' ' . $this->qualified($name);
        if ($type === 'FUNCTION') {
            $sql .= '(' . implode(', ', $params) . ')' . "\nRETURNS " . self::returnsSql($def['returns'] ?? '');
        } elseif ($params) {
            $sql .= "\n    " . implode(",\n    ", $params);
        }
        if ($options) {
            $sql .= "\nWITH " . implode(', ', $options);
        }
        if ($type === 'PROCEDURE' && !empty($def['for_replication'])) {
            $sql .= "\nFOR REPLICATION";
        }
        return $sql . "\nAS\n" . self::body($def['body'] ?? '');
    }

    private static function returnsSql($value): string
    {
        $s = trim(self::str($value));
        if (strcasecmp($s, 'TABLE') === 0) {
            return 'TABLE';
        }
        if (preg_match('/^(@[A-Za-z_][A-Za-z0-9_@$#]*)\s+TABLE\s*\((.*)\)$/is', $s, $m)) {
            if (!self::isSingleExpression($m[2])) {
                throw ApiException::badRequest('Invalid RETURNS table definition');
            }
            return $m[1] . ' TABLE (' . trim($m[2]) . ')';
        }
        return self::type($s, 'return type');
    }

    private function commentSql(string $type, string $name, ?string $comment, bool $exists): array
    {
        $args = "N'SCHEMA', " . self::lit($this->schema()) . ', ' . self::lit($type) . ', ' . self::lit($name);
        if ($comment === null || $comment === '') {
            return $exists ? ["EXEC sys.sp_dropextendedproperty @name = N'MS_Description', @level0type = N'SCHEMA', @level0name = " . self::lit($this->schema())
                . ', @level1type = ' . self::lit($type) . ', @level1name = ' . self::lit($name)] : [];
        }
        return ['EXEC sys.' . ($exists ? 'sp_updateextendedproperty' : 'sp_addextendedproperty')
            . " @name = N'MS_Description', @value = " . self::lit($comment)
            . ', @level0type = N\'SCHEMA\', @level0name = ' . self::lit($this->schema())
            . ', @level1type = ' . self::lit($type) . ', @level1name = ' . self::lit($name)];
    }

    public function buildRoutineSave(array $def, ?array $original): array
    {
        $type = self::choice($def['type'] ?? '', ['PROCEDURE', 'FUNCTION'], 'routine type');
        $name = self::name($def['name'] ?? '', 'routine name', self::MAX_NAME);
        $comment = self::optStr($def['comment'] ?? null);
        $def = self::withKept($def, $original, self::KEPT);
        if ($original === null) {
            $sql = array_merge([$this->createRoutineSql($def)], $this->commentSql($type, $name, $comment, false));
            return self::plan($sql, [], count($sql) > 1);
        }
        $oname = self::name($original['name'] ?? '', 'original routine name', self::MAX_NAME);
        $otype = self::choice($original['type'] ?? '', ['PROCEDURE', 'FUNCTION'], 'original routine type');
        $ocomment = self::optStr($original['comment'] ?? null);
        $okind = $original['function_kind'] ?? null;
        $nkind = $type === 'FUNCTION' ? self::functionKind(self::str($def['returns'] ?? '')) : null;
        if ($oname === $name && $otype === $type && $okind === $nkind) {
            $verb = $this->canCreateOrAlter() ? 'CREATE OR ALTER' : 'ALTER';
            $sql = [$this->createRoutineSql($def, $verb)];
            if ($comment !== $ocomment) {
                $sql = array_merge($sql, $this->commentSql($type, $name, $comment, $ocomment !== null));
            }
            return self::plan($sql, [], count($sql) > 1);
        }
        $sql = array_merge(
            ['DROP ' . $otype . ' ' . $this->qualified($oname), $this->createRoutineSql($def)],
            $this->commentSql($type, $name, $comment, false),
        );
        return self::plan($sql, [self::WARN_GRANTS_LOST], true);
    }

    /** scalar | inline | multi from a RETURNS clause (ALTER cannot change the function kind). */
    private static function functionKind(string $returns): string
    {
        $r = trim($returns);
        if (strcasecmp($r, 'TABLE') === 0) {
            return 'inline';
        }
        return preg_match('/^@\S+\s+TABLE\b/i', $r) ? 'multi' : 'scalar';
    }

    public function buildRoutineDrop(string $name, string $type, ?string $signature = null): array
    {
        return self::plan(['DROP ' . self::choice($type, ['PROCEDURE', 'FUNCTION'], 'routine type') . ' ' . $this->qualified(self::name($name, 'routine name', self::MAX_NAME))]);
    }

    // ------------------------------------------------------------------ routines: execute

    public function buildExecute(array $info, array $args): array
    {
        $args = self::normalizeArgs($args);
        $name = $this->qualified((string) $info['name']);
        if (($info['type'] ?? '') === 'FUNCTION') {
            $items = [];
            $params = [];
            foreach ($info['parameters'] as $i => $p) {
                $a = $args[$i] ?? ['value' => null, 'null' => true, 'default' => false];
                if ($a['default']) {
                    $items[] = 'DEFAULT';
                    continue;
                }
                $type = self::type(preg_replace('/\s+READONLY$/i', '', (string) $p['type']));
                $items[] = self::isHexBinary($type, $a['value']) ? 'CONVERT(' . $type . ', ?, 1)' : 'CAST(? AS ' . $type . ')';
                $params[] = $a['null'] ? null : $a['value'];
            }
            $call = $name . '(' . implode(', ', $items) . ')';
            $sql = ($info['function_kind'] ?? 'scalar') === 'scalar'
                ? 'SELECT ' . $call . ' AS ' . self::q((string) $info['name'])
                : 'SELECT * FROM ' . $call;
            return ['steps' => [['sql' => $sql, 'params' => $params, 'role' => 'call']]];
        }
        // EXEC arguments must be variables or constants (no CAST(? AS …)): every argument goes
        // through a typed variable declared first.
        $decl = ['SET NOCOUNT ON;', 'DECLARE @ldb_rc int;'];
        $declParams = [];
        $exec = [];
        $outs = ['@ldb_rc AS [RETURN_VALUE]'];
        foreach ($info['parameters'] as $i => $p) {
            $a = $args[$i] ?? ['value' => null, 'null' => true, 'default' => false];
            $pname = self::paramName($p['name']);
            $in = ($p['mode'] ?? 'IN') === 'IN';
            // table-valued parameters (READONLY) cannot be filled here: omitted, i.e. an empty table
            if ($in && ($a['default'] || preg_match('/\sREADONLY$/i', (string) $p['type']))) {
                continue;
            }
            $type = self::type((string) $p['type']);
            if (preg_match('/^cursor\b/i', $type)) {
                throw ApiException::unsupported('Running a procedure with a cursor parameter');
            }
            $var = '@ldb_p' . ($i + 1);
            $value = self::isHexBinary($type, $a['value']) ? 'CONVERT(varbinary(max), ?, 1)' : '?';
            $decl[] = 'DECLARE ' . $var . ' ' . $type . ' = ' . ($a['null'] ? 'NULL' : $value) . ';';
            if (!$a['null']) {
                $declParams[] = $a['value'];
            }
            $exec[] = $pname . ' = ' . $var . ($in ? '' : ' OUTPUT');
            if (!$in) {
                $outs[] = $var . ' AS ' . self::q($pname);
            }
        }
        $sql = implode("\n", $decl) . "\nEXEC @ldb_rc = " . $name . ($exec ? ' ' . implode(', ', $exec) : '') . ";\nSELECT " . implode(', ', $outs) . ';';
        return ['steps' => [['sql' => $sql, 'params' => $declParams, 'role' => 'call_out']]];
    }

    /** Whether a value is the 0x… notation of a binary parameter, which a plain cast would take as text. */
    private static function isHexBinary(string $type, ?string $value): bool
    {
        return preg_match('/^(?:var)?binary\b/i', $type) && preg_match('/^0x(?:[0-9a-f]{2})*$/i', (string) $value);
    }

    // ------------------------------------------------------------------ triggers

    public function triggerInfo(string $name, ?string $table = null): array
    {
        $pdo = $this->requireDb()->pdo();
        $stmt = $pdo->prepare('SELECT t.object_id, t.name, OBJECT_NAME(t.parent_id) AS tbl, t.is_instead_of_trigger, t.is_disabled,
                OBJECT_DEFINITION(t.object_id) AS def
            FROM sys.triggers t JOIN sys.objects p ON p.object_id = t.parent_id JOIN sys.schemas s ON s.schema_id = p.schema_id
            WHERE t.parent_class = 1 AND s.name = ? AND t.name = ?');
        $stmt->execute([$this->schema(), $name]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$r) {
            throw ApiException::notFound('Trigger "' . $name . '" not found');
        }
        $events = [];
        $stmt = $pdo->prepare('SELECT type_desc, is_first, is_last FROM sys.trigger_events WHERE object_id = ? ORDER BY type');
        $stmt->execute([(int) $r['object_id']]);
        $order = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $events[] = strtoupper((string) $e['type_desc']);
            if ($e['is_first'] || $e['is_last']) {
                $order[strtoupper((string) $e['type_desc'])] = $e['is_first'] ? 'First' : 'Last';
            }
        }
        $parsed = $r['def'] !== null ? self::parseDefinition((string) $r['def']) : null;
        $options = self::parseOptions((string) ($parsed['options'] ?? ''));
        return [
            'kind' => 'trigger',
            'name' => (string) $r['name'],
            'table' => (string) $r['tbl'],
            'timing' => $r['is_instead_of_trigger'] ? 'INSTEAD OF' : 'AFTER',
            'events' => $events,
            'level' => 'STATEMENT',
            'body' => $parsed['body'] ?? null,
            'enabled' => !$r['is_disabled'],
            'execute_as' => $options['execute_as'],
            'options' => $options['options'],
            'for_replication' => !preg_match('/\bNOT\s+FOR\s+REPLICATION$/i', trim(self::withoutComments((string) ($parsed['params'] ?? '')))),
            'order' => $order,
            'sql' => $r['def'] === null ? null : rtrim((string) $r['def']),
        ];
    }

    public function createTriggerSql(array $def, string $verb = 'CREATE'): string
    {
        $name = self::name($def['name'] ?? '', 'trigger name', self::MAX_NAME);
        $table = self::name($def['table'] ?? '', 'table', self::MAX_NAME);
        $timing = self::choice($def['timing'] ?? '', ['AFTER', 'INSTEAD OF', 'FOR'], 'trigger timing');
        $events = [];
        foreach ((array) ($def['events'] ?? []) as $e) {
            $events[self::choice($e, ['INSERT', 'UPDATE', 'DELETE'], 'trigger event')] = true;
        }
        if (!$events) {
            throw ApiException::badRequest('Choose at least one trigger event');
        }
        $list = array_values(array_filter(['INSERT', 'UPDATE', 'DELETE'], static fn(string $e): bool => isset($events[$e])));
        $options = array_merge(self::otherOptions($def, []), self::executeAsOption($def));
        return $verb . ' TRIGGER ' . $this->qualified($name) . ' ON ' . $this->qualified($table)
            . ($options ? "\nWITH " . implode(', ', $options) : '')
            . "\n" . ($timing === 'FOR' ? 'AFTER' : $timing) . ' ' . implode(', ', $list)
            . (($def['for_replication'] ?? true) ? '' : "\nNOT FOR REPLICATION") . "\nAS\n" . self::body($def['body'] ?? '');
    }

    public function buildTriggerSave(array $def, ?array $original): array
    {
        if ($original === null) {
            return self::plan([$this->createTriggerSql($def)]);
        }
        $oname = self::name($original['name'] ?? '', 'original trigger name', self::MAX_NAME);
        $otable = self::name($original['table'] ?? '', 'original table', self::MAX_NAME);
        $def = self::withKept($def, $original, array_merge(self::KEPT, ['execute_as']));
        if ($oname === trim(self::str($def['name'] ?? '')) && $otable === trim(self::str($def['table'] ?? ''))) {
            $sql = array_merge([$this->createTriggerSql($def, $this->canCreateOrAlter() ? 'CREATE OR ALTER' : 'ALTER')], $this->triggerOrderSql($def));
            return self::plan($sql, [], count($sql) > 1);
        }
        $sql = array_merge(['DROP TRIGGER ' . $this->qualified($oname), $this->createTriggerSql($def)], $this->triggerOrderSql($def));
        if (!($original['enabled'] ?? true)) {
            $sql[] = 'DISABLE TRIGGER ' . $this->qualified(trim(self::str($def['name'] ?? ''))) . ' ON ' . $this->qualified(trim(self::str($def['table'] ?? '')));
        }
        return self::plan($sql, [], true);
    }

    /** SQL Server forgets the first / last place of a trigger with every change. @return string[] */
    private function triggerOrderSql(array $def): array
    {
        $out = [];
        $events = array_map(static fn($e): string => strtoupper(self::str($e)), (array) ($def['events'] ?? []));
        foreach ((array) ($def['order'] ?? []) as $event => $place) {
            if (in_array((string) $event, $events, true) && in_array($place, ['First', 'Last'], true)) {
                $out[] = 'EXEC sys.sp_settriggerorder @triggername = ' . self::lit($this->qualified(trim(self::str($def['name'] ?? ''))))
                    . ", @order = '" . $place . "', @stmttype = '" . $event . "'";
            }
        }
        return $out;
    }

    public function buildTriggerDrop(string $name, ?string $table = null): array
    {
        return self::plan(['DROP TRIGGER ' . $this->qualified(self::name($name, 'trigger name', self::MAX_NAME))]);
    }
}

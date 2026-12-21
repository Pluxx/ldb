<?php

declare(strict_types=1);

namespace Ldb\Diff;

/** Collects the statements and warnings of a migration plan, in execution order. */
final class MigrationScript
{
    private bool $sqlite;
    /** @var array<int,array{sql:string,phase:string,changes:string[],tx_control:bool,destructive:bool}> */
    private array $statements = [];
    /** @var array<int,array{code:string,params:array,change:?string}> */
    private array $warnings = [];

    public function __construct(string $driver)
    {
        $this->sqlite = $driver === 'sqlite';
    }

    /**
     * @param string[] $sqls
     * @param string[] $changeIds changes the statements come from
     */
    public function emit(string $phase, array $sqls, array $changeIds = [], bool $destructive = false): void
    {
        foreach ($sqls as $sql) {
            $sql = rtrim(trim((string) $sql), ';');
            if ($sql === '') {
                continue;
            }
            $tx = $this->sqlite && (preg_match('/^BEGIN\b.*ldb:rebuild/s', $sql) || preg_match('/^COMMIT$/i', $sql));
            if ($this->sqlite && preg_match('/^PRAGMA\s+foreign_keys\s*=\s*(ON|OFF)$/i', $sql)) {
                continue; // one OFF/ON pair around the whole plan instead
            }
            $this->statements[] = ['sql' => $sql, 'phase' => $phase, 'changes' => array_values($changeIds), 'tx_control' => (bool) $tx, 'destructive' => $destructive];
        }
    }

    public function warn(string $code, array $params = [], ?string $change = null): void
    {
        $this->warnings[] = ['code' => $code, 'params' => $params, 'change' => $change];
    }

    /** @return array<int,array{sql:string,phase:string,changes:string[],tx_control:bool,destructive:bool}> */
    public function statements(): array
    {
        if (!$this->sqlite || !$this->statements) {
            return $this->statements;
        }
        $setup = ['phase' => 'setup', 'changes' => [], 'tx_control' => true, 'destructive' => false];
        return array_merge(
            [['sql' => 'PRAGMA foreign_keys = OFF'] + $setup],
            $this->statements,
            [['sql' => 'PRAGMA foreign_keys = ON'] + $setup],
        );
    }

    /** @return array<int,array{code:string,params:array,change:?string}> */
    public function warnings(): array
    {
        return $this->warnings;
    }
}

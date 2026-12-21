<?php

declare(strict_types=1);

namespace Ldb\Privileges;

/**
 * The plan a privilege planner is building for one account: the statements in execution order plus
 * the warnings and self-lockout reasons shown before they are applied.
 */
final class PrivilegePlan
{
    /** Quoted account / role / login name the statements are for. */
    public string $grantee;
    /** PrivilegeState of the account; null = unknown (nothing can be dropped as a no-op). */
    public ?array $current;
    /** The account is the one LDB is logged in with. */
    public bool $self;

    /** @var array<int,array{sql:string,db:?string}> */
    private array $statements = [];
    /** @var string[] */
    private array $warnings = [];
    /** @var string[] */
    private array $lockout = [];

    public function __construct(string $grantee, ?array $current)
    {
        $this->grantee = $grantee;
        $this->current = $current;
        $this->self = !empty($current['self']);
    }

    /** @param string|null $db database the statement must run in, null = anywhere */
    public function add(string $sql, ?string $db = null): void
    {
        $this->statements[] = ['sql' => $sql, 'db' => $db];
    }

    public function warn(string $code): void
    {
        $this->warnings[] = $code;
    }

    /** The change could lock the account out: only matters (and is only kept) for the login account itself. */
    public function lockoutRisk(string $code): void
    {
        if ($this->self) {
            $this->lockout[] = $code;
        }
    }

    /** @return array{statements:array<int,array{sql:string,db:?string}>,warnings:string[],self_lockout:string[]} */
    public function toArray(): array
    {
        return [
            'statements' => $this->statements,
            'warnings' => $this->warnings,
            'self_lockout' => array_values(array_unique($this->lockout)),
        ];
    }
}

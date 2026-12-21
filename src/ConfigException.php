<?php

declare(strict_types=1);

namespace Ldb;

/** Thrown by Config::load() when the configuration has fatal problems (messages never contain values or paths). */
final class ConfigException extends \RuntimeException
{
    /** @var list<string> */
    private array $errors;

    /** @var list<string> */
    private array $warnings;

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    public function __construct(array $errors, array $warnings = [])
    {
        parent::__construct(
            "LDB configuration error:\n- " . implode("\n- ", $errors),
        );
        $this->errors = $errors;
        $this->warnings = $warnings;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }
}

<?php

declare(strict_types=1);

namespace Ldb\Import;

/** Bytes for a binary column: they cannot be bound like text. */
final class BinaryValue
{
    public string $bytes;

    public function __construct(string $bytes)
    {
        $this->bytes = $bytes;
    }
}

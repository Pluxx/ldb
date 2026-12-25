<?php

declare(strict_types=1);

namespace Ldb\Import;

/** The server ended the transaction an import runs in; its changes are undone. */
final class LostTransaction extends \RuntimeException {}

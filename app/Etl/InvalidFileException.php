<?php

namespace App\Etl;

use RuntimeException;

/**
 * A file does not have the layout its parser expects. Messages name rows and
 * columns only, never values, because they are stored in the ledger and logged.
 */
class InvalidFileException extends RuntimeException {}

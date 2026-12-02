<?php

namespace App\Etl;

final readonly class ParseResult
{
    public function __construct(
        public int $rowsTotal,
        public int $rowsLoaded,
    ) {}
}

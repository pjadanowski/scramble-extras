<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

class FileData extends NodeData
{
    public function __construct(
        string $kind,
        public int $size,
    ) {
        parent::__construct($kind);
    }
}

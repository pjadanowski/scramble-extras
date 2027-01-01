<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

class FolderData extends NodeData
{
    public function __construct(
        string $kind,
        /** @var NodeData[] */
        public array $children,
    ) {
        parent::__construct($kind);
    }
}

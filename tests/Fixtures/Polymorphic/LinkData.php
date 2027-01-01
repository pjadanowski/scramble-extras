<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

class LinkData extends NodeData
{
    public function __construct(
        string $kind,
        public string $url,
    ) {
        parent::__construct($kind);
    }
}

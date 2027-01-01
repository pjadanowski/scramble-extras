<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

class VirtualPropertyController
{
    public function store(VirtualPropertyData $data): VirtualPropertyData
    {
        return $data;
    }
}

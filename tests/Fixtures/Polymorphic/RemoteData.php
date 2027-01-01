<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

class RemoteData extends MediaData
{
    public function __construct(
        string $kind,
        int $version,
        public string $url,
    ) {
        parent::__construct($kind, $version);
    }
}

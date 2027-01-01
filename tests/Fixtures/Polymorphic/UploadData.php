<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

use Illuminate\Http\UploadedFile;

class UploadData extends MediaData
{
    public function __construct(
        string $kind,
        int $version,
        public UploadedFile $file,
    ) {
        parent::__construct($kind, $version);
    }
}

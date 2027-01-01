<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Illuminate\Http\Request;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\StatusEnum;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use Spatie\LaravelData\Data;

/**
 * PHP only reads a list from a query string when its name ends with [].
 */
class EnumListParametersTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('api/enums', [EnumListController::class, 'index']);
    }

    public function test_a_list_of_enums_has_brackets(): void
    {
        $this->assertSame(['statuses[]', 'people'], array_column($this->openApi()['paths']['/enums']['get']['parameters'], 'name'));
    }

    public function test_laravel_reads_it_like_this(): void
    {
        $this->assertSame(['active'], EnumListData::from(Request::create('/?statuses[]=active'))->statuses);
    }
}

class EnumListPersonData extends Data
{
    public function __construct(
        public string $name,
        /** @var EnumListPersonData[] */
        public array $people = [],
    ) {}
}

class EnumListData extends Data
{
    public function __construct(
        /** @var StatusEnum[] */
        public array $statuses,
        /** @var EnumListPersonData[] */
        public array $people = [],
    ) {}
}

class EnumListController
{
    public function index(EnumListData $data): void {}
}

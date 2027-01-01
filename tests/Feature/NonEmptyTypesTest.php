<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * PHPDoc types of values that cannot be empty.
 */
class NonEmptyTypesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('api/response', [NonEmptyController::class, 'response']);
        $router->get('api/query', [NonEmptyController::class, 'query']);
    }

    #[DataProvider('types')]
    public function test_the_type_is_documented(string $property, array $schema): void
    {
        $actual = $this->openApi()['components']['schemas']['NonEmptyData']['properties'][$property];

        // Older Scramble versions write a union as anyOf.
        if (isset($actual['anyOf'])) {
            $actual = ['type' => array_column($actual['anyOf'], 'type')];
        }

        $this->assertEquals($schema, $actual);
    }

    public static function types(): array
    {
        $integers = ['type' => 'array', 'items' => ['type' => 'integer']];

        return [
            ['string', ['type' => 'string', 'minLength' => 1]],
            ['truthy', ['type' => 'string', 'minLength' => 1]],
            ['nullable', ['type' => ['string', 'null'], 'minLength' => 1]],
            ['orNull', ['type' => ['string', 'null'], 'minLength' => 1]],
            ['longer', ['type' => 'string', 'minLength' => 3]],
            ['list', $integers + ['minItems' => 1]],
            ['array', $integers + ['minItems' => 1]],
            ['map', ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]],
            ['maybeEmpty', ['type' => 'string']],
            ['either', ['type' => ['string', 'integer']]],
        ];
    }

    public function test_fields_of_an_object_keep_their_part_of_its_default(): void
    {
        $parameters = array_column($this->openApi()['paths']['/query']['get']['parameters'], 'schema', 'name');

        $this->assertSame(5, $parameters['range[from]']['default']);
        $this->assertSame(2, $parameters['range[inner][a]']['default']);
        $this->assertArrayNotHasKey('default', $parameters['range[to]']);
    }

    public function test_laravel_fills_in_the_same_default(): void
    {
        $this->getJson('api/query')->assertExactJson(['from' => 5, 'inner' => ['a' => 2]]);
    }
}

class NonEmptyData extends Data
{
    public function __construct(
        /** @var non-empty-string */
        public string $string,
        /** @var non-falsy-string */
        public string $truthy,
        /** @var ?non-empty-string */
        public ?string $nullable,
        /** @var non-empty-string|null */
        public ?string $orNull,
        /** @var non-empty-string */
        #[Min(3)]
        public string $longer,
        /** @var non-empty-list<int> */
        public array $list,
        /** @var non-empty-array<int> */
        public array $array,
        /** @var non-empty-array<string, int> */
        public array $map,
        /** @var string */
        public string $maybeEmpty,
        /** @var non-empty-string|int */
        public string|int $either,
    ) {}
}

class NonEmptyQueryData extends Data
{
    public function __construct(
        /** @var array{from: int, to?: int, inner: array{a: int}} */
        public array $range = ['from' => 5, 'inner' => ['a' => 2]],
    ) {}
}

class NonEmptyController
{
    public function response(): NonEmptyData
    {
        return NonEmptyData::from([]);
    }

    public function query(NonEmptyQueryData $data)
    {
        return response()->json($data->range);
    }
}

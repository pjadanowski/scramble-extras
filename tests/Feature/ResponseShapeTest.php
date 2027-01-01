<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Dedoc\Scramble\Support\Type\ObjectType;
use Illuminate\Pagination\LengthAwarePaginator;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\PaginatedDataCollection;

/**
 * only(), except() and additional() change what is returned: the schema has to
 * say what Laravel really answers.
 */
class ResponseShapeTest extends TestCase
{
    /**
     * Method => the properties and, when fewer, the required ones.
     */
    private const SHAPES = [
        'only' => [['name', 'year']],
        'onlyTwice' => [['name', 'year']],
        'onlyPermanently' => [['name']],
        'onlyNested' => [['artist']],
        'onlySeveral' => [['name', 'year']],
        'onlyAll' => [['name', 'year', 'released_by', 'artist', 'guest', 'songs']],
        'onlyUnknown' => [['name', 'year', 'released_by', 'artist', 'guest', 'songs'], []],
        'onlyWhen' => [['name', 'year', 'released_by', 'artist', 'guest', 'songs'], ['name']],
        'onlyAndWhen' => [['name', 'year'], ['name']],
        'except' => [['released_by', 'artist', 'guest', 'songs']],
        'exceptMapped' => [['name', 'year', 'artist', 'guest', 'songs']],
        'exceptPermanently' => [['name', 'released_by', 'artist', 'guest', 'songs']],
        'exceptAll' => [[]],
        'exceptUnknown' => [['name', 'year', 'released_by', 'artist', 'guest', 'songs'], []],
        'exceptWhen' => [['name', 'year', 'released_by', 'artist', 'guest', 'songs'], ['year', 'released_by', 'artist', 'guest', 'songs']],
        'onlyAndExcept' => [['name']],
        'additional' => [['name', 'age', 'count', 'later', 'more']],
        'additionalOverrides' => [['name', 'age']],
        'inArray' => [['name']],
        'inJson' => [['name']],
        'toResponse' => [['name', 'extra']],
    ];

    protected function defineRoutes($router): void
    {
        foreach ([...array_keys(self::SHAPES), 'collection', 'paginated', 'wrapped', 'wrappedToResponse', 'either', 'shapedOrWhole', 'wholeOrShaped', 'eitherWrap', 'eitherCollection', 'sameTwice', 'union', 'whole', 'nestedLists', 'additionalUnknown'] as $method) {
            $router->get("api/$method", [ResponseShapeController::class, $method]);
        }
    }

    private function schema(string $method): array
    {
        return $this->openApi()['paths']["/$method"]['get']['responses'][200]['content']['application/json']['schema'];
    }

    public static function shapes(): array
    {
        return array_map(fn (string $method, array $shape) => [$method, $shape[0], $shape[1] ?? $shape[0]], array_keys(self::SHAPES), self::SHAPES);
    }

    #[DataProvider('shapes')]
    public function test_the_schema_has_what_is_returned(string $method, array $properties, array $required): void
    {
        $schema = $this->schema($method);
        $answer = array_keys($this->getJson("api/$method")->assertOk()->json());

        $this->assertEqualsCanonicalizing($properties, array_keys($schema['properties'] ?? []));
        $this->assertEqualsCanonicalizing($required, $schema['required'] ?? []);
        $this->assertSame([], array_diff($required, $answer), 'Required, but not returned.');
        $this->assertSame([], array_diff($answer, $properties), 'Returned, but not documented.');
    }

    public function test_nested_data_have_their_own_shape(): void
    {
        $this->assertSame(['name'], array_keys($this->schema('onlyNested')['properties']['artist']['properties']));
        $this->assertSame(['artist' => ['name' => 'x']], $this->getJson('api/onlyNested')->json());

        $properties = $this->schema('nestedLists')['properties'];
        $this->assertSame(['age'], array_keys($properties['songs']['items']['properties']));
        $this->assertSame(['age'], array_keys($properties['guest']['properties']));
        $this->assertSame(['object', 'null'], $properties['guest']['type']);
        $this->assertSame('#/components/schemas/ShapedPersonData', $properties['artist']['$ref']);
        $this->assertSame([['age' => 1]], $this->getJson('api/nestedLists')->json('songs'));
    }

    public function test_data_that_can_be_something_else_has_its_shape(): void
    {
        $schemas = array_column($this->schema('union')['properties']['by']['anyOf'], null, 'type');

        $this->assertSame(['name'], array_keys($schemas['object']['properties']));
        $this->assertArrayHasKey('string', $schemas);
        $this->assertSame(['by' => ['name' => 'x']], $this->getJson('api/union')->json());
    }

    public function test_items_of_collections_have_the_shape(): void
    {
        $this->assertSame(['name'], array_keys($this->schema('collection')['items']['properties']));
        $this->assertSame([['name' => 'x']], $this->getJson('api/collection')->json());

        $this->assertSame(['name'], array_keys($this->schema('paginated')['properties']['data']['items']['properties']));
        $this->assertSame([['name' => 'x']], $this->getJson('api/paginated')->json('data'));
    }

    #[DataProvider('wrapped')]
    public function test_additional_values_are_next_to_the_wrap_key(string $method): void
    {
        $schema = $this->schema($method);

        $this->assertSame(['data', 'total'], array_keys($schema['properties']));
        $this->assertSame(['data', 'total'], $schema['required']);
        $this->assertSame('#/components/schemas/ShapedPersonData', $schema['properties']['data']['$ref']);
        $this->assertSame(['data', 'total'], array_keys($this->getJson("api/$method")->json()));
    }

    public static function wrapped(): array
    {
        return [['wrapped'], ['wrappedToResponse']];
    }

    public function test_additional_values_have_their_types(): void
    {
        $properties = $this->schema('additional')['properties'];

        $this->assertSame('integer', $properties['count']['type']);
        $this->assertSame('string', $properties['later']['type']);
        $this->assertSame('boolean', $this->schema('additionalOverrides')['properties']['age']['type']);
    }

    public function test_the_component_stays_as_it_is(): void
    {
        $component = $this->openApi()['components']['schemas']['ShapedPersonData'];

        $this->assertSame(['name', 'age'], $component['required']);
        $this->assertSame(['$ref' => '#/components/schemas/ShapedPersonData'], $this->schema('whole'));
        $this->assertSame(['$ref' => '#/components/schemas/ShapedPersonData'], $this->schema('additionalUnknown'));
    }

    #[DataProvider('alternatives')]
    public function test_every_returned_shape_is_documented(string $method, array $shapes): void
    {
        if (! property_exists(ObjectType::class, 'propertyTypes')) {
            $this->markTestSkipped('This Scramble version keeps one returned type of each class.');
        }

        $this->assertEqualsCanonicalizing($shapes, array_map(
            fn (array $schema) => $schema['$ref'] ?? array_keys($schema['properties'] ?? $schema['items']['properties']),
            $this->schema($method)['anyOf'],
        ));
    }

    public static function alternatives(): array
    {
        return [
            ['either', [['name'], ['age']]],
            ['shapedOrWhole', [['name'], '#/components/schemas/ShapedPersonData']],
            ['wholeOrShaped', [['name'], '#/components/schemas/ShapedPersonData']],
            ['eitherWrap', [['a'], ['b']]],
            ['eitherCollection', [['name'], ['age']]],
        ];
    }

    public function test_the_same_shape_is_documented_once(): void
    {
        $this->assertSame(['name'], array_keys($this->schema('sameTwice')['properties']));
    }
}

class ShapedPersonData extends Data
{
    public function __construct(
        public string $name = 'x',
        public int $age = 1,
    ) {}
}

class ShapedAlbumData extends Data
{
    public function __construct(
        public string $name,
        public int $year,
        #[MapOutputName('released_by')]
        public string $label,
        public ShapedPersonData $artist,
        public ?ShapedPersonData $guest,
        /** @var ShapedPersonData[] */
        public array $songs,
    ) {}

    public static function make(): self
    {
        return new self('x', 1, 'x', new ShapedPersonData, null, [new ShapedPersonData]);
    }
}

class ShapedUnionData extends Data
{
    public function __construct(
        public ShapedPersonData|string $by,
        public int $year = 1,
    ) {}
}

class ResponseShapeController
{
    public function union()
    {
        return (new ShapedUnionData(new ShapedPersonData))->only('by.name');
    }

    public function only()
    {
        return ShapedAlbumData::make()->only('name', 'year');
    }

    public function onlyTwice()
    {
        return ShapedAlbumData::make()->only('name')->only('year');
    }

    public function onlyPermanently()
    {
        return ShapedAlbumData::make()->onlyPermanently('name');
    }

    public function onlyNested()
    {
        return ShapedAlbumData::make()->only('artist.name');
    }

    public function onlySeveral()
    {
        return ShapedAlbumData::make()->only('{name, year}');
    }

    public function onlyAll()
    {
        return ShapedAlbumData::make()->only('*');
    }

    public function onlyUnknown()
    {
        return ShapedAlbumData::make()->only(request('only', 'name'));
    }

    public function onlyWhen()
    {
        return ShapedAlbumData::make()->onlyWhen('name', request()->isMethod('GET'));
    }

    public function onlyAndWhen()
    {
        return ShapedAlbumData::make()->only('name')->onlyWhen('year', fn () => false);
    }

    public function except()
    {
        return ShapedAlbumData::make()->except('name', 'year');
    }

    public function exceptMapped()
    {
        return ShapedAlbumData::make()->except('label');
    }

    public function exceptPermanently()
    {
        return ShapedAlbumData::make()->exceptPermanently('year');
    }

    public function exceptAll()
    {
        return ShapedAlbumData::make()->except('*');
    }

    public function exceptUnknown()
    {
        return ShapedAlbumData::make()->except(request('except', 'name'));
    }

    public function exceptWhen()
    {
        return ShapedAlbumData::make()->exceptWhen('name', request()->isMethod('GET'));
    }

    public function onlyAndExcept()
    {
        return ShapedAlbumData::make()->only('name', 'year')->except('year');
    }

    public function additional()
    {
        return (new ShapedPersonData)->additional(['count' => 1, 'later' => fn () => 'x'])->additional(['more' => true]);
    }

    public function additionalOverrides()
    {
        return (new ShapedPersonData)->additional(['age' => true]);
    }

    public function additionalUnknown()
    {
        return (new ShapedPersonData)->additional(request()->all());
    }

    public function inArray()
    {
        return (new ShapedPersonData)->only('name')->toArray();
    }

    public function inJson()
    {
        return response()->json((new ShapedPersonData)->only('name'));
    }

    public function toResponse()
    {
        return (new ShapedPersonData)->only('name')->additional(['extra' => 1])->toResponse(request());
    }

    public function nestedLists()
    {
        return ShapedAlbumData::make()->except('songs.name', 'guest.name');
    }

    public function collection()
    {
        return ShapedPersonData::collect([new ShapedPersonData], DataCollection::class)->only('name');
    }

    public function paginated()
    {
        return ShapedPersonData::collect(new LengthAwarePaginator([new ShapedPersonData], 1, 5), PaginatedDataCollection::class)->only('name');
    }

    public function wrapped()
    {
        return (new ShapedPersonData)->wrap('data')->additional(['total' => 1]);
    }

    public function wrappedToResponse()
    {
        return (new ShapedPersonData)->additional(['total' => 1])->wrap('data')->toResponse(request());
    }

    public function either()
    {
        if (request('x')) {
            return (new ShapedPersonData)->only('name');
        }

        return (new ShapedPersonData)->only('age');
    }

    public function shapedOrWhole()
    {
        if (request('x')) {
            return (new ShapedPersonData)->only('name');
        }

        return new ShapedPersonData;
    }

    public function wholeOrShaped()
    {
        if (request('x')) {
            return new ShapedPersonData;
        }

        return (new ShapedPersonData)->only('name');
    }

    public function eitherWrap()
    {
        if (request('x')) {
            return (new ShapedPersonData)->wrap('a');
        }

        return (new ShapedPersonData)->wrap('b');
    }

    public function eitherCollection()
    {
        $people = ShapedPersonData::collect([], DataCollection::class);

        if (request('x')) {
            return $people->only('name');
        }

        return $people->only('age');
    }

    public function sameTwice()
    {
        if (request('x')) {
            return (new ShapedPersonData('a'))->only('name');
        }

        return (new ShapedPersonData('b'))->only('name');
    }

    public function whole()
    {
        return new ShapedPersonData;
    }
}

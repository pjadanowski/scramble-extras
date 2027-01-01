<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\SchemaCache;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * The with() method of a Data adds values to every response holding it.
 */
class WithValuesTest extends TestCase
{
    private const ALL = ['name', 'id', 'link', 'owner'];

    protected function defineRoutes($router): void
    {
        foreach (['plain', 'wrapped', 'wrappedToResponse', 'additional', 'only', 'collection', 'nested', 'unreadable', 'parent'] as $method) {
            $router->get("api/$method", [WithValuesController::class, $method]);
        }
        $router->post('api/input', [WithValuesController::class, 'input']);
    }

    private function schema(string $method): array
    {
        $document = $this->openApi();
        $schema = $document['paths']["/$method"]['get']['responses'][200]['content']['application/json']['schema'];

        return isset($schema['$ref']) ? $document['components']['schemas'][basename($schema['$ref'])] : $schema;
    }

    #[DataProvider('shapes')]
    public function test_the_values_are_where_laravel_puts_them(string $method, array $keys): void
    {
        $schema = $this->schema($method);

        $this->assertEqualsCanonicalizing($keys, array_keys($schema['properties']));
        $this->assertEqualsCanonicalizing($keys, $schema['required']);
        $this->assertEqualsCanonicalizing($keys, array_keys($this->getJson("api/$method")->assertOk()->json()));
    }

    public static function shapes(): array
    {
        return [
            ['plain', self::ALL],
            ['wrapped', ['data', 'id', 'link', 'owner']],
            ['wrappedToResponse', ['data', 'id', 'link', 'owner']],
            ['additional', [...self::ALL, 'extra']],
            ['only', self::ALL],
            ['parent', self::ALL],
        ];
    }

    public function test_they_have_their_types(): void
    {
        $properties = $this->schema('plain')['properties'];

        $this->assertSame('integer', $properties['id']['type']);
        $this->assertSame('string', $properties['link']['type']);
        $this->assertSame('#/components/schemas/WithOwnerData', $properties['owner']['$ref']);
    }

    public function test_what_is_wrapped_has_only_the_properties(): void
    {
        $this->assertSame(['name'], array_keys($this->schema('wrapped')['properties']['data']['properties']));
        $this->assertSame(['name' => 'x'], $this->getJson('api/wrapped')->json('data'));
    }

    public function test_nested_data_have_them_too(): void
    {
        $reference = ['$ref' => '#/components/schemas/WithValuesData'];

        $this->assertSame($reference, $this->schema('collection')['items']);
        $this->assertEqualsCanonicalizing(self::ALL, array_keys($this->getJson('api/collection')->json(0)));
        $this->assertSame($reference, $this->schema('nested')['properties']['inner']);
        $this->assertEqualsCanonicalizing(self::ALL, array_keys($this->getJson('api/nested')->json('inner')));
    }

    public function test_a_request_does_not_ask_for_them(): void
    {
        $schema = $this->openApi()['paths']['/input']['post']['requestBody']['content']['application/json']['schema'];

        $this->assertSame(['name'], array_keys($schema['properties']));
    }

    public function test_values_that_are_not_known_are_left_out(): void
    {
        $this->assertSame(['name'], array_keys($this->schema('unreadable')['properties']));
    }

    public function test_they_come_from_the_cache_as_well(): void
    {
        config(['scramble-extras.cache.enabled' => true]);
        $this->app->instance(SchemaCache::class, new SchemaCache(sys_get_temp_dir().'/scramble-extras-'.uniqid().'.php'));

        $built = $this->schema('plain');

        $this->assertEqualsCanonicalizing(self::ALL, array_keys($built['properties']));
        $this->assertEquals(json_encode($built), json_encode($this->schema('plain')));
    }
}

class WithOwnerData extends Data
{
    public function __construct(
        public string $email = 'x',
    ) {}
}

class WithValuesData extends Data
{
    public function __construct(
        public string $name,
    ) {}

    public function with(): array
    {
        return [
            'id' => 5,
            'link' => fn () => 'https://example.com',
            'owner' => new WithOwnerData,
        ];
    }
}

class WithValuesChildData extends WithValuesData {}

class WithUnknownValuesData extends Data
{
    public function __construct(
        public string $name,
    ) {}

    public function with(): array
    {
        return request()->all();
    }
}

class WithNestedValuesData extends Data
{
    public function __construct(
        public WithValuesData $inner,
    ) {}
}

class WithValuesController
{
    public function plain()
    {
        return new WithValuesData('x');
    }

    public function parent()
    {
        return new WithValuesChildData('x');
    }

    public function wrapped()
    {
        return (new WithValuesData('x'))->wrap('data');
    }

    public function wrappedToResponse()
    {
        return (new WithValuesData('x'))->wrap('data')->toResponse(request());
    }

    public function additional()
    {
        return (new WithValuesData('x'))->additional(['extra' => 1]);
    }

    public function only()
    {
        return (new WithValuesData('x'))->only('name');
    }

    public function collection()
    {
        return WithValuesData::collect([new WithValuesData('x')], DataCollection::class);
    }

    public function nested()
    {
        return new WithNestedValuesData(new WithValuesData('x'));
    }

    public function unreadable()
    {
        return new WithUnknownValuesData('x');
    }

    public function input(WithValuesData $data): void {}
}

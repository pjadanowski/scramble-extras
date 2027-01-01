<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Illuminate\Pagination\LengthAwarePaginator;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\PaginatedDataCollection;

/**
 * Data turned into an array has the same shape, but Laravel answers with it
 * instead of laravel-data: with 200, unwrapped, without partials.
 */
class DataToArrayTest extends TestCase
{
    private const ITEM = ['$ref' => '#/components/schemas/ArrayedData'];

    protected function defineRoutes($router): void
    {
        foreach (['data', 'all', 'own', 'paginated', 'serialized', 'inJson', 'nested', 'collection', 'unpacked', 'key'] as $method) {
            $router->post("api/$method", [DataToArrayController::class, $method]);
        }
    }

    private function operation(string $path): array
    {
        return $this->openApi()['paths'][$path]['post'];
    }

    private function schema(string $path): array
    {
        return $this->operation($path)['responses'][200]['content']['application/json']['schema'];
    }

    /**
     * all() leaves the values as they are, so dates have another format.
     */
    public function test_an_array_of_another_shape_is_not_described_by_the_component(): void
    {
        $this->assertArrayNotHasKey('$ref', $this->schema('/all'));
        $this->assertStringNotContainsString('OwnArrayData', json_encode($this->schema('/own')));
        $this->postJson('api/own')->assertExactJson(['own' => 1]);
    }

    public function test_a_paginated_collection_keeps_its_wrap_key(): void
    {
        $this->assertSame(['items', 'links', 'meta'], array_keys($this->schema('/paginated')['properties']));
        $this->assertSame(['items', 'links', 'meta'], array_keys($this->postJson('api/paginated')->json()));
    }

    #[DataProvider('schemas')]
    public function test_the_schema_is_kept(string $path, array $schema): void
    {
        $operation = $this->operation($path);

        $this->assertSame([200], array_keys($operation['responses']));
        $this->assertSame($schema, $operation['responses'][200]['content']['application/json']['schema']);
        $this->assertSame([], $operation['parameters'] ?? []);
    }

    public static function schemas(): array
    {
        return [
            ['/data', self::ITEM],
            ['/serialized', self::ITEM],
            ['/inJson', self::ITEM],
            ['/nested', ['type' => 'object', 'properties' => ['data' => self::ITEM], 'required' => ['data']]],
            ['/collection', ['type' => 'array', 'items' => self::ITEM]],
        ];
    }

    public function test_laravel_answers_like_this(): void
    {
        $this->postJson('api/data?include=lazy')->assertStatus(200)->assertExactJson(['name' => 'x', 'items' => []]);
    }

    public function test_an_array_used_further_does_not_break_the_document(): void
    {
        $this->assertArrayHasKey(200, $this->operation('/unpacked')['responses']);
        $this->assertArrayHasKey(200, $this->operation('/key')['responses']);
    }

    public function test_a_global_wrap_key_leaves_it_generic(): void
    {
        config(['data.wrap' => 'data']);

        $this->assertArrayNotHasKey('$ref', $this->schema('/data'));
    }
}

class ArrayedData extends Data
{
    public function __construct(
        public string $name,
        #[DataCollectionOf(self::class)]
        public array $items = [],
        public Lazy|string|null $lazy = null,
    ) {}

    public static function make(): self
    {
        return new self('x', [], Lazy::create(fn () => 'lazy'));
    }

    public static function allowedRequestIncludes(): ?array
    {
        return ['lazy'];
    }

    public function defaultWrap(): string
    {
        return 'wrapped';
    }
}

class OwnArrayData extends Data
{
    public function __construct(
        public string $name,
    ) {}

    public function toArray(): array
    {
        return ['own' => 1];
    }
}

class DataToArrayController
{
    public function own()
    {
        return (new OwnArrayData('x'))->toArray();
    }

    public function paginated()
    {
        return ArrayedData::collect(new LengthAwarePaginator([], 0, 5), PaginatedDataCollection::class)->wrap('items')->toArray();
    }

    public function data()
    {
        return ArrayedData::make()->toArray();
    }

    public function all()
    {
        return ArrayedData::make()->all();
    }

    public function serialized()
    {
        return ArrayedData::make()->jsonSerialize();
    }

    public function inJson()
    {
        return response()->json(ArrayedData::make()->toArray());
    }

    public function nested()
    {
        return ['data' => ArrayedData::make()->toArray()];
    }

    public function collection()
    {
        return ArrayedData::collect([], DataCollection::class)->toArray();
    }

    public function unpacked()
    {
        return [...ArrayedData::make()->toArray(), 'extra' => 1];
    }

    public function key()
    {
        $data = ArrayedData::make()->toArray();
        $data['extra'] = 1;

        return ['name' => $data['name'], 'all' => array_merge($data, ['x' => 1])];
    }
}

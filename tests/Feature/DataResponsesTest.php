<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\Fixtures\CollectionParentData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\ResponsesController as C;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\PlainData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\WrappedData;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The status, wrapping and pagination envelope laravel-data really answers with.
 */
class DataResponsesTest extends TestCase
{
    private const PLAIN = ['$ref' => '#/components/schemas/PlainData'];

    protected function defineRoutes($router): void
    {
        foreach (['data', 'accepted', 'collection', 'explicitStatus', 'toResponse', 'documentedStatus'] as $method) {
            $router->post("api/$method", [C::class, $method]);
        }
        foreach (['data', 'collection', 'paginatedCollection', 'wrapped', 'paginate', 'simplePaginate', 'cursorPaginate', 'plainList', 'wrappedInline', 'withoutWrapping', 'toResponse', 'parent', 'queryBuilderPaginate', 'contractPaginator'] as $method) {
            $router->get("api/$method", [C::class, $method]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function operation(string $path, string $method = 'get'): array
    {
        return $this->openApi()['paths'][$path][$method];
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(string $path): array
    {
        return $this->operation($path)['responses']['200']['content']['application/json']['schema'];
    }

    #[Test]
    public function data_returned_from_post_is_a_201(): void
    {
        foreach (['/data', '/collection', '/toResponse'] as $path) {
            $this->assertSame([201], array_keys($this->operation($path, 'post')['responses']), $path);
        }

        $this->assertSame([200], array_keys($this->operation('/data')['responses']));
        // What laravel-data itself does.
        $this->assertSame(201, PlainData::from(['firstName' => 'a'])->toResponse(Request::create('/', 'POST'))->getStatusCode());
    }

    #[Test]
    public function an_overridden_response_status_is_used(): void
    {
        $this->assertSame([202], array_keys($this->operation('/accepted', 'post')['responses']));
    }

    #[Test]
    public function an_explicit_status_code_is_kept(): void
    {
        $this->assertSame([200], array_keys($this->operation('/explicitStatus', 'post')['responses']));
    }

    #[Test]
    public function responses_are_wrapped_in_the_configured_key(): void
    {
        config()->set('data.wrap', 'payload');

        $this->assertSame(
            ['type' => 'object', 'properties' => ['payload' => self::PLAIN], 'required' => ['payload']],
            $this->schema('/data'),
        );
        $this->assertSame(['type' => 'array', 'items' => self::PLAIN], $this->schema('/collection')['properties']['payload'] ?? null);
        $this->assertSame(['payload', 'links', 'meta'], array_keys($this->schema('/paginatedCollection')['properties']));
    }

    #[Test]
    public function to_response_is_wrapped_too(): void
    {
        config()->set('data.wrap', 'payload');

        $this->assertSame(['payload' => self::PLAIN], $this->schema('/toResponse')['properties'] ?? null);
    }

    #[Test]
    public function wrapping_chosen_by_the_route_wins(): void
    {
        config()->set('data.wrap', 'payload');

        $this->assertSame(['inline' => self::PLAIN], $this->schema('/wrappedInline')['properties'] ?? null);
        $this->assertSame(self::PLAIN, $this->schema('/withoutWrapping'));
    }

    #[Test]
    public function nested_collections_are_wrapped_like_the_real_response(): void
    {
        config()->set('data.wrap', 'payload');

        $actual = CollectionParentData::from(['children' => [['child_name' => 'a']]])
            ->toResponse(Request::create('/'))->getData(true);
        $this->assertSame(['payload'], array_keys($actual['payload']['children']));

        $this->assertSame(['payload'], array_keys(
            $this->openApi()['components']['schemas']['CollectionParentData']['properties']['children']['properties'] ?? [],
        ));
    }

    #[Test]
    public function a_status_documented_by_the_route_replaces_the_inferred_one(): void
    {
        $responses = $this->operation('/documentedStatus', 'post')['responses'];

        $this->assertSame([201], array_keys($responses));
        $this->assertSame('Created and documented by hand.', $responses[201]['description']);
    }

    #[Test]
    public function default_wrap_of_the_class_is_used(): void
    {
        $this->assertSame(['item'], array_keys($this->schema('/wrapped')['properties'] ?? []));
        $this->assertSame(['item'], array_keys(WrappedData::from(['name' => 'a'])->toResponse(Request::create('/'))->getData(true)));
    }

    #[Test]
    #[DataProvider('paginators')]
    public function collecting_a_paginator_keeps_the_paginator(string $path, string $expectedKey, string $parameter): void
    {
        $schema = $this->schema($path);

        $this->assertSame('object', $schema['type']);
        $this->assertSame(self::PLAIN, $schema['properties']['data']['items'] ?? null);
        $this->assertArrayHasKey($expectedKey, $schema['properties']);
        $this->assertContains($parameter, array_column($this->operation($path)['parameters'] ?? [], 'name'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function paginators(): iterable
    {
        yield 'paginate' => ['/paginate', 'total', 'page'];
        yield 'query builder' => ['/queryBuilderPaginate', 'total', 'page'];
        yield 'type-hinted contract' => ['/contractPaginator', 'total', 'page'];
        yield 'simplePaginate' => ['/simplePaginate', 'current_page', 'page'];
        yield 'cursorPaginate' => ['/cursorPaginate', 'next_cursor', 'cursor'];
    }

    #[Test]
    public function collecting_a_collection_stays_a_list(): void
    {
        $this->assertSame(['type' => 'array', 'items' => self::PLAIN], $this->schema('/plainList'));
    }
}

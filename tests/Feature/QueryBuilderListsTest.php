<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Illuminate\Support\Collection;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\ListingController as C;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The ways a query builder list can be written, and the configuration that
 * renames the query parameters.
 */
class QueryBuilderListsTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        foreach (['constants', 'spread', 'trashed', 'branches', 'defaultSorts', 'appended', 'jsonPaginated', 'firstClassCallable'] as $method) {
            $router->get("api/$method", [C::class, $method]);
        }
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    private function parameters(string $path): Collection
    {
        return collect($this->openApi()['paths'][$path]['get']['parameters'] ?? [])->keyBy('name');
    }

    #[Test]
    public function class_constants_are_read(): void
    {
        $parameters = $this->parameters('/constants');

        $this->assertSame(['filter[name]', 'filter[city]', 'sort', 'fields'], $parameters->keys()->all());
        $this->assertStringContainsString('`name`, `email`', $parameters['sort']['description']);
        $this->assertStringContainsString('`email`', $parameters['fields']['description']);
    }

    #[Test]
    public function spread_and_merged_lists_are_read(): void
    {
        $parameters = $this->parameters('/spread');

        $this->assertSame(['filter[name]', 'filter[email]', 'filter[city]', 'sort'], $parameters->keys()->all());
        $this->assertStringContainsString('`id`, `name`, `email`', $parameters['sort']['description']);
    }

    #[Test]
    public function trashed_filter_has_its_default_name_and_values(): void
    {
        $parameters = $this->parameters('/trashed');

        $this->assertTrue($parameters->has('filter[trashed]'));
        $this->assertSame(['with', 'only'], $parameters['filter[trashed]']['schema']['enum'] ?? null);
    }

    #[Test]
    public function internal_name_can_be_a_named_argument(): void
    {
        $this->assertSame(
            ['active', 'inactive', 'pending'],
            $this->parameters('/trashed')['filter[state]']['schema']['enum'] ?? null,
        );
    }

    #[Test]
    public function a_parameter_configured_in_two_branches_is_listed_once(): void
    {
        $names = array_column($this->openApi()['paths']['/branches']['get']['parameters'], 'name');
        $builderNames = array_values(array_filter($names, fn (string $name) => $name !== 'admin'));

        $this->assertSame(['filter[name]', 'filter[email]', 'sort'], $builderNames);
        // The leading "-" of an allowed sort isn't part of its name.
        $this->assertStringEndsWith('Allowed: `name`, `id`', $this->parameters('/branches')['sort']['description']);
    }

    #[Test]
    public function every_default_sort_is_documented(): void
    {
        $this->assertSame('-name,id', $this->parameters('/defaultSorts')['sort']['schema']['default'] ?? null);
    }

    #[Test]
    public function a_list_built_step_by_step_is_read(): void
    {
        $parameters = $this->parameters('/appended');

        $this->assertSame(['filter[name]', 'filter[city]', 'filter[email]', 'sort'], $parameters->keys()->all());
        $this->assertSame('-name', $parameters['sort']['schema']['default'] ?? null);
    }

    #[Test]
    public function configured_parameter_names_are_used(): void
    {
        config()->set('query-builder.parameters', ['filter' => 'where', 'sort' => 'order', 'include' => 'with', 'fields' => 'only']);

        $this->assertSame(
            ['where[name]', 'order', 'with', 'only', 'only[posts]', 'page[number]', 'page[size]'],
            $this->parameters('/jsonPaginated')->keys()->all(),
        );
    }

    #[Test]
    public function json_paginate_follows_its_config(): void
    {
        config()->set('json-api-paginate', [
            'pagination_parameter' => 'p',
            'number_parameter' => 'no',
            'size_parameter' => 'len',
            'default_size' => 15,
            'max_results' => 50,
        ]);

        $parameters = $this->parameters('/jsonPaginated');

        $this->assertTrue($parameters->has('p[no]'));
        $this->assertSame(15, $parameters['p[len]']['schema']['default'] ?? null);
        $this->assertSame(50, $parameters['p[len]']['schema']['maximum'] ?? null);
    }

    #[Test]
    public function json_paginate_with_a_cursor_documents_the_cursor(): void
    {
        config()->set('json-api-paginate', ['use_cursor_pagination' => true]);

        $parameters = $this->parameters('/jsonPaginated');

        $this->assertTrue($parameters->has('page[cursor]'));
        $this->assertFalse($parameters->has('page[number]'));
    }

    #[Test]
    public function first_class_callables_do_not_break_generation(): void
    {
        $this->assertSame([], $this->parameters('/firstClassCallable')->keys()->all());
    }
}

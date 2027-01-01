<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\Fixtures\User;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class QueryBuilderReadingTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('api/users', [QueryBuilderReadingController::class, 'index']);
    }

    private function parameters(): array
    {
        return array_column($this->openApi()['paths']['/users']['get']['parameters'], null, 'name');
    }

    public function test_nested_fields_are_grouped_by_their_whole_relation_path(): void
    {
        $parameters = $this->parameters();

        $this->assertStringContainsString('Allowed: `id`', $parameters['fields[posts.comments]']['description']);
        $this->assertArrayNotHasKey('fields[posts]', $parameters);
    }

    public function test_a_default_with_several_values_is_documented(): void
    {
        $this->assertSame('a,2', $this->parameters()['filter[state]']['schema']['default']);
        $this->assertArrayNotHasKey('default', $this->parameters()['filter[unknown]']['schema']);
    }

    public function test_every_branch_of_a_condition_is_listed(): void
    {
        $sort = $this->parameters()['sort'];

        $this->assertStringContainsString('Allowed: `name`, `email`, `id`', $sort['description']);
        // Only one of them is the default.
        $this->assertArrayNotHasKey('default', $sort['schema']);
        $this->assertArrayHasKey('filter[one]', $this->parameters());
        $this->assertArrayHasKey('filter[two]', $this->parameters());
    }

    public function test_filters_can_be_at_the_top_level(): void
    {
        config(['query-builder.parameters.filter' => null]);

        $this->assertArrayHasKey('state', $this->parameters());
        $this->assertArrayNotHasKey('filter[state]', $this->parameters());
    }
}

class QueryBuilderReadingController
{
    public function index(): mixed
    {
        $more = match (request('kind')) {
            'one' => ['one'],
            default => ['two'],
        };

        return QueryBuilder::for(User::class)
            ->allowedFilters([
                AllowedFilter::exact('state')->default(['a', 2]),
                AllowedFilter::exact('unknown')->default(['a', request('x')]),
                ...$more,
            ])
            ->allowedSorts(request('admin') ? ['name', 'email'] : ['id'])
            ->defaultSort(request('admin') ? 'name' : 'id')
            ->allowedFields(['id', 'posts.comments.id'])
            ->get();
    }
}

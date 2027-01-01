<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\Fixtures\User;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Lists the route method gets from somewhere else: methods, properties and
 * variables that depend on a condition.
 */
class QueryBuilderIndirectListsTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        foreach (['methods', 'conditions', 'leavingBranch', 'manyConditions', 'recursive', 'conditionalModel'] as $method) {
            $router->get("api/$method", [QueryBuilderIndirectListsController::class, $method]);
        }
    }

    private function parameters(string $path): array
    {
        return array_column($this->openApi()['paths'][$path]['get']['parameters'] ?? [], null, 'name');
    }

    /** @return list<string> */
    private function filters(string $path): array
    {
        return array_values(array_filter(array_keys($this->parameters($path)), fn (string $name) => str_starts_with($name, 'filter[')));
    }

    public function test_lists_returned_by_methods_are_read(): void
    {
        $parameters = $this->parameters('/methods');

        $this->assertSame(['filter[early]', 'filter[base]', 'filter[status]', 'filter[own]', 'filter[passed]'], $this->filters('/methods'));
        $this->assertSame(['active', 'inactive', 'pending'], $parameters['filter[status]']['schema']['enum'] ?? null);
        $this->assertSame('The one passed. Partial (LIKE %value%) match.', $parameters['filter[base]']['description']);
        $this->assertStringContainsString('Allowed: `posts`', $parameters['include']['description']);
        $this->assertStringContainsString('Allowed: `id`, `email`', $parameters['fields']['description']);
    }

    public function test_lists_in_properties_are_read(): void
    {
        $sort = $this->parameters('/methods')['sort'];

        $this->assertStringContainsString('Allowed: `id`, `name`', $sort['description']);
        $this->assertSame('-id', $sort['schema']['default'] ?? null);
    }

    public function test_a_variable_has_the_entries_of_every_branch(): void
    {
        $this->assertEqualsCanonicalizing(['filter[a]', 'filter[b]', 'filter[c]', 'filter[d]'], $this->filters('/conditions'));
        // Only one of them is the default.
        $this->assertArrayNotHasKey('default', $this->parameters('/conditions')['sort']['schema']);
    }

    public function test_a_branch_that_returns_does_not_count(): void
    {
        $this->assertSame(['filter[a]'], $this->filters('/leavingBranch'));
    }

    public function test_many_conditions_are_read(): void
    {
        $this->assertCount(25, $this->filters('/manyConditions'));
    }

    public function test_a_method_calling_itself_ends(): void
    {
        $this->assertSame(['filter[again]'], $this->filters('/recursive'));
    }

    public function test_the_model_is_found_through_a_variable(): void
    {
        $this->assertSame(
            ['active', 'inactive', 'pending'],
            $this->parameters('/conditionalModel')['filter[status]']['schema']['enum'] ?? null,
        );
    }
}

class QueryBuilderIndirectListsController
{
    private const OWN = 'own';

    /** @var list<string> */
    private array $sorts = ['id', 'name'];

    private string $defaultSort = '-id';

    /** @var list<string> */
    private static array $fields = ['id', 'email'];

    public function methods(): mixed
    {
        return QueryBuilder::for(User::class)
            ->allowedFilters($this->filters('passed'))
            ->allowedSorts($this->sorts)
            ->defaultSort($this->defaultSort)
            ->allowedIncludes(self::includes())
            ->allowedFields(...self::$fields)
            ->get();
    }

    private function filters(string $last): array
    {
        $base = [
            /** The one passed. */
            'base',
        ];

        if (request('early')) {
            return ['early'];
        }

        array_map(function () {
            return ['not a filter'];
        }, []);

        return [...$base, AllowedFilter::exact('status'), self::OWN, $last];
    }

    private static function includes(): array
    {
        return ['posts'];
    }

    public function conditions(): mixed
    {
        $filters = ['a'];
        $sort = 'id';

        if (request('x')) {
            $filters = ['b'];
            $sort = 'name';
        } elseif (request('y')) {
            $filters[] = 'c';
        } else {
            $filters = ['d'];
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->allowedSorts($sort)->defaultSort($sort)->get();
    }

    public function leavingBranch(): mixed
    {
        $filters = ['a'];

        if (request('x')) {
            $filters = ['b'];

            return $filters;
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function manyConditions(): mixed
    {
        $f = [];
        if (request('x')) { $f[] = 'f1'; }
        if (request('x')) { $f[] = 'f2'; }
        if (request('x')) { $f[] = 'f3'; }
        if (request('x')) { $f[] = 'f4'; }
        if (request('x')) { $f[] = 'f5'; }
        if (request('x')) { $f[] = 'f6'; }
        if (request('x')) { $f[] = 'f7'; }
        if (request('x')) { $f[] = 'f8'; }
        if (request('x')) { $f[] = 'f9'; }
        if (request('x')) { $f[] = 'f10'; }
        if (request('x')) { $f[] = 'f11'; }
        if (request('x')) { $f[] = 'f12'; }
        if (request('x')) { $f[] = 'f13'; }
        if (request('x')) { $f[] = 'f14'; }
        if (request('x')) { $f[] = 'f15'; }
        if (request('x')) { $f[] = 'f16'; }
        if (request('x')) { $f[] = 'f17'; }
        if (request('x')) { $f[] = 'f18'; }
        if (request('x')) { $f[] = 'f19'; }
        if (request('x')) { $f[] = 'f20'; }
        if (request('x')) { $f[] = 'f21'; }
        if (request('x')) { $f[] = 'f22'; }
        if (request('x')) { $f[] = 'f23'; }
        if (request('x')) { $f[] = 'f24'; }
        if (request('x')) { $f[] = 'f25'; }

        return QueryBuilder::for(User::class)->allowedFilters($f)->get();
    }

    public function recursive(): mixed
    {
        return QueryBuilder::for(User::class)->allowedFilters($this->again())->get();
    }

    private function again(): array
    {
        return ['again', ...$this->again()];
    }

    public function conditionalModel(): mixed
    {
        $query = User::query();

        if (request('x')) {
            $query = $query->where('x', 1);
        }

        return QueryBuilder::for($query)->allowedFilters(AllowedFilter::exact('status'))->get();
    }
}

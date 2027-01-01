<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\Fixtures\User;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Lists made with array functions and loops.
 */
class QueryBuilderMappedListsTest extends TestCase
{
    private const LISTS = [
        'mapped' => ['status', 'b'],
        'mappedByClosure' => ['a', 'b'],
        'mappedByCallable' => ['a', 'b'],
        'mappedNames' => ['a', 'b'],
        'unreadableCallback' => [],
        'filtered' => ['a', 'b'],
        'keys' => ['name', 'email'],
        'looped' => ['first', 'status', 'b'],
        'loopedKeys' => ['name', 'email'],
        'loopedTwice' => ['a', 'b', 'c'],
        'loopedPush' => ['a', 'b'],
        'loopWithoutVariable' => ['same'],
        'loopOverAKnownVariable' => ['a', 'b'],
        'mergedInLoop' => ['first', 'a', 'b'],
        'spreadInLoop' => ['first', 'a', 'b'],
        'replacedInLoop' => [],
        'insideWhen' => ['a', 'b'],
        'valueChangedInLoop' => ['first'],
        'valueAppendedInLoop' => ['first'],
        'keyChangedInLoop' => ['first'],
        'appendedOutsideOfLoops' => ['first'],
    ];

    protected function defineRoutes($router): void
    {
        foreach (array_keys(self::LISTS) as $method) {
            $router->get("api/$method", [QueryBuilderMappedListsController::class, $method]);
        }
    }

    private function parameters(string $method): array
    {
        return array_column($this->openApi()['paths']["/$method"]['get']['parameters'] ?? [], null, 'name');
    }

    public static function lists(): array
    {
        return array_map(null, array_keys(self::LISTS), self::LISTS);
    }

    #[DataProvider('lists')]
    public function test_the_list_is_read(string $method, array $expected): void
    {
        $this->assertSame(array_map(fn (string $name) => "filter[$name]", $expected), array_keys($this->parameters($method)));
    }

    #[DataProvider('exactFilters')]
    public function test_what_is_made_of_an_entry_is_known(string $method): void
    {
        $filter = $this->parameters($method)['filter[status]'];

        $this->assertSame('Exact match.', $filter['description']);
        $this->assertSame(['active', 'inactive', 'pending'], $filter['schema']['enum']);
    }

    public static function exactFilters(): array
    {
        return [['mapped'], ['looped']];
    }
}

class QueryBuilderMappedListsController
{
    private const COLUMNS = ['name' => 1, 'email' => true];

    public function mapped(): mixed
    {
        return QueryBuilder::for(User::class)
            ->allowedFilters(array_map(fn (string $name) => AllowedFilter::exact($name), ['status', 'b']))
            ->get();
    }

    public function mappedByClosure(): mixed
    {
        $names = ['a', 'b'];

        return QueryBuilder::for(User::class)->allowedFilters(array_map(function (string $name) {
            return AllowedFilter::partial($name);
        }, $names))->get();
    }

    public function mappedByCallable(): mixed
    {
        return QueryBuilder::for(User::class)->allowedFilters(array_map(AllowedFilter::exact(...), ['a', 'b']))->get();
    }

    public function mappedNames(): mixed
    {
        return QueryBuilder::for(User::class)->allowedFilters(array_map(fn ($name) => $name, ['a', 'b']))->get();
    }

    public function unreadableCallback(): mixed
    {
        return QueryBuilder::for(User::class)->allowedFilters(array_map('strtoupper', ['a', 'b']))->get();
    }

    public function filtered(): mixed
    {
        return QueryBuilder::for(User::class)
            ->allowedFilters(array_values(array_unique(array_filter(['a', request('admin') ? 'b' : null]))))
            ->get();
    }

    public function keys(): mixed
    {
        return QueryBuilder::for(User::class)->allowedFilters(array_keys(self::COLUMNS))->get();
    }

    public function looped(): mixed
    {
        $filters = ['first'];
        foreach (['status', 'b'] as $name) {
            $filters[] = AllowedFilter::exact($name);
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function loopedKeys(): mixed
    {
        $filters = [];
        foreach (self::COLUMNS as $name => $unused) {
            $filters[] = AllowedFilter::exact($name);
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function loopedTwice(): mixed
    {
        $filters = [];
        foreach ([['a', 'b'], ['c']] as $group) {
            foreach ($group as $name) {
                $filters[] = AllowedFilter::exact($name);
            }
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function loopedPush(): mixed
    {
        $filters = [];
        foreach (['a', 'b'] as $name) {
            if (request($name)) {
                array_push($filters, $name);
            }
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function loopOverAKnownVariable(): mixed
    {
        $name = 'before';
        $filters = [];
        foreach (['a', 'b'] as $name) {
            $filters[] = AllowedFilter::exact($name);
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function mergedInLoop(): mixed
    {
        $filters = ['first'];
        foreach (['a', 'b'] as $name) {
            $filters = array_merge($filters, [AllowedFilter::exact($name)]);
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function spreadInLoop(): mixed
    {
        $filters = ['first'];
        foreach (['a', 'b'] as $name) {
            $filters = [...$filters, AllowedFilter::exact($name)];
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function replacedInLoop(): mixed
    {
        $filters = ['first'];
        foreach (['a', 'b'] as $name) {
            $filters = [AllowedFilter::exact($name)];
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function insideWhen(): mixed
    {
        $names = ['a', 'b'];

        return QueryBuilder::for(User::class)->when(request('x'), function ($query) use ($names) {
            $query->allowedFilters($names);
        })->get();
    }

    public function valueChangedInLoop(): mixed
    {
        $filters = ['first'];
        foreach (['a', 'b'] as $name) {
            $name = request('prefix').$name;
            $filters[] = AllowedFilter::exact($name);
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function valueAppendedInLoop(): mixed
    {
        $filters = ['first'];
        foreach (['a', 'b'] as $name) {
            $name .= request('suffix');
            $filters[] = AllowedFilter::exact($name);
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function keyChangedInLoop(): mixed
    {
        $filters = ['first'];
        foreach (self::COLUMNS as $name => $unused) {
            $name = request('prefix').$name;
            $filters[] = AllowedFilter::exact($name);
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function appendedOutsideOfLoops(): mixed
    {
        $name = 'a';
        $name .= request('suffix');

        return QueryBuilder::for(User::class)->allowedFilters(['first', AllowedFilter::exact($name)])->get();
    }

    public function loopWithoutVariable(): mixed
    {
        $filters = [];
        foreach ([1, 2] as $round) {
            $filters[] = 'same';
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }
}

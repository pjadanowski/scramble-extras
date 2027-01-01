<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\Fixtures\User;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Variables of closures, and lists changed in a switch or with array_push().
 */
class QueryBuilderScopesTest extends TestCase
{
    private const LISTS = [
        'closure' => ['name'],
        'sharedClosure' => ['name', 'shared'],
        'insideClosure' => ['used'],
        'arrowFunction' => ['name'],
        'switched' => ['name', 'one', 'two', 'three'],
        'switchedWithDefault' => ['one', 'other'],
        'fallingThrough' => ['name', 'first', 'second'],
        'pushed' => ['name', 'pushed', 'exact'],
    ];

    protected function defineRoutes($router): void
    {
        foreach (array_keys(self::LISTS) as $method) {
            $router->get("api/$method", [QueryBuilderScopesController::class, $method]);
        }
    }

    public static function lists(): array
    {
        return array_map(null, array_keys(self::LISTS), self::LISTS);
    }

    #[DataProvider('lists')]
    public function test_the_list_is_read(string $method, array $expected): void
    {
        $names = array_column($this->openApi()['paths']["/$method"]['get']['parameters'] ?? [], 'name');

        $this->assertEqualsCanonicalizing(array_map(fn (string $name) => "filter[$name]", $expected), $names);
    }
}

class QueryBuilderScopesController
{
    public function closure(): mixed
    {
        $filters = ['name'];
        $callback = function () {
            $filters = ['inner'];
        };

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function sharedClosure(): mixed
    {
        $filters = ['name'];
        $add = function () use (&$filters) {
            $filters[] = 'shared';
        };
        $add();

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function insideClosure(): mixed
    {
        $filters = ['used'];

        return cache()->remember('users', 60, function () use ($filters) {
            return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
        });
    }

    public function arrowFunction(): mixed
    {
        $filters = ['name'];
        $callback = fn (array $filters) => $filters = ['inner'];

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function switched(): mixed
    {
        $filters = ['name'];
        switch (request('type')) {
            case 'a':
                $filters = ['one'];
                break;
            case 'b':
                $filters[] = 'two';
                break;
            case 'c':
                return QueryBuilder::for(User::class)->get();
            case 'd':
                $filters[] = 'three';
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function switchedWithDefault(): mixed
    {
        $filters = ['name'];
        switch (request('type')) {
            case 'a':
                $filters = ['one'];
                break;
            default:
                $filters = ['other'];
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function fallingThrough(): mixed
    {
        $filters = ['name'];
        switch (request('type')) {
            case 'a':
                $filters[] = 'first';
            case 'b':
                $filters[] = 'second';
                break;
        }

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }

    public function pushed(): mixed
    {
        $filters = ['name'];
        array_push($filters, 'pushed', AllowedFilter::exact('exact'));

        return QueryBuilder::for(User::class)->allowedFilters($filters)->get();
    }
}

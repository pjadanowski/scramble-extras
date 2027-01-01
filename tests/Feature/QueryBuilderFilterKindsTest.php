<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\Fixtures\User;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\Filters\FiltersExact;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Every kind of filter, and what its doc comment adds. The route is only read,
 * never run, so a builder an older query builder doesn't have is fine.
 */
class QueryBuilderFilterKindsTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('api/kinds', [QueryBuilderFilterKindsController::class, 'index']);
    }

    private function parameter(string $filter): array
    {
        return array_column($this->openApi()['paths']['/kinds']['get']['parameters'], null, 'name')["filter[$filter]"];
    }

    #[DataProvider('kinds')]
    public function test_the_kind_is_described(string $filter, string $description): void
    {
        $this->assertSame($description, $this->parameter($filter)['description']);
    }

    public static function kinds(): array
    {
        return [
            ['exact', 'Exact match.'],
            ['partial', 'Partial (LIKE %value%) match.'],
            ['begins', 'Begins-with match.'],
            ['ends', 'Ends-with match.'],
            ['belongs', 'Filters related belongsTo records.'],
            ['scope', 'Applies a model scope.'],
            ['callback', 'Applies a custom callback filter.'],
            ['trashed', 'Filters soft-deleted records.'],
            ['operator', 'Operator filter.'],
            ['custom', 'Custom filter class.'],
            ['or', 'Matches any of the grouped filters.'],
            ['and', 'Matches all of the grouped filters.'],
            ['from-enum', 'Partial (LIKE %value%) match.'],
        ];
    }

    public function test_the_doc_comment_adds_an_example_and_a_format(): void
    {
        $parameter = $this->parameter('since');

        $this->assertSame('Created after this day. Applies a custom callback filter.', $parameter['description']);
        $this->assertSame('date', $parameter['schema']['format']);
        $this->assertSame('2026-01-31', $parameter['example']);
    }
}

enum QueryBuilderFilterName: string
{
    case FromEnum = 'from-enum';
}

class QueryBuilderFilterKindsController
{
    public function index(): mixed
    {
        return QueryBuilder::for(User::class)
            ->allowedFilters([
                AllowedFilter::exact('exact'),
                AllowedFilter::partial('partial'),
                AllowedFilter::beginsWith('begins'),
                AllowedFilter::endsWith('ends'),
                AllowedFilter::belongsTo('belongs'),
                AllowedFilter::scope('scope'),
                AllowedFilter::callback('callback', fn () => null),
                AllowedFilter::trashed(),
                AllowedFilter::operator('operator', null),
                AllowedFilter::custom('custom', new FiltersExact),
                AllowedFilter::groupOr('or', []),
                AllowedFilter::groupAnd('and', []),
                QueryBuilderFilterName::FromEnum->value,
                /**
                 * Created after this day.
                 *
                 * @example 2026-01-31
                 *
                 * @format date
                 */
                AllowedFilter::callback('since', fn () => null),
            ])
            ->get();
    }
}

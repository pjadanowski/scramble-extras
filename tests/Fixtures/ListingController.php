<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\Enums\SortDirection;
use Spatie\QueryBuilder\QueryBuilder;

class ListingController
{
    private const FILTERS = ['name', 'city'];

    public function constants()
    {
        return QueryBuilder::for(User::class)
            ->allowedFilters(...self::FILTERS)
            ->allowedSorts(ListOptions::SORTS)
            ->allowedFields(ListOptions::EMAIL)
            ->get();
    }

    public function spread()
    {
        $common = ['name', AllowedFilter::exact(ListOptions::EMAIL)];

        return QueryBuilder::for(User::class)
            ->allowedFilters([...$common, 'city'])
            ->allowedSorts(array_merge(['id'], ListOptions::SORTS))
            ->get();
    }

    public function trashed()
    {
        return QueryBuilder::for(User::class)
            ->allowedFilters(AllowedFilter::trashed(), AllowedFilter::exact('state', internalName: 'status'))
            ->get();
    }

    public function branches(bool $admin)
    {
        $query = QueryBuilder::for(User::class);

        if ($admin) {
            return $query->allowedFilters('name', 'email')->allowedSorts('name', '-id')->get();
        }

        return $query->allowedFilters('name')->allowedSorts('name')->get();
    }

    public function defaultSorts()
    {
        return QueryBuilder::for(User::class)
            ->allowedSorts('name', 'id')
            ->defaultSorts('-name', AllowedSort::field('id'))
            ->get();
    }

    public function appended()
    {
        $filters = ['name'];
        $filters[] = 'city';
        $filters = [...$filters, 'email'];

        return QueryBuilder::for(User::class)
            ->allowedFilters($filters)
            ->allowedSorts('name')
            ->defaultSort(AllowedSort::field('name')->defaultDirection(SortDirection::DESCENDING))
            ->get();
    }

    public function jsonPaginated()
    {
        return QueryBuilder::for(User::class)
            ->allowedFilters('name')
            ->allowedSorts('name')
            ->allowedIncludes('posts')
            ->allowedFields('id', 'posts.title')
            ->jsonPaginate();
    }

    public function firstClassCallable()
    {
        $apply = QueryBuilder::for(User::class)->allowedFilters(...);

        return $apply('name')->get();
    }
}

<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Dedoc\Scramble\Attributes\Response;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\PaginatedDataCollection;
use Spatie\QueryBuilder\QueryBuilder;

class ResponsesController
{
    public function data(): PlainData
    {
        return PlainData::from([]);
    }

    public function accepted(): AcceptedData
    {
        return AcceptedData::from([]);
    }

    public function collection()
    {
        return PlainData::collect([], DataCollection::class);
    }

    public function paginatedCollection()
    {
        return PlainData::collect([], PaginatedDataCollection::class);
    }

    public function explicitStatus(Request $request)
    {
        return PlainData::from([])->toResponse($request)->setStatusCode(200);
    }

    public function wrapped(): WrappedData
    {
        return WrappedData::from([]);
    }

    public function wrappedInline()
    {
        return PlainData::from([])->wrap('inline');
    }

    public function withoutWrapping()
    {
        return PlainData::from([])->withoutWrapping();
    }

    public function toResponse(Request $request)
    {
        return PlainData::from([])->toResponse($request);
    }

    public function parent(): CollectionParentData
    {
        return CollectionParentData::from([]);
    }

    #[Response(201, 'Created and documented by hand.')]
    public function documentedStatus(): PlainData
    {
        return PlainData::from([]);
    }

    public function queryBuilderPaginate()
    {
        return PlainData::collect(QueryBuilder::for(User::class)->allowedFilters('name')->paginate());
    }

    public function contractPaginator(LengthAwarePaginator $users)
    {
        return PlainData::collect($users);
    }

    public function paginate()
    {
        return PlainData::collect(User::query()->paginate());
    }

    public function simplePaginate()
    {
        return PlainData::collect(User::query()->simplePaginate());
    }

    public function cursorPaginate()
    {
        return PlainData::collect(User::query()->cursorPaginate());
    }

    public function plainList()
    {
        return PlainData::collect(User::query()->get());
    }

    public function search(NestedSearchData $query): PlainData
    {
        return PlainData::from([]);
    }
}

<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;

class PartialsParametersTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        foreach (['show', 'collection', 'toResponse', 'accepted', 'json', 'everything', 'closed'] as $action) {
            $router->get("api/{$action}", [PartialsController::class, $action]);
        }
    }

    public function test_only_what_the_class_allows_is_documented(): void
    {
        $this->assertSame([
            'include' => ['label_name', 'artist', 'artist.songs'],
            'only' => ['title'],
        ], $this->partials('show'));
    }

    public function test_the_documented_values_work(): void
    {
        $this->getJson('api/show')->assertExactJson(['title' => 'T']);
        $this->getJson('api/show?include=label_name')->assertExactJson(['title' => 'T', 'label_name' => 'L']);
        $this->getJson('api/show?include=artist.songs')->assertExactJson(['title' => 'T', 'artist' => ['name' => 'A', 'songs' => ['S']]]);
        // Not listed: the class doesn't allow it.
        $this->getJson('api/show?include=secret')->assertExactJson(['title' => 'T']);
    }

    public function test_collections_and_explicit_responses(): void
    {
        $expected = $this->partials('show');

        $this->assertSame($expected, $this->partials('collection'));
        $this->assertSame($expected, $this->partials('toResponse'));
        $this->assertSame($expected, $this->partials('accepted'));
    }

    public function test_routes_that_do_not_read_them_have_none(): void
    {
        $this->assertSame([], $this->partials('json'));
        $this->assertSame([], $this->partials('closed'));
        $this->getJson('api/json?include=label_name')->assertExactJson(['title' => 'T']);
    }

    public function test_when_everything_is_allowed(): void
    {
        $this->assertSame([
            'include' => ['lazy'],
            'except' => ['id', 'lazy', 'child'],
        ], $this->partials('everything'));
    }

    /**
     * @return array<string, list<string>>
     */
    private function partials(string $path): array
    {
        $partials = [];

        foreach ($this->openApi()['paths']["/{$path}"]['get']['parameters'] ?? [] as $parameter) {
            preg_match_all('/`([^`,]+)`/', explode('Allowed:', $parameter['description'])[1], $matches);
            $partials[$parameter['name']] = $matches[1];
        }

        return $partials;
    }
}

class PartialsArtistData extends Data
{
    public function __construct(public string $name, public Lazy|array $songs) {}

    public static function allowedRequestIncludes(): ?array
    {
        return ['songs'];
    }
}

class PartialsAlbumData extends Data
{
    public function __construct(
        public string $title,
        #[MapOutputName('label_name')]
        public Lazy|string $label,
        public Lazy|PartialsArtistData $artist,
        public Lazy|string $secret,
    ) {}

    public static function allowedRequestIncludes(): ?array
    {
        return ['label', 'artist', 'missing'];
    }

    public static function allowedRequestOnly(): ?array
    {
        return ['title'];
    }

    public static function example(): self
    {
        return new self(
            'T',
            Lazy::create(fn () => 'L'),
            Lazy::create(fn () => new PartialsArtistData('A', Lazy::create(fn () => ['S']))),
            Lazy::create(fn () => 'hidden'),
        );
    }
}

class PartialsEverythingData extends Data
{
    public function __construct(
        public int $id,
        public Lazy|string $lazy,
        public ?PartialsEverythingData $child,
    ) {}

    public static function allowedRequestIncludes(): ?array
    {
        return null;
    }

    public static function allowedRequestExcept(): ?array
    {
        return ['*'];
    }
}

class PartialsClosedData extends Data
{
    public function __construct(public Lazy|string $lazy) {}
}

class PartialsController
{
    public function show(): PartialsAlbumData
    {
        return PartialsAlbumData::example();
    }

    /** @return DataCollection<int, PartialsAlbumData> */
    public function collection(): DataCollection {}

    public function toResponse()
    {
        return PartialsAlbumData::from([])->toResponse(request());
    }

    public function accepted()
    {
        return PartialsAlbumData::from([])->wrap('album')->toResponse(request())->setStatusCode(202);
    }

    public function json()
    {
        return response()->json(PartialsAlbumData::example());
    }

    public function everything(): PartialsEverythingData {}

    public function closed(): PartialsClosedData {}
}

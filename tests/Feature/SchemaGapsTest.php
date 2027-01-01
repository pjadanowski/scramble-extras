<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\FromRouteParameter;
use Spatie\LaravelData\Attributes\Validation as V;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Dto;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class SchemaGapsTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('api/album', [GapsController::class, 'album']);
        $router->get('api/factory', [GapsController::class, 'factory']);
        $router->get('api/factory-list', [GapsController::class, 'factoryList']);
        $router->get('api/injected-query', [GapsController::class, 'injectedQuery']);
        $router->get('api/filter-defaults', [GapsController::class, 'filterDefaults']);
        $router->post('api/rules', [GapsController::class, 'rules']);
        $router->post('api/dto', [GapsController::class, 'dto']);
        $router->put('api/owners/{owner}', [GapsController::class, 'owner']);
        $router->post('api/owners', [GapsController::class, 'owner']);
        $router->put('api/nested/{owner}', [GapsController::class, 'nestedOwner']);
    }

    public function test_lazy_and_optional_in_a_phpdoc_union_are_not_types(): void
    {
        $properties = $this->openApi()['components']['schemas']['GapsAlbumData']['properties'];
        $songs = ['$ref' => '#/components/schemas/GapsSongData'];

        $this->assertSame(['type' => 'array', 'items' => $songs], $properties['lazySongs']);
        $this->assertSame(['type' => ['array', 'null'], 'items' => $songs], $properties['optionalSongs']);
    }

    public function test_descriptions_come_from_var_and_param_tags(): void
    {
        $properties = $this->openApi()['components']['schemas']['GapsAlbumData']['properties'];

        $this->assertSame('From the param tag', $properties['fromParam']['description']);
        $this->assertSame('From the var tag', $properties['fromVar']['description']);
        $this->assertSame('Own text.', $properties['ownText']['description']);
    }

    public function test_a_data_factory_returns_the_data(): void
    {
        $paths = $this->openApi()['paths'];
        $schema = fn (string $path) => $paths[$path]['get']['responses'][200]['content']['application/json']['schema'];

        $this->assertSame(['$ref' => '#/components/schemas/GapsSongData'], $schema('/factory'));
        $this->assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/GapsSongData']], $schema('/factory-list'));
    }

    public function test_an_injected_query_builder_subclass_is_followed(): void
    {
        $names = array_column($this->openApi()['paths']['/injected-query']['get']['parameters'], 'name');

        $this->assertSame(['filter[name]', 'sort'], $names);
    }

    public function test_filter_defaults_are_documented(): void
    {
        $parameters = array_column($this->openApi()['paths']['/filter-defaults']['get']['parameters'], null, 'name');

        $this->assertSame('x', $parameters['filter[text]']['schema']['default']);
        $this->assertSame('5', $parameters['filter[number]']['schema']['default']);
        $this->assertSame('true', $parameters['filter[flag]']['schema']['default']);
        $this->assertSame('a', $parameters['filter[enum]']['schema']['default']);
        $this->assertArrayNotHasKey('default', $parameters['filter[none]']['schema']);
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('ruleSchemas')]
    public function test_rules(string $property, array $expected): void
    {
        $actual = $this->body('/rules', 'post')['properties'][$property];
        ksort($expected);
        ksort($actual);

        // As JSON: an empty schema is an object.
        $this->assertSame(json_encode($expected), json_encode($actual));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function ruleSchemas(): iterable
    {
        $string = ['type' => 'string'];

        yield 'in on an array' => ['tags', ['type' => 'array', 'minItems' => 1, 'items' => $string + ['enum' => ['a', 'b']]]];
        yield 'numbers in a string' => ['level', $string + ['enum' => ['1', '2']]];
        yield 'escaped literals' => ['code', $string + ['pattern' => '^(ORD-|#x|a\\.b)']];
        yield 'needless regex escapes' => ['postcode', $string + ['pattern' => '^\\d{2}-[\\d\\-@]+$']];
        yield 'two patterns' => ['twoPatterns', $string + ['pattern' => '^[\\p{L}\\p{M}]+$', 'description' => 'Must also match pattern `^(a)`.']];
        yield 'password' => ['password', $string + ['format' => 'password', 'minLength' => 10, 'description' => 'Must contain: numbers.']];
        yield 'default password length' => ['defaultPassword', $string + ['format' => 'password', 'minLength' => 12]];
        yield 'longer than' => ['longer', $string + ['minLength' => 4]];
        yield 'fewer than' => ['fewer', ['type' => 'array', 'minItems' => 1, 'items' => (object) [], 'maxItems' => 2]];
    }

    public function test_present_is_required(): void
    {
        $this->assertContains('present', $this->body('/rules', 'post')['required']);
    }

    public function test_a_dto_argument_documents_422(): void
    {
        $this->assertArrayHasKey(422, $this->openApi()['paths']['/dto']['post']['responses']);
    }

    /**
     * Each documented body is also what laravel-data itself accepts.
     */
    public function test_properties_filled_from_the_route_are_not_asked_for(): void
    {
        $body = $this->body('/owners/{owner}', 'put');
        $this->assertSame(['fallbackId', 'name'], array_keys($body['properties']));
        $this->assertSame(['name'], $body['required']);
        $this->putJson('api/owners/7', ['name' => 'A'])->assertOk()->assertJson(['ownerId' => 7, 'fallbackId' => 7]);
        $this->putJson('api/owners/7', ['name' => 'A', 'ownerId' => 1, 'fallbackId' => 2])->assertOk()->assertJson(['ownerId' => 7, 'fallbackId' => 2]);
    }

    public function test_they_are_asked_for_when_the_route_has_no_such_parameter(): void
    {
        $this->assertSame(['ownerId', 'fallbackId', 'name'], $this->body('/owners', 'post')['required']);
        $this->postJson('api/owners', ['name' => 'A'])->assertJsonValidationErrors(['ownerId', 'fallbackId']);
    }

    public function test_they_are_asked_for_in_nested_data(): void
    {
        $this->assertSame(['ownerId', 'fallbackId', 'name'], $this->body('/nested/{owner}', 'put')['properties']['owner']['required']);
        $this->putJson('api/nested/7', ['owner' => ['name' => 'A']])->assertJsonValidationErrors(['owner.ownerId']);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $path, string $method): array
    {
        return $this->openApi()['paths'][$path][$method]['requestBody']['content']['application/json']['schema'];
    }
}

enum GapsStatus: string
{
    case A = 'a';
}

class GapsUser extends Model {}

class GapsSongData extends Data
{
    public function __construct(public int $id) {}
}

class GapsAlbumData extends Data
{
    /**
     * @param  string  $fromParam  From the param tag
     * @param  string  $ownText  Not used
     */
    public function __construct(
        /** @var Lazy|Collection<int, GapsSongData> */
        public Lazy|Collection $lazySongs,
        /** @var Collection<int, GapsSongData>|Optional|null */
        public Collection|Optional|null $optionalSongs,
        public string $fromParam,
        /** @var string From the var tag */
        public string $fromVar,
        /** Own text. */
        public string $ownText,
    ) {}
}

class GapsRulesData extends Data
{
    public function __construct(
        #[V\In('a', 'b')]
        public array $tags,
        #[V\In(1, 2)]
        public string $level,
        #[V\StartsWith('ORD-', '#x', 'a.b')]
        public string $code,
        #[V\Regex('/^\d{2}\-[\d\-\@]+$/')]
        public string $postcode,
        #[V\Alpha, V\StartsWith('a')]
        public string $twoPatterns,
        #[V\Password(min: 10, numbers: true)]
        public string $password,
        #[V\Password]
        public string $defaultPassword,
        #[V\GreaterThan(3)]
        public string $longer,
        #[V\LessThan(3)]
        public array $fewer,
        #[V\Present]
        public ?string $present,
    ) {}
}

class GapsOwnerData extends Data
{
    public function __construct(
        #[FromRouteParameter('owner')]
        public int $ownerId,
        #[FromRouteParameter('owner', replaceWhenPresentInPayload: false)]
        public int $fallbackId,
        public string $name,
    ) {}
}

class GapsNestedOwnerData extends Data
{
    public function __construct(public GapsOwnerData $owner) {}
}

class GapsDto extends Dto
{
    public function __construct(public int $id) {}
}

class GapsUserQuery extends QueryBuilder
{
    public function __construct(Request $request)
    {
        parent::__construct(GapsUser::query(), $request);

        $this->allowedFilters('name')->allowedSorts('id');
    }
}

class GapsController
{
    public function album(): GapsAlbumData {}

    public function factory()
    {
        return GapsSongData::factory()->withoutMagicalCreation()->from(['id' => 1]);
    }

    public function factoryList()
    {
        return GapsSongData::factory()->collect([['id' => 1]]);
    }

    public function injectedQuery(GapsUserQuery $query)
    {
        return $query->get();
    }

    public function filterDefaults()
    {
        return QueryBuilder::for(GapsUser::class)->allowedFilters([
            AllowedFilter::exact('text')->default('x'),
            AllowedFilter::exact('number')->default(5)->ignore('y'),
            AllowedFilter::exact('flag')->default(true),
            AllowedFilter::exact('enum')->default(GapsStatus::A),
            AllowedFilter::exact('none')->default(now()),
        ])->get();
    }

    public function rules(GapsRulesData $data)
    {
        return response()->noContent();
    }

    public function dto(GapsDto $data)
    {
        return response()->noContent();
    }

    public function owner(GapsOwnerData $data)
    {
        return response()->json($data->toArray());
    }

    public function nestedOwner(GapsNestedOwnerData $data)
    {
        return response()->json($data->toArray());
    }
}

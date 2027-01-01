<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Carbon\CarbonImmutable;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;

class DefaultValuesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/defaults', [DefaultsController::class, 'store']);
        $router->get('api/defaults', [DefaultsController::class, 'index']);
        $router->get('api/response', [DefaultsController::class, 'show']);
    }

    public function test_request_fields_have_their_default(): void
    {
        $body = $this->openApi()['paths']['/defaults']['post']['requestBody']['content']['application/json']['schema']['properties'];

        $defaults = array_map(
            fn (array $schema) => $schema['default'] ?? 'none',
            $body,
        );

        $this->assertSame([
            'nested' => 'none',
            'perPage' => 15,
            'archived' => false,
            'direction' => 'asc',
            'secondDirection' => 'desc',
            'directions' => ['asc', 'desc'],
            'documented' => 'from the tag',
            'body' => 'x',
            'nothing' => 'none',
            'date' => 'none',
            // Left out, it isn't even validated.
            'mandatory' => 3,
        ], array_diff_key($defaults, ['inherited' => 1]));
        $this->assertSame('kept', $defaults['inherited']);
        $this->assertSame(7, $body['nested']['properties']['level']['default']);
    }

    public function test_query_parameters_have_their_default(): void
    {
        $parameters = array_column($this->openApi()['paths']['/defaults']['get']['parameters'], null, 'name');

        $this->assertSame(15, $parameters['perPage']['schema']['default']);
        $this->assertSame(7, $parameters['nested[level]']['schema']['default']);
    }

    public function test_responses_have_no_defaults(): void
    {
        $schema = $this->openApi()['components']['schemas']['DefaultsData'];

        $this->assertStringNotContainsString('"default":15', json_encode($schema));
    }
}

enum DefaultsDirection: string
{
    case Asc = 'asc';
    case Desc = 'desc';
}

class DefaultsNestedData extends Data
{
    public function __construct(public int $level = 7) {}
}

abstract class DefaultsBaseData extends Data
{
    public string $inherited = 'kept';
}

class DefaultsData extends DefaultsBaseData
{
    public function __construct(
        public DefaultsNestedData $nested,
        public int $perPage = 15,
        public bool $archived = false,
        public DefaultsDirection $direction = DefaultsDirection::Asc,
        public DefaultsDirection $secondDirection = DefaultsDirection::Desc,
        /** @var array<int, DefaultsDirection> */
        public array $directions = [DefaultsDirection::Asc, DefaultsDirection::Desc],
        /** @default from the tag */
        public string $documented = 'from the code',
        public ?string $body = 'x',
        public ?string $nothing = null,
        public CarbonImmutable $date = new CarbonImmutable('2020-01-01'),
        #[Required]
        public int $mandatory = 3,
    ) {}
}

class DefaultsController
{
    public function store(DefaultsData $data)
    {
        return response()->noContent();
    }

    public function index(DefaultsData $data)
    {
        return response()->noContent();
    }

    public function show(): DefaultsData {}
}

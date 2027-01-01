<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;
use PawelJadanowski\ScrambleExtras\SchemaCache;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer;

/**
 * Properties with every kind of native type, in a response and in a request.
 */
class NativeTypesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/native', [NativeTypesController::class, 'store']);
        $router->post('api/mixed-rules', [NativeTypesController::class, 'mixedRules']);
    }

    private function input(string $path = '/native'): array
    {
        return $this->openApi()['paths'][$path]['post']['requestBody']['content']['application/json']['schema'];
    }

    #[DataProvider('types')]
    public function test_the_type_is_documented(string $property, array $schema): void
    {
        $output = $this->openApi()['components']['schemas']['NativeTypesData'];

        foreach ([$this->input(), $output] as $side) {
            // An empty schema is an object.
            $actual = (array) $side['properties'][$property];

            // Older Scramble versions write a union as anyOf.
            if (isset($actual['anyOf'])) {
                $actual['type'] = array_column($actual['anyOf'], 'type');
            }

            // Newer ones add null to the values of a nullable type.
            if (isset($actual['enum'])) {
                $actual['enum'] = array_values(array_filter($actual['enum'], fn (mixed $value) => $value !== null));
            }

            $this->assertEqualsCanonicalizing($schema, array_intersect_key($actual, ['type' => 0, 'format' => 0, 'enum' => 0, 'description' => 0]));
        }
    }

    public static function types(): array
    {
        return [
            ['float', ['type' => 'number']],
            ['floatOrBool', ['type' => ['number', 'boolean']]],
            ['textOrList', ['type' => ['array', 'string']]],
            ['iterable', ['type' => 'array']],
            ['object', ['type' => 'object']],
            'anything' => ['mixed', []],
            'no type' => ['untyped', []],
            'anything of a list' => ['mixedIn', ['description' => 'One of them.', 'enum' => ['a', 1]]],
            'an interface says nothing' => ['interface', []],
            ['dateInterface', ['type' => 'string', 'format' => 'date-time']],
            ['carbonInterface', ['type' => ['string', 'null'], 'format' => 'date-time']],
            ['dateImmutable', ['type' => 'string', 'format' => 'date-time']],
            ['formattedDate', ['type' => 'string', 'format' => 'date']],
            ['docDate', ['type' => ['string', 'null'], 'format' => 'date-time']],
        ];
    }

    public function test_dates_are_written_as_documented(): void
    {
        $data = new NativeTypesData;
        $data->dateImmutable = new DateTimeImmutable('2026-01-31 10:00:00 UTC');
        $data->formattedDate = $data->dateImmutable;

        $this->assertSame('2026-01-31T10:00:00+00:00', $data->only('dateImmutable')->toArray()['dateImmutable']);
        $this->assertSame('2026-01-31', $data->only('formattedDate')->toArray()['formattedDate']);
    }

    public function test_only_what_cannot_be_null_is_required_in_a_request(): void
    {
        try {
            $rejected = [];
            NativeTypesData::validate([]);
        } catch (ValidationException $e) {
            $rejected = array_keys($e->errors());
        }

        // Older laravel-data versions don't insist on booleans.
        $this->assertEqualsCanonicalizing(array_diff($rejected, ['floatOrBool']), array_diff($this->input()['required'], ['floatOrBool']));
        $this->assertNotContains('untyped', $rejected);
    }

    public function test_the_cache_keeps_them(): void
    {
        $path = sys_get_temp_dir().'/scramble-extras-native-'.getmypid().'.php';
        $uncached = $this->openApi();

        config(['scramble-extras.cache.enabled' => true, 'scramble-extras.cache.path' => $path]);

        try {
            $this->assertEquals($uncached, $this->openApi());
            app(SchemaCache::class)->flush();
            app()->forgetInstance(SchemaCache::class);
            $this->assertFileExists($path);
            $this->assertEquals($uncached, $this->openApi());
        } finally {
            @unlink($path);
        }
    }

    public function test_rules_give_a_type_to_a_mixed_property(): void
    {
        $this->assertEquals(
            ['type' => ['integer', 'null'], 'minimum' => 3, 'description' => 'How many.', 'default' => 5],
            $this->input('/mixed-rules')['properties']['count'],
        );
    }
}

interface NativeTypesMarker {}

class NativeTypesData extends Data
{
    public float $float;

    public float|bool $floatOrBool;

    public string|array $textOrList;

    public iterable $iterable;

    public object $object;

    public mixed $mixed;

    public $untyped;

    /** One of them. */
    #[In('a', 1)]
    public mixed $mixedIn;

    public NativeTypesMarker $interface;

    public DateTimeInterface $dateInterface;

    public ?CarbonInterface $carbonInterface;

    public DateTimeImmutable $dateImmutable;

    #[WithCast(DateTimeInterfaceCast::class, format: 'Y-m-d'), WithTransformer(DateTimeInterfaceTransformer::class, format: 'Y-m-d')]
    public DateTimeImmutable $formattedDate;

    /** @var DateTimeImmutable|null */
    public $docDate;
}

class MixedRulesData extends Data
{
    public function __construct(
        /** How many. */
        public mixed $count = 5,
    ) {}

    public static function rules(): array
    {
        return ['count' => ['nullable', 'integer', 'min:3']];
    }
}

class NativeTypesController
{
    public function store(NativeTypesData $data): NativeTypesData
    {
        return $data;
    }

    public function mixedRules(MixedRulesData $data): void {}
}

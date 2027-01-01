<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Dedoc\Scramble\Attributes\Response;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\Validation as V;
use Spatie\LaravelData\Data;

/**
 * Values that rules and PHPDoc tags can hold, and statuses a route declares.
 */
class RuleValuesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/values', [RuleValuesController::class, 'store']);
        $router->post('api/declared', [RuleValuesController::class, 'declared']);
    }

    private function properties(): array
    {
        return $this->openApi()['paths']['/values']['post']['requestBody']['content']['application/json']['schema']['properties'];
    }

    #[DataProvider('schemas')]
    public function test_values_are_documented(string $property, array $schema): void
    {
        $actual = $this->properties()[$property];

        // Older Scramble versions write a single one as `example`.
        if (array_key_exists('example', $actual)) {
            $actual['examples'] = [$actual['example']];
            unset($actual['example']);
        }

        $this->assertEquals($schema, $actual);
    }

    public static function schemas(): array
    {
        return [
            'backed enum cases' => ['backed', ['type' => 'string', 'enum' => ['a']]],
            'a case in a note' => ['requiredIf', ['type' => ['string', 'null'], 'description' => 'Required when backed = a.']],
            'a boolean in a note' => ['requiredIfTrue', ['type' => ['string', 'null'], 'description' => 'Required when flag = true.']],
            'both exclusive bounds' => ['between', ['type' => 'integer', 'exclusiveMinimum' => 1, 'exclusiveMaximum' => 9, 'multipleOf' => 2]],
            'a number rule on a float' => ['ruled', ['type' => 'number', 'minimum' => 0.5]],
            'two patterns' => ['patterns', ['type' => 'string', 'pattern' => '^(a)', 'description' => 'Must also match pattern `(b)$`.']],
            'several examples' => ['examples', ['type' => 'integer', 'examples' => [1, 2]]],
            'a boolean example' => ['flag', ['type' => 'boolean', 'examples' => [true]]],
        ];
    }

    public function test_a_declared_status_is_kept(): void
    {
        if (! class_exists(Response::class)) {
            $this->markTestSkipped('This Scramble version has no #[Response].');
        }

        $responses = $this->openApi()['paths']['/declared']['post']['responses'];

        $this->assertArrayHasKey(200, $responses);
        $this->assertArrayNotHasKey(201, $responses);
    }
}

enum RuleValuesEnum: string
{
    case A = 'a';
}

class RuleValuesData extends Data
{
    #[V\In([RuleValuesEnum::A])]
    public string $backed;

    #[V\RequiredIf('backed', RuleValuesEnum::A)]
    public ?string $requiredIf;

    #[V\RequiredIf('flag', true)]
    public ?string $requiredIfTrue;

    #[V\GreaterThan(1), V\LessThan(9), V\MultipleOf(2)]
    public int $between;

    #[V\Rule('min:0.5')]
    public float $ruled;

    #[V\StartsWith('a'), V\EndsWith('b')]
    public string $patterns;

    /**
     * @example 1
     * @example 2
     */
    public int $examples;

    /** @example TRUE */
    public bool $flag;
}

class RuleValuesController
{
    public function store(RuleValuesData $data): void {}

    #[Response(200, 'Found instead of created.')]
    public function declared(): RuleValuesData
    {
        return RuleValuesData::from([]);
    }
}

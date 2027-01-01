<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Illuminate\Validation\ValidationException;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\MergeValidationRules;
use Spatie\LaravelData\Attributes\Validation\Email;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\WithoutValidation;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Resolvers\DataValidationRulesResolver;

/**
 * rules() replaces what laravel-data infers from a property, and nested Data
 * bring their own. Every expectation is checked against its validation.
 */
class ClassRulesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/replaced', [ClassRulesController::class, 'replaced']);
        $router->post('api/merged', [ClassRulesController::class, 'merged']);
        $router->post('api/confirmed', [ClassRulesController::class, 'confirmed']);
        $router->post('api/failing', [ClassRulesController::class, 'failing']);
        $router->post('api/outer', [ClassRulesController::class, 'outer']);
    }

    private function schema(string $path): array
    {
        return $this->openApi()['paths'][$path]['post']['requestBody']['content']['application/json']['schema'];
    }

    public static function payloads(): array
    {
        $replaced = ['name' => 'ab', 'default' => 'x', 'note' => 'x'];

        return [
            'rules() replace the attributes' => [ReplacedRulesData::class, $replaced, true],
            'attributes of other properties count' => [ReplacedRulesData::class, ['kept' => 'abcd'] + $replaced, false],
            'rules() apply despite a default' => [ReplacedRulesData::class, array_diff_key($replaced, ['default' => 0]), false],
            'required rejects null' => [ReplacedRulesData::class, ['note' => null] + $replaced, false],
            'an unvalidated property' => [ReplacedRulesData::class, ['free' => 'ab'] + $replaced, true],
            'merged rules keep the attributes' => [MergedRulesData::class, ['name' => 'ab'], false],
            'confirmed by default field' => [ConfirmedRulesData::class, ['password' => 'x', 'inner' => ['pin' => 'x', 'pin_confirmation' => 'x']], false],
            'confirmed nested' => [ConfirmedRulesData::class, ['password' => 'x', 'password_confirmation' => 'x', 'inner' => ['pin' => 'x']], false],
            'confirmed by another field' => [ConfirmedRulesData::class, ['password' => 'x', 'password_confirmation' => 'x', 'inner' => ['pin' => 'x', 'pin_confirmation' => 'x'], 'code' => 'x'], false],
            'all confirmed' => [ConfirmedRulesData::class, ['password' => 'x', 'password_confirmation' => 'x', 'inner' => ['pin' => 'x', 'pin_confirmation' => 'x'], 'code' => 'x', 'code_again' => 'x'], true],
            'nested rules' => [OuterRulesData::class, ['inner' => ['code' => 'abcd'], 'many' => []], false],
            'rules of nested items' => [OuterRulesData::class, ['inner' => ['code' => 'a'], 'many' => [['code' => 'abcd']]], false],
        ];
    }

    #[DataProvider('payloads')]
    public function test_laravel_data_validates_like_this(string $class, array $payload, bool $valid): void
    {
        // Older versions don't apply rules() to a property left out with a default.
        if ($this->dataName() === 'rules() apply despite a default' && ! method_exists(DataValidationRulesResolver::class, 'applyOverwrittenRules')) {
            $this->markTestSkipped('This laravel-data version skips rules() of a missing property with a default.');
        }

        try {
            $class::validate($payload);
            $this->assertTrue($valid);
        } catch (ValidationException) {
            $this->assertFalse($valid);
        }
    }

    public function test_rules_replace_the_attributes_of_their_properties(): void
    {
        $schema = $this->schema('/replaced');

        $this->assertEquals(['type' => 'string', 'maxLength' => 9], $schema['properties']['name']);
        $this->assertEquals(3, $schema['properties']['kept']['maxLength']);
        $this->assertSame(['name', 'default', 'note'], $schema['required']);
        $this->assertSame('string', $schema['properties']['note']['type']);
        $this->assertArrayNotHasKey('default', $schema['properties']['default']);
    }

    public function test_an_unvalidated_property_has_no_constraints(): void
    {
        $this->assertArrayNotHasKey('minLength', $this->schema('/replaced')['properties']['free']);
    }

    public function test_merged_rules_keep_the_attributes(): void
    {
        $this->assertEquals(['type' => 'string', 'minLength' => 5, 'maxLength' => 9], $this->schema('/merged')['properties']['name']);
    }

    public function test_confirmations_asked_for_in_rules_are_documented(): void
    {
        $schema = $this->schema('/confirmed');

        $this->assertSame(['password', 'inner', 'password_confirmation'], $schema['required']);
        $this->assertSame('Must equal field password.', $schema['properties']['password_confirmation']['description']);
        $this->assertSame('Must equal field code.', $schema['properties']['code_again']['description']);
        $this->assertSame(['type' => 'string', 'description' => 'Must equal field pin.'], $schema['properties']['inner']['properties']['pin_confirmation']);
        $this->assertSame(['pin', 'pin_confirmation'], $schema['properties']['inner']['required']);
    }

    public function test_rules_that_need_a_request_are_left_out(): void
    {
        $this->assertSame(['name' => ['type' => 'string', 'minLength' => 5]], $this->schema('/failing')['properties']);
    }

    public function test_nested_data_bring_their_own_rules(): void
    {
        $properties = $this->schema('/outer')['properties'];

        $this->assertEquals(3, $properties['inner']['properties']['code']['maxLength']);
        $this->assertEquals(3, $properties['many']['items']['properties']['code']['maxLength']);
    }
}

class ReplacedRulesData extends Data
{
    public function __construct(
        #[Email, Min(5)]
        public string $name,
        public string $default = 'q',
        public ?string $note = null,
        #[Max(3)]
        public ?string $kept = null,
        #[WithoutValidation, Min(5)]
        public ?string $free = null,
    ) {}

    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:9'],
            'default' => 'required|string',
            'note' => ['required', 'string'],
        ];
    }
}

#[MergeValidationRules]
class MergedRulesData extends Data
{
    public function __construct(
        #[Min(5)]
        public string $name,
    ) {}

    public static function rules(): array
    {
        return ['name' => ['max:9']];
    }
}

class InnerRulesData extends Data
{
    public function __construct(public string $code) {}

    public static function rules(): array
    {
        return ['code' => ['required', 'string', 'max:3']];
    }
}

class OuterRulesData extends Data
{
    public function __construct(
        public InnerRulesData $inner,
        #[DataCollectionOf(InnerRulesData::class)]
        public array $many,
    ) {}
}

class PinData extends Data
{
    public function __construct(public string $pin) {}
}

class ConfirmedRulesData extends Data
{
    public function __construct(
        public string $password,
        public PinData $inner,
        public ?string $code = null,
    ) {}

    public static function rules(): array
    {
        return [
            'password' => ['required', 'confirmed'],
            'inner.pin' => ['required', 'confirmed'],
            'code' => ['nullable', 'confirmed:code_again'],
        ];
    }
}

class FailingRulesData extends Data
{
    public function __construct(
        #[Min(5)]
        public string $name,
    ) {}

    public static function rules(): array
    {
        throw new \RuntimeException('No user.');
    }
}

class ClassRulesController
{
    public function confirmed(ConfirmedRulesData $data): void {}

    public function failing(FailingRulesData $data): void {}

    public function replaced(ReplacedRulesData $data): void {}

    public function merged(MergedRulesData $data): void {}

    public function outer(OuterRulesData $data): void {}
}

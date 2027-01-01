<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\Validation\Confirmed;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Rule;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Data;

/**
 * What the request schema says is compared with what laravel-data accepts.
 */
class RequestMatchesValidationTest extends TestCase
{
    private const VALID = ['notNull' => 'x', 'pass' => 'a', 'pass_confirmation' => 'a'];

    protected function defineRoutes($router): void
    {
        $router->post('api/validated', [ValidatedController::class, 'store']);
        $router->post('api/ruled', [ValidatedController::class, 'ruled']);
    }

    private function schema(string $path = '/validated'): array
    {
        return $this->openApi()['paths'][$path]['post']['requestBody']['content']['application/json']['schema'];
    }

    private function accepts(array $payload): bool
    {
        try {
            ValidatedData::validate($payload);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function test_only_what_has_to_be_sent_is_required(): void
    {
        $this->assertTrue($this->accepts(self::VALID));
        $this->assertEqualsCanonicalizing(array_keys(self::VALID), $this->schema()['required']);
    }

    #[DataProvider('requiredFields')]
    public function test_a_required_field_cannot_be_left_out(string $field): void
    {
        $this->assertFalse($this->accepts(array_diff_key(self::VALID, [$field => true])));
    }

    public static function requiredFields(): array
    {
        return [['notNull'], ['pass'], ['pass_confirmation']];
    }

    public function test_a_required_field_cannot_be_null(): void
    {
        $this->assertFalse($this->accepts(['notNull' => null] + self::VALID));
        $this->assertSame('string', $this->schema()['properties']['notNull']['type']);
        $this->assertSame(['string', 'null'], $this->openApi()['components']['schemas']['ValidatedData']['properties']['notNull']['type']);
    }

    public function test_a_confirmed_field_has_its_confirmation(): void
    {
        $confirmation = $this->schema()['properties']['pass_confirmation'];

        $this->assertSame('string', $confirmation['type']);
        $this->assertSame(8, $confirmation['maxLength']);
        $this->assertSame('Must equal field pass.', $confirmation['description']);
        $this->assertArrayHasKey('pin_repeat', $this->schema()['properties']);
        $this->assertArrayNotHasKey('pass_confirmation', $this->openApi()['components']['schemas']['ValidatedData']['properties']);
    }

    public function test_a_date_rule_keeps_the_format_of_the_cast(): void
    {
        foreach (['/validated', '/ruled'] as $path) {
            $date = $this->schema($path)['properties']['date'];

            $this->assertArrayNotHasKey('format', $date);
            $this->assertSame('Date format: `d.m.Y` (PHP date format).', $date['description']);
        }
    }

    public function test_the_size_of_a_map_is_described(): void
    {
        $this->assertSame('Minimum number of entries: 2.', $this->schema()['properties']['map']['description']);
    }
}

class ValidatedData extends Data
{
    public function __construct(
        #[Required]
        public ?string $notNull,
        #[MapInputName('pass'), Confirmed, Max(8)]
        public string $password,
        #[Required]
        public string $requiredWithDefault = 'x',
        #[Present]
        public string $presentWithDefault = 'x',
        #[Rule('confirmed:pin_repeat')]
        public ?string $pin = null,
        #[Rule('date'), WithCast(DateTimeInterfaceCast::class, format: 'd.m.Y')]
        public ?Carbon $date = null,
        /** @var array<string, int> */
        #[Min(2)]
        public array $map = [],
    ) {}
}

class RuledDateData extends Data
{
    public function __construct(
        #[WithCast(DateTimeInterfaceCast::class, format: 'd.m.Y')]
        public ?Carbon $date = null,
    ) {}

    public static function rules(): array
    {
        return ['date' => ['nullable', 'date']];
    }
}

class ValidatedController
{
    public function store(ValidatedData $data): ValidatedData
    {
        return $data;
    }

    public function ruled(RuledDateData $data): void {}
}

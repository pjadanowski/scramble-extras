<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Carbon\Carbon;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\AddressData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\StatusEnum;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Data;

class NestedNamesAndTypesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/nested', [NestedNamesController::class, 'store']);
        $router->get('api/nested', [NestedNamesController::class, 'index']);
    }

    private function requestBody(): array
    {
        return $this->openApi()['paths']['/nested']['post']['requestBody']['content']['application/json']['schema'];
    }

    private function outputSchema(): array
    {
        return $this->openApi()['components']['schemas']['NestedNamesData'];
    }

    public function test_a_dotted_input_name_is_a_nested_value(): void
    {
        $body = $this->requestBody();

        $this->assertArrayNotHasKey('customer.name', $body['properties']);
        $this->assertSame('string', $body['properties']['customer']['properties']['name']['type']);
        $this->assertSame(['integer', 'null'], $body['properties']['customer']['properties']['company']['properties']['id']['type']);
        $this->assertSame(['name'], $body['properties']['customer']['required']);
        $this->assertContains('customer', $body['required']);
        // Nothing in it is required.
        $this->assertArrayHasKey('meta', $body['properties']);
        $this->assertNotContains('meta', $body['required']);
    }

    public function test_a_dotted_input_name_joins_a_data_property(): void
    {
        $address = $this->requestBody()['properties']['address']['properties'];

        $this->assertArrayHasKey('street', $address);
        $this->assertArrayHasKey('floor', $address);
    }

    public function test_a_dotted_input_name_is_a_bracket_query_parameter(): void
    {
        $names = array_column($this->openApi()['paths']['/nested']['get']['parameters'], 'name');

        $this->assertContains('customer[name]', $names);
        $this->assertContains('customer[company][id]', $names);
    }

    public function test_type_rules_keep_objects_and_enums(): void
    {
        foreach ([$this->requestBody(), $this->outputSchema()] as $schema) {
            $this->assertSame('integer', $schema['properties']['counts']['additionalProperties']['type'] ?? null);
            $this->assertSame('#/components/schemas/StatusEnum', $schema['properties']['status']['$ref'] ?? null);
        }

        $this->assertSame('object', $this->requestBody()['properties']['address']['type']);
        $this->assertSame('#/components/schemas/AddressData', $this->outputSchema()['properties']['address']['$ref'] ?? null);
    }

    public function test_a_date_rule_does_not_replace_the_format_the_cast_reads(): void
    {
        $this->assertSame('date-time', $this->requestBody()['properties']['at']['format']);
        $this->assertSame('date', $this->requestBody()['properties']['day']['format']);
        // Without a cast, the rule is all there is.
        $this->assertSame('date', $this->requestBody()['properties']['text']['format']);
    }

    public function test_class_property_tags_are_read(): void
    {
        $addresses = $this->outputSchema()['properties']['addresses'];

        $this->assertSame('#/components/schemas/AddressData', $addresses['items']['$ref'] ?? null);
        $this->assertSame('Where it goes.', $addresses['description']);
    }

    public function test_a_tag_inside_a_word_is_text(): void
    {
        $mail = $this->requestBody()['properties']['mail'];

        $this->assertArrayNotHasKey('examples', $mail);
        $this->assertArrayNotHasKey('example', $mail);
    }
}

/**
 * @property array<int, AddressData> $addresses Where it goes.
 */
class NestedNamesData extends Data
{
    public function __construct(
        #[MapInputName('customer.name')]
        public string $name,
        #[MapInputName('customer.company.id')]
        public ?int $companyId,
        #[MapInputName('meta.note')]
        public ?string $note,
        #[MapInputName('address.floor')]
        public int $floor,
        #[ArrayType]
        public AddressData $address,
        /** @var array<string, int> */
        #[ArrayType]
        public array $counts,
        #[StringType]
        public StatusEnum $status,
        #[Date]
        public Carbon $at,
        #[Date]
        #[WithCast(DateTimeInterfaceCast::class, format: 'Y-m-d')]
        public Carbon $day,
        #[Date]
        public string $text,
        public array $addresses,
        /** Write to me@example com */
        public string $mail,
    ) {}
}

class NestedNamesController
{
    public function store(NestedNamesData $data): NestedNamesData
    {
        return $data;
    }

    public function index(NestedNamesData $data): void {}
}

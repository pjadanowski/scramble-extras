<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Carbon\CarbonImmutable;
use Dedoc\Scramble\Support\Generator\Types\Type;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\VirtualPropertyController;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use Spatie\LaravelData\Attributes\Validation\Digits;
use Spatie\LaravelData\Attributes\Validation\MaxDigits;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\MinDigits;
use Spatie\LaravelData\Attributes\Validation\Rule;
use Spatie\LaravelData\Attributes\WithCastAndTransformer;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Transformation\TransformationContext;
use Spatie\LaravelData\Transformers\Transformer;

class RuleAttributesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/rules', [RuleAttributesController::class, 'store']);
        $router->get('api/rules', [RuleAttributesController::class, 'index']);
    }

    private function body(): array
    {
        return $this->openApi()['paths']['/rules']['post']['requestBody']['content']['application/json']['schema'];
    }

    public function test_plain_rules_are_documented(): void
    {
        $body = $this->body();
        $properties = $body['properties'];

        $this->assertEquals(['type' => 'string', 'minLength' => 3, 'maxLength' => 9], $properties['piped']);
        // The property's type decides what min means.
        $this->assertEquals(['type' => 'integer', 'minimum' => 18], $properties['age']);
        $this->assertEquals(5, $properties['nestedRule']['minLength']);
        $this->assertSame('email', $properties['email']['format']);

        $this->assertContains('email', $body['required']);
        $this->assertContains('piped', $body['required']);
        $this->assertNotContains('maybe', $body['required']);
    }

    public function test_digit_counts_beyond_an_integer_do_not_break_the_body(): void
    {
        $properties = $this->body()['properties'];

        $this->assertSame(['type' => 'integer'], $properties['huge']);
        $this->assertSame(['type' => 'integer', 'minimum' => 100], $properties['halfHuge']);
    }

    public function test_deprecated_properties_are_marked(): void
    {
        $this->assertSame('Old name. Deprecated: use piped', $this->body()['properties']['old']['description']);

        if (! method_exists(Type::class, 'deprecated')) {
            $this->markTestSkipped('This Scramble version has no deprecated schemas.');
        }

        $this->assertTrue($this->body()['properties']['old']['deprecated']);
        $this->assertArrayNotHasKey('deprecated', $this->body()['properties']['piped']);

        $parameters = array_column($this->openApi()['paths']['/rules']['get']['parameters'], null, 'name');
        $this->assertTrue($parameters['old']['deprecated']);
        $this->assertArrayNotHasKey('deprecated', $parameters['piped']);
    }

    public function test_a_custom_cast_and_transformer_has_an_unknown_date_format(): void
    {
        config(['data.date_format' => 'd.m.Y']);

        $this->assertStringNotContainsString('d.m.Y', json_encode($this->body()['properties']['date']));
    }

    #[RequiresPhp('>= 8.4.0')]
    public function test_virtual_properties_are_not_part_of_the_request(): void
    {
        $this->app['router']->post('api/virtual', [VirtualPropertyController::class, 'store']);

        $openApi = $this->openApi();

        $this->assertSame(['first'], array_keys($openApi['paths']['/virtual']['post']['requestBody']['content']['application/json']['schema']['properties']));
        $this->assertArrayHasKey('full', $openApi['components']['schemas']['VirtualPropertyData']['properties']);
    }
}

class RuleAttributesDateCast implements Cast, Transformer
{
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): mixed
    {
        return CarbonImmutable::parse($value);
    }

    public function transform(DataProperty $property, mixed $value, TransformationContext $context): mixed
    {
        return (string) $value;
    }
}

class RuleAttributesData extends Data
{
    public function __construct(
        #[Rule('min:3|max:9')]
        public string $piped,
        #[Rule(['min:18'])]
        public int $age,
        #[Rule(new Min(5))]
        public string $nestedRule,
        #[Rule('required', 'email')]
        public ?string $email,
        #[Rule('sometimes')]
        public string $maybe,
        #[Digits(26)]
        public int $huge,
        #[MinDigits(3), MaxDigits(19)]
        public int $halfHuge,
        /**
         * Old name.
         *
         * @deprecated use piped
         */
        public string $old,
        #[WithCastAndTransformer(RuleAttributesDateCast::class)]
        public CarbonImmutable $date,
    ) {}
}

class RuleAttributesController
{
    public function store(RuleAttributesData $data): array
    {
        return [];
    }

    public function index(RuleAttributesData $data): array
    {
        return [];
    }
}

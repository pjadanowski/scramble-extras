<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Unit;

use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use PawelJadanowski\ScrambleExtras\AttributeAnalysis;
use PawelJadanowski\ScrambleExtras\PhpDocValues;
use PawelJadanowski\ScrambleExtras\SchemaAttributeApplier;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\AttributeArgumentsData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Validation\Enum;

/**
 * Attributes are read from their raw arguments, so named arguments, field
 * references and the order of the attributes must not change the outcome.
 */
class AttributeArgumentsTest extends TestCase
{
    private function analyze(string $property, OpenApiType $base): AttributeAnalysis
    {
        return (new SchemaAttributeApplier)->analyze(new ReflectionProperty(AttributeArgumentsData::class, $property), $base);
    }

    #[Test]
    public function named_arguments_are_read(): void
    {
        $bounds = $this->analyze('namedBounds', new StringType)->type->toArray();
        $this->assertSame([3, 9], [$bounds['minLength'] ?? null, $bounds['maxLength'] ?? null]);

        $outOfOrder = $this->analyze('namedOutOfOrder', new StringType)->type->toArray();
        $this->assertSame([2, 8], [$outOfOrder['minLength'] ?? null, $outOfOrder['maxLength'] ?? null]);

        $this->assertSame('^[a-z]+$', $this->analyze('namedRegex', new StringType)->type->toArray()['pattern'] ?? null);
        $this->assertSame(['active', 'inactive', 'pending'], $this->analyze('namedEnum', new StringType)->type->enum);
    }

    #[Test]
    public function enum_only_and_except_narrow_the_values(): void
    {
        $parameters = array_map(
            fn (ReflectionParameter $parameter) => $parameter->getName(),
            (new ReflectionMethod(Enum::class, '__construct'))->getParameters(),
        );
        if (! in_array('only', $parameters, true)) {
            $this->markTestSkipped('This laravel-data version has no only/except on #[Enum].');
        }

        $this->assertSame(['active'], $this->analyze('enumOnly', new StringType)->type->enum);
        $this->assertSame(['inactive', 'pending'], $this->analyze('enumExcept', new StringType)->type->enum);
    }

    #[Test]
    public function a_type_attribute_after_the_bounds_keeps_them(): void
    {
        $schema = $this->analyze('boundsBeforeType', new IntegerType)->type->toArray();

        $this->assertSame('integer', $schema['type']);
        $this->assertSame(0, $schema['exclusiveMinimum'] ?? null);
        $this->assertSame(10, $schema['maximum'] ?? null);
    }

    #[Test]
    #[DataProvider('fieldReferences')]
    public function fields_are_named_in_notes(string $property, OpenApiType $base, string $note): void
    {
        $this->assertSame([$note], $this->analyze($property, $base)->notes);
    }

    /**
     * @return iterable<string, array{string, OpenApiType, string}>
     */
    public static function fieldReferences(): iterable
    {
        yield 'reference in a list' => ['requiredWithReference', new StringType, 'Required with: email, phone.'];
        yield 'reference' => ['sameReference', new StringType, 'Must equal field password.'];
        yield 'greater than a field' => ['greaterThanField', new IntegerType, 'Must be greater than field start.'];
        yield 'at most a field' => ['lessThanField', new IntegerType, 'Must be less than or equal to field limit.'];
    }

    #[Test]
    public function phpdoc_values_keep_their_characters_and_type(): void
    {
        $cron = $this->withPhpDocValues('exampleWithStars', new StringType);
        $this->assertSame('* /5 * * * *', $cron->example);
        $this->assertSame('a*b', $cron->default);

        $this->assertSame('true', $this->withPhpDocValues('exampleBooleanLookingString', new StringType)->example);
        $this->assertSame(['a', 'b'], $this->withPhpDocValues('exampleList', new ArrayType)->example);
    }

    private function withPhpDocValues(string $property, OpenApiType $type): OpenApiType
    {
        (new PhpDocValues)->apply(new ReflectionProperty(AttributeArgumentsData::class, $property), $type);

        return $type;
    }
}

<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Unit;

use Dedoc\Scramble\Support\Generator\Types\StringType;
use PawelJadanowski\ScrambleExtras\AnyType;
use PawelJadanowski\ScrambleExtras\CachedSchemaType;
use PawelJadanowski\ScrambleExtras\ConstrainedNumberType;
use PawelJadanowski\ScrambleExtras\PatternedStringType;
use Dedoc\Scramble\Support\Generator\Types\NumberType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SupportTypesTest extends TestCase
{
    #[Test]
    public function constrained_number_type_serializes_exclusive_bounds(): void
    {
        $type = (new ConstrainedNumberType('integer'))
            ->setExclusiveMin(0)
            ->setExclusiveMax(100)
            ->setMultipleOf(5);

        $array = $type->toArray();

        $this->assertSame('integer', $array['type']);
        $this->assertSame(0, $array['exclusiveMinimum']);
        $this->assertSame(100, $array['exclusiveMaximum']);
        $this->assertSame(5, $array['multipleOf']);
    }

    #[Test]
    public function constrained_number_type_omits_null_bounds(): void
    {
        $array = (new ConstrainedNumberType('number'))->toArray();

        $this->assertArrayNotHasKey('exclusiveMinimum', $array);
        $this->assertArrayNotHasKey('multipleOf', $array);
    }

    #[Test]
    public function patterned_string_type_renders_pattern(): void
    {
        $array = (new PatternedStringType)->setPattern('^[a-z]+$')->toArray();

        $this->assertSame('^[a-z]+$', $array['pattern']);
    }

    #[Test]
    public function patterned_string_type_without_pattern_has_no_key(): void
    {
        $array = (new PatternedStringType)->toArray();

        $this->assertArrayNotHasKey('pattern', $array);
    }

    #[Test]
    public function cached_schema_type_returns_cached_array(): void
    {
        $cached = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']];

        $type = new CachedSchemaType($cached);

        $this->assertSame($cached, $type->toArray());
        $this->assertSame(['id'], $type->required);
    }

    #[Test]
    public function cached_schema_type_set_description_propagates_to_array(): void
    {
        $type = new CachedSchemaType(['type' => 'object']);
        $type->setDescription('Hello');

        $this->assertSame('Hello', $type->toArray()['description']);
    }

    #[Test]
    public function cached_schema_type_nullable_adds_null_to_type(): void
    {
        $type = new CachedSchemaType(['type' => 'object']);
        $type->nullable(true);

        $this->assertSame(['object', 'null'], $type->toArray()['type']);
    }

    #[Test]
    public function cached_schema_type_takes_changes_made_by_other_extensions(): void
    {
        $type = new CachedSchemaType(['type' => ['object', 'null'], 'description' => 'Cached.']);

        $this->assertSame('Cached.', $type->description);
        $this->assertSame(['type' => ['object', 'null'], 'description' => 'Cached.', 'format' => 'custom'], $type->format('custom')->nullable(true)->toArray());
    }

    #[Test]
    public function extra_keywords_are_in_every_openapi_version(): void
    {
        $type = (new ConstrainedNumberType('integer'))->setExclusiveMin(0);

        if (! method_exists(NumberType::class, 'serializeAs32')) {
            $this->markTestSkipped('This Scramble version only writes OpenAPI 3.1.');
        }

        $this->assertSame(0, $type->serializeAs32()['exclusiveMinimum']);
        $this->assertSame('^a', (new PatternedStringType)->setPattern('^a')->serializeAs32()['pattern']);
        $this->assertSame(['type' => 'object'], (new CachedSchemaType(['type' => 'object']))->serializeAs32());
    }

    #[Test]
    public function any_type_says_what_is_known_about_the_value(): void
    {
        $this->assertSame('{}', json_encode((new AnyType)->toArray()));
        $this->assertSame(['description' => 'Anything.', 'enum' => ['a', 1]], (new AnyType)->setDescription('Anything.')->enum(['a', 1])->toArray());
    }
}

<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Unit;

use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use PawelJadanowski\ScrambleExtras\LaravelDataReflector;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\BaseInheritedData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\EnumCaseData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\HasNoteField;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\InheritedData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\StatusEnum;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

/**
 * A cached schema must be rebuilt when anything it was built from changes,
 * not only the Data class's own file.
 */
class SchemaFingerprintTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string, 1?: class-string}>
     */
    public static function sources(): array
    {
        return [
            'the class itself' => [InheritedData::class],
            'a parent class' => [BaseInheritedData::class],
            'a trait' => [HasNoteField::class],
            'a class named in an attribute' => [StatusEnum::class],
            'an enum whose case is in an attribute' => [StatusEnum::class, EnumCaseData::class],
        ];
    }

    #[Test]
    #[DataProvider('sources')]
    public function fingerprint_changes_when_a_source_file_changes(string $source, string $dataClass = InheritedData::class): void
    {
        $reflector = new class($this->createStub(TypeTransformer::class), new Components) extends LaravelDataReflector
        {
            public function fingerprintOf(string $class): string
            {
                return $this->fingerprint($class);
            }
        };

        $file = (new ReflectionClass($source))->getFileName();
        $originalMtime = filemtime($file);
        $before = $reflector->fingerprintOf($dataClass);

        try {
            touch($file, $originalMtime + 60);
            clearstatcache(true, $file);

            $this->assertNotSame($before, $reflector->fingerprintOf($dataClass));
        } finally {
            touch($file, $originalMtime);
            clearstatcache(true, $file);
        }
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function configs(): array
    {
        return [
            'name mapping strategy' => ['data.name_mapping_strategy.output', 'snake_case'],
            'date format' => ['data.date_format', 'Y-m-d'],
        ];
    }

    #[Test]
    #[DataProvider('configs')]
    public function fingerprint_changes_when_a_config_it_depends_on_changes(string $key, mixed $value): void
    {
        $reflector = new class($this->createStub(TypeTransformer::class), new Components) extends LaravelDataReflector
        {
            public function fingerprintOf(string $class): string
            {
                return $this->fingerprint($class);
            }
        };

        $before = $reflector->fingerprintOf(InheritedData::class);
        config([$key => $value]);

        $this->assertNotSame($before, $reflector->fingerprintOf(InheritedData::class));
    }
}

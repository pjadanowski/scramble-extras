<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Illuminate\Validation\ValidationException;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\UserData;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Enum;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Data;

/**
 * To Laravel's `required`, an empty list is a missing one.
 */
class RequiredListsTest extends TestCase
{
    private const VALID = ['tags' => ['a'], 'present' => ['a'], 'users' => [], 'level' => '1', 'text' => 'x'];

    protected function defineRoutes($router): void
    {
        $router->post('api/lists', [RequiredListsController::class, 'store']);
    }

    private function properties(): array
    {
        return $this->openApi()['paths']['/lists']['post']['requestBody']['content']['application/json']['schema']['properties'];
    }

    private function accepts(array $payload): bool
    {
        try {
            RequiredListsData::validate($payload + self::VALID);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    #[DataProvider('lists')]
    public function test_a_list_that_cannot_be_empty_says_so(string $property, bool $canBeEmpty): void
    {
        $this->assertSame($canBeEmpty, $this->accepts([$property => []]));
        $this->assertSame($canBeEmpty ? null : 1, $this->properties()[$property]['minItems'] ?? null);
    }

    public static function lists(): array
    {
        return [['tags', false], ['present', true], ['users', true], ['nullable', true]];
    }

    public function test_enum_values_have_the_type_of_the_property(): void
    {
        $this->assertTrue($this->accepts([]));
        $this->assertFalse($this->accepts(['level' => 1]));
        $this->assertSame(['1', '2'], $this->properties()['level']['enum']);
    }

    public function test_the_nullable_rule_does_not_allow_null_on_its_own(): void
    {
        $this->assertFalse($this->accepts(['text' => null]));
        $this->assertSame('string', $this->properties()['text']['type']);
    }
}

enum RequiredListsLevel: int
{
    case Low = 1;
    case High = 2;
}

class RequiredListsData extends Data
{
    public function __construct(
        public array $tags,
        #[Present]
        public array $present,
        #[DataCollectionOf(UserData::class)]
        public array $users,
        public ?array $nullable,
        #[Enum(RequiredListsLevel::class)]
        public string $level,
        #[Nullable]
        public string $text,
    ) {}
}

class RequiredListsController
{
    public function store(RequiredListsData $data): void {}
}

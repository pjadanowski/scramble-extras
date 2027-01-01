<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Data;

/**
 * An `array` that doesn't say what is in it can hold anything.
 */
class OpenListsTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/lists', [OpenListsController::class, 'store']);
    }

    #[DataProvider('lists')]
    public function test_the_items_are_documented(string $property, array $items): void
    {
        $document = $this->openApi();
        $input = $document['paths']['/lists']['post']['requestBody']['content']['application/json']['schema'];

        foreach ([$input, $document['components']['schemas']['OpenListsData']] as $side) {
            $list = $side['properties'][$property];
            foreach ($list['anyOf'] ?? [] as $member) {
                $list = isset($member['items']) ? $member : $list;
            }

            // A union of an open list and text is written as its types alone.
            $this->assertSame($items, (array) ($list['items'] ?? []));
        }
    }

    public static function lists(): array
    {
        return [
            ['plain', []],
            ['nullable', []],
            ['or', []],
            ['strings', ['type' => 'string']],
            ['in', ['type' => 'string', 'enum' => ['a', 'b']]],
        ];
    }

    public function test_rules_say_what_is_in_it(): void
    {
        $input = $this->openApi()['paths']['/lists']['post']['requestBody']['content']['application/json']['schema'];

        $this->assertSame('integer', $input['properties']['ruled']['items']['type']);
    }

    public function test_laravel_accepts_anything(): void
    {
        $this->postJson('api/lists', [
            'plain' => [1, 'a', ['b' => true]], 'nullable' => null, 'strings' => ['a'], 'in' => ['a'], 'ruled' => [1],
        ])->assertSuccessful()->assertJsonPath('plain', [1, 'a', ['b' => true]]);
    }
}

class OpenListsData extends Data
{
    public function __construct(
        public array $plain,
        public ?array $nullable,
        /** @var string[] */
        public array $strings,
        #[In('a', 'b')]
        public array $in,
        public array $ruled,
        public array|string $or = 'x',
    ) {}

    public static function rules(): array
    {
        return [
            'in' => ['required', 'array'],
            'in.*' => ['in:a,b'],
            'ruled' => ['required', 'array'],
            'ruled.*' => ['integer'],
        ];
    }
}

class OpenListsController
{
    public function store(OpenListsData $data): OpenListsData
    {
        return $data;
    }
}

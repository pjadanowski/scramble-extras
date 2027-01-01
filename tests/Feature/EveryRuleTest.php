<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Attributes\Validation as V;
use Spatie\LaravelData\Data;

/**
 * Each validation attribute with its schema, a value laravel-data accepts and
 * one it rejects.
 */
class EveryRuleTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('api/every', [EveryRuleController::class, 'store']);
    }

    public static function rules(): array
    {
        $string = ['type' => ['string', 'null']];
        $note = fn (string $text, array $schema = ['type' => ['string', 'null']]) => $schema + ['description' => $text];

        return [
            ['uuid', $string + ['format' => 'uuid'], '7b7a1a9c-6e0f-4b6c-9d57-1c9a1a5e0b3e', 'x'],
            ['ulid', $string + ['format' => 'ulid'], '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'x'],
            ['ip', $string + ['format' => 'ip'], '::1', 'x'],
            ['ipv4', $string + ['format' => 'ipv4'], '1.1.1.1', '::1'],
            ['ipv6', $string + ['format' => 'ipv6'], '::1', '1.1.1.1'],
            ['mac', $string + ['format' => 'mac'], '00:00:5e:00:53:01', 'x'],
            ['json', $string + ['format' => 'json'], '{}', '{'],
            ['timezone', $string + ['format' => 'timezone'], 'Europe/Warsaw', 'Warsaw'],
            ['alphaNumeric', $string + ['pattern' => '^[\\p{L}\\p{M}\\p{N}]+$'], 'Łódź1', 'a-b'],
            ['lowercase', $string + ['pattern' => '^[^A-Z]*$'], 'abc', 'aBc'],
            ['uppercase', $string + ['pattern' => '^[^a-z]*$'], 'ABC', 'aBc'],
            ['endsWith', $string + ['pattern' => '(a|\\.b)$'], 'x.b', 'xb'],
            ['gteNumber', ['type' => ['integer', 'null'], 'minimum' => 3], 3, 2],
            ['lteNumber', ['type' => ['integer', 'null'], 'maximum' => 3], 3, 4],
            ['multiple', ['type' => ['number', 'null'], 'multipleOf' => 0.5], 1.5, 1.2],
            ['minDigitsText', $string + ['minLength' => 3], '123', '12'],
            ['maxDigitsText', $string + ['maxLength' => 3], '123', '1234'],
            ['accepted', ['type' => ['boolean', 'null'], 'enum' => [true]], true, false],
            ['declined', ['type' => ['boolean', 'null'], 'enum' => [false]], false, true],
            ['acceptedText', $note('Must be accepted (true/yes/on/1).'), 'yes', 'no'],
            ['declinedText', $note('Must be declined (false/no/off/0).'), 'no', 'yes'],
            ['numericText', ['type' => ['number', 'null']], 1.5, 'x'],
            ['booleanText', ['type' => ['boolean', 'null']], true, 'x'],
            ['notRegex', $note('Must not match pattern /^a/.'), 'b', 'a'],
            ['doesntStart', $note('Must not start with: a, b.'), 'c', 'b'],
            ['doesntEnd', $note('Must not end with: a, b.'), 'c', 'b'],
            ['notIn', $note('Must not be one of: a, b.'), 'c', 'b'],
            ['inArray', $note('Must exist in field list.*.'), 'a', 'z'],
            ['acceptedIf', $note('Must be accepted when other = 1.'), 'yes', 'no'],
            ['declinedIf', $note('Must be declined when other = 1.'), 'no', 'yes'],
            ['filled', $note('Must not be empty when present.'), 'a', ''],
            ['prohibited', $note('Must not be present.'), '', 'a'],
            ['prohibitedIf', $note('Prohibited when other = 1|2.'), '', 'a'],
            ['prohibitedUnless', $note('Prohibited unless other = 3|4.'), '', 'a'],
            ['prohibits', $note('Prohibits: other.'), '', 'a'],
            ['different', $note('Must differ from field other.'), 'a', '1'],
            ['after', $note('Must be after 2020-01-01.'), '2021-01-01', '2020-01-01'],
            ['afterOrEqual', $note('Must be on or after 2020-01-01.'), '2020-01-01', '2019-01-01'],
            ['before', $note('Must be before 2020-01-01.'), '2019-01-01', '2020-01-01'],
            ['beforeOrEqual', $note('Must be on or before 2020-01-01.'), '2020-01-01', '2021-01-01'],
            ['dateEquals', $note('Must equal date 2020-01-01.'), '2020-01-01', '2021-01-01'],
            ['requiredUnless', $note('Required unless other = 3|4.'), 'a', ''],
            ['requiredWith', $note('Required with: other, list.'), 'a', ''],
            ['requiredWithAll', $note('Required when all present: other, list.'), 'a', ''],
            ['requiredWithout', $note('Required without: none, other.'), 'a', ''],
            ['requiredWithoutAll', $note('Required when none present: none, nobody.'), 'a', ''],
            ['arrayKeys', ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Must contain keys: a, b.'], ['a' => 1, 'b' => 2], ['a' => 1]],
            ['mimes', $note('Allowed file extensions: txt, csv.', ['type' => ['string', 'null'], 'format' => 'binary', 'contentMediaType' => 'application/octet-stream']), 'a.txt', 'a.png'],
            ['mimeTypes', $note('Allowed mime types: text/plain.', ['type' => ['string', 'null'], 'format' => 'binary', 'contentMediaType' => 'application/octet-stream']), 'a.txt', 'a.png'],
        ];
    }

    #[DataProvider('rules')]
    public function test_the_schema_matches_the_rule(string $property, array $schema, mixed $valid, mixed $invalid): void
    {
        $this->assertTrue($this->accepts($property, $valid), 'The valid value was rejected.');
        $this->assertFalse($this->accepts($property, $invalid), 'The invalid value was accepted.');

        $body = reset($this->openApi()['paths']['/every']['post']['requestBody']['content']);

        $actual = $body['schema']['properties'][$property] ?? $body['schema']['properties'][$property.'[]'];

        // Newer Scramble versions add null to the values of a nullable type.
        if (isset($actual['enum'])) {
            $actual['enum'] = array_values(array_filter($actual['enum'], fn (mixed $value) => $value !== null));
        }

        $this->assertEquals($schema, $actual);
    }

    private function accepts(string $property, mixed $value): bool
    {
        if (str_starts_with($property, 'mime')) {
            $value = UploadedFile::fake()->create($value, 1);
        }

        $payload = [$property => $value, 'other' => '1', 'list' => ['a']];

        return ! Validator::make($payload, EveryRuleData::getValidationRules($payload))->errors()->has($property);
    }

    public function test_rules_that_always_apply_are_described(): void
    {
        $properties = reset($this->openApi()['paths']['/every']['post']['requestBody']['content'])['schema']['properties'];

        foreach ([
            'dimensions' => 'Image dimension constraints apply.',
            'excluded' => 'Excluded from the payload.',
            'excludedIf' => 'Conditionally excluded.',
            'currentPassword' => 'Must match the authenticated user\'s current password.',
            'unique' => 'Must be unique in `users`.',
            'described' => 'Must not be one of: a, b. Must differ from field other.',
        ] as $name => $description) {
            $this->assertSame($description, $properties[$name]['description'] ?? null, $name);
        }

        $this->assertArrayNotHasKey('description', $properties['bailed']);
    }
}

class EveryRuleData extends Data
{
    public ?string $other = null;

    public ?array $list = null;

    #[V\Uuid]
    public ?string $uuid = null;

    #[V\Ulid]
    public ?string $ulid = null;

    #[V\IP]
    public ?string $ip = null;

    #[V\IPv4]
    public ?string $ipv4 = null;

    #[V\IPv6]
    public ?string $ipv6 = null;

    #[V\MacAddress]
    public ?string $mac = null;

    #[V\Json]
    public ?string $json = null;

    #[V\Timezone]
    public ?string $timezone = null;

    #[V\AlphaNumeric]
    public ?string $alphaNumeric = null;

    #[V\Lowercase]
    public ?string $lowercase = null;

    #[V\Uppercase]
    public ?string $uppercase = null;

    #[V\EndsWith('a', '.b')]
    public ?string $endsWith = null;

    #[V\GreaterThanOrEqualTo(3)]
    public ?int $gteNumber = null;

    #[V\LessThanOrEqualTo(3)]
    public ?int $lteNumber = null;

    #[V\MultipleOf(0.5)]
    public ?float $multiple = null;

    #[V\MinDigits(3)]
    public ?string $minDigitsText = null;

    #[V\MaxDigits(3)]
    public ?string $maxDigitsText = null;

    #[V\Accepted]
    public ?bool $accepted = null;

    #[V\Declined]
    public ?bool $declined = null;

    #[V\Accepted]
    public ?string $acceptedText = null;

    #[V\Declined]
    public ?string $declinedText = null;

    #[V\Numeric]
    public mixed $numericText = null;

    #[V\BooleanType]
    public mixed $booleanText = null;

    #[V\NotRegex('/^a/')]
    public ?string $notRegex = null;

    #[V\DoesntStartWith('a', 'b')]
    public ?string $doesntStart = null;

    #[V\DoesntEndWith(['a', 'b'])]
    public ?string $doesntEnd = null;

    #[V\NotIn('a', 'b')]
    public ?string $notIn = null;

    #[V\InArray('list.*')]
    public ?string $inArray = null;

    #[V\AcceptedIf('other', '1')]
    public ?string $acceptedIf = null;

    #[V\DeclinedIf('other', '1')]
    public ?string $declinedIf = null;

    #[V\Filled]
    public ?string $filled = null;

    #[V\Prohibited]
    public ?string $prohibited = null;

    #[V\ProhibitedIf('other', ['1', '2'])]
    public ?string $prohibitedIf = null;

    #[V\ProhibitedUnless('other', ['3', '4'])]
    public ?string $prohibitedUnless = null;

    #[V\Prohibits('other')]
    public ?string $prohibits = null;

    #[V\Different('other')]
    public ?string $different = null;

    #[V\After('2020-01-01')]
    public ?string $after = null;

    #[V\AfterOrEqual('2020-01-01')]
    public ?string $afterOrEqual = null;

    #[V\Before('2020-01-01')]
    public ?string $before = null;

    #[V\BeforeOrEqual('2020-01-01')]
    public ?string $beforeOrEqual = null;

    #[V\DateEquals('2020-01-01')]
    public ?string $dateEquals = null;

    #[V\RequiredUnless('other', ['3', '4'])]
    public ?string $requiredUnless = null;

    #[V\RequiredWith(['other', 'list'])]
    public ?string $requiredWith = null;

    #[V\RequiredWithAll('other', 'list')]
    public ?string $requiredWithAll = null;

    #[V\RequiredWithout('none', 'other')]
    public ?string $requiredWithout = null;

    #[V\RequiredWithoutAll('none', 'nobody')]
    public ?string $requiredWithoutAll = null;

    #[V\RequiredArrayKeys('a', 'b')]
    public ?array $arrayKeys = null;

    #[V\Mimes('txt', 'csv')]
    public ?UploadedFile $mimes = null;

    #[V\MimeTypes('text/plain')]
    public ?UploadedFile $mimeTypes = null;

    #[V\Dimensions(minWidth: 10)]
    public ?UploadedFile $dimensions = null;

    #[V\Exclude]
    public ?string $excluded = null;

    #[V\ExcludeIf('other', '2')]
    public ?string $excludedIf = null;

    #[V\CurrentPassword]
    public ?string $currentPassword = null;

    #[V\Unique('users')]
    public ?string $unique = null;

    #[V\NotIn('a', 'b'), V\Different('other')]
    public ?string $described = null;

    #[V\Bail]
    public ?string $bailed = null;
}

class EveryRuleController
{
    public function store(EveryRuleData $data): void {}
}

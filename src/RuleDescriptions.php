<?php

namespace PawelJadanowski\ScrambleExtras;

use Spatie\LaravelData\Attributes\Validation as V;

/**
 * Validation attributes in words, for the rules OpenAPI has no field for.
 */
class RuleDescriptions
{
    /**
     * Empty for a rule that says nothing about the value (#[Bail]).
     *
     * @param  array<int, mixed>  $args
     */
    public static function describe(string $attribute, array $args): string
    {
        $first = AttributeValues::stringify($args[0] ?? null);
        $others = AttributeValues::listOf(array_slice($args, 1), '|');
        $all = AttributeValues::listOf($args);

        $description = match ($attribute) {
            // Patterns
            V\NotRegex::class => 'Must not match pattern '.$first,
            V\DoesntStartWith::class => 'Must not start with: '.$all,
            V\DoesntEndWith::class => 'Must not end with: '.$all,

            // Enums
            V\NotIn::class => 'Must not be one of: '.implode(', ', AttributeValues::scalarize($args)),
            V\InArray::class => 'Must exist in field '.$first,

            // Booleans / acceptance
            V\AcceptedIf::class => 'Must be accepted when '.$first.' = '.AttributeValues::stringify($args[1] ?? null),
            V\DeclinedIf::class => 'Must be declined when '.$first.' = '.AttributeValues::stringify($args[1] ?? null),

            // Files
            V\Mimes::class => 'Allowed file extensions: '.$all,
            V\MimeTypes::class => 'Allowed mime types: '.$all,
            V\Dimensions::class => 'Image dimension constraints apply',

            // Required / presence
            V\Filled::class => 'Must not be empty when present',
            V\RequiredIf::class => 'Required when '.$first.' = '.$others,
            V\RequiredUnless::class => 'Required unless '.$first.' = '.$others,
            V\RequiredWith::class => 'Required with: '.$all,
            V\RequiredWithAll::class => 'Required when all present: '.$all,
            V\RequiredWithout::class => 'Required without: '.$all,
            V\RequiredWithoutAll::class => 'Required when none present: '.$all,
            V\RequiredArrayKeys::class => 'Must contain keys: '.$all,

            // Prohibited / exclude
            V\Prohibited::class => 'Must not be present',
            V\ProhibitedIf::class => 'Prohibited when '.$first.' = '.$others,
            V\ProhibitedUnless::class => 'Prohibited unless '.$first.' = '.$others,
            V\Prohibits::class => 'Prohibits: '.$all,
            V\Exclude::class => 'Excluded from the payload',
            V\ExcludeIf::class,
            V\ExcludeUnless::class,
            V\ExcludeWith::class,
            V\ExcludeWithout::class => 'Conditionally excluded',

            // Cross-field / DB
            V\Confirmed::class => 'Must be confirmed by a matching `_confirmation` field',
            V\Same::class => 'Must equal field '.$first,
            V\Different::class => 'Must differ from field '.$first,
            V\CurrentPassword::class => 'Must match the authenticated user\'s current password',
            V\Exists::class => 'Must exist in `'.$first.'`',
            V\Unique::class => 'Must be unique in `'.$first.'`',
            // Not uniqueItems: on a non-wildcard property Laravel's `distinct`
            // doesn't enforce unique items, and it compares loosely.
            V\Distinct::class => 'All array items must be distinct',

            // Dates
            V\After::class => 'Must be after '.$first,
            V\AfterOrEqual::class => 'Must be on or after '.$first,
            V\Before::class => 'Must be before '.$first,
            V\BeforeOrEqual::class => 'Must be on or before '.$first,
            V\DateEquals::class => 'Must equal date '.$first,
            default => '',
        };

        // Several notes on one property follow each other.
        return $description === '' ? '' : "{$description}.";
    }
}

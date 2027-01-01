<?php

namespace PawelJadanowski\ScrambleExtras;

use Illuminate\Support\Arr;
use ReflectionClass;
use Spatie\LaravelData\Attributes\MergeValidationRules;
use Spatie\LaravelData\Support\Validation\ValidationContext;
use Spatie\LaravelData\Support\Validation\ValidationPath;
use Throwable;

/**
 * What the rules() method of a Data class says about its properties. Its
 * constraints are documented by DataRulesSchemaMerger.
 */
class DataClassRules
{
    /**
     * @param  array<mixed>  $rules  name in the request => rules
     */
    private function __construct(private array $rules, private bool $merged) {}

    /**
     * Empty when rules() can't run outside a request.
     */
    public static function of(string $dataClass): self
    {
        if (! method_exists($dataClass, 'rules')) {
            return new self([], false);
        }

        try {
            $rules = app()->call([$dataClass, 'rules'], ['context' => new ValidationContext([], [], ValidationPath::create())]);
        } catch (Throwable) {
            $rules = [];
        }

        return new self((array) $rules, self::merges(new ReflectionClass($dataClass)));
    }

    /**
     * laravel-data takes the rules of a property from rules() instead of its
     * type and attributes, unless the class has #[MergeValidationRules].
     */
    public function replaceAttributesOf(string $name): bool
    {
        return ! $this->merged && array_key_exists($name, $this->rules);
    }

    public function require(string $name): bool
    {
        return in_array('required', $this->for($name), true);
    }

    /**
     * @return list<mixed>
     */
    public function for(string $name): array
    {
        return DataRulesSchemaMerger::normalizeRules(Arr::wrap($this->rules[$name] ?? []));
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private static function merges(ReflectionClass $class): bool
    {
        for ($r = $class; $r !== false; $r = $r->getParentClass()) {
            if ($r->getAttributes(MergeValidationRules::class) !== []) {
                return true;
            }
        }

        return false;
    }
}

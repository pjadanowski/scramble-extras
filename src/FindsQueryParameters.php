<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Illuminate\Support\Str;

/**
 * A query parameter the operation already has (from #[QueryParameter], a Data
 * property or another extension) wins over one an extension would add.
 */
trait FindsQueryParameters
{
    /**
     * @param  list<string>  $startingWith  prefixes that count as the same parameter
     */
    protected function hasQueryParameter(Operation $operation, string $name, array $startingWith = []): bool
    {
        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'query'
                && ($parameter->name === $name || Str::startsWith($parameter->name, $startingWith))) {
                return true;
            }
        }

        return false;
    }
}

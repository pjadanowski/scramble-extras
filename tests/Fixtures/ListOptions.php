<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

/**
 * Query builder lists shared through constants.
 */
class ListOptions
{
    public const EMAIL = 'email';

    public const SORTS = ['name', self::EMAIL];
}

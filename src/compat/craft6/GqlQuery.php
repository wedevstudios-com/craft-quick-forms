<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Gql\GqlMutations;
use CraftCms\Cms\Gql\GqlQueries;
use CraftCms\Cms\Gql\Queries\Query;
use wedevstudios\quickforms\gql\Schema;

/**
 * Craft 6 only: the plugin's GraphQL queries, in the shape Craft 6's query registry takes.
 */
final class GqlQuery extends Query
{
    /** Adds the plugin's queries and mutations to Craft 6's registries. */
    public static function register(): void
    {
        app(GqlQueries::class)->register(self::class);
        app(GqlMutations::class)->register(GqlMutation::class);
    }

    public static function getQueries(bool $checkToken = true): array
    {
        return Schema::queries($checkToken);
    }
}

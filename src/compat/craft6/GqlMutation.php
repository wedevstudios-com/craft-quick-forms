<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Gql\Mutations\Mutation;
use wedevstudios\quickforms\gql\Schema;

/**
 * Craft 6 only: the plugin's GraphQL mutations, in the shape Craft 6's mutation registry takes.
 */
final class GqlMutation extends Mutation
{
    public static function getMutations(): array
    {
        return Schema::mutations();
    }
}

<?php

namespace wedevstudios\quickforms\elements\db;

use wedevstudios\quickforms\helpers\Compat;

/*
 * The base class of the plugin's element queries is Craft-version specific: Craft 5 builds element
 * queries with Yii's query builder, Craft 6 with Laravel's. Both bases read the same declarations
 * (columns, filters, conditions, statuses) from the plugin's queries.
 */
class_alias(
    Compat::isCraft6() ? craft6\ElementQueryBase::class : craft5\ElementQueryBase::class,
    ElementQueryBase::class,
);

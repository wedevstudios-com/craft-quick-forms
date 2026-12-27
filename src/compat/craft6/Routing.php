<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Cms;

final class Routing
{
    /**
     * The `routing.actionTrigger` setting, which replaced the general config's `actionTrigger`.
     */
    public static function actionTrigger(): string
    {
        return (string)Cms::config()->routing->actionTrigger;
    }
}

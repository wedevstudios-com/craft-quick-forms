<?php

namespace wedevstudios\quickforms\web\assets\front;

use craft\web\AssetBundle;

/**
 * The plain theme's stylesheet. It only styles the `qf-` classes.
 */
class PlainThemeAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->css = ['quick-forms.css'];

        parent::init();
    }
}

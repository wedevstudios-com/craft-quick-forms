<?php

namespace wedevstudios\quickforms\web\assets\builder;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * The form builder, built from `builder/` with Vite. The built files are committed, so sites need no Node.
 */
class BuilderAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CpAsset::class];
        $this->js = ['builder.js'];
        $this->css = ['builder.css'];
        parent::init();
    }
}

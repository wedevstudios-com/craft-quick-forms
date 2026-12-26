<?php

namespace wedevstudios\quickforms\web\assets\front;

use craft\web\AssetBundle;

/**
 * The front-end core: one small ES module that enhances every form on the page. It loads a field type's own
 * module only when a form on the page has that type.
 */
class FrontAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->js = ['quick-forms.js'];
        $this->jsOptions = ['type' => 'module'];

        parent::init();
    }
}

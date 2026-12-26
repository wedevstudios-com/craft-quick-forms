<?php

namespace wedevstudios\quickforms\web\assets\cp;

use Craft;
use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * Styles of the plugin's control panel screens, which only style what's inside `.qf`, and the inbox's slide-out.
 */
class CpAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CraftCpAsset::class];
        $this->css = ['cp.css'];
        $this->js = ['cp.js'];

        parent::init();
    }

    /**
     * Craft takes the address of these files from `@web`. When that's another one than the control panel is open at,
     * such as another site's, the files are taken from the control panel's.
     */
    public function publish($am): void
    {
        parent::publish($am);

        $request = Craft::$app->getRequest();
        $web = rtrim((string)Craft::getAlias('@web', false), '/');
        if (!$request->getIsConsoleRequest() && $web !== '' && str_starts_with((string)$this->baseUrl, "$web/") && !str_starts_with("$web/", $request->getHostInfo() . '/')) {
            $this->baseUrl = $request->getBaseUrl() . substr((string)$this->baseUrl, strlen($web));
        }
    }
}

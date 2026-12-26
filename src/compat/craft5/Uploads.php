<?php

namespace wedevstudios\quickforms\compat\craft5;

use Craft;
use craft\elements\Asset;

/**
 * Craft 5's way of readying a new asset for its volume, and its settings for uploads.
 */
final class Uploads
{
    /** @return list<string> */
    public static function allowedFileExtensions(): array
    {
        return array_values(Craft::$app->getConfig()->getGeneral()->allowedFileExtensions);
    }

    public static function maxUploadFileSize(): int|string
    {
        return Craft::$app->getConfig()->getGeneral()->maxUploadFileSize;
    }

    public static function prepareAsset(Asset $asset, int $volumeId): void
    {
        $asset->volumeId = $volumeId;
        $asset->setScenario(Asset::SCENARIO_CREATE);
    }
}

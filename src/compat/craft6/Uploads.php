<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use wedevstudios\quickforms\models\IncomingFile;

/**
 * The files a post sent, as Laravel's request holds them, and Craft 6's settings for uploads, which moved to
 * `assets.*`.
 */
final class Uploads
{
    /** @return list<string> */
    public static function allowedFileExtensions(): array
    {
        return array_values(Cms::config()->assets->allowedFileExtensions);
    }

    public static function maxUploadFileSize(): int|string
    {
        return Cms::config()->assets->maxUploadFileSize;
    }

    /**
     * @return list<IncomingFile>
     */
    public static function incoming(string $name): array
    {
        $sent = request()->file($name);
        $files = [];
        foreach (is_array($sent) ? $sent : ($sent !== null ? [$sent] : []) as $file) {
            if ($file instanceof UploadedFile) {
                $files[] = new IncomingFile($file->getClientOriginalName(), $file->getPathname(), (string)$file->getClientMimeType(), (int)$file->getSize(), $file->getError());
            }
        }

        return $files;
    }

    /**
     * Readies a new asset for its volume, to be created from its temp file.
     */
    public static function prepareAsset(\CraftCms\Cms\Asset\Elements\Asset $asset, int $volumeId): void
    {
        $asset->setVolumeId($volumeId);
        $asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);
    }
}

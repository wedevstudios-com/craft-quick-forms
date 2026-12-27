<?php

// What PHPStan needs to know of Blitz, which isn't one of the plugin's dependencies: src/cache/Blitz.php uses it
// only when it's installed. The real classes have more; these are the parts the plugin calls.

namespace putyourlightson\blitz;

class Blitz
{
    public static ?Blitz $plugin = null;

    public services\GenerateCacheService $generateCache;

    public services\RefreshCacheService $refreshCache;
}

namespace putyourlightson\blitz\services;

class GenerateCacheService
{
    public \putyourlightson\blitz\models\CacheOptionsModel $options;
}

class RefreshCacheService
{
    /**
     * @param string[] $tags
     */
    public function refreshCacheTags(array $tags): void
    {
    }
}

namespace putyourlightson\blitz\models;

class CacheOptionsModel
{
    /**
     * @param array<string>|string|null $value
     */
    public function addTags(array|string|null $value): self
    {
        return $this;
    }

    public function cachingEnabled(bool $value): self
    {
        return $this;
    }
}

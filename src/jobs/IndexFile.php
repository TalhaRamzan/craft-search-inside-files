<?php

namespace talharamzan\searchinsidefiles\jobs;

use Craft;
use craft\elements\Asset;
use craft\queue\BaseJob;
use talharamzan\searchinsidefiles\Plugin;

class IndexFile extends BaseJob
{
    /** Enough for large PDFs, without letting an odd file use up the server's memory */
    private const MEMORY_LIMIT = '512M';

    public int $assetId;

    public function execute($queue): void
    {
        $asset = Asset::find()->id($this->assetId)->siteId('*')->unique()->status(null)->one();
        if (!$asset) {
            return;
        }

        $done = false;
        register_shutdown_function(function() use (&$done) {
            if (!$done) {
                ini_set('memory_limit', '-1');
                Plugin::getInstance()->documents->markCrashed($this->assetId);
            }
        });

        $limit = ini_get('memory_limit');
        ini_set('memory_limit', self::MEMORY_LIMIT);

        try {
            Plugin::getInstance()->documents->process($asset);
        } finally {
            $done = true;
            // Fails if more than the old limit is still in use, which is harmless
            @ini_set('memory_limit', $limit);
        }
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('search-inside-files', 'Reading file text');
    }
}

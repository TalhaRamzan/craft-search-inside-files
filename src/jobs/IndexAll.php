<?php

namespace talharamzan\searchinsidefiles\jobs;

use Craft;
use craft\elements\Asset;
use craft\helpers\Db;
use craft\queue\BaseJob;
use talharamzan\searchinsidefiles\Plugin;

/**
 * Queues every file that still has to be read.
 */
class IndexAll extends BaseJob
{
    /** Read files again even if they did not change */
    public bool $force = false;

    public function execute($queue): void
    {
        $query = Asset::find()
            ->siteId('*')
            ->unique()
            ->status(null)
            ->kind([Asset::KIND_PDF, Asset::KIND_WORD]);
        $total = max(1, $query->count());

        foreach (Db::each($query) as $i => $asset) {
            Plugin::getInstance()->documents->queueIfNeeded($asset, $this->force);
            $this->setProgress($queue, ($i + 1) / $total);
        }
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('search-inside-files', 'Looking for files to read');
    }
}

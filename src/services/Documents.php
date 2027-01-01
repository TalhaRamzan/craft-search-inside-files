<?php

namespace talharamzan\searchinsidefiles\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\helpers\Db;
use talharamzan\searchinsidefiles\jobs\IndexFile;
use talharamzan\searchinsidefiles\Plugin;
use Throwable;
use yii\caching\TagDependency;

/**
 * Keeps track of which files were read, and their text.
 */
class Documents extends Component
{
    public const TABLE = '{{%searchinsidefiles_documents}}';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_INDEXED = 'indexed';
    /** The file was read, but has no text (usually a scan) */
    public const STATUS_EMPTY = 'empty';
    public const STATUS_FAILED = 'failed';

    public function isEligible(Asset $asset): bool
    {
        // Assets in the temporary upload folder have no volume yet
        if (!$asset->id || !$asset->getVolumeId() || !in_array(strtolower($asset->getExtension()), Extractor::EXTENSIONS, true)) {
            return false;
        }

        return Plugin::getInstance()->getSettings()->includesVolume($asset->getVolume());
    }

    public function getText(int $assetId): string
    {
        return (string)(new Query())
            ->select('text')
            ->from(self::TABLE)
            ->where(['assetId' => $assetId, 'status' => self::STATUS_INDEXED])
            ->scalar();
    }

    /**
     * Queues a file to be read, unless its current version was already dealt with.
     */
    public function queueIfNeeded(Asset $asset, bool $force = false): bool
    {
        $record = (new Query())->select(['fileStamp', 'status'])->from(self::TABLE)->where(['assetId' => $asset->id])->one();

        if (!$this->isEligible($asset)) {
            if ($record) {
                $this->forget($asset);
            }
            return false;
        }

        $stamp = $this->fileStamp($asset);
        if (!$force && $record && $record['fileStamp'] === $stamp) {
            return false;
        }

        $this->save($asset->id, ['fileStamp' => $stamp, 'status' => self::STATUS_PENDING, 'message' => null]);
        Craft::$app->getQueue()->push(new IndexFile(['assetId' => $asset->id]));

        return true;
    }

    /**
     * Reads a file, stores its text and updates the search index.
     */
    public function process(Asset $asset): void
    {
        $record = (new Query())->select(['fileStamp', 'status'])->from(self::TABLE)->where(['assetId' => $asset->id])->one();
        $stamp = $this->fileStamp($asset);

        if (!$this->isEligible($asset)) {
            if ($record) {
                $this->forget($asset);
            }
            return;
        }

        // An earlier run died on this very file, so don't let it take the queue down again
        if ($record && $record['status'] === self::STATUS_PROCESSING && $record['fileStamp'] === $stamp) {
            $this->finish($asset, self::STATUS_FAILED, 'Reading this file ran out of memory or time.');
            return;
        }

        $this->save($asset->id, ['fileStamp' => $stamp, 'status' => self::STATUS_PROCESSING, 'message' => null]);

        $maxSize = Plugin::getInstance()->getSettings()->maxFileSize;
        if ($asset->size > $maxSize * 1024 * 1024) {
            $this->finish($asset, self::STATUS_FAILED, "The file is bigger than the $maxSize MB limit.");
            return;
        }

        $path = null;
        try {
            $path = $asset->getCopyOfFile();
            $text = Plugin::getInstance()->extractor->extract($path, $asset->getExtension());
        } catch (Throwable $e) {
            Craft::warning("Could not read asset $asset->id: {$e->getMessage()}", __METHOD__);
            $this->finish($asset, self::STATUS_FAILED, mb_substr($e->getMessage(), 0, 500));
            return;
        } finally {
            if ($path && is_file($path)) {
                @unlink($path);
            }
        }

        if ($text === '') {
            $this->finish($asset, self::STATUS_EMPTY, 'No text found. This is probably a scan.');
        } else {
            $this->finish($asset, self::STATUS_INDEXED, null, $text);
        }
    }

    /**
     * Marks a file as failed after PHP died while reading it.
     */
    public function markCrashed(int $assetId): void
    {
        Db::update(self::TABLE, [
            'status' => self::STATUS_FAILED,
            'message' => 'Reading this file ran out of memory or time.',
        ], ['assetId' => $assetId, 'status' => self::STATUS_PROCESSING]);
    }

    /** @return array<string,int> */
    public function getCounts(): array
    {
        $rows = $this->visible()->select(['d.status', 'total' => 'COUNT(*)'])->groupBy('d.status')->all();

        return array_map('intval', array_column($rows, 'total', 'status'));
    }

    /** @return array<array{assetId:int,filename:string,status:string,message:string}> */
    public function getProblems(int $limit = 100): array
    {
        return $this->visible()
            ->select(['d.assetId', 'a.filename', 'd.status', 'd.message'])
            ->andWhere(['d.status' => [self::STATUS_FAILED, self::STATUS_EMPTY]])
            ->orderBy(['d.dateUpdated' => SORT_DESC, 'd.assetId' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /** @return string[] Names of the volumes whose files are not read */
    public function getSkippedVolumes(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $skipped = array_filter(Craft::$app->getVolumes()->getAllVolumes(), fn($volume) => !$settings->includesVolume($volume));

        return array_values(array_map(fn($volume) => $volume->name, $skipped));
    }

    private function visible(): Query
    {
        return (new Query())
            ->from(['d' => self::TABLE])
            ->innerJoin(['a' => Table::ASSETS], '[[a.id]] = [[d.assetId]]')
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[d.assetId]]')
            ->where(['e.dateDeleted' => null]);
    }

    private function forget(Asset $asset): void
    {
        Db::delete(self::TABLE, ['assetId' => $asset->id]);
        $this->updateSearchIndex($asset);
    }

    private function finish(Asset $asset, string $status, ?string $message, ?string $text = null): void
    {
        Db::update(self::TABLE, ['status' => $status, 'message' => $message, 'text' => $text], ['assetId' => $asset->id]);
        $this->updateSearchIndex($asset);
    }

    private function save(int $assetId, array $values): void
    {
        Db::upsert(self::TABLE, ['assetId' => $assetId] + $values, $values);
    }

    private function fileStamp(Asset $asset): string
    {
        return implode('-', [$asset->dateModified?->getTimestamp() ?? 0, $asset->size ?? 0, strtolower($asset->getExtension())]);
    }

    private function updateSearchIndex(Asset $asset): void
    {
        $mutex = Craft::$app->getMutex();
        $versions = Asset::find()->id($asset->id)->siteId('*')->status(null)->all();

        foreach ($versions as $version) {
            // Craft skips an element that is being indexed elsewhere, and that run may have missed our text
            $lock = "searchindex:$version->id:$version->siteId";
            if ($mutex->acquire($lock, 10)) {
                $mutex->release($lock);
            }
            // An empty list leaves the custom fields' keywords alone
            Craft::$app->getSearch()->indexElementAttributes($version, []);
        }
        Plugin::getInstance()->keywords->flush();

        // Cached search results and template caches don't know about the new text yet
        Craft::$app->getElements()->invalidateCachesForElement($asset);
        TagDependency::invalidate(Craft::$app->getCache(), ['element-index-query', 'element-search-query::' . Asset::class]);
    }
}

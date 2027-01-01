<?php

namespace talharamzan\searchinsidefiles\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use talharamzan\searchinsidefiles\jobs\IndexAll;
use talharamzan\searchinsidefiles\Plugin;
use yii\console\ExitCode;

/**
 * Manages the text of PDF and Word files.
 */
class FilesController extends Controller
{
    /** @var bool Read files again even if they did not change */
    public bool $force = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'index' ? ['force'] : []);
    }

    /**
     * Queues every file that still has to be read.
     */
    public function actionIndex(): int
    {
        Craft::$app->getQueue()->push(new IndexAll(['force' => $this->force]));
        $this->stdout("Queued. Craft's queue will read the files." . PHP_EOL, Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Shows how many files were read, and which ones could not be.
     */
    public function actionStatus(): int
    {
        $documents = Plugin::getInstance()->documents;
        foreach ($documents->getCounts() as $status => $total) {
            $this->stdout(str_pad($status, 12) . $total . PHP_EOL);
        }
        if ($skipped = $documents->getSkippedVolumes()) {
            $this->stdout('Volumes that are not read: ' . implode(', ', $skipped) . PHP_EOL);
        }
        foreach ($documents->getProblems() as $problem) {
            $this->stdout("- {$problem['filename']} (asset {$problem['assetId']}): {$problem['message']}" . PHP_EOL, Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }
}

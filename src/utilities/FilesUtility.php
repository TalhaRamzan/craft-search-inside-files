<?php

namespace talharamzan\searchinsidefiles\utilities;

use Craft;
use craft\base\Utility;
use talharamzan\searchinsidefiles\Plugin;

class FilesUtility extends Utility
{
    public static function displayName(): string
    {
        return Craft::t('search-inside-files', 'Search Inside Files');
    }

    public static function id(): string
    {
        return 'search-inside-files';
    }

    public static function icon(): ?string
    {
        return 'file-magnifying-glass';
    }

    public static function contentHtml(): string
    {
        $documents = Plugin::getInstance()->documents;

        return Craft::$app->getView()->renderTemplate('search-inside-files/utility', [
            'counts' => $documents->getCounts(),
            'problems' => $documents->getProblems(),
            'skippedVolumes' => $documents->getSkippedVolumes(),
        ]);
    }
}

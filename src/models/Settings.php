<?php

namespace talharamzan\searchinsidefiles\models;

use Craft;
use craft\base\Model;
use craft\models\Volume;

class Settings extends Model
{
    /** Only volumes whose files have public URLs */
    public const VOLUMES_PUBLIC = 'public';
    /** Every volume, also the private ones */
    public const VOLUMES_ALL = '*';

    /** @var string|string[] One of the constants above, or a list of volume UIDs */
    public string|array $volumes = self::VOLUMES_PUBLIC;

    /** @var int Files bigger than this many megabytes are skipped */
    public int $maxFileSize = 20;

    public function setAttributes($values, $safeOnly = true): void
    {
        // The settings page posts the choice and the checkboxes together
        if (is_array($values) && isset($values['volumes']['mode']) && is_array($values['volumes'])) {
            ['mode' => $mode, 'uids' => $uids] = $values['volumes'] + ['uids' => []];
            // An empty checkbox list is posted as an empty string
            $values['volumes'] = $mode === 'custom' ? ($uids ?: []) : $mode;
        }
        parent::setAttributes($values, $safeOnly);
    }

    public function includesVolume(Volume $volume): bool
    {
        return match ($this->volumes) {
            self::VOLUMES_ALL => true,
            self::VOLUMES_PUBLIC => $volume->getFs()->hasUrls,
            default => in_array($volume->uid, (array)$this->volumes, true),
        };
    }

    protected function defineRules(): array
    {
        return [
            // Craft doesn't store empty lists, so the default would come back
            [['volumes'], 'required', 'message' => Craft::t('search-inside-files', 'Choose at least one volume.')],
            [['maxFileSize'], 'required'],
            [['maxFileSize'], 'integer', 'min' => 1, 'max' => 500],
        ];
    }
}

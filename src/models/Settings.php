<?php

namespace talharamzan\searchinsidefiles\models;

use craft\base\Model;

class Settings extends Model
{
    /** @var string|string[] '*' for every volume, or a list of volume UIDs */
    public string|array $volumes = '*';

    /** @var int Files bigger than this many megabytes are skipped */
    public int $maxFileSize = 20;

    public function setAttributes($values, $safeOnly = true): void
    {
        // An empty checkbox list is posted as an empty string
        if (is_array($values) && ($values['volumes'] ?? null) === '') {
            $values['volumes'] = [];
        }
        parent::setAttributes($values, $safeOnly);
    }

    protected function defineRules(): array
    {
        return [
            [['volumes'], 'safe'],
            [['maxFileSize'], 'required'],
            [['maxFileSize'], 'integer', 'min' => 1, 'max' => 500],
        ];
    }
}

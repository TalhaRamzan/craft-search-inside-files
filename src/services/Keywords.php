<?php

namespace talharamzan\searchinsidefiles\services;

use Craft;
use craft\base\Component;
use craft\db\Table;
use craft\events\IndexKeywordsEvent;
use craft\helpers\Db;
use talharamzan\searchinsidefiles\Plugin;
use yii\db\Expression;
use yii\db\Schema;

/**
 * Fits the text of long documents in Craft's search index.
 *
 * Craft cuts keywords off after about 62 KB on MySQL, and after about 2 KB on Postgres. On MySQL we
 * store each word of a longer text once, and use extra rows if even that doesn't fit. On Postgres
 * only the plain column is that small, so we write every word to the full-text column once Craft
 * has inserted the row.
 */
class Keywords extends Component
{
    /** Postgres allows 1 MB per row, including overhead */
    private const MAX_VECTOR_BYTES = 400_000;

    /** @var array<string,array{int,int,string}> */
    private array $pending = [];

    /** @var array<string,string> Text for the extra rows, by attribute */
    private array $overflow = [];

    public function handleIndexing(IndexKeywordsEvent $event): void
    {
        $key = $event->element->id . ':' . $event->element->siteId;

        // Craft has inserted the rows of the previous elements by now
        if ($this->pending && !isset($this->pending[$key])) {
            $this->flush();
        }

        if (in_array($event->attribute, Plugin::OVERFLOW_ATTRIBUTES, true)) {
            $event->keywords = $this->overflow[$event->attribute] ?? '';
            // Don't store empty rows
            $event->isValid = $event->keywords !== '';
            return;
        }
        if ($event->attribute !== Plugin::ATTRIBUTE) {
            return;
        }

        $this->overflow = [];
        if ($event->keywords === '') {
            $event->isValid = false;
            return;
        }

        // Neither database can index words this long
        $event->keywords = preg_replace('/\S{100}(?=\S)/u', '$0 ', $event->keywords) ?? $event->keywords;

        if (Craft::$app->getDb()->getIsPgsql()) {
            [$words] = $this->pack($this->uniqueWords($event->keywords), self::MAX_VECTOR_BYTES, 1);
            $this->pending[$key] = [$event->element->id, $event->element->siteId, $words];
            return;
        }

        $rows = $this->split($event->keywords, (int)(Db::getTextualColumnStorageCapacity(Schema::TYPE_TEXT) * 0.94));
        $event->keywords = array_shift($rows);
        foreach ($rows as $i => $row) {
            $this->overflow[Plugin::OVERFLOW_ATTRIBUTES[$i]] = $row;
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as [$elementId, $siteId, $words]) {
            Db::update(Table::SEARCHINDEX, [
                'keywords_vector' => new Expression("array_to_tsvector(string_to_array(:words, ' '))", [':words' => $words]),
            ], [
                'elementId' => $elementId,
                'siteId' => $siteId,
                'attribute' => Plugin::ATTRIBUTE,
            ], updateTimestamp: false);
        }
    }

    /**
     * Splits keywords over as few rows as possible.
     *
     * If they don't fit in one row, each word is stored once. The original start of the text is kept
     * if there is room, so phrases can be found in it.
     *
     * @return string[]
     */
    public function split(string $keywords, int $maxBytes): array
    {
        if (strlen($keywords) <= $maxBytes) {
            return [$keywords];
        }

        $rows = $this->pack($this->uniqueWords($keywords), $maxBytes, 1 + count(Plugin::OVERFLOW_ATTRIBUTES));
        if (count($rows) > 1) {
            return $rows;
        }

        $start = mb_strcut($keywords, 0, $maxBytes - strlen($rows[0]));
        $start = substr($start, 0, strrpos($start, ' ') ?: 0);
        $rest = array_diff($this->uniqueWords(substr($keywords, strlen($start))), $this->uniqueWords($start));

        return [trim($start . ' ' . implode(' ', $rest))];
    }

    /**
     * @param string[] $words
     * @return string[]
     */
    private function pack(array $words, int $maxBytes, int $maxRows): array
    {
        $rows = [''];
        $row = 0;
        foreach ($words as $word) {
            if (strlen($rows[$row]) + strlen($word) + 1 > $maxBytes) {
                if (++$row === $maxRows) {
                    break;
                }
                $rows[$row] = '';
            }
            $rows[$row] .= ($rows[$row] === '' ? '' : ' ') . $word;
        }

        return $rows;
    }

    /** @return string[] */
    private function uniqueWords(string $keywords): array
    {
        return array_map('strval', array_keys(array_fill_keys(preg_split('/ +/', $keywords, -1, PREG_SPLIT_NO_EMPTY), true)));
    }
}

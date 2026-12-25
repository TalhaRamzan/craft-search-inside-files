<?php

namespace talharamzan\searchinsidefiles\web\twig;

use craft\elements\Asset;
use craft\helpers\Html;
use Normalizer;
use talharamzan\searchinsidefiles\Plugin;
use Twig\Markup;

/**
 * craft.searchInsideFiles
 */
class Variable
{
    /** The text that was found in a file. */
    public function text(Asset $asset): string
    {
        $documents = Plugin::getInstance()->documents;

        return $documents->isEligible($asset) ? $documents->getText($asset->id) : '';
    }

    /** The part of a file that matches a search, with the words marked. Safe to output as is. */
    public function excerpt(Asset $asset, ?string $search, int $length = 200): Markup
    {
        // Accents become separate characters, so "cafe" can match "café" like it does in Craft's search
        $text = Normalizer::normalize(trim(preg_replace('/\s+/u', ' ', $this->text($asset))), Normalizer::FORM_D);
        $words = $this->words((string)$search);
        $pattern = $words ? '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map($this->wordPattern(...), $words)) . ')/iu' : null;

        $start = 0;
        if ($pattern && preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
            $position = mb_strlen(substr($text, 0, $match[0][1]));
            $start = max(0, $position - intdiv($length, 3));
            // Don't start in the middle of a word
            if ($start > 0) {
                $space = mb_strpos($text, ' ', $start);
                $start = $space !== false && $space < $position ? $space + 1 : $position;
            }
        }

        $excerpt = mb_substr($text, $start, $length);
        $cut = $start + $length < mb_strlen($text);
        if ($cut && ($space = mb_strrpos($excerpt, ' '))) {
            $excerpt = mb_substr($excerpt, 0, $space);
        }

        $html = '';
        $offset = 0;
        if ($pattern) {
            preg_match_all($pattern, $excerpt, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$word, $at]) {
                $html .= Html::encode(substr($excerpt, $offset, $at - $offset)) . '<mark>' . Html::encode($word) . '</mark>';
                $offset = $at + strlen($word);
            }
        }
        $html .= Html::encode(substr($excerpt, $offset));

        return new Markup(Normalizer::normalize(($start > 0 ? '…' : '') . $html . ($cut ? '…' : ''), Normalizer::FORM_C), 'UTF-8');
    }

    private function wordPattern(string $word): string
    {
        $letters = mb_str_split(preg_replace('/\p{M}/u', '', Normalizer::normalize($word, Normalizer::FORM_D)));

        return implode('', array_map(fn($letter) => preg_quote($letter, '/') . '\p{M}*', $letters));
    }

    /** @return string[] */
    private function words(string $search): array
    {
        preg_match_all('/(-?)(?:\w+:{1,2})?(?:"([^"]+)"|(\S+))/u', $search, $matches, PREG_SET_ORDER);
        $words = [];
        foreach ($matches as $match) {
            $word = trim(($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? ''), "*\"' \t");
            if ($match[1] === '' && $word !== '' && $word !== 'OR') {
                $words[] = $word;
            }
        }
        usort($words, fn($a, $b) => strlen($b) <=> strlen($a));

        return $words;
    }
}

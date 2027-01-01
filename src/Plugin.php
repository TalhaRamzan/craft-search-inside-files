<?php

namespace talharamzan\searchinsidefiles;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\elements\Asset;
use craft\events\DefineAttributeKeywordsEvent;
use craft\events\ElementEvent;
use craft\events\IndexKeywordsEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterElementSearchableAttributesEvent;
use craft\services\Elements;
use craft\services\ProjectConfig;
use craft\services\Search;
use craft\services\Utilities;
use craft\web\twig\variables\CraftVariable;
use talharamzan\searchinsidefiles\jobs\IndexAll;
use talharamzan\searchinsidefiles\models\Settings;
use talharamzan\searchinsidefiles\services\Documents;
use talharamzan\searchinsidefiles\services\Extractor;
use talharamzan\searchinsidefiles\services\Keywords;
use talharamzan\searchinsidefiles\utilities\FilesUtility;
use talharamzan\searchinsidefiles\web\twig\Variable;
use yii\base\Application;
use yii\base\Event;
use yii\queue\Queue;

/**
 * @property-read Documents $documents
 * @property-read Extractor $extractor
 * @property-read Keywords $keywords
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    /** The search attribute the text is stored under. Craft allows 25 characters. */
    public const ATTRIBUTE = 'filetext';
    /** Extra rows for very long files, only filled on MySQL */
    public const OVERFLOW_ATTRIBUTES = ['filetext2', 'filetext3'];

    public string $schemaVersion = '1.1.0';
    public bool $hasCpSettings = true;

    public static function config(): array
    {
        return [
            'components' => [
                'documents' => Documents::class,
                'extractor' => Extractor::class,
                'keywords' => Keywords::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        // Let Craft index a "filetext" attribute for assets
        Event::on(Asset::class, Element::EVENT_REGISTER_SEARCHABLE_ATTRIBUTES, function(RegisterElementSearchableAttributesEvent $e) {
            array_push($e->attributes, self::ATTRIBUTE, ...self::OVERFLOW_ATTRIBUTES);
        });
        Event::on(Asset::class, Element::EVENT_DEFINE_KEYWORDS, function(DefineAttributeKeywordsEvent $e) {
            if ($e->attribute === self::ATTRIBUTE) {
                /** @var Asset $asset */
                $asset = $e->sender;
                $e->keywords = $this->documents->isEligible($asset) ? $this->documents->getText($asset->id) : '';
                $e->handled = true;
            } elseif (in_array($e->attribute, self::OVERFLOW_ATTRIBUTES, true)) {
                // Filled by the keywords service
                $e->keywords = '';
                $e->handled = true;
            }
        });

        // Make long documents fit in the search index
        Event::on(Search::class, Search::EVENT_BEFORE_INDEX_KEYWORDS, fn(IndexKeywordsEvent $e) => $this->keywords->handleIndexing($e));
        Event::on(Queue::class, Queue::EVENT_AFTER_EXEC, fn() => $this->keywords->flush());
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, fn() => $this->keywords->flush());
        Craft::$app->on(Application::EVENT_AFTER_REQUEST, fn() => $this->keywords->flush());

        // Read new, replaced and moved files
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function(ElementEvent $e) {
            if ($e->element instanceof Asset && !$e->element->propagating) {
                $this->documents->queueIfNeeded($e->element);
            }
        });

        // A volume can become private or public later
        $recheck = function() {
            if ($this->getSettings()->volumes === Settings::VOLUMES_PUBLIC) {
                Craft::$app->getQueue()->push(new IndexAll());
            }
        };
        Craft::$app->getProjectConfig()
            ->onUpdate(ProjectConfig::PATH_FS . '.{uid}', $recheck)
            ->onUpdate(ProjectConfig::PATH_VOLUMES . '.{uid}', $recheck);

        Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, function(RegisterComponentTypesEvent $e) {
            $e->types[] = FilesUtility::class;
        });
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $e) {
            $e->sender->set('searchInsideFiles', Variable::class);
        });
    }

    public function afterSaveSettings(): void
    {
        parent::afterSaveSettings();
        Craft::$app->getQueue()->push(new IndexAll());
    }

    protected function afterInstall(): void
    {
        Craft::$app->getQueue()->push(new IndexAll());
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('search-inside-files/settings', [
            'settings' => $this->getSettings(),
            'volumes' => array_map(
                fn($volume) => [
                    'label' => $volume->getFs()->hasUrls ? $volume->name : Craft::t('search-inside-files', '{name} (private)', ['name' => $volume->name]),
                    'value' => $volume->uid,
                ],
                Craft::$app->getVolumes()->getAllVolumes()
            ),
        ]);
    }
}

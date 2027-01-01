<?php

namespace talharamzan\searchinsidefiles\migrations;

use Craft;
use craft\db\Migration;
use talharamzan\searchinsidefiles\jobs\IndexAll;

/**
 * Private volumes are no longer read unless someone chose them, so take their text out of the search index.
 */
class m270102_000000_public_volumes extends Migration
{
    public function safeUp(): bool
    {
        Craft::$app->getQueue()->push(new IndexAll());

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}

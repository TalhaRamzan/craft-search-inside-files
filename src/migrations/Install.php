<?php

namespace talharamzan\searchinsidefiles\migrations;

use craft\db\Migration;
use craft\db\Table;
use talharamzan\searchinsidefiles\Plugin;
use talharamzan\searchinsidefiles\services\Documents;

class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(Documents::TABLE, [
            'assetId' => $this->integer()->notNull(),
            'fileStamp' => $this->string()->notNull(),
            'status' => $this->string(20)->notNull(),
            'message' => $this->text(),
            'text' => $this->mediumText(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[assetId]])',
        ]);
        $this->createIndex(null, Documents::TABLE, ['status']);
        $this->addForeignKey(null, Documents::TABLE, ['assetId'], Table::ASSETS, ['id'], 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Documents::TABLE);
        $this->delete(Table::SEARCHINDEX, ['attribute' => [Plugin::ATTRIBUTE, ...Plugin::OVERFLOW_ATTRIBUTES]]);

        return true;
    }
}

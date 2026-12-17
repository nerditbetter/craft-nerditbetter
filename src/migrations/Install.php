<?php
/**
 * nerditbetter® for Craft CMS
 *
 * @author    Markus Antoni
 * @copyright Copyright (c) 2026 Markus Antoni
 * @license   Proprietary
 * @link      https://github.com/nerditbetter/craft-nerditbetter
 * @link      https://nerditbetter.com
 */

namespace nerditbetter\craft\migrations;

use craft\db\Migration;

/**
 * Creates the event log for the tracking collector.
 *
 * @author Markus Antoni
 */
class Install extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $table = '{{%nerditbetter_tracking_events}}';
        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'eventId' => $this->string(36)->notNull(),
            'body' => $this->text()->notNull(),
            'status' => $this->string(16)->notNull()->defaultValue('pending'),
            'attempts' => $this->integer()->notNull()->defaultValue(0),
            'availableAt' => $this->dateTime(),
            'httpStatus' => $this->smallInteger(),
            'reason' => $this->string(32),
            'response' => $this->text(),
            'instruction' => $this->text(),
            'instructionDone' => $this->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
        ]);
        $this->createIndex(null, $table, 'eventId', false);
        $this->createIndex(null, $table, ['status', 'availableAt'], false);

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%nerditbetter_tracking_events}}');
        return true;
    }
}

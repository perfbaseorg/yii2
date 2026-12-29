<?php

declare(strict_types=1);

namespace Perfbase\Yii2\migrations;

use Perfbase\Yii2\Buffer\DatabaseBuffer;
use Perfbase\Yii2\PerfbaseComponent;
use yii\db\Connection;
use yii\db\Migration;

/**
 * The table of traces that wait for `yii perfbase/sync` (sending mode
 * "database"). It takes its connection and name from the component.
 */
class M261229000000CreatePerfbaseTraces extends Migration
{
    /** @var string */
    public $table = DatabaseBuffer::TABLE;

    public function init(): void
    {
        $component = PerfbaseComponent::current();

        if ($component !== null) {
            $buffer = new DatabaseBuffer($component->getConfig()['sending']);
            $this->db = $buffer->db();
            $this->table = $buffer->table();
        }

        parent::init();
    }

    public function safeUp()
    {
        /** @var Connection $db Older Yii versions declare the property less precisely */
        $db = $this->db;

        // MySQL's TEXT holds only 64 kB.
        $payload = $db->driverName === 'mysql'
            ? $db->getSchema()->createColumnSchemaBuilder('longtext')
            : $this->text();

        $this->createTable($this->table, [
            'id' => $this->bigPrimaryKey(),
            'uuid' => $this->string(36)->notNull(),
            'payload' => $payload->notNull(),
            'extension_version' => $this->string(64)->notNull(),
            'wire_version' => $this->smallInteger()->notNull(),
            'created_at' => $this->string(20)->notNull(),
            'size' => $this->integer()->notNull(),
            'claim' => $this->string(32),
            'claimed_until' => $this->bigInteger(),
        ]);

        // Index names are one per database on PostgreSQL and SQLite.
        $name = preg_replace('/\W/', '_', $db->getSchema()->getRawTableName($this->table));
        $this->createIndex("idx_{$name}_claim", $this->table, 'claim');
        // The order of sending.
        $this->createIndex("idx_{$name}_order", $this->table, ['created_at', 'id']);
    }

    public function safeDown()
    {
        $this->dropTable($this->table);
    }
}

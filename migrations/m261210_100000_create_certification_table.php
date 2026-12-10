<?php

use yii\db\Migration;

/**
 * SIP-047: certificazioni BlockCert inviate dal wallet. Solo stato di lavoro (transazione inviata, registrazione in
 * BlockCert riuscita o da ripetere): lo storico si consulta su BlockCert. Nessun dato da importare dalla v1.
 */
class m261210_100000_create_certification_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('certification', [
            'id'            => $this->primaryKey(),
            'id_user'       => $this->integer()->notNull(),
            'request_id'    => $this->integer()->unsigned()->notNull(),
            'title'         => $this->string(255)->notNull(),
            'document_hash' => $this->char(64)->notNull(),
            'tx_hash'       => $this->char(66)->notNull(),
            'status'        => $this->string(16)->notNull(),
            'created_at'    => $this->integer()->notNull(),
            'updated_at'    => $this->integer()->notNull(),
        ]);
        $this->createIndex('idx_certification_user_status', 'certification', ['id_user', 'status']);
        $this->createIndex('uq_certification_tx_hash', 'certification', 'tx_hash', true);
    }

    public function safeDown()
    {
        $this->dropTable('certification');
    }
}

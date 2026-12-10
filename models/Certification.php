<?php

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * Certificazione BlockCert inviata dal wallet (SIP-047): stato di lavoro, non storico.
 *
 * @property int $id
 * @property int $id_user
 * @property int $request_id id della richiesta in BlockCert
 * @property string $title
 * @property string $document_hash SHA-256 del documento, esadecimale minuscolo
 * @property string $tx_hash
 * @property string $status sent (transazione inviata, BlockCert da aggiornare) | registered (hash registrato in BlockCert)
 * @property int $created_at
 * @property int $updated_at
 */
class Certification extends ActiveRecord
{
    public const STATUS_SENT = 'sent';
    public const STATUS_REGISTERED = 'registered';

    public static function tableName()
    {
        return 'certification';
    }

    public function behaviors()
    {
        return [TimestampBehavior::class];
    }

    public function rules()
    {
        return [
            [['id_user', 'request_id', 'title', 'document_hash', 'tx_hash', 'status'], 'required'],
            [['id_user', 'request_id'], 'integer', 'min' => 1],
            ['title', 'string', 'max' => 255],
            ['document_hash', 'match', 'pattern' => '/^[0-9a-f]{64}$/D'],
            ['tx_hash', 'match', 'pattern' => '/^0x[0-9a-f]{64}$/D'],
            ['status', 'in', 'range' => [self::STATUS_SENT, self::STATUS_REGISTERED]],
        ];
    }
}

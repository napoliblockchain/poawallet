<?php

namespace app\components;

use Yii;

/**
 * Una sola operazione firmata alla volta per utente (SIP-047, decisione 4), tra invii di TTS e certificazioni.
 * Il server prepara i campi della transazione e li tiene qui per 5 minuti; una nuova preparazione sostituisce quella
 * precedente, che non si può più inviare. Così due transazioni dello stesso utente non prendono lo stesso nonce.
 */
class SigningSlot
{
    public const TTL = 300;

    /** Apre l'operazione dell'utente con i dati preparati e restituisce il suo id; quella precedente decade. */
    public static function open(int $userId, string $kind, array $data): string
    {
        $id = bin2hex(random_bytes(16));
        Yii::$app->cache->set(self::key($userId), ['id' => $id, 'kind' => $kind, 'data' => $data], self::TTL);
        return $id;
    }

    /**
     * Dati preparati se $id è l'operazione in corso dell'utente e del tipo indicato; l'operazione si chiude subito
     * (una sola volta per id, anche se la firma poi è sbagliata). Null se scaduta, sostituita o di un altro tipo.
     */
    public static function take(int $userId, $id, string $kind): ?array
    {
        if (!is_string($id) || preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
            return null;
        }
        $slot = Yii::$app->cache->get(self::key($userId));
        if (!is_array($slot) || !hash_equals((string) ($slot['id'] ?? ''), $id) || ($slot['kind'] ?? null) !== $kind) {
            return null;
        }
        Yii::$app->cache->delete(self::key($userId));
        return $slot['data'];
    }

    private static function key(int $userId): string
    {
        return 'signing-slot:' . $userId;
    }
}

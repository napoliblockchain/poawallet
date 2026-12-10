<?php

namespace app\components;

use Yii;

/**
 * Sessione BlockCert dell'utente, solo sul server (SIP-047): in cache, cifrata e legata all'utente, valida per
 * l'indirizzo con cui è stata aperta. Mai inviata al browser. BlockCert la tiene 8 ore: qui un po' meno.
 */
class BlockCertSession
{
    public const LIFETIME = 8 * 3600 - 600;

    public static function store(int $userId, string $address, string $token): void
    {
        $value = WebApp::encryptForUser(json_encode(['address' => strtolower($address), 'token' => $token]), $userId);
        Yii::$app->cache->set(self::key($userId), $value, self::LIFETIME);
    }

    /** Token della sessione aperta con questo indirizzo; null se manca, è scaduta o l'indirizzo è cambiato. */
    public static function get(int $userId, string $address): ?string
    {
        $stored = Yii::$app->cache->get(self::key($userId));
        $plain = is_string($stored) ? WebApp::decryptForUser($stored, $userId) : null;
        $data = $plain === null || $plain['legacy'] ? null : json_decode($plain['value'], true);
        if (!is_array($data) || !is_string($data['token'] ?? null) || ($data['address'] ?? null) !== strtolower($address)) {
            return null;
        }
        return $data['token'];
    }

    public static function clear(int $userId): void
    {
        Yii::$app->cache->delete(self::key($userId));
    }

    private static function key(int $userId): string
    {
        return 'blockcert-session:' . $userId;
    }
}

<?php

namespace app\components;

use yii\base\InvalidConfigException;

/**
 * BlockCert per la certificazione dei documenti (SIP-047), solo da variabili d'ambiente:
 * BLOCKCERT_URL (origine https, senza percorso), BLOCKCERT_REGISTRY_ADDRESS (contratto di registro sulla chain
 * del wallet), BLOCKCERT_SERVICE_TOKEN_FILE (file privato con la credenziale del wallet presso BlockCert).
 * Senza BLOCKCERT_URL la funzione è spenta; configurata a metà è un errore (mai una configurazione incompleta).
 * Il contratto configurato qui è il riferimento dei controlli nel browser, non quello che risponde BlockCert.
 */
final class BlockCertConfig
{
    /** @throws InvalidConfigException se la configurazione è presente ma incompleta o non valida */
    public static function get(): ?object
    {
        $url = self::env('BLOCKCERT_URL');
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])
            || preg_match('/^[a-z0-9.-]+$/D', $parts['host']) !== 1 || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new InvalidConfigException('BLOCKCERT_URL must be an https origin without path.');
        }
        $domain = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $registry = self::env('BLOCKCERT_REGISTRY_ADDRESS');
        if (preg_match('/^0x[0-9a-fA-F]{40}$/D', $registry) !== 1) {
            throw new InvalidConfigException('BLOCKCERT_REGISTRY_ADDRESS is missing or invalid.');
        }
        $file = self::env('BLOCKCERT_SERVICE_TOKEN_FILE');
        $token = $file !== '' && is_file($file) && is_readable($file) ? trim((string) file_get_contents($file)) : '';
        if (preg_match('/^[\x21-\x7e]{32,256}$/D', $token) !== 1) {
            throw new InvalidConfigException('BLOCKCERT_SERVICE_TOKEN_FILE is missing or invalid.');
        }

        return (object) [
            'origin' => 'https://' . $domain,
            'domain' => $domain,
            'registry' => strtolower($registry),
            'token' => $token,
        ];
    }

    /** Certificazione accesa (URL di BlockCert impostato): per mostrare la voce di menu senza leggere il segreto. */
    public static function enabled(): bool
    {
        return self::env('BLOCKCERT_URL') !== '';
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        return $value === false ? '' : trim($value);
    }
}

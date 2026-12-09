<?php

namespace app\components;

use Yii;
use yii\web\View;

/**
 * View del wallet con Content-Security-Policy (SIP-045 passo E): script solo dal sito o con il nonce della pagina.
 * Gli script registrati con registerJs ricevono il nonce qui; uno script scritto a mano nella vista usa cspNonce().
 * Niente 'unsafe-inline' ne 'unsafe-eval' per gli script: un'iniezione HTML non può eseguire codice che
 * leggerebbe la chiave sbloccata durante la firma.
 */
class WalletView extends View
{
    private ?string $nonce = null;

    public function cspNonce(): string
    {
        return $this->nonce ??= bin2hex(random_bytes(16));
    }

    public static function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            // attributi style e stili dei componenti Bootstrap: gli stili non eseguono codice
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "media-src 'self' blob:",
            "worker-src 'self'",
            "manifest-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);
    }

    protected function renderHeadHtml()
    {
        $this->sendPolicy();
        return $this->withNonce(parent::renderHeadHtml());
    }

    protected function renderBodyBeginHtml()
    {
        return $this->withNonce(parent::renderBodyBeginHtml());
    }

    protected function renderBodyEndHtml($ajaxMode)
    {
        $this->sendPolicy();
        return $this->withNonce(parent::renderBodyEndHtml($ajaxMode));
    }

    private function sendPolicy(): void
    {
        $response = Yii::$app->response;
        if ($response instanceof \yii\web\Response) {
            $response->headers->set('Content-Security-Policy', self::policy($this->cspNonce()));
        }
    }

    /** nonce sui tag script generati da Yii (blocchi registerJs e file): stesso valore per tutta la pagina */
    private function withNonce(string $html): string
    {
        return preg_replace('/<script(?=[\s>])(?![^>]*\snonce=)/i', '<script nonce="' . $this->cspNonce() . '"', $html);
    }
}

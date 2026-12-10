<?php

namespace app\components;

use Yii;
use yii\httpclient\Client;
use yii\httpclient\CurlTransport;
use yii\httpclient\Response;

/**
 * Client di BlockCert dal server del wallet (SIP-047): il browser non chiama BlockCert.
 * Ogni richiesta porta la credenziale del wallet (Bearer); la sessione BlockCert dell'utente resta sul server.
 * Credenziale e sessione non finiscono mai in eccezioni, log o risposte.
 */
class BlockCertClient
{
    /** cookie di sessione di BlockCert (`__Host-`: solo https, percorso /) */
    public const SESSION_COOKIE = '__Host-bc_session';

    private Client $http;

    /** @param object $config da BlockCertConfig::get(); $transport solo per i test */
    public function __construct(private object $config, $transport = null)
    {
        $this->http = new Client([
            'baseUrl' => $config->origin,
            'transport' => $transport ?? CurlTransport::class,
            'requestConfig' => [
                'format' => Client::FORMAT_JSON,
                'options' => ['timeout' => 10, 'followLocation' => false, 'sslVerifyPeer' => true],
            ],
            'responseConfig' => ['format' => Client::FORMAT_JSON],
        ]);
    }

    /**
     * Messaggio di accesso (Sign-In with Ethereum) per l'indirizzo dell'utente, nella sua lingua.
     * @throws BlockCertException
     */
    public function signInMessage(string $address, int $chainId, string $language): string
    {
        $data = $this->call('/auth/nonce', ['address' => $address, 'chainId' => $chainId], null, $language)['data'];
        $message = $data['message'] ?? null;
        if (!is_string($message) || $message === '' || strlen($message) > 2000) {
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        return $message;
    }

    /**
     * Accesso con il messaggio firmato nel browser: restituisce il token di sessione BlockCert.
     * @throws BlockCertException
     */
    public function signIn(string $message, string $signature): string
    {
        $response = $this->call('/auth/verify', ['message' => $message, 'signature' => $signature], null, null)['response'];
        $cookie = $response->getCookies()->get(self::SESSION_COOKIE);
        $token = $cookie === null ? '' : (string) $cookie->value;
        if (preg_match('/^[\x21-\x7e]{16,512}$/D', $token) !== 1) {
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        return $token;
    }

    /**
     * @return array{response: Response, data: array}
     * @throws BlockCertException
     */
    private function call(string $path, array $json, ?string $session, ?string $language): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->config->token, 'Accept' => 'application/json'];
        if ($language !== null) {
            $headers['Accept-Language'] = substr($language, 0, 2);
        }
        $request = $this->http->post($path, $json, $headers);
        if ($session !== null) {
            $request->addCookies([['name' => self::SESSION_COOKIE, 'value' => $session]]);
        }
        try {
            $response = $request->send();
            $status = (int) $response->statusCode;
            $data = $response->data;
        } catch (\Throwable $e) {
            // solo la classe: il messaggio di curl può contenere l'URL, mai la credenziale
            Yii::warning('BlockCert not reachable: ' . get_class($e), __METHOD__);
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        if ($status === 429) {
            throw new BlockCertException(BlockCertException::RATE_LIMITED);
        }
        if (in_array($status, [400, 401, 403, 409, 422], true)) {
            throw new BlockCertException(BlockCertException::REJECTED, $status);
        }
        if ($status !== 200 || !is_array($data) || ($data['ok'] ?? false) !== true) {
            Yii::warning('BlockCert unexpected answer: HTTP ' . $status, __METHOD__);
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        return ['response' => $response, 'data' => $data];
    }
}

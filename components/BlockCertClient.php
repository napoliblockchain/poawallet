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

    /** tipo di documento "Generic" di BlockCert: primo tipo di sistema (migrazione iniziale), unico nel primo rilascio */
    public const GENERIC_TYPE_ID = 1;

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
     * Richiesta di certificazione (tipo "Generic") per l'impronta del documento: id della richiesta in BlockCert.
     * Stesso documento già certificato o in attesa con questo wallet: BlockCertException REJECTED, stato 409.
     * @throws BlockCertException
     */
    public function createRequest(string $session, string $title, string $documentHash, string $chain, string $language): int
    {
        $data = $this->call('/certifications', [
            'title' => $title, 'documentTypeId' => self::GENERIC_TYPE_ID, 'documentHash' => $documentHash, 'chainId' => $chain,
        ], $session, $language)['data'];
        return self::requestId($data['requestId'] ?? null);
    }

    /**
     * Transazione certify da firmare per la richiesta, come la prepara BlockCert (il chiamante la controlla tutta).
     * Null se BlockCert ha trovato la certificazione già sulla chain e l'ha collegata alla richiesta.
     * @return array{from: string, to: string, value: string, data: string, chainId: string}|null
     * @throws BlockCertException
     */
    public function prepareTx(string $session, int $requestId, string $language): ?array
    {
        $data = $this->call('/certifications/' . $requestId . '/tx', [], $session, $language)['data'];
        if (($data['recovered'] ?? false) === true) {
            return null;
        }
        $tx = $data['tx'] ?? null;
        $fields = ['from', 'to', 'value', 'data', 'chainId'];
        if (!is_array($tx) || count(array_filter($fields, static fn($f) => is_string($tx[$f] ?? null))) !== count($fields)) {
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        return array_intersect_key($tx, array_flip($fields));
    }

    /**
     * Hash della transazione inviata, registrato nella richiesta (BlockCert poi controlla la ricevuta).
     * @throws BlockCertException
     */
    public function submitTx(string $session, int $requestId, string $txHash): void
    {
        $this->call('/certifications/' . $requestId . '/submit', ['txHash' => $txHash], $session, null);
    }

    /** stati di una richiesta in BlockCert */
    public const STATUSES = ['awaiting_user_tx', 'pending_confirmation', 'confirmed', 'failed'];

    /**
     * Stato della richiesta; BlockCert, quando è il momento, rilegge prima la ricevuta sulla chain.
     * @throws BlockCertException
     */
    public function check(string $session, int $requestId): string
    {
        $status = $this->call('/certifications/' . $requestId . '/check', [], $session, null)['data']['status'] ?? null;
        if (!in_array($status, self::STATUSES, true)) {
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        return $status;
    }

    /** testi dell'attestato PDF, tradotti da BlockCert nella lingua dell'utente */
    public const ATTESTATION_LABELS = ['title', 'subtitle', 'sectionDocument', 'documentTitle', 'documentType', 'fingerprint',
        'sectionCertification', 'certifiedAt', 'certificationId', 'certifier', 'sectionBlockchain', 'network', 'contract',
        'transaction', 'block', 'verifyTitle', 'verifySteps', 'noteTitle', 'noteText', 'generatedOn', 'fileName'];

    /**
     * Dati e testi dell'attestato di una certificazione confermata (il PDF si costruisce nel browser).
     * BlockCert lo rilascia solo dopo aver ricontrollato la certificazione sul contratto.
     * Solo i campi attesi, ognuno col suo formato: il resto della risposta non passa.
     * @return array{locale: string, data: array, labels: array<string, string>}
     * @throws BlockCertException
     */
    public function attestation(string $session, int $requestId, string $language): array
    {
        $answer = $this->call('/certifications/' . $requestId . '/attestation', null, $session, $language)['data'];
        $data = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        $labels = is_array($answer['labels'] ?? null) ? $answer['labels'] : [];
        $text = static fn($v, int $max) => is_string($v) && $v !== '' && strlen($v) <= $max && preg_match('/^[^\p{Cc}]*$/u', $v) === 1;
        $hex = static fn($v, int $length) => is_string($v) && preg_match('/^0x[0-9a-fA-F]{' . $length . '}$/D', $v) === 1;
        $url = static fn($v) => is_string($v) && strlen($v) <= 512 && preg_match('~^https://[^\s"<>]+$~D', $v) === 1;
        $valid = $text($answer['locale'] ?? null, 8)
            && is_int($data['requestId'] ?? null) && $data['requestId'] === $requestId
            && $text($data['title'] ?? null, 255) && $text($data['documentType'] ?? null, 255)
            && is_string($data['documentHash'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $data['documentHash']) === 1
            && $hex($data['walletAddress'] ?? null, 40) && $hex($data['contractAddress'] ?? null, 40) && $hex($data['txHash'] ?? null, 64)
            && $text($data['chainId'] ?? null, 64) && $text($data['chainName'] ?? null, 255) && is_int($data['numericChainId'] ?? null)
            && (($data['blockNumber'] ?? null) === null || is_int($data['blockNumber'])) && is_int($data['certifiedAt'] ?? null)
            && is_string($data['certificationId'] ?? null) && preg_match('/^[0-9]{1,78}$/D', $data['certificationId']) === 1
            && $url($data['verifyUrl'] ?? null) && (($data['explorerUrl'] ?? null) === null || $url($data['explorerUrl']));
        foreach (self::ATTESTATION_LABELS as $key) {
            $valid = $valid && $text($labels[$key] ?? null, 1000);
        }
        if (!$valid) {
            Yii::warning('BlockCert attestation not in the expected format', __METHOD__);
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        $fields = ['requestId', 'title', 'documentType', 'documentHash', 'walletAddress', 'chainId', 'chainName', 'numericChainId',
            'contractAddress', 'txHash', 'blockNumber', 'certifiedAt', 'certificationId', 'verifyUrl', 'explorerUrl'];
        return [
            'locale' => $answer['locale'],
            'data' => array_intersect_key($data + ['blockNumber' => null, 'explorerUrl' => null], array_flip($fields)),
            'labels' => array_intersect_key($labels, array_flip(self::ATTESTATION_LABELS)),
        ];
    }

    private static function requestId($value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        return $value;
    }

    /**
     * @return array{response: Response, data: array}
     * @throws BlockCertException
     */
    /** $json null: richiesta GET (sola lettura), altrimenti POST con il corpo JSON */
    private function call(string $path, ?array $json, ?string $session, ?string $language): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->config->token, 'Accept' => 'application/json'];
        if ($language !== null) {
            $headers['Accept-Language'] = substr($language, 0, 2);
        }
        $request = $json === null ? $this->http->get($path, null, $headers) : $this->http->post($path, $json, $headers);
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
        if ($status === 401 && $session !== null) {
            throw new BlockCertException(BlockCertException::SESSION_EXPIRED, $status);
        }
        if (in_array($status, [400, 401, 403, 404, 409, 422], true)) {
            throw new BlockCertException(BlockCertException::REJECTED, $status);
        }
        if ($status !== 200 || !is_array($data) || ($data['ok'] ?? false) !== true) {
            Yii::warning('BlockCert unexpected answer: HTTP ' . $status, __METHOD__);
            throw new BlockCertException(BlockCertException::UNAVAILABLE);
        }
        return ['response' => $response, 'data' => $data];
    }
}

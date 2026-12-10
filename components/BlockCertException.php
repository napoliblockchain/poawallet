<?php

namespace app\components;

/** Errore di BlockCert senza dettagli della risposta: il motivo basta per il messaggio all'utente. */
class BlockCertException extends \RuntimeException
{
    public const UNAVAILABLE = 'unavailable';
    public const RATE_LIMITED = 'rate_limited';
    public const REJECTED = 'rejected';
    /** sessione BlockCert scaduta o revocata: serve un nuovo accesso */
    public const SESSION_EXPIRED = 'session_expired';

    public function __construct(public readonly string $reason, public readonly int $status = 0)
    {
        parent::__construct('BlockCert: ' . $reason);
    }
}

<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/** KrossKomm a refusé un envoi, ou n'a pas pu être joint. */
final class PushFailed extends \RuntimeException
{
    /** Vrai si recommencer plus tard a un sens (panne, délai, trop d'envois). */
    public readonly bool $retryable;

    /**
     * @param int $status Statut HTTP, ou 0 si KrossKomm n'a pas répondu.
     * @param array<string, list<string>> $fieldErrors Pour un refus 400 : `"1.amount_ht" => ["too_many_decimals"]`.
     * @param int $alreadySent Ventes déjà enregistrées par des envois précédents du même appel.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly array $fieldErrors = [],
        public readonly int $alreadySent = 0,
    ) {
        parent::__construct(
            'Envoi refusé par KrossKomm (' . ($status ?: 'pas de réponse') . ', ' . $errorCode . ').'
        );
        $this->retryable = $status === 0 || $status === 429 || $status >= 500;
    }
}

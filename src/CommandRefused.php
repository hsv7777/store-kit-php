<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * À lever depuis un gestionnaire pour **refuser** une demande de KrossKomm
 * (réponse documentée `{"status": "error", "code": …}`). Le code est réduit à
 * des lettres, chiffres et `_` : jamais de valeur reçue dans une réponse.
 */
class CommandRefused extends \RuntimeException
{
    public readonly string $refusalCode;

    public function __construct(string $code)
    {
        parent::__construct($code);
        $cleaned = substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower($code)), 0, 40);
        $this->refusalCode = $cleaned !== '' ? $cleaned : 'refused';
    }
}

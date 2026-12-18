<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/** Ce que KrossKomm demande pour un code : identique pour les quatre demandes. */
final class CodeCommand
{
    public function __construct(
        /** Le code promo, en majuscules (`LEA-10`). */
        public readonly string $code,
        /** Référence KrossKomm du code (`KK:…`), à conserver avec lui dans la boutique. */
        public readonly string $reference,
        /** Réduction pour l'acheteur, en points de base : 1000 = 10 %. */
        public readonly int $discountBps,
        public readonly \DateTimeImmutable $startsAt,
        public readonly \DateTimeImmutable $endsAt,
        /** Identifiant unique de la demande. */
        public readonly string $commandId,
    ) {
    }
}

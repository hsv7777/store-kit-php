<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * Ce que le site branche sur sa boutique. Partir de `NotImplementedStore` et
 * remplacer, une à une, les méthodes reliées à la boutique : une méthode non
 * remplacée refuse la demande (`not_implemented`) — jamais « fait » pour un
 * geste que la boutique n'a pas fait.
 *
 * Chaque méthode **fait** le geste dans la boutique, puis rend `'done'`. Pour
 * refuser une demande précise : `throw new CommandRefused('motif')`. Toute
 * autre exception est traitée comme une panne passagère (KrossKomm réessaiera).
 */
interface StoreHandlers
{
    /**
     * Créer le code, actif, avec sa réduction et ses dates. Si le code existe
     * déjà **et** porte `$command->reference` (déjà créé à la demande de
     * KrossKomm) : le remettre exactement dans cet état, puis `'done'`. S'il
     * existe sans avoir été demandé par KrossKomm : `'conflict'`, sans rien toucher.
     *
     * @return 'done'|'conflict'
     */
    public function createCode(CodeCommand $command): string;

    /** Désactiver le code, sans le supprimer. @return 'done' */
    public function suspendCode(CodeCommand $command): string;

    /** Réactiver le code **et** lui remettre la date de fin `endsAt`. @return 'done' */
    public function reactivateCode(CodeCommand $command): string;

    /** Arrêter définitivement le code. @return 'done' */
    public function endCode(CodeCommand $command): string;

    /**
     * Les ventes du code modifiées dans la fenêtre : cent au plus, toutes de
     * `$query->promoCode`, avec les six champs. S'il en reste, `next_cursor`
     * (500 caractères au plus) ; sinon `null`.
     *
     * @return array{orders: list<array<string,mixed>>, next_cursor?: ?string}
     */
    public function listOrders(ListOrdersQuery $query): array;
}

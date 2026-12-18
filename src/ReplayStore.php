<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * « N'exécuter chaque demande qu'une fois. » Une demande déjà reçue reçoit la
 * réponse déjà donnée. Une demande de plus de cinq minutes étant refusée, il
 * suffit de se souvenir des dix dernières minutes.
 *
 * La réservation d'un identifiant doit être **atomique** : une seule gagne.
 */
interface ReplayStore
{
    /**
     * `['state' => 'new']` : première réception, l'exécuter puis `complete`.
     * `['state' => 'answered', 'answer' => [...]]` : rendre cette réponse.
     * `['state' => 'in_progress']` : en cours d'exécution ailleurs.
     *
     * @return array{state: string, answer?: array<string,mixed>}
     */
    public function claim(string $commandId): array;

    /** @param array<string,mixed> $answer */
    public function complete(string $commandId, array $answer): void;

    /** Échec passager : oublier la réservation, pour qu'un renvoi soit exécuté. */
    public function release(string $commandId): void;
}

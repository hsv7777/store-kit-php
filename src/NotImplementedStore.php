<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/** Point de départ : chaque demande sur un code est refusée tant qu'elle n'est pas reliée. */
abstract class NotImplementedStore implements StoreHandlers
{
    public function createCode(CodeCommand $command): string
    {
        throw new NotImplemented();
    }

    public function suspendCode(CodeCommand $command): string
    {
        throw new NotImplemented();
    }

    public function reactivateCode(CodeCommand $command): string
    {
        throw new NotImplemented();
    }

    public function endCode(CodeCommand $command): string
    {
        throw new NotImplemented();
    }

    public function listOrders(ListOrdersQuery $query): array
    {
        throw new NotImplemented();
    }
}

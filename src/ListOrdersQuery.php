<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

final class ListOrdersQuery
{
    public function __construct(
        public readonly string $promoCode,
        public readonly \DateTimeImmutable $updatedSince,
        public readonly \DateTimeImmutable $updatedUntil,
        /** `null` la première fois ; ensuite le `next_cursor` que vous avez rendu. */
        public readonly ?string $cursor,
    ) {
    }
}

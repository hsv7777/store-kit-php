<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/** Des ventes sont refusées **avant** tout envoi : rien n'est parti. */
final class OrdersRejected extends \RuntimeException
{
    /** @param list<array{row:int, field:string, code:string}> $errors */
    public function __construct(public readonly array $errors)
    {
        $named = array_map(
            static fn (array $e): string => $e['row'] . '.' . $e['field'] . ' ' . $e['code'],
            array_slice($errors, 0, 5)
        );
        parent::__construct(
            'Ventes refusées avant l\'envoi : ' . implode(', ', $named) . (count($errors) > 5 ? '…' : '')
        );
    }
}

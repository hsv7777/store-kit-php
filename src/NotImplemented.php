<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/** Demande sur un code que le site n'a pas encore reliée à sa boutique. */
final class NotImplemented extends CommandRefused
{
    public function __construct()
    {
        parent::__construct('not_implemented');
    }
}

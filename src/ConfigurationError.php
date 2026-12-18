<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/** Réglage absent ou mal collé : levée au démarrage, jamais en silence. */
final class ConfigurationError extends \InvalidArgumentException
{
}

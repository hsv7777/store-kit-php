<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/** Clés Ed25519 : celle de KrossKomm (vérifier) et celle de la marque (signer). */
final class Keys
{
    public const SECRET_KEY_PREFIX = 'kksk_';

    /** Clé publique de KrossKomm (32 octets, base64), ou erreur de configuration. */
    public static function platformPublicKey(string $base64): string
    {
        $raw = base64_decode(trim($base64), true);
        if (!is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new ConfigurationError(
                'publicKey : coller la clé publique de KrossKomm (32 octets en base64), telle que l\'écran la donne.'
            );
        }
        return $raw;
    }

    /**
     * Clé secrète d'envoi : `kksk_` + base64url(graine ‖ partie publique),
     * 64 octets. La partie publique est recalculée depuis la graine et
     * comparée : une clé tronquée ou mal collée est refusée au démarrage.
     */
    public static function brandSecretKey(string $secretKey): string
    {
        $fail = static function (): never {
            throw new ConfigurationError(
                'secretKey : coller la clé secrète d\'envoi telle que KrossKomm l\'a montrée (elle commence par kksk_).'
            );
        };
        $secretKey = trim($secretKey);
        if (!str_starts_with($secretKey, self::SECRET_KEY_PREFIX)) {
            $fail();
        }
        $encoded = substr($secretKey, strlen(self::SECRET_KEY_PREFIX));
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $encoded) !== 1) {
            $fail();
        }
        try {
            $raw = sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            $fail();
        }
        if (strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            $fail();
        }
        $pair = sodium_crypto_sign_seed_keypair(substr($raw, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES));
        if (!hash_equals(sodium_crypto_sign_publickey($pair), substr($raw, 32))) {
            $fail();
        }
        return sodium_crypto_sign_secretkey($pair);
    }

    /** Ce qui est signé : l'horodatage, un point, puis le corps **brut**. */
    public static function signedMessage(string $timestamp, string $body): string
    {
        return $timestamp . '.' . $body;
    }

    public static function signatureIsValid(string $publicKey, string $timestamp, string $body, string $signatureBase64): bool
    {
        $signature = base64_decode($signatureBase64, true);
        if (!is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($signature, self::signedMessage($timestamp, $body), $publicKey);
        } catch (\SodiumException) {
            return false;
        }
    }

    public static function sign(string $secretKey, string $timestamp, string $body): string
    {
        return base64_encode(sodium_crypto_sign_detached(self::signedMessage($timestamp, $body), $secretKey));
    }
}

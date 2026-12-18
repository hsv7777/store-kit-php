<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * Contrôle d'une vente, **avant** de l'envoyer ou de la renvoyer à KrossKomm.
 *
 * Mêmes règles, mêmes codes et même ordre que le serveur
 * (`transmitted.validate_order`), prouvés par les vecteurs partagés. Une seule
 * différence, voulue : les devises ouvertes ne sont connues que du serveur ; le
 * module vérifie seulement qu'une devise est un code de trois lettres.
 *
 * **Aucune donnée de client.** Seuls six champs sont admis ; tout autre champ
 * est refusé, pas ignoré.
 */
final class Orders
{
    public const FIELDS = ['order_id', 'ordered_at', 'currency', 'amount_ht', 'promo_code', 'refunded_ht'];

    public const MAX_ORDERS_PER_PUSH = 100;
    public const MAX_ORDERS_PER_PAGE = 100;
    public const MAX_CURSOR_LENGTH = 500;
    public const MAX_ORDER_AMOUNT = '1000000';
    public const AMOUNT_DECIMALS = 2;
    public const MAX_ORDER_AGE_DAYS = 400;
    public const MAX_CLOCK_SKEW_SECONDS = 3600;
    public const COMMAND_MAX_AGE_SECONDS = 300;

    public const PROMO_CODE_PATTERN = '/^[A-Z0-9][A-Z0-9_-]{2,49}$/D';
    private const REQUIRED = ['amount_ht', 'currency', 'order_id', 'ordered_at', 'promo_code'];
    private const CUSTOMER_DATA_HINT = '/customer|client|buyer|acheteur|email|e_mail|mail|courriel|name|nom|prenom|address|adresse|phone|telephone|tel|billing|shipping|livraison|facturation|ip|city|ville|zip|postal|street|rue|country|pays|birth|naissance/i';
    private const ORDER_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9#._\/-]{0,63}$/D';
    private const CURRENCY_SHAPE = '/^[A-Z]{3}$/D';
    private const AMOUNT_TEXT = '/^\d+(\.\d+)?$/D';

    /**
     * Une vente → sa forme envoyée (six champs en texte), ou ses refus.
     *
     * @param int $nowMicro Heure de référence, en microsecondes.
     * @param bool $checkAge Ancienneté contrôlée à l'envoi seulement, jamais à la relecture.
     * @return array{order: ?array<string,string>, errors: list<array{row:int, field:string, code:string}>}
     */
    public static function validateOrder(mixed $raw, int $row, int $nowMicro, bool $checkAge): array
    {
        $errors = [];
        $fail = static function (string $field, string $code) use (&$errors, $row): void {
            $errors[] = ['row' => $row, 'field' => $field, 'code' => $code];
        };
        if (!is_array($raw) || array_is_list($raw)) {
            // Une liste (ou un tableau vide) n'est pas une vente.
            $fail('', 'invalid_order');
            return ['order' => null, 'errors' => $errors];
        }
        foreach (array_keys($raw) as $name) {
            $name = (string) $name;
            if (!in_array($name, self::FIELDS, true)) {
                $fail(function_exists('mb_substr') ? mb_substr($name, 0, 40) : substr($name, 0, 40), preg_match(self::CUSTOMER_DATA_HINT, $name) === 1 ? 'customer_data_refused' : 'unknown_field');
            }
        }
        foreach (self::FIELDS as $name) {
            $value = $raw[$name] ?? null;
            if (is_array($value) || (is_object($value) && !$value instanceof \DateTimeInterface)) {
                $fail($name, 'nested_value_refused');
            }
        }
        foreach (self::REQUIRED as $name) {
            if (self::isBlank($raw[$name] ?? null)) {
                $fail($name, 'required');
            }
        }
        if ($errors !== []) {
            return ['order' => null, 'errors' => $errors];
        }

        $orderId = self::scalarText($raw['order_id']);
        if ($orderId === null || preg_match(self::ORDER_ID_PATTERN, $orderId) !== 1) {
            $fail('order_id', 'invalid_order_id');
        }

        $rawMoment = $raw['ordered_at'];
        $orderedAt = $rawMoment instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($rawMoment)->format('Y-m-d\TH:i:s.uP')
            : (is_string($rawMoment) ? trim($rawMoment) : null);
        $moment = $orderedAt === null ? null : Moment::parse($orderedAt);
        if ($moment === null) {
            $fail('ordered_at', 'invalid_date');
        } elseif ($moment > $nowMicro + self::MAX_CLOCK_SKEW_SECONDS * 1_000_000) {
            $fail('ordered_at', 'date_in_future');
        } elseif ($checkAge && $moment < $nowMicro - self::MAX_ORDER_AGE_DAYS * 86_400 * 1_000_000) {
            $fail('ordered_at', 'date_too_old');
        }

        $currency = is_string($raw['currency']) ? strtoupper(trim($raw['currency'])) : '';
        if (preg_match(self::CURRENCY_SHAPE, $currency) !== 1) {
            $fail('currency', 'currency_not_available');
        }

        $amount = self::decimal($raw['amount_ht']);
        $amountProblem = self::amountError($amount);
        if ($amountProblem !== '') {
            $fail('amount_ht', $amountProblem);
        }

        $refunded = self::isBlank($raw['refunded_ht'] ?? null) ? '0' : self::decimal($raw['refunded_ht']);
        $refundedProblem = self::amountError($refunded);
        if ($refundedProblem !== '') {
            $fail('refunded_ht', $refundedProblem);
        } elseif ($amount !== null && $refunded !== null && $amountProblem === '' && self::compare($refunded, $amount) > 0) {
            $fail('refunded_ht', 'refund_exceeds_amount');
        }

        $code = is_string($raw['promo_code']) ? strtoupper(trim($raw['promo_code'])) : '';
        if (preg_match(self::PROMO_CODE_PATTERN, $code) !== 1) {
            $fail('promo_code', 'invalid_promo_code');
        }

        if ($errors !== [] || $orderId === null || $orderedAt === null || $amount === null || $refunded === null) {
            return ['order' => null, 'errors' => $errors];
        }
        return [
            'order' => [
                'order_id' => $orderId,
                'ordered_at' => $orderedAt,
                'currency' => $currency,
                'amount_ht' => $amount,
                'promo_code' => $code,
                'refunded_ht' => $refunded,
            ],
            'errors' => [],
        ];
    }

    /**
     * Toutes les ventes, ou aucune : une seule erreur refuse le lot (comme au serveur).
     *
     * @param list<mixed> $raws
     * @return list<array<string,string>>
     * @throws OrdersRejected
     */
    public static function validateOrders(array $raws, int $nowMicro, bool $checkAge): array
    {
        $orders = [];
        $errors = [];
        $seen = [];
        foreach (array_values($raws) as $index => $raw) {
            $row = $index + 1;
            $result = self::validateOrder($raw, $row, $nowMicro, $checkAge);
            array_push($errors, ...$result['errors']);
            if ($result['order'] !== null) {
                $id = $result['order']['order_id'];
                if (isset($seen[$id])) {
                    $errors[] = ['row' => $row, 'field' => 'order_id', 'code' => 'duplicate_in_batch'];
                }
                $seen[$id] = true;
                $orders[] = $result['order'];
            }
        }
        if ($errors !== []) {
            throw new OrdersRejected($errors);
        }
        return $orders;
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    private static function scalarText(mixed $value): ?string
    {
        if (is_string($value)) {
            return trim($value);
        }
        return is_int($value) ? (string) $value : null;
    }

    /** Montant exact en texte (`"49.90"`), ou `null`. Un nombre à virgule n'est jamais exact : refusé. */
    private static function decimal(mixed $raw): ?string
    {
        if (is_int($raw)) {
            return (string) $raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $text = trim($raw);
        return preg_match(self::AMOUNT_TEXT, $text) === 1 ? $text : null;
    }

    private static function amountError(?string $value): string
    {
        if ($value === null || str_starts_with($value, '-')) {
            return 'invalid_amount';
        }
        if (self::compare($value, self::MAX_ORDER_AMOUNT) > 0) {
            return 'amount_too_large';
        }
        $dot = strpos($value, '.');
        if ($dot !== false && strlen($value) - $dot - 1 > self::AMOUNT_DECIMALS) {
            return 'too_many_decimals';
        }
        return '';
    }

    /** Compare deux montants positifs écrits en texte, sans arrondi. */
    private static function compare(string $a, string $b): int
    {
        [$aWhole, $aFraction] = array_pad(explode('.', $a, 2), 2, '');
        [$bWhole, $bFraction] = array_pad(explode('.', $b, 2), 2, '');
        $aWhole = ltrim($aWhole, '0');
        $bWhole = ltrim($bWhole, '0');
        if (strlen($aWhole) !== strlen($bWhole)) {
            return strlen($aWhole) <=> strlen($bWhole);
        }
        $width = max(strlen($aFraction), strlen($bFraction));
        return strcmp($aWhole . str_pad($aFraction, $width, '0'), $bWhole . str_pad($bFraction, $width, '0')) <=> 0;
    }
}

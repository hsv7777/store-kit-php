<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * L'adresse technique du site : reçoit les demandes de KrossKomm, les vérifie,
 * les exécute une seule fois et répond exactement ce que KrossKomm attend.
 *
 * **Fail-closed.** Une signature fausse, un destinataire autre que la marque,
 * une heure à plus de cinq minutes, un corps illisible : refus `401`, rien
 * n'est exécuté. Une demande sur un code non reliée : refus `not_implemented`
 * — jamais « fait » pour un geste que la boutique n'a pas fait. Un gestionnaire
 * qui rend autre chose que ce qui est attendu : refus.
 */
final class CommandReceiver
{
    /** Une demande de KrossKomm tient en quelques kilo-octets : au-delà, refus. */
    public const MAX_BODY_BYTES = 65536;

    private const CODE_COMMANDS = [
        'create_code' => 'createCode',
        'suspend_code' => 'suspendCode',
        'reactivate_code' => 'reactivateCode',
        'end_code' => 'endCode',
    ];

    private readonly string $publicKey;
    private readonly string $audience;
    private readonly ReplayStore $replay;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var \Closure(\Throwable): void */
    private readonly \Closure $onHandlerError;

    /**
     * @param string $publicKey Clé publique de KrossKomm (base64), donnée par l'écran « Relier ma boutique ».
     * @param string $audience Identifiant de votre marque, donné par le même écran.
     * @param string|ReplayStore $replay Dossier propre au site, hors de la partie publique, où
     *     sont retenues les demandes déjà exécutées ; ou une mémoire partagée (`ReplayStore`).
     *     Jamais un dossier temporaire partagé par l'hébergement.
     * @param ?callable(): int $clock Horloge, en secondes (essais seulement).
     * @param ?callable(\Throwable): void $onHandlerError Prévenu d'une panne d'un gestionnaire (journal du site).
     */
    public function __construct(
        string $publicKey,
        string $audience,
        private readonly StoreHandlers $handlers,
        string|ReplayStore $replay,
        ?callable $clock = null,
        ?callable $onHandlerError = null,
    ) {
        $this->publicKey = Keys::platformPublicKey($publicKey);
        if (trim($audience) === '') {
            throw new ConfigurationError('audience : coller l\'identifiant de votre marque donné par KrossKomm.');
        }
        $this->audience = trim($audience);
        $this->replay = $replay instanceof ReplayStore ? $replay : new FileReplayStore($replay);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
        $this->onHandlerError = $onHandlerError !== null
            ? \Closure::fromCallable($onHandlerError)
            : static function (\Throwable $error): void {
            };
    }

    /**
     * Tout en un, pour un fichier PHP classique : lit la demande reçue, la
     * traite et envoie la réponse.
     */
    public function run(): void
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
        $headers = [
            'x-krosskomm-timestamp' => (string) ($_SERVER['HTTP_X_KROSSKOMM_TIMESTAMP'] ?? ''),
            'x-krosskomm-signature' => (string) ($_SERVER['HTTP_X_KROSSKOMM_SIGNATURE'] ?? ''),
        ];
        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        try {
            $result = $this->handle($method, $headers, $body);
        } catch (\Throwable $error) {
            ($this->onHandlerError)($error);
            $result = ['status' => 503, 'body' => self::refusal('temporarily_unavailable')];
        }
        http_response_code($result['status']);
        header('Content-Type: application/json');
        echo self::encode($result['body']);
    }

    /**
     * Vérifie puis exécute une demande ; rend le statut HTTP et la réponse à
     * envoyer en JSON (voir `encode`). Pour un cadriciel (Laravel, Symfony…) :
     * passer la méthode, les en-têtes et le corps **brut** de la requête.
     *
     * @param array<string, string|list<string>> $headers
     * @return array{status: int, body: array<string,mixed>}
     */
    public function handle(string $method, array $headers, string $rawBody): array
    {
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return ['status' => 403, 'body' => self::refusal('too_large')];
        }
        $demand = $this->verified($method, $headers, $rawBody);
        if ($demand === null) {
            return ['status' => 401, 'body' => self::refusal('refused')];
        }
        $commandId = $demand['command_id'] ?? null;
        if (!is_string($commandId) || $commandId === '' || strlen($commandId) > 200) {
            return ['status' => 200, 'body' => self::refusal('command_id_missing')];
        }
        $claim = $this->replay->claim($commandId);
        if ($claim['state'] === 'answered') {
            return ['status' => 200, 'body' => $claim['answer'] ?? self::refusal('in_progress')];
        }
        if ($claim['state'] !== 'new') {
            return ['status' => 200, 'body' => self::refusal('in_progress')];
        }
        try {
            $answer = $this->execute($demand, $commandId);
        } catch (\Throwable $error) {
            // Panne passagère : la réservation est oubliée, KrossKomm réessaiera.
            $this->replay->release($commandId);
            ($this->onHandlerError)($error);
            return ['status' => 503, 'body' => self::refusal('temporarily_unavailable')];
        }
        $this->replay->complete($commandId, $answer);
        return ['status' => 200, 'body' => $answer];
    }

    /** La réponse en JSON, telle qu'elle doit partir. @param array<string,mixed> $body */
    public static function encode(array $body): string
    {
        return (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Signature, heure, destinataire : la demande, ou `null` si un seul échoue.
     *
     * @param array<string, string|list<string>> $headers
     * @return ?array<string,mixed>
     */
    private function verified(string $method, array $headers, string $rawBody): ?array
    {
        if (strtoupper($method) !== 'POST') {
            return null;
        }
        $timestamp = self::header($headers, 'x-krosskomm-timestamp');
        $signature = self::header($headers, 'x-krosskomm-signature');
        if (preg_match('/^\d{1,12}$/D', $timestamp) !== 1) {
            return null;
        }
        if (abs(($this->clock)() - (int) $timestamp) > Orders::COMMAND_MAX_AGE_SECONDS) {
            return null;
        }
        if (!Keys::signatureIsValid($this->publicKey, $timestamp, $rawBody, $signature)) {
            return null;
        }
        try {
            $demand = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($demand) || ($demand !== [] && array_is_list($demand))) {
            return null;
        }
        return ($demand['audience'] ?? null) === $this->audience ? $demand : null;
    }

    /** @param array<string,mixed> $demand @return array<string,mixed> */
    private function execute(array $demand, string $commandId): array
    {
        $params = $demand['params'] ?? null;
        if (!is_array($params) || ($params !== [] && array_is_list($params))) {
            return self::refusal('invalid_params');
        }
        $command = $demand['command'] ?? null;
        try {
            if ($command === 'ping') {
                return ['status' => 'done', 'audience' => $this->audience];
            }
            if ($command === 'list_orders') {
                return $this->listOrders($params);
            }
            if (is_string($command) && isset(self::CODE_COMMANDS[$command])) {
                return $this->codeCommand($command, $params, $commandId);
            }
            return self::refusal('unknown_command');
        } catch (CommandRefused $refused) {
            return self::refusal($refused->refusalCode);
        }
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function codeCommand(string $command, array $params, string $commandId): array
    {
        $code = $params['code'] ?? null;
        $reference = $params['reference'] ?? null;
        $discount = $params['discount_bps'] ?? null;
        $startsAt = $params['starts_at'] ?? null;
        $endsAt = $params['ends_at'] ?? null;
        $starts = is_string($startsAt) ? Moment::parse($startsAt) : null;
        $ends = is_string($endsAt) ? Moment::parse($endsAt) : null;
        if (
            !is_string($code) || preg_match(Orders::PROMO_CODE_PATTERN, $code) !== 1
            || !is_string($reference) || $reference === '' || strlen($reference) > 100
            || !is_int($discount) || $discount < 1 || $discount > 10000
            || $starts === null || $ends === null
        ) {
            return self::refusal('invalid_params');
        }
        $input = new CodeCommand($code, $reference, $discount, self::date($starts), self::date($ends), $commandId);
        $method = self::CODE_COMMANDS[$command];
        $result = $this->handlers->{$method}($input);
        if ($command === 'create_code' && $result === 'conflict') {
            return ['status' => 'conflict'];
        }
        if ($result !== 'done') {
            return self::refusal('handler_invalid_result');
        }
        // La réponse redit exactement la demande : la date de fin telle que reçue.
        return $command === 'create_code' || $command === 'reactivate_code'
            ? ['status' => 'done', 'code' => $code, 'active' => true, 'ends_at' => $endsAt]
            : ['status' => 'done', 'code' => $code, 'active' => false];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function listOrders(array $params): array
    {
        $code = $params['promo_code'] ?? null;
        $since = is_string($params['updated_since'] ?? null) ? Moment::parse($params['updated_since']) : null;
        $until = is_string($params['updated_until'] ?? null) ? Moment::parse($params['updated_until']) : null;
        $cursor = $params['cursor'] ?? null;
        if (
            !is_string($code) || preg_match(Orders::PROMO_CODE_PATTERN, $code) !== 1
            || $since === null || $until === null
            || !($cursor === null || (is_string($cursor) && strlen($cursor) <= Orders::MAX_CURSOR_LENGTH))
        ) {
            return self::refusal('invalid_params');
        }
        $page = $this->handlers->listOrders(new ListOrdersQuery($code, self::date($since), self::date($until), $cursor));
        // Rien ne part d'une page douteuse : KrossKomm la refuserait en entier.
        $raws = $page['orders'] ?? null;
        if (!is_array($raws) || !array_is_list($raws) || count($raws) > Orders::MAX_ORDERS_PER_PAGE) {
            return self::refusal('invalid_orders');
        }
        try {
            $orders = Orders::validateOrders($raws, ($this->clock)() * 1_000_000, false);
        } catch (OrdersRejected) {
            return self::refusal('invalid_orders');
        }
        foreach ($orders as $order) {
            if ($order['promo_code'] !== $code) {
                return self::refusal('invalid_orders');
            }
        }
        // Fin de liste : `null`, absent ou texte vide — le serveur lit les trois comme « plus rien ».
        $next = $page['next_cursor'] ?? null;
        $next = $next === '' ? null : $next;
        if ($next !== null && (!is_string($next) || strlen($next) > Orders::MAX_CURSOR_LENGTH)) {
            return self::refusal('invalid_orders');
        }
        return ['status' => 'done', 'orders' => $orders, 'next_cursor' => $next];
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                if (is_array($value)) {
                    return count($value) === 1 ? (string) $value[0] : '';
                }
                return (string) $value;
            }
        }
        return '';
    }

    private static function date(int $micro): \DateTimeImmutable
    {
        $seconds = intdiv($micro, 1_000_000);
        $fraction = $micro % 1_000_000;
        return (new \DateTimeImmutable('@' . $seconds))->modify('+' . $fraction . ' microseconds');
    }

    /** @return array{status: string, code: string} */
    private static function refusal(string $code): array
    {
        return ['status' => 'error', 'code' => $code];
    }
}

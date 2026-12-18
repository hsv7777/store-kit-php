<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * Envoi des ventes à KrossKomm, signé avec la clé d'envoi de la marque.
 *
 * Les ventes sont contrôlées **avant** l'envoi (mêmes règles que le serveur) :
 * une vente refusée n'est jamais envoyée, et rien ne part d'un lot douteux.
 * Au-delà de cent ventes, plusieurs envois sont faits. Un renvoi ne crée jamais
 * de doublon chez KrossKomm : recommencer un envoi échoué est sans risque.
 */
final class OrderSender
{
    private readonly string $keyId;
    private readonly string $secretKey;
    private readonly string $endpoint;
    /** @var \Closure(string, array<string,string>, string): array{status:int, body:string} */
    private readonly \Closure $transport;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param string $keyId Identifiant de la clé d'envoi (`kkk_…`).
     * @param string $secretKey Clé secrète d'envoi (`kksk_…`) : sur le serveur du site uniquement.
     * @param string $endpoint Adresse d'envoi donnée par KrossKomm avec la clé.
     * @param ?callable(string, array<string,string>, string): array{status:int, body:string} $transport Essais seulement.
     * @param ?callable(): int $clock Horloge, en secondes (essais seulement).
     */
    public function __construct(
        string $keyId,
        string $secretKey,
        string $endpoint,
        ?callable $transport = null,
        ?callable $clock = null,
        private readonly int $timeoutSeconds = 30,
    ) {
        if (preg_match('/^kkk_[A-Za-z0-9]{1,36}$/D', trim($keyId)) !== 1) {
            throw new ConfigurationError('keyId : coller l\'identifiant de la clé d\'envoi (il commence par kkk_).');
        }
        $this->keyId = trim($keyId);
        $this->secretKey = Keys::brandSecretKey($secretKey);
        $endpoint = trim($endpoint);
        if (filter_var($endpoint, FILTER_VALIDATE_URL) === false || parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
            throw new ConfigurationError('endpoint : coller l\'adresse d\'envoi donnée par KrossKomm (https://…).');
        }
        $this->endpoint = $endpoint;
        $this->transport = $transport !== null ? \Closure::fromCallable($transport) : \Closure::fromCallable([$this, 'post']);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
    }

    /**
     * Contrôle puis envoie les ventes.
     *
     * @param list<array<string,mixed>> $orders Six champs par vente : `order_id`, `ordered_at`, `currency`, `amount_ht`, `promo_code`, `refunded_ht`.
     * @return array{created:int, updated:int, unchanged:int, ignored:int}
     * @throws OrdersRejected si une vente ne respecte pas les règles (rien n'est parti)
     * @throws PushFailed si KrossKomm refuse ou ne répond pas
     */
    public function send(array $orders): array
    {
        $checked = Orders::validateOrders($orders, ($this->clock)() * 1_000_000, true);
        $total = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'ignored' => 0];
        foreach (array_chunk($checked, Orders::MAX_ORDERS_PER_PUSH) as $batch) {
            $result = $this->sendBatch($batch, array_sum($total));
            foreach ($total as $name => $count) {
                $total[$name] = $count + $result[$name];
            }
        }
        return $total;
    }

    /**
     * Le corps exact d'un envoi : champs dans un ordre fixe, sans espace.
     *
     * @param list<array<string,string>> $orders
     */
    public static function body(array $orders): string
    {
        $ordered = array_map(
            static fn (array $order): array => array_combine(
                Orders::FIELDS,
                array_map(static fn (string $field): string => $order[$field], Orders::FIELDS)
            ),
            $orders
        );
        return (string) json_encode(['orders' => $ordered], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Un envoi signé : corps et en-têtes, sans l'envoyer.
     *
     * @param list<array<string,string>> $orders
     * @return array{body: string, headers: array<string,string>}
     */
    public function signedRequest(array $orders): array
    {
        $body = self::body($orders);
        $timestamp = (string) ($this->clock)();
        return [
            'body' => $body,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-KrossKomm-Key-Id' => $this->keyId,
                'X-KrossKomm-Timestamp' => $timestamp,
                'X-KrossKomm-Signature' => Keys::sign($this->secretKey, $timestamp, $body),
            ],
        ];
    }

    /**
     * @param list<array<string,string>> $orders
     * @return array{created:int, updated:int, unchanged:int, ignored:int}
     */
    private function sendBatch(array $orders, int $alreadySent): array
    {
        $request = $this->signedRequest($orders);
        try {
            $response = ($this->transport)($this->endpoint, $request['headers'], $request['body']);
        } catch (\Throwable) {
            throw new PushFailed(0, 'network', [], $alreadySent);
        }
        $payload = json_decode($response['body'], true);
        $payload = is_array($payload) ? $payload : [];
        if ($response['status'] !== 200) {
            $fieldErrors = is_array($payload['field_errors'] ?? null) ? $payload['field_errors'] : [];
            $code = is_string($payload['code'] ?? null) ? $payload['code'] : 'http_' . $response['status'];
            throw new PushFailed($response['status'], $code, $fieldErrors, $alreadySent);
        }
        $count = static fn (string $name): int => is_int($payload[$name] ?? null) && $payload[$name] >= 0 ? $payload[$name] : 0;
        return [
            'created' => $count('created'),
            'updated' => $count('updated'),
            'unchanged' => $count('unchanged'),
            'ignored' => $count('ignored'),
        ];
    }

    /**
     * Envoi réel : cURL si présent, sinon les flux de PHP. Aucune redirection
     * suivie, certificat vérifié.
     *
     * @param array<string,string> $headers
     * @return array{status:int, body:string}
     */
    private function post(string $url, array $headers, string $body): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $answer = curl_exec($curl);
            if ($answer === false) {
                throw new \RuntimeException('network');
            }
            return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => (string) $answer];
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => $this->timeoutSeconds,
            ],
        ]);
        $answer = @file_get_contents($url, false, $context);
        if ($answer === false || !isset($http_response_header[0])) {
            throw new \RuntimeException('network');
        }
        preg_match('/^HTTP\/\S+\s+(\d{3})/', $http_response_header[0], $match);
        return ['status' => (int) ($match[1] ?? 0), 'body' => $answer];
    }
}

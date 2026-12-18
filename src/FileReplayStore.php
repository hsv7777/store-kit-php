<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * Mémoire des demandes dans un dossier **propre au site** : un fichier par
 * demande, réservé de façon atomique (`fopen(…, 'x')`), lisible par le seul
 * compte qui fait tourner PHP. Convient à plusieurs processus PHP sur un même
 * serveur. Plusieurs serveurs : un dossier partagé entre eux, ou une mémoire en
 * base qui implémente `ReplayStore`.
 *
 * Le dossier est refusé s'il appartient à un autre compte, s'il est modifiable
 * par d'autres ou s'il est un lien : sur un hébergement mutualisé, un voisin
 * pourrait sinon lire les réponses retenues ou effacer une entrée, et rouvrir
 * le rejeu d'une demande interceptée. Sous Windows, qui ne connaît pas ces
 * droits, seuls le lien et l'écriture sont contrôlés : l'accès au dossier se
 * règle alors par les droits Windows de l'hébergement.
 */
final class FileReplayStore implements ReplayStore
{
    public const MEMORY_SECONDS = 600;

    private const WINDOWS = PHP_OS_FAMILY === 'Windows';

    private readonly string $directory;

    public function __construct(string $directory)
    {
        $directory = rtrim(trim($directory), '/');
        if ($directory === '') {
            throw new ConfigurationError('Dossier des demandes : donner un dossier propre au site, hors de la partie publique.');
        }
        if (!is_dir($directory)) {
            // Jamais de masque de droits (umask) : il vaut pour tout le processus, et
            // changerait aussi les droits des fichiers que la boutique crée au même instant
            // (serveur PHP multi-fils). Les droits se posent fichier par fichier.
            @mkdir($directory, 0700, true);
        }
        clearstatcache(true, $directory);
        if (is_link($directory) || !is_dir($directory)) {
            throw new ConfigurationError('Dossier des demandes impossible à créer ou à utiliser : ' . $directory);
        }
        $user = self::currentUser($directory);
        if ($user === null) {
            throw new ConfigurationError('Dossier des demandes non inscriptible par le compte qui fait tourner PHP : ' . $directory);
        }
        if (self::WINDOWS) {
            // Windows ne connaît ni propriétaire ni droits Unix (PHP y rend 0 et 0777 pour tout) :
            // l'accès passe par les droits Windows du dossier, à régler par l'hébergement.
            $this->directory = $directory;
            return;
        }
        if (@fileowner($directory) !== $user) {
            throw new ConfigurationError('Dossier des demandes appartenant à un autre compte : ' . $directory);
        }
        $permissions = @fileperms($directory);
        if ($permissions === false || ($permissions & 0o022) !== 0) {
            throw new ConfigurationError('Dossier des demandes modifiable par d\'autres comptes (droits attendus : 0700) : ' . $directory);
        }
        $this->directory = $directory;
    }

    public function claim(string $commandId): array
    {
        // Vieilles réponses, et sondes de propriétaire qu'un effacement manqué aurait laissées
        // (Windows : un antivirus peut tenir le fichier ouvert un instant). Le dossier est lu par
        // `scandir`, jamais par `glob` : `glob` lit `[`, `*` ou `?` du chemin comme un motif, et un
        // dossier nommé `site[1]` ne serait alors jamais nettoyé (I-4). Seuls les fichiers que le
        // module crée lui-même sont retirés : une réponse `<empreinte sha256>.json`, ou une sonde
        // `.proprietaire-…` ; tout autre fichier du dossier est laissé en place (J-3).
        foreach (@scandir($this->directory) ?: [] as $name) {
            if (preg_match('/^[0-9a-f]{64}\.json$/D', $name) !== 1 && !str_starts_with($name, '.proprietaire-')) {
                continue;
            }
            $old = $this->directory . '/' . $name;
            $modified = @filemtime($old);
            if ($modified !== false && $modified < time() - self::MEMORY_SECONDS) {
                @unlink($old);
            }
        }
        $path = $this->path($commandId);
        $handle = @fopen($path, 'x');
        if ($handle !== false) {
            fclose($handle);
            // Vide à cet instant : la réponse n'y est écrite qu'après ce passage en 0600.
            @chmod($path, 0600);
            return ['state' => 'new'];
        }
        $previous = json_decode((string) @file_get_contents($path), true);
        return is_array($previous) ? ['state' => 'answered', 'answer' => $previous] : ['state' => 'in_progress'];
    }

    public function complete(string $commandId, array $answer): void
    {
        file_put_contents($this->path($commandId), json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public function release(string $commandId): void
    {
        @unlink($this->path($commandId));
    }

    /**
     * Le compte qui fait tourner PHP : propriétaire d'un fichier qu'il vient de
     * créer. Sans dépendre de l'extension `posix`, absente de bien des
     * hébergements. Dossier où l'on ne peut pas écrire : `null`, donc refusé.
     */
    private static function currentUser(string $directory): ?int
    {
        $probe = $directory . '/.proprietaire-' . bin2hex(random_bytes(8));
        $handle = @fopen($probe, 'x');
        if ($handle === false) {
            return null;
        }
        fclose($handle);
        clearstatcache(true, $probe);
        $owner = @fileowner($probe);
        @unlink($probe);
        return $owner === false ? null : $owner;
    }

    private function path(string $commandId): string
    {
        return $this->directory . '/' . hash('sha256', $commandId) . '.json';
    }
}

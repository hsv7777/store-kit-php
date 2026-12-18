# Module KrossKomm pour un site sur mesure — PHP

Ce module relie le site de votre marque à KrossKomm en quelques lignes. Il fait à votre place
la partie technique des consignes de l'écran « Relier ma boutique → Site sur mesure » :

- il **vérifie** chaque demande de KrossKomm — signature, destinataire, heure — et refuse toute
  demande douteuse sans rien exécuter ;
- il n'exécute **qu'une fois** une demande reçue deux fois (sur un même serveur, ou avec une
  mémoire partagée entre plusieurs) ;
- il **répond** exactement ce que KrossKomm attend ;
- il **envoie** vos ventes signées, après avoir vérifié qu'elles ne contiennent **aucune donnée
  de vos clients** ;
- il **renvoie** les ventes d'un code quand KrossKomm les redemande, pour retrouver un envoi perdu.

Il vous reste à brancher quatre gestes sur votre boutique (créer, suspendre, réactiver, arrêter un
code promo) et la lecture de vos commandes. Et les règles qui dépendent de votre boutique restent
les vôtres, comme le disent les consignes de l'écran : n'envoyer que de vraies ventes payées sur
votre boutique en ligne (jamais une commande de test), garder une commande identique d'un envoi à
l'autre — seul `refunded_ht` change, `amount_ht` ne baisse jamais —, et garder secrète la clé
d'envoi. Le module ne peut pas le vérifier à votre place.

PHP 8.1 ou plus (éprouvé sous PHP 8.1 et 8.3, sous Linux). L'extension `sodium` est **requise** : livrée avec
PHP mais pas activée partout, vérifiez-la avec `php -m` (elle doit apparaître dans la liste).
Aucune autre dépendance.

## 1. Installer

Avec Composer : `composer require krosskomm/store-kit`.

Sans Composer : copier le dossier du module sur le serveur et ajouter
`require __DIR__ . '/store-kit-php/autoload.php';`.

## 2. Les valeurs à coller

| Valeur                                  | Où la trouver                                          | Secrète ?                    |
| --------------------------------------- | ------------------------------------------------------ | ---------------------------- |
| Clé publique de KrossKomm               | Écran « Relier ma boutique », consignes du développeur | Non                          |
| Identifiant de votre marque             | Même écran                                             | Non                          |
| Identifiant de la clé d'envoi (`kkk_…`) | Montré avec la clé d'envoi, une fois le site relié     | Non                          |
| Clé secrète d'envoi (`kksk_…`)          | Montrée **une seule fois** à sa création               | **Oui** : serveur uniquement |
| Adresse d'envoi                         | Montrée avec la clé d'envoi                            | Non                          |

Ne les écrivez pas dans le code : lisez-les dans la configuration du serveur (variables
d'environnement, fichier hors du dossier public). Une valeur mal collée arrête le module au
démarrage avec un message qui dit laquelle.

## 3. L'adresse technique : recevoir les demandes

Créer un fichier servi en `https://` (port 443, sans redirection), par exemple
`https://votre-boutique.fr/krosskomm.php` :

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use KrossKomm\StoreKit\{CodeCommand, CommandReceiver, ListOrdersQuery, NotImplemented, NotImplementedStore};

final class MaBoutique extends NotImplementedStore
{
    // Chaque méthode refuse la demande (« not_implemented ») tant que son geste n'est pas
    // écrit : jamais « fait » pour un geste que la boutique n'a pas fait. Une fois le geste
    // écrit, remplacer la ligne « throw new NotImplemented(); » par la réponse en commentaire.

    public function createCode(CodeCommand $c): string
    {
        // Si $c->code existe déjà SANS porter $c->reference : return 'conflict';
        // Sinon créer (ou remettre dans cet état) le code $c->code, actif,
        // réduction $c->discountBps / 100 %, du $c->startsAt au $c->endsAt,
        // en conservant $c->reference avec lui. Puis : return 'done';
        throw new NotImplemented();
    }

    public function suspendCode(CodeCommand $c): string
    {
        // Désactiver $c->code, sans le supprimer. Puis : return 'done';
        throw new NotImplemented();
    }

    public function reactivateCode(CodeCommand $c): string
    {
        // Réactiver $c->code ET lui remettre la date de fin $c->endsAt. Puis : return 'done';
        throw new NotImplemented();
    }

    public function endCode(CodeCommand $c): string
    {
        // Arrêter définitivement $c->code. Puis : return 'done';
        throw new NotImplemented();
    }

    public function listOrders(ListOrdersQuery $q): array
    {
        // Les ventes du code $q->promoCode modifiées entre $q->updatedSince et
        // $q->updatedUntil, 100 au plus, à partir de $q->cursor (null la première fois).
        // Puis : return ['orders' => $ventes, 'next_cursor' => $suite]; ($suite : null à la fin)
        throw new NotImplemented();
    }
}

(new CommandReceiver(
    getenv('KROSSKOMM_PUBLIC_KEY'),
    getenv('KROSSKOMM_BRAND_AUDIENCE'),
    new MaBoutique(),
    // Dossier propre au site, hors de la partie publique, où le module retient les demandes
    // déjà exécutées. Jamais un dossier temporaire partagé par l'hébergement.
    __DIR__ . '/../krosskomm-demandes',
))->run();
```

Ce qu'il faut savoir :

- **Rendez `'done'` seulement après avoir fait le geste.** Tant qu'une méthode lève
  `NotImplemented`, la demande est refusée : KrossKomm ne tient rien pour fait.
- **Les gestes doivent pouvoir être refaits sans dommage.** Une demande reçue deux fois n'est
  exécutée qu'une fois ; mais si votre méthode a échoué (exception), KrossKomm la renverra.
- **`'conflict'`** : seulement si le code existe déjà dans la boutique **sans** avoir été demandé
  par KrossKomm (il ne porte pas `$c->reference`). Une demande `createCode` peut revenir : si le
  code porte déjà la référence, le remettre dans l'état demandé et rendre `'done'`.
- **Refuser une demande précise** : `throw new CommandRefused('motif');`. Toute autre exception
  est traitée comme une panne passagère : KrossKomm réessaiera.
- **Le dossier des demandes** doit appartenir au compte qui fait tourner PHP, lui être inscriptible
  et n'être modifiable par personne d'autre : sinon le module refuse de démarrer, avec un message
  qui dit pourquoi. Sous Windows, le module ne peut pas lire ces droits : réservez vous-même le
  dossier au compte du site. Plusieurs serveurs derrière une même
  adresse : un dossier partagé entre eux, ou votre propre `ReplayStore` en base, à la place du
  chemin.
- **Laravel, Symfony…** : au lieu de `run()`, appeler
  `$receiver->handle($method, $headers, $corpsBrut)` avec le corps **brut** de la requête, puis
  répondre `CommandReceiver::encode($result['body'])` avec le statut `$result['status']`.

## 4. Envoyer les ventes

Dès qu'une commande portant le code d'un contrat KrossKomm est payée, puis à chaque
remboursement :

```php
use KrossKomm\StoreKit\{OrderSender, OrdersRejected, PushFailed};

$envoi = new OrderSender(
    getenv('KROSSKOMM_KEY_ID'),
    getenv('KROSSKOMM_SECRET_KEY'),
    getenv('KROSSKOMM_ORDERS_ENDPOINT'),
);

try {
    $envoi->send([[
        'order_id' => '1001',                         // votre numéro de commande, sans « # »
        'ordered_at' => '2026-11-14T15:02:00+01:00',  // avec fuseau ; un DateTime convient aussi
        'currency' => 'EUR',
        'amount_ht' => '49.90',                       // hors taxes, après réductions, sans port
        'promo_code' => 'LEA-10',
        'refunded_ht' => '0',                         // total remboursé à ce jour
    ]]);
} catch (OrdersRejected $e) {
    // Une vente ne respecte pas les règles : rien n'est parti. $e->errors dit quel champ.
} catch (PushFailed $e) {
    // KrossKomm a refusé ou n'a pas répondu. Si $e->retryable : recommencer plus tard,
    // un renvoi ne crée jamais de doublon.
}
```

- N'envoyez que les commandes passées avec **un code demandé par KrossKomm** (ceux qui portent une
  référence `KK:…`) : une commande d'un autre code bien formée est seulement ignorée, mais une
  commande mal formée fait refuser tout l'envoi.
- Seuls les six champs ci-dessus sont acceptés : un champ de plus (nom, courriel, adresse…) fait
  refuser l'envoi **avant** qu'il parte.
- Les montants s'écrivent en texte (`'49.90'`) ou en nombre entier, jamais en nombre à virgule.
- Plus de cent ventes : le module fait plusieurs envois.

## 5. Avant que la marque clique « Relier mon site »

- L'adresse technique répond en `https://`, sans redirection.
- La clé publique de KrossKomm et l'identifiant de la marque sont dans la configuration du serveur.
- Les quatre gestes sur les codes et la lecture des ventes sont branchés.

En reliant le site, KrossKomm envoie exprès trois demandes que le module doit refuser — une
destinée à une autre marque, une trop ancienne, une mal signée. Le module les refuse : la liaison
réussit si le reste est branché.

## Tests du module

Le module est éprouvé dans le dépôt de KrossKomm : `php tests/run.php` y rejoue des cas de test produits par
le code serveur de KrossKomm (toutes les clés y sont factices). Deux cas ne se jouent que sous un
compte précis : lancer la suite une fois en administrateur et une fois en compte ordinaire —
`tests/run-all-accounts.sh` fait les deux, en PHP 8.1 et 8.3, et la CI du dépôt le lance.
Un cas qui ne peut pas tourner est affiché « sauté », jamais compté réussi. Ces tests ne sont pas
livrés avec le module.

## Licence

Licence MIT (fichier `LICENSE`) : vous pouvez utiliser, modifier et redistribuer le module
librement. Il est fourni tel quel, sans garantie.

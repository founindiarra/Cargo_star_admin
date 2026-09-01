# `api_web` — API du Dashboard Web CARGO STAR

Backend **partagé**, à l'intérieur de `api-cargo`, sur le serveur.

Il a commencé comme l'API du seul Dashboard Web ; il porte aujourd'hui aussi
les ressources communes aux deux Dashboards Admin — colis, agences, barème,
règlements, journal, armateurs — et les gestes de l'espace client :
déclaration d'un colis, suivi maritime.

```
Dashboard Web (Vue 3) ──┐
Dashboard Admin Mobile ─┼─→  api-cargo/api_web   ─┐
Espace client (mobile) ─┘                         ├─→  MySQL
                                                  │
Application Mobile (comptes, fichiers) ─→ api-cargo/api_mobile
```

`api_mobile` sert les comptes, la connexion et les fichiers de
l'application ; `api_web` sert tout ce que les deux Dashboards partagent.
**Les deux partagent le même `CARGO_SECRET`** : une session ouverte d'un côté
vaut de l'autre. Changer ce secret déconnecte tout le monde.

Aucun des deux frontends ne contient de code serveur. Chacun n'a que des
adresses à connaître :

```
# Dashboard Web — .env
VITE_API_URL=https://api-cargo.aeemci-ce.ci/api_web

# Application Mobile — .env
EXPO_PUBLIC_API_URL=https://api-cargo.aeemci-ce.ci/api_mobile
EXPO_PUBLIC_SHARED_API_URL=https://api-cargo.aeemci-ce.ci/api_web
```

---

## Mise en service

1. **Envoyer le dossier** `api_web/` dans `api-cargo/` sur le serveur, en
   conservant l'arborescence.
2. **Vérifier PHP 8.1 ou plus** dans le panneau d'hébergement. En dessous,
   l'API répond `php_trop_ancien` et rien ne fonctionne.
3. **Ouvrir `config/env.php`** et contrôler les identifiants MySQL. C'est le
   seul fichier à modifier ; tout le reste s'y réfère.
4. **Appeler la racine** dans un navigateur :
   `https://…/api-cargo/api_web/index.php`
   Une réponse `"success": true` accompagnée de la liste des routes signifie
   que la connexion à MySQL est bonne et que la table est en place.

Il n'y a **pas de script de migration à lancer** : la table est créée ou
complétée au premier appel. Si la base est entièrement vide, un compte
administrateur est semé — `admin@cargo-star.com` / `Admin@2026` — à changer
immédiatement.

Le fichier `sql/001_cargo_users.sql` donne le schéma en clair, pour
consultation ou pour un import manuel dans phpMyAdmin.

---

## Organisation

Chaque couche a un seul métier, et ne déborde pas sur la suivante.

```
api_web/
├── index.php            le seul fichier atteignable : en-têtes, routes, exécution
├── .htaccess            réécriture d'URL + passage de l'en-tête Authorization
│
├── config/
│   ├── env.php          identifiants MySQL, secret, CORS   ← à régler au déploiement
│   └── Database.php     connexion PDO, création/mise à niveau de la table
│
├── core/                briques sans connaissance du métier
│   ├── Request.php      méthode, chemin, corps JSON, jeton porteur
│   ├── Response.php     forme unique des réponses JSON
│   ├── Router.php       table de routage, paramètres d'URL
│   ├── Auth.php         signature et lecture des jetons, contrôle des droits
│   └── Validator.php    nettoyage et contrôle des champs
│
├── domain/              les règles du produit, sans SQL ni HTTP
│   ├── Roles.php        les deux rôles et leurs permissions
│   └── Agencies.php     les six agences du réseau
│
├── modules/
│   ├── Users/
│   │   ├── UserRepository.php   requêtes SQL, et rien d'autre
│   │   ├── UserService.php      validation, garde-fous, mise en forme
│   │   └── UserController.php   points d'entrée HTTP
│   ├── Auth/AuthController.php  connexion, renouvellement, profil, déconnexion
│   └── Reference/…              rôles et agences, pour peupler les menus
│
├── sql/001_cargo_users.sql      le schéma, pour référence
└── verify.sh                    55 contrôles contre une vraie base
```

Les sous-dossiers portent chacun un `.htaccess` qui les rend inatteignables
depuis le web : seul `index.php` répond.

---

## Réponses

Toutes les réponses ont la même forme, succès comme échec. Le Dashboard n'a
donc qu'un seul cas à traiter.

```jsonc
// succès
{ "success": true,  "message": "Compte créé.", "data": { … }, "meta": { … } }

// échec
{ "success": false, "code": "validation", "message": "…",
  "errors": { "email": "Cette adresse est déjà utilisée." } }
```

`code` dit ce qui s'est passé, en un mot exploitable par le code appelant :

| `code`             | HTTP | Sens                                              |
| ------------------ | ---- | ------------------------------------------------- |
| `validation`       | 422  | un champ est refusé ; `errors` dit lequel          |
| `identifiants`     | 401  | e-mail ou mot de passe faux                        |
| `compte_inactif`   | 403  | le compte existe mais ne peut plus se connecter    |
| `non_authentifie`  | 401  | jeton absent, expiré ou révoqué                    |
| `forbidden`        | 403  | le rôle ne permet pas cette action                 |
| `self`             | 409  | on ne se rétrograde ni ne se désactive soi-même    |
| `lastAdmin`        | 409  | retirer le dernier administrateur actif est refusé |
| `notFound`         | 404  | ce compte n'existe pas                             |
| `db_indisponible`  | 500  | MySQL injoignable — vérifier `config/env.php`      |

---

## Points d'entrée

Deux formes d'URL sont acceptées. La seconde fonctionne même là où la
réécriture d'URL n'est pas active — c'est celle qu'emploie le Dashboard.

```
https://…/api_web/users/12
https://…/api_web/index.php?route=users/12
```

### Session

| Méthode | Route           | Rôle                                            |
| ------- | --------------- | ----------------------------------------------- |
| POST    | `auth/login`    | e-mail, identifiant court ou téléphone + mot de passe |
| POST    | `auth/refresh`  | renouvelle le jeton court avec le jeton long    |
| GET     | `auth/me`       | le compte porteur du jeton, droits compris      |
| POST    | `auth/logout`   | invalide tous les jetons du compte              |

### Utilisateurs

| Méthode | Route                       | Rôle                                       |
| ------- | --------------------------- | ------------------------------------------ |
| GET     | `users`                     | liste, avec `search`, `role`, `statut`, `agence`, `sort`, `page`, `per_page` |
| GET     | `users/stats`               | compteurs du réseau                        |
| POST    | `users`                     | création                                   |
| GET     | `users/{id}`                | fiche détaillée                            |
| PUT     | `users/{id}`                | modification                               |
| DELETE  | `users/{id}`                | suppression                                |
| PATCH   | `users/{id}/role`           | changement de rôle                         |
| PATCH   | `users/{id}/agence`         | rattachement à une agence                  |
| PATCH   | `users/{id}/statut`         | actif / inactif / suspendu                 |
| PATCH   | `users/{id}/permissions`    | droits accordés en plus du rôle            |
| POST    | `users/{id}/activer`        | réactivation                               |
| POST    | `users/{id}/desactiver`     | désactivation                              |
| POST    | `users/{id}/password`       | nouveau mot de passe, rendu une seule fois |

### Référentiel

`GET reference/roles` et `GET reference/agences` — de quoi peupler les menus
sans que le Dashboard ait à connaître la liste en dur.

---

## Sécurité

**Les mots de passe ne sont jamais stockés en clair.** La colonne
`password_hash` contient un bcrypt produit par `password_hash()` avec un
coût de 10, et `password_verify()` est la seule façon de le comparer. Le
hachage ne sort d'ailleurs jamais de l'API : aucune réponse ne le contient,
et `verify.sh` le vérifie explicitement.

**Les jetons ne sont pas des sessions.** Un jeton porte `id`, `type`,
`token_version`, expiration et signature HMAC-SHA256. Rien n'est stocké
côté serveur : c'est la signature qui fait foi. `token_version` est
incrémenté à chaque déconnexion et à chaque changement de mot de passe, ce
qui invalide d'un coup tous les jetons émis avant — sans liste de
révocation à maintenir.

**Cinq échecs consécutifs bloquent le compte quinze minutes.** Le compteur
est remis à zéro par une connexion réussie.

**Toutes les requêtes SQL sont préparées.** Aucune valeur venue du réseau
n'est concaténée dans une requête. Le seul élément interpolé est le nom de
la table, qui vient de la configuration et est contrôlé par une expression
régulière avant usage.

**Les garde-fous sont refaits côté serveur.** Le Dashboard grise les boutons
qu'il faut, mais l'API refuse de son côté : on ne se rétrograde pas
soi-même, on ne se désactive pas soi-même, on ne retire pas le dernier
administrateur actif, et un agent ne voit que son agence. Un écran se
contourne ; une requête non.

---

## Rôles

Deux rôles, et deux seulement.

| Rôle    | Niveau | Portée   | Ce qu'il peut faire                                     |
| ------- | ------ | -------- | ------------------------------------------------------- |
| `admin` | 100    | réseau   | tout, sur toutes les agences                            |
| `agent` | 50     | agence   | colis, expéditions, encaissements, lots, scan, sur sa seule agence ; comptes en lecture |

Les comptes `client` de l'application mobile vivent dans la même table mais
n'apparaissent jamais dans les listes du Dashboard.

Une permission peut être accordée à une personne en particulier, en plus de
celles de son rôle : `PATCH users/{id}/permissions`. Elle est stockée en JSON
dans la colonne `permissions`, ce qui permet d'ajouter de nouveaux droits au
produit sans jamais toucher au schéma de la base.

---

## Vérification

```bash
BASE=https://votre-domaine/api-cargo/api_web ./verify.sh
```

55 contrôles, contre une vraie base : chaque point d'entrée est appelé pour
de bon. Les refus comptent autant que les succès — un garde-fou qui ne
refuse pas ne sert à rien.

---

## Dépannage

| Symptôme dans le Dashboard              | Piste                                                     |
| --------------------------------------- | --------------------------------------------------------- |
| « L'API n'a pas renvoyé de JSON »       | `VITE_API_URL` ne pointe pas sur `api_web`, ou PHP renvoie une page d'erreur de l'hébergeur |
| `db_indisponible`                       | nom de base / utilisateur / mot de passe dans `config/env.php` — attention au souligné de la base et au trait d'union de l'utilisateur |
| `php_trop_ancien`                       | passer le domaine en PHP 8.1 ou plus                       |
| Tout renvoie `route_inconnue`           | `.htaccess` non pris en compte ; le Dashboard fonctionne quand même via `index.php?route=…` |
| PUT / PATCH / DELETE bloqués par l'hôte | mettre `VITE_API_METHOD_OVERRIDE=1` dans le `.env` du Dashboard |

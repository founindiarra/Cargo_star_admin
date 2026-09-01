# `api_mobile` — API de l'application Mobile CARGO STAR

Backend de l'application Mobile, à l'intérieur de `api-cargo`.

```
Application Mobile (Expo / React Native)  →  api-cargo/api_mobile  →  MySQL
```

Le dossier `api-cargo` héberge désormais deux API, une par client :

```
api-cargo/
├── api/          l'ancienne API, laissée en place — référence, plus appelée
├── api_web/      API du Dashboard Web
└── api_mobile/   API de l'application Mobile   ← ce dossier
```

Les deux nouvelles API lisent **la même table de comptes** (`cargo_users`) et
**signent leurs jetons avec le même secret** : un agent connecté sur son
téléphone est reconnu par le Dashboard, et réciproquement. Une seule
personne, un seul mot de passe.

---

## Ce dossier n'est pas une réécriture

C'est l'ancienne API, déplacée. `api/login.php`, `api/auth.php`,
`api/upload.php`, `config/database.php` et `config/token.php` sont repris
**tels quels** : mêmes actions, mêmes réponses, mêmes règles. L'application
n'a donc rien à réapprendre.

Quatre choses seulement ont changé, chacune parce que le déménagement
l'imposait :

| Ce qui change | Pourquoi |
|---|---|
| identifiants MySQL, dans `config/config.php` | ils étaient encore ceux d'exemple (`capbvkkqah_cargo` / `change_me`) : aucune connexion ne pouvait aboutir |
| secret des jetons | partagé avec `api_web`, pour que les deux API reconnaissent la même session |
| `UPLOAD_URL` | déduite du chemin du dossier et non plus du domaine : sinon chaque photo téléversée renvoyait un 404 |
| `.htaccess` (nouveau) | Apache en CGI ne transmet pas l'en-tête `Authorization` ; sans lui, la connexion réussit puis tout répond 401 |

S'y ajoute `index.php`, qui ne traite aucune requête de l'application : il
sert uniquement à diagnostiquer (voir plus bas).

---

## Mise en service

1. **Envoyer le dossier** `api_mobile/` dans `api-cargo/` sur le serveur, en
   conservant l'arborescence.
2. **Vérifier PHP 8.1 ou plus** dans le panneau d'hébergement.
3. **Ouvrir la racine** dans un navigateur :
   `https://…/api-cargo/api_mobile/`
4. **Régler l'application** : `EXPO_PUBLIC_API_URL` ou `expo.extra.apiUrl`
   dans `app.json` doivent pointer sur ce dossier.

Il n'y a **pas de script de migration à lancer** : `ensureSchema()` crée ou
complète les tables au premier appel, exactement comme avant.

---

## Points d'entrée

L'application appelle directement les fichiers, comme auparavant. Seule
l'adresse de base a changé.

```
avant :  https://api-cargo.aeemci-ce.ci/api/login.php?action=login
après :  https://api-cargo.aeemci-ce.ci/api_mobile/api/login.php?action=login
```

### `api/login.php`

| Action | Rôle |
|---|---|
| `login` | connexion par e-mail **ou** téléphone |
| `code` | connexion rapide du personnel par code à 6 chiffres |
| `logout` | déconnexion — invalide tous les jetons du compte |

### `api/auth.php`

| Action | Rôle |
|---|---|
| `register` | inscription d'un client, jeton délivré immédiatement |
| `me` | profil du porteur du jeton |
| `verify` | le jeton est-il encore valide ? |
| `refresh` | nouveau couple de jetons |
| `password` | changement de mot de passe |
| `profile` | mise à jour de son propre profil |
| `revoke` | invalide tous les jetons du compte |
| `users` | liste des comptes *(personnel)* |
| `statut` | activer / suspendre un compte *(administrateur)* |
| `role` | changer le rôle d'un compte *(administrateur)* |

### `api/upload.php`

| Action | Rôle |
|---|---|
| `upload` | téléversement d'un fichier |
| `multiple` | téléversement multiple |
| `avatar` | photo de profil |
| `list` | liste des fichiers, filtrable par catégorie et référence |
| `get` | détail d'un fichier |
| `download` | téléchargement |
| `delete` | suppression |

Le jeton se transmet toujours dans l'en-tête :

```
Authorization: Bearer <access_token>
```

---

## Diagnostic

Devant un « Serveur injoignable », ouvrir la racine de l'API dans un
navigateur répond en une adresse :

```
https://…/api-cargo/api_mobile/
```

```jsonc
{
  "success": true,
  "php": "8.2.0",
  "base": { "connectee": true, "base": "capbvkkqah_cargo_star", "comptes": 5 },
  "uploads": { "dossier": true, "accessible": true, "url": "…/api_mobile/uploads" },
  "authorization_recu": false,
  "points_entree": { … }
}
```

| Ce qu'on lit | Ce que cela veut dire |
|---|---|
| la page ne s'ouvre pas | le dossier n'est pas là, ou le domaine est faux |
| `php_trop_ancien` | passer le domaine en PHP 8.1 ou plus |
| `"connectee": false` | l'API tourne mais MySQL refuse — voir `erreur` et `piste` |
| `"accessible": false` | le dossier `uploads` n'est pas inscriptible (droits 755) |
| tout est vert | le problème est côté application : URL, réseau du téléphone |

L'application dispose du même diagnostic sans quitter l'écran : le bouton
« Lancer un diagnostic » de l'écran d'inscription essaie les emplacements
plausibles et dit lequel répond.

---

## « Serveur injoignable » — les causes, dans l'ordre

1. **L'adresse ne se termine pas par `/api_mobile`.** L'application appelle
   `<base>/api/login.php` : sans le suffixe, la requête part vers l'ancienne
   API ou vers rien. `apiUrlWarning()` le signale côté application.
2. **`localhost` sur un téléphone physique.** Sur le téléphone, `localhost`
   désigne le téléphone. Il faut l'adresse du poste sur le réseau local
   (`http://192.168.1.12/api-cargo/api_mobile`) ou celle du serveur — même
   Wi-Fi, et le pare-feu doit laisser passer le port.
3. **Les identifiants MySQL.** Ils étaient ceux d'exemple : l'API répondait,
   mais en erreur 500. La racine le dit maintenant explicitement.
4. **L'en-tête `Authorization` avalé par Apache.** La connexion réussit puis
   tout répond 401 — ce qui ressemble à un mauvais mot de passe. Le
   `.htaccess` livré corrige le cas ; `authorization_recu` permet de le
   vérifier.
5. **HTTPS et certificat.** Un certificat invalide fait échouer `fetch` sans
   message clair. Ouvrir l'adresse dans le navigateur du téléphone lève le
   doute en quelques secondes.

---

## Sécurité

Inchangée par rapport à l'ancienne API — c'est le même code.

- **Mots de passe en bcrypt** (coût 10), jamais stockés ni renvoyés en clair.
- **Jetons HMAC-SHA256** portant un `token_version` : l'incrémenter invalide
  d'un coup tous les jetons émis avant, sans liste de révocation.
- **Cinq échecs consécutifs** bloquent le compte quinze minutes ; les essais
  de code d'accès sont comptés par IP dans `storage/`.
- **Toutes les requêtes SQL sont préparées.**
- **Les fichiers téléversés** sont vérifiés sur leur contenu, pas sur ce que
  déclare le client, et le dossier `uploads` refuse d'exécuter du PHP.
- **Les dossiers internes** (`config/`, `storage/`) sont fermés au web.

---

## Vérification

```bash
BASE=https://votre-domaine/api-cargo/api_mobile ./verify.sh
```

59 contrôles couvrant les vingt points d'entrée, contre une vraie base : les
refus comptent autant que les succès.

Du côté de l'application, `verify-mobile.mjs` (dans le projet Expo) ouvre
l'application pour de bon et vérifie chaque écrit **par une requête SQL
directe**, pas par l'API qui vient de l'écrire.

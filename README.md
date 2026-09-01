# CARGO STAR — Panneau d'administration web

Back-office logistique pour le suivi des colis et des expéditions
**Chine · Turquie → Afrique de l'Ouest**.
Vue 3 + Vite + Tailwind v4, conforme au cahier des charges v2.1.

> **Aucune donnée d'exemple.** L'application démarre vide : ce que le
> Dashboard affiche est ce que vos agents y ont saisi, jamais un jeu de
> démonstration qu'on prendrait pour du réel. La connexion et la page
> « Utilisateurs » parlent à l'API `api-cargo/api_web` et à sa base MySQL ;
> les colis et les expéditions vivent pour l'instant dans le stockage du
> navigateur, en attendant que leurs tables soient branchées — la couche
> métier est isolée dans les stores Pinia, c'est là que le raccordement se
> fera. Le réseau d'agences, lui, est une donnée fixe de l'entreprise.

```
Dashboard Web (Vue 3)  →  api-cargo/api_web  →  MySQL
```

> **Aucun code serveur dans ce dépôt.** Le backend du Dashboard vit dans
> `api-cargo/api_web/`, sur le serveur, et se déploie séparément. Le
> frontend n'en connaît que l'adresse.

---

## Démarrer

```bash
npm install
npm run dev      # http://localhost:5173
npm run build    # production dans dist/
npm run preview  # sert le build
```

### Adresse de l'API

Le back-office n'a qu'un point de contact avec le serveur, réglé dans `.env` :

```
VITE_API_URL=https://api-cargo.aeemci-ce.ci/api_web
```

L'adresse pointe sur le dossier `api_web` de `api-cargo` — pas sur `api-cargo`
lui-même : `api/` sert l'application mobile, `api_web/` sert le Dashboard.

Pour travailler contre un PHP lancé en local, créez `.env.development.local`
avec l'adresse de votre `php -S`.

Si l'hébergement bloque PUT, PATCH et DELETE — cela arrive sur du mutualisé —
ajoutez `VITE_API_METHOD_OVERRIDE=1` : ces verbes passent alors en POST
accompagné de `_method`, que l'API accepte aussi.

### Premier accès

L'API crée la table et un premier administrateur au premier appel, si la
base est vide :

| Identifiant | Mot de passe |
|---|---|
| `admin@cargo-star.com` | `Admin@2026` |

**À changer dès la première connexion.** Le champ de connexion accepte
indifféremment l'e-mail, le téléphone ou l'identifiant court du compte.

---

## Deux objets, deux niveaux

Le back-office manipule **deux entités distinctes**, et c'est la clé de lecture
de toute l'arborescence :

- le **colis** — ce que le client dépose et vient retirer. Il porte une
  référence unique, un QR Code, un destinataire, une tarification et un solde ;
- l'**expédition** — le conteneur ou le lot qui transporte les colis. Elle porte
  un connaissement, un navire, une date d'arrivée et son **tableau de colisage**
  (le manifeste, ligne par ligne).

Un colis peut être rattaché à une expédition (`shipmentId`) mais existe sans
elle. Les deux écrans coexistent parce que les deux questions se posent : « où
en est le conteneur ? » et « où en est mon carton ? ».

---

## Ce que couvre l'application

### 1. Colis

- **Liste** : recherche sur référence, code de suivi, destinataire, téléphone,
  compte client, produit ; filtres statut / mode / agence / paiement ;
  pagination et export CSV. Totaux de la sélection en tête.
- **Enregistrement** d'un colis : photos du produit, marchandise, destinataire
  (résolution automatique du compte par identifiant, e-mail ou téléphone —
  sinon saisie libre et référence de suivi générée), mode de transport, mesure,
  agences de départ et d'arrivée, rattachement à une expédition, option
  « l'agence ne prépare pas ce colis ». **Le montant s'affiche pendant la
  saisie** : l'agent annonce un prix au comptoir, il ne peut pas attendre.
- **Fiche** : avancement, mise à jour du statut étape par étape, encaissement,
  détail du montant, photos, QR Code, **étiquette et facture à imprimer**,
  historique horodaté.

### 2. Tableau de colisage

Deux lectures du même chargement, sur un même écran :

- **Par colis** — une ligne par carton avec sa mesure, son montant et son état
  de paiement ; totaux quantité / volume / poids / montant.
- **Par expédition** — le manifeste d'un conteneur, nature bilingue Fr/中文,
  n° de balle, unité (CTN, PCS, PKG, BOX), volume CBM, montant, client, avec la
  ligne de totaux et la liste des colis rattachés.

Le manifeste **s'imprime** depuis la fiche de l'expédition : A4 paysage,
en-tête du conteneur (connaissement, plomb, compagnie, navire, agences,
dates), lignes de colisage avec leur ligne de totaux, colis rattachés, et
trois visas de signature. En portrait, la nature de la marchandise se casse
sur trois lignes et le document devient illisible là où on le lit — à quai.

### 3. Scanner et suivi

- **Scanner** : lecture du QR Code par la caméra (`BarcodeDetector`), avec
  verrou anti double-lecture. Repli systématique par **saisie manuelle** — c'est
  aussi ce qui permet de brancher une douchette sur un poste fixe.
- **Suivi** : une référence, et tout ce qu'il faut pour répondre à un client au
  téléphone — étape courante, avancement, reste à payer, historique complet.
  Les recherches récentes sont conservées, trouvées ou non : trois échecs de
  suite sur la même référence signalent une étiquette illisible.

### 4. Statuts

- Cycle de vie **aligné sur l'application mobile** :
  **Préparation → Réception → Départ → Arrivée → Retrait**.
  La préparation est facultative ; sautée, elle disparaît réellement du parcours
  et l'avancement se calcule sur quatre étapes.
- Changement individuel depuis la fiche, ou **par lot** — l'écran de lot couvre
  les colis *et* les expéditions, sur deux périmètres séparés.
- Un retour en arrière est refusé, une étape déjà enregistrée aussi : l'alerte
  partie chez le client ne se rattrape pas.
- Chaque changement **déclenche une alerte** vers l'application mobile. Le
  nombre de clients notifiés est affiché **avant** validation, et le journal des
  alertes est consultable.

### 5. Tarification et paiements

- **Barème par défaut** versionné : maritime et groupage au CBM, aérien au
  kilogramme, frais de dossier, remise globale. Chaque enregistrement incrémente
  la révision, inscrite dans la tarification de chaque colis créé ensuite. Les
  colis déjà enregistrés **gardent leur prix** — il a été annoncé au client.
  Trois exemples chiffrés montrent l'effet du barème saisi avant de valider.
- **Détail du montant** conservé colis par colis : transport, frais, remise,
  montant calculé, prix imposé le cas échéant. Remise et prix forcé exigent un
  motif, tracé avec son auteur.
- **Encaissements** : espèces, mobile money, virement, carte ; solde plafonné,
  statut payé / partiel / non payé.
- **Journal des paiements** : montant dû, encaissé, restant à recouvrer, tri par
  solde décroissant, répartition par moyen de paiement pour le rapprochement de
  caisse. L'écran est en lecture — on encaisse depuis la fiche du colis, là où
  le destinataire et le solde sont sous les yeux.

### 6. Importation Excel / CSV

Trois étapes : dépôt du fichier, correspondance des colonnes, vérification puis
import. Les en-têtes sont reconnus par un dictionnaire d'alias en français,
anglais et chinois ; ce qui n'est pas reconnu reste « à définir » plutôt que
deviné. Les lignes sans nature ni quantité valide sont écartées, avec leur
numéro et le motif.

### 7. Réseau, comptes et historique

- **Agences** : création, modification, activation / désactivation. Une agence
  désactivée sort des sélecteurs de départ et d'arrivée mais reste lisible dans
  l'historique — c'est ce qu'on veut d'un site fermé pour la saison. La
  suppression est refusée dès qu'un colis, une expédition ou un compte s'y
  rattache.
- **Utilisateurs** : **données réelles, servies par l'API**. Liste, recherche
  et filtres côté serveur ; création, modification, changement de rôle,
  rattachement à une agence, permissions individuelles, activation,
  désactivation, réinitialisation de mot de passe et suppression. Un agent et
  un administrateur sont **le même type de compte**, dans la même table, avec
  la même fiche : seul le rôle change. L'entrée « Agents » de la barre
  latérale est cette page filtrée sur le rôle, pas un second écran.
  Les états de chargement, les erreurs d'API, les erreurs de validation champ
  par champ et les confirmations avant désactivation ou suppression sont
  traités par l'écran.
- **Historique** : relecture chronologique des événements que chaque colis et
  chaque expédition portent déjà, groupée par journée, filtrable et exportable.
  Rien n'y est enregistré séparément — un même fait n'apparaît jamais deux fois
  sous deux formes différentes.

### 8. Périodes

Le tableau de bord, l'historique et les paiements portent un **sélecteur de
plage de dates** : sept jours, trente jours, mois, trimestre, année, tout, ou
deux bornes saisies à la main pour une clôture. Le choix est retenu par écran
d'une visite à l'autre, et les bornes effectives sont affichées — « ce
trimestre » ne reste pas une promesse que rien ne confirme.

Ce que la période borne, et ce qu'elle ne borne pas, est dit à l'écran :

| Écran | Bornes | Date de référence |
|---|---|---|
| Tableau de bord | compteurs, répartitions, volumes | enregistrement |
| Tableau de bord — files de travail | **rien** : un colis en attente depuis deux mois attend toujours | — |
| Historique | le journal | date de l'événement |
| Paiements — liste | les colis à recouvrer | enregistrement du colis |
| Paiements — répartition par moyen | la caisse | date de l'encaissement |

Un écran vidé par une période trop étroite le dit ainsi, au lieu d'afficher
le même « aucun résultat » qu'un filtre trop serré.

---

## Rôles et permissions

Six agences : Foshan, Guangzhou, Istanbul (origine) — Abidjan, Bamako,
Dakar (destination).

Le registre vit dans `lib/roles.js`, **source de vérité unique**, avec son
miroir serveur dans `api-cargo/api_web/domain/Roles.php`. Ajouter un rôle ou une
permission, c'est ajouter une entrée et sa traduction : menus, gardes de
route, formulaire de création et filtres se construisent tous à partir de là.

**Deux rôles, et deux seulement :**

| Rôle | Portée | Droits |
|---|---|---|
| Administrateur | tout le réseau | toutes les permissions — c'est le sommet du système |
| Agent | son agence | colis, cinq étapes du cycle, encaissement, lot, import, consultation des comptes |

L'agent tient une agence de bout en bout. Ce qui lui reste refusé tient en
trois points : les comptes, les agences et le barème — et sa portée s'arrête
à son agence.

**Permissions accordées à la personne.** Au-delà de son rôle, un compte peut
recevoir des droits supplémentaires, cochés dans son formulaire et stockés
en JSON dans `cargo_users.permissions`. C'est ce qui évite d'inventer un rôle
intermédiaire chaque fois qu'une personne a besoin d'une exception — et ce
qui rend le système évolutif sans migration.

Le cloisonnement joue au départ **comme à l'arrivée** : un agent de Dakar voit
les colis qui partent vers Dakar et ceux qui en partent. Les entrées de menu
qu'un rôle ne peut pas ouvrir disparaissent au lieu d'être grisées, les routes
sont gardées côté navigation — taper l'URL ne suffit pas — et l'API refuse une
seconde fois côté serveur.

---

## Charte graphique

Reprise du cahier des charges :

| Rôle | Couleur |
|---|---|
| Structure, navigation, en-têtes | Bleu Marine Profond `#1E3A8A` |
| Actions, alertes, accents | Rouge Dynamique `#DC2626` |

Le rouge est rare par construction : bouton d'action principal, retards,
impayés, suppressions. C'est ce qui lui garde sa force.

Thème clair et sombre, tous deux composés explicitement — le sombre n'est pas
une inversion automatique. Trois langues d'interface : français, 中文, English,
avec un interligne plus généreux en chinois dans les tableaux denses.

### Couleurs des graphiques

Elles ne sont pas choisies à l'œil. Chaque palette a été passée au validateur
de la méthode de visualisation (bandes de clarté, plancher de chroma, écart
perceptuel pour les daltonismes protan / deutan / tritan, contraste) :

- **Statuts** — rampe ordinale d'une seule teinte, clarté croissante avec
  l'avancement. Un statut est une progression, pas une identité.
- **Modes de transport** — trois emplacements catégoriels, ordre fixe :
  le mode « aérien » garde sa couleur même si « maritime » sort d'un filtre.
- **Retard, impayé, soldé** — états réservés, jamais réutilisés comme couleur
  de série, et toujours accompagnés de leur libellé.

Chaque graphique porte une bascule **« Voir les données »** : la couleur n'est
jamais le seul porteur de l'information.

---

## Arborescence

```
src/
├── main.js                 point d'entrée
├── App.vue                 coquille (barre latérale + en-tête) ou écran nu
├── style.css               jetons de design, thèmes clair et sombre
│
├── router/                 routes + garde d'authentification et de droits
├── i18n/                   fr · zh · en
│
├── stores/
│   ├── auth.js             session réelle (login.php), rôle, portée par agence
│   ├── parcels.js          colis, cycle de vie, tarification, paiements, barème
│   ├── shipments.js        expéditions, colisage, statuts, alertes
│   ├── agencies.js         réseau d'agences, activation
│   ├── users.js            comptes et droits — servis par l'API
│   └── ui.js               thème, densité, messages éphémères
│
├── data/                   données de départ — vides, sauf le réseau
│   ├── agencies.js         le réseau — les comptes, eux, viennent de l'API
│   ├── parcels.js          barème par défaut ; aucun colis
│   └── shipments.js        aucune expédition, aucun colisage
│
├── lib/
│   ├── api.js              client HTTP, jetons, traduction API ↔ back-office
│   ├── roles.js            rôles, permissions, garde-fous d'attribution
│   ├── status.js           cycle de vie, modes, unités
│   ├── parcels.js          tarification, paiement, références, QR Code
│   ├── format.js           nombres, dates, volumes — via Intl
│   ├── period.js           plages de dates, bornes alignées sur la journée
│   ├── print.js            impression d'un fragment isolé (étiquette, facture, manifeste)
│   ├── import.js           lecture .xlsx et .csv, alias de colonnes
│   └── export.js           export CSV (BOM UTF-8, séparateur Excel)
│
├── components/
│   ├── layout/             BrandMark, AppSidebar, AppTopbar
│   ├── ui/                 boutons, champs, modale, badges, QR Code, frise,
│   │                       photos, détail du montant, toasts, pagination
│   └── charts/             ChartCard, BarChart, AreaChart, StatusPipeline, StatTile
│
└── views/                  un fichier par écran
    ├── DashboardView, ParcelsView, ParcelDetailView, ParcelNewView
    ├── PackingView, ScanView, TrackingView
    ├── ShipmentsView, ShipmentDetailView, ImportView, BatchView
    ├── PaymentsView, TariffsView, HistoryView
    └── AgenciesView, UsersView, NotificationsView, SettingsView, LoginView
```

---

## Notes techniques

**Cycle de vie.** Le vocabulaire des statuts est celui de l'application mobile
(`types/parcel.ts`), pour que le colis scanné à Foshan et le même colis consulté
depuis le téléphone d'un client affichent le même mot. `lib/status.js` conserve
une table d'équivalences avec l'ancien vocabulaire du back-office
(`en_mer`, `port`, `dedouane`, `livre`) : un export ou une URL enregistrés avant
l'alignement se relisent sans perte.

**QR Code.** Encodé par `qrcode-generator`, rendu en SVG. Un encodeur maison a
été écarté : un QR Code mal formé se voit à l'écran mais ne se lit pas au quai
de chargement, et l'erreur ne se découvre qu'en agence. Le SVG s'imprime net à
n'importe quelle taille, et la zone de silence de quatre modules fait partie de
la norme.

**Lecture caméra.** `BarcodeDetector`, natif sur les navigateurs à moteur
Chromium. Ailleurs — Firefox, Safari — la saisie manuelle prend le relais ;
l'écran le dit au lieu de laisser un bouton inerte.

**Lecture des tableurs.** `read-excel-file` pour le .xlsx, analyseur CSV maison
(RFC 4180 : guillemets, guillemets doublés, sauts de ligne dans un champ,
détection du séparateur, BOM d'Excel). SheetJS a été écarté : sa dernière
version publiée sur npm traîne une pollution de prototype et un ReDoS sans
correctif, et c'est précisément ici qu'on ouvre des fichiers venus de
l'extérieur. **Conséquence : l'ancien format binaire .xls n'est pas lu**, il
faut réenregistrer en .xlsx ou .csv — l'écran le dit.

**Session et jetons.** `lib/api.js` est la seule porte de sortie vers le
réseau. Il porte le jeton, renouvelle une fois avec le `refresh_token` quand
l'accès a expiré — plutôt que de renvoyer quelqu'un à l'écran de connexion au
milieu d'une saisie — et normalise les erreurs en `code` + `message` +
erreurs par champ. Un réseau coupé et un refus applicatif ne se traitent pas
pareil : le premier se réessaie, le second se corrige.

**Photos.** Converties en `data:` URL et gardées en mémoire : cette version ne
dépose rien sur un serveur, et une URL `blob:` ne survivrait pas au
rechargement. Poids plafonné à 4 Mo par image.

**Premier démarrage.** Une base vide affiche une grille de zéros, et un
tableau de zéros ressemble beaucoup à un écran cassé. Le tableau de bord
porte donc un encart qui dit ce qui manque et ouvre les deux chemins qui le
comblent : enregistrer un colis, ou importer un manifeste Excel. L'encart
disparaît dès la première donnée.

**Export CSV.** BOM UTF-8 et point-virgule : sans le BOM, Excel affiche
« DÃ©douanÃ© ».

---

## Vérification

Quatre parcours, tous exécutés contre du réel — pas de simulacre de serveur.

**1. L'API, contre une vraie base MySQL**

```bash
php -S 127.0.0.1:8089 -t /chemin/vers/api-cargo
BASE=http://127.0.0.1:8089/api_web ./api_web/verify.sh   # 55 contrôles
```

**2. La page « Utilisateurs », de bout en bout**

Front → API → MySQL, puis MySQL → API → front : un compte créé dans
l'interface doit se retrouver en base, et une modification faite hors
interface doit réapparaître après rechargement.

```bash
node verify-users.mjs                               # 33 contrôles
```

**3. Le cycle complet d'un compte, contrôlé dans MySQL**

Chaque geste est fait dans le navigateur — création, modification, rôle,
agence, désactivation, suppression — puis vérifié **par une requête SQL
directe**, pas par l'API qui vient de l'écrire. C'est la seule façon de
répondre à « ce que l'écran affiche correspond-il vraiment à la base ? ».
Le parcours crée aussi un compte alors qu'un filtre est posé sur une autre
agence : le compte doit apparaître quand même, et l'écran doit dire pourquoi
les filtres ont été levés.

```bash
node verify-cycle.mjs                               # 15 contrôles
```

**4. Le reste du back-office**

`verify.mjs` ouvre chaque écran dans Chromium, contrôle les gardes de rôle
pour un administrateur et un agent réels — créé puis supprimé par le script —
et exerce les écritures : étape de cycle, encaissement, remise avec motif
obligatoire, création de colis, création et désactivation d'agence,
enregistrement du barème. Puis les trois langues, le thème sombre et
l'absence de débordement horizontal à 820 px.

```bash
node verify.mjs                                     # 48 contrôles
```

**5. Périodes, impression et écrans étroits**

Le sélecteur de plage sur les trois écrans qui le portent — il doit réduire
les compteurs, se souvenir du choix d'une visite à l'autre, et distinguer
« aucune donnée sur cette période » de « aucun résultat » ; l'aperçu du
manifeste avec sa ligne de totaux et ses visas ; puis les dix-sept écrans à
1024, 820, 768 et 640 px, où **la page** ne doit jamais défiler
latéralement — un tableau large défile dans son cadre, c'est voulu ; la page
qui défile emmène la barre latérale avec elle, ce qui ne l'est pas.

Le parcours ne compte plus sur une donnée posée d'avance : là où il lui faut
une expédition, il la crée par l'écran de création. Il vérifie donc aussi ce
chemin-là, et ne dépend plus de ce que quelqu'un aura laissé en base.

Ce parcours n'a pas besoin du serveur : la session est posée dans le
stockage et l'API répondue sur place.

```bash
npm run build && npm run preview                    # port 4173
node verify-periode-impression.mjs                  # 24 contrôles
```

Soit **175 contrôles** au total, tous au vert.

**Toute erreur de console fait échouer un parcours.** Les réponses HTTP
non-2xx provoquées volontairement — mot de passe faux, e-mail en double, API
coupée — sont exclues : ce sont des refus corrects, gérés par l'écran.

Playwright n'est pas une dépendance du produit : `npm i -D playwright` avant
de lancer les parcours 2 à 4.

---

## Brancher le reste de l'API

La connexion et les comptes passent déjà par `api-cargo/api_web`. Pour les
expéditions et les colis, le chemin est le même :

1. Créer côté API les tables métier (colis, événements, tarification,
   paiements, expéditions, lignes de colisage, agences, alertes) et leurs
   points d'entrée, sur le modèle du module `api_web/modules/Users/` —
   un dépôt pour le SQL, un service pour les règles, un contrôleur pour
   le HTTP.
2. Dans `stores/parcels.js` et `stores/shipments.js`, remplacer les tableaux
   en mémoire par des appels via `lib/api.js` — les vues consomment
   `visible`, `search()`, `stats` et ne changent pas.

Les vues n'appellent jamais le réseau directement : c'est ce qui rend ce
remplacement local.

---

## Reste à faire

- Brancher les expéditions et les colis sur l'API (voir ci-dessus).
- Envoi réel des notifications push (le journal est simulé).
- Export PDF direct, sans passer par le dialogue d'impression du navigateur
  (l'étiquette, la facture et le manifeste s'impriment déjà).
- Filtre par plage de dates sur les expéditions et la liste des colis (le
  tableau de bord, l'historique et les paiements le portent déjà).

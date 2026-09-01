#!/usr/bin/env bash
#
# Parcours de vérification de l'API Dashboard Web.
#
# Chaque point d'entrée est appelé pour de vrai, contre une base MySQL
# réelle. Les refus comptent autant que les succès : un garde-fou qui ne
# refuse pas ne sert à rien.
#
#   BASE=http://127.0.0.1:8089/api-cargo/api_web ./verify.sh
#
# `BASE` pointe sur le dossier api_web. Le script essaie d'abord les URL
# lisibles (/users/12) puis, si la réécriture n'est pas active, retombe sur
# la forme longue (index.php?route=users/12) — comme le fait le Dashboard.
set -u

BASE="${BASE:-http://127.0.0.1:8089/api_web}"
OK=0
KO=0
TOKEN=""

say()  { printf '%s\n' "$*"; }

check() {
  if printf '%s' "$3" | grep -q -- "$2"; then
    OK=$((OK + 1)); printf '  ok   %s\n' "$1"
  else
    KO=$((KO + 1)); printf ' ÉCHEC %s\n     attendu « %s »\n     reçu    %s\n' \
      "$1" "$2" "$(printf '%s' "$3" | head -c 320)"
  fi
}

# call <méthode> <route> [corps-json]
call() {
  local method="$1" route="$2" body="${3:-}"
  local args=(-s -X "$method" "$BASE/index.php?route=$route" -H 'Content-Type: application/json')
  [ -n "$TOKEN" ] && args+=(-H "Authorization: Bearer $TOKEN")
  [ -n "$body" ] && args+=(-d "$body")
  curl "${args[@]}"
}

say ''
say '— Accueil —'
check "l'API répond" '"success":true' "$(curl -s "$BASE/index.php")"
check 'la table est annoncée' '"table"' "$(curl -s "$BASE/index.php")"

say ''
say '— Connexion —'
check 'identifiants faux refusés' '"code":"identifiants"' \
  "$(call POST auth/login '{"identifiant":"admin@cargo-star.com","password":"faux"}')"
check 'champs manquants refusés' '"code":"validation"' \
  "$(call POST auth/login '{}')"

LOGIN=$(call POST auth/login '{"identifiant":"admin@cargo-star.com","password":"Admin@2026"}')
check 'connexion administrateur' '"success":true' "$LOGIN"
check 'le mot de passe ne revient jamais' '^0$' \
  "$(printf '%s' "$LOGIN" | grep -c 'password_hash')"
TOKEN=$(printf '%s' "$LOGIN" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')
check 'jeton reçu' '.' "$TOKEN"

check 'profil du porteur' '"email":"admin@cargo-star.com"' "$(call GET auth/me)"

say ''
say '— Référentiel —'
ROLES=$(call GET reference/roles)
check 'rôles : admin et agent'  '"id":"admin"'  "$ROLES"
check 'rôles : pas de superviseur' '^0$' "$(printf '%s' "$ROLES" | grep -c 'superviseur')"
check 'agences du réseau' '"id":"abidjan"' "$(call GET reference/agences)"

say ''
say '— Liste —'
LIST=$(call GET users)
check 'liste des comptes'        '"success":true' "$LIST"
check 'pagination'               '"pagination"'   "$LIST"
check 'compteurs joints'         '"stats"'        "$LIST"
check 'clients du mobile exclus' '^0$' "$(printf '%s' "$LIST" | grep -o '"role":"client"' | wc -l)"
check 'recherche'      'li.wei' "$(call GET 'users&search=wei')"
check 'filtre rôle'    '"role":"agent"' "$(call GET 'users&role=agent')"
check 'filtre statut'  '"success":true' "$(call GET 'users&statut=actif')"
check 'compteurs seuls' '"administrateurs"' "$(call GET users/stats)"

say ''
say '— Création —'
STAMP="$(date +%s | tail -c 6)"
MAIL="verif.web.$STAMP@cargostar.com"
CREATE=$(call POST users "{
  \"nom\":\"ZOUMANA\",\"prenom\":\"Test\",\"username\":\"z.test$STAMP\",
  \"email\":\"$MAIL\",\"telephone\":\"+22507000$STAMP\",
  \"password\":\"Agent2026\",\"role\":\"agent\",\"agence\":\"abidjan\",
  \"statut\":\"actif\",\"code_acces\":\"4$STAMP\",\"notes\":\"Parcours de vérification\"
}")
check 'création d’un agent' '"message":"Compte créé."' "$CREATE"
NEW_ID=$(printf '%s' "$CREATE" | sed -n 's/.*"data":{"id":\([0-9]*\).*/\1/p')
check 'identifiant renvoyé' '[0-9]' "$NEW_ID"

# Le point qui posait problème : le compte tout juste créé doit se trouver
# en tête de la liste, là où regarde celui qui vient de le créer.
FIRST=$(call GET users | sed -n 's/.*"data":\[{"id":\([0-9]*\).*/\1/p')
check 'le compte créé arrive en tête de liste' "^${NEW_ID}$" "$FIRST"

check 'e-mail en double refusé'      'déjà utilisée' "$(call POST users "{\"nom\":\"X\",\"email\":\"$MAIL\",\"password\":\"Agent2026\",\"role\":\"agent\"}")"
check 'identifiant en double refusé' 'déjà utilisé'  "$(call POST users "{\"nom\":\"Y\",\"username\":\"z.test$STAMP\",\"email\":\"autre.$STAMP@cargostar.com\",\"password\":\"Agent2026\",\"role\":\"agent\"}")"
check 'mot de passe trop court refusé' 'au moins 8 caractères' "$(call POST users '{"nom":"X","email":"court@cargostar.com","password":"abc","role":"agent"}')"
check 'rôle inconnu refusé'  '"code":"validation"' "$(call POST users '{"nom":"X","email":"role@cargostar.com","password":"Agent2026","role":"superviseur"}')"
check 'agence inconnue refusée' '"code":"validation"' "$(call POST users "{\"nom\":\"X\",\"email\":\"ag.$STAMP@cargostar.com\",\"password\":\"Agent2026\",\"role\":\"agent\",\"agence\":\"tombouctou\"}")"

say ''
say '— Consultation —'
check 'fiche par identifiant' "\"email\":\"$MAIL\"" "$(call GET "users/$NEW_ID")"
check 'compte inexistant'    '"code":"notFound"'    "$(call GET users/999999)"

say ''
say '— Modification —'
check 'modification des coordonnées' '"prenom":"Kouassi"' \
  "$(call PUT "users/$NEW_ID" '{"prenom":"Kouassi","ville":"Abidjan"}')"
check 'changement de rôle'  '"role":"admin"' "$(call PATCH "users/$NEW_ID/role" '{"role":"admin"}')"
check 'retour au rôle agent' '"role":"agent"' "$(call PATCH "users/$NEW_ID/role" '{"role":"agent"}')"
check 'rattachement à une agence' '"agence":"dakar"' "$(call PATCH "users/$NEW_ID/agence" '{"agence":"dakar"}')"
check 'agence libellée' '"agence_libelle":"Dakar"' "$(call GET "users/$NEW_ID")"
check 'permission hors rôle accordée' '"permissions_sup":\["tariffs.edit"\]' \
  "$(call PATCH "users/$NEW_ID/permissions" '{"permissions":["tariffs.edit"]}')"
check 'permission inconnue ignorée' '"permissions_sup":\[\]' \
  "$(call PATCH "users/$NEW_ID/permissions" '{"permissions":["licorne.voler"]}')"

say ''
say '— Statut —'
check 'désactivation' '"statut":"inactif"'  "$(call POST "users/$NEW_ID/desactiver")"
check 'le compte désactivé ne se connecte plus' '"code":"compte_inactif"' \
  "$(curl -s -X POST "$BASE/index.php?route=auth/login" -H 'Content-Type: application/json' \
      -d "{\"identifiant\":\"$MAIL\",\"password\":\"Agent2026\"}")"
check 'activation'   '"statut":"actif"'     "$(call POST "users/$NEW_ID/activer")"
check 'statut suspendu' '"statut":"suspendu"' "$(call PATCH "users/$NEW_ID/statut" '{"statut":"suspendu"}')"
check 'retour actif' '"statut":"actif"'     "$(call POST "users/$NEW_ID/activer")"

say ''
say '— Mot de passe —'
RESET=$(call POST "users/$NEW_ID/password")
check 'réinitialisation' '"password"' "$RESET"
NEWPASS=$(printf '%s' "$RESET" | sed -n 's/.*"password":"\([^"]*\)".*/\1/p')
check 'le nouveau mot de passe ouvre une session' '"success":true' \
  "$(curl -s -X POST "$BASE/index.php?route=auth/login" -H 'Content-Type: application/json' \
      -d "{\"identifiant\":\"$MAIL\",\"password\":\"$NEWPASS\"}")"
check 'connexion par identifiant court' '"success":true' \
  "$(curl -s -X POST "$BASE/index.php?route=auth/login" -H 'Content-Type: application/json' \
      -d "{\"identifiant\":\"z.test$STAMP\",\"password\":\"$NEWPASS\"}")"

say ''
say '— Garde-fous —'
check 'action sur son propre compte refusée' '"code":"self"' "$(call POST users/1/desactiver)"
check 'se rétrograder soi-même refusé'       '"code":"self"' "$(call PATCH users/1/role '{"role":"agent"}')"
check 'sans jeton, rien ne passe' '"code":"non_authentifie"' \
  "$(curl -s "$BASE/index.php?route=users")"
check 'méthode inadaptée signalée' '"code":"method_not_allowed"' \
  "$(call DELETE users)"
check 'route inconnue signalée' '"code":"route_inconnue"' "$(call GET licornes)"

say ''
say '— Session agent : lecture seule —'
call POST "users/$NEW_ID/password" '{"password":"Agent2026"}' >/dev/null
AGENT=$(curl -s -X POST "$BASE/index.php?route=auth/login" -H 'Content-Type: application/json' \
  -d "{\"identifiant\":\"$MAIL\",\"password\":\"Agent2026\"}")
ADMIN_TOKEN="$TOKEN"
TOKEN=$(printf '%s' "$AGENT" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')

check 'agent : lecture autorisée'   '"success":true'     "$(call GET users)"
check 'agent : création refusée'    '"code":"forbidden"' "$(call POST users '{"nom":"Z","email":"z@cargostar.com","password":"Agent2026","role":"agent"}')"
check 'agent : suppression refusée' '"code":"forbidden"' "$(call DELETE users/3)"
check 'agent : cloisonné sur son agence' '^0$' \
  "$(call GET users | grep -o '"agence":"foshan"' | wc -l)"

say ''
say '— Suppression —'
TOKEN="$ADMIN_TOKEN"
check 'suppression du compte de test' '"message":"Compte supprimé."' "$(call DELETE "users/$NEW_ID")"
check 'le compte a bien disparu' '"code":"notFound"' "$(call GET "users/$NEW_ID")"

say ''
say "$OK contrôle(s) réussi(s), $KO échec(s)."
[ "$KO" -eq 0 ]

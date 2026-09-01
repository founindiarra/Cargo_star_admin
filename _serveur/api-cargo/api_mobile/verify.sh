#!/usr/bin/env bash
#
# Parcours de vérification de l'API Mobile.
#
# Les vingt points d'entrée repris de l'ancienne API sont appelés pour de
# vrai, contre une base MySQL réelle. Le but n'est pas de prouver que le
# code est nouveau — il ne l'est pas — mais qu'il fonctionne toujours depuis
# son nouveau dossier : chemins, en-tête Authorization, URL des fichiers.
#
#   BASE=https://votre-domaine/api-cargo/api_mobile ./verify.sh
#
set -u

BASE="${BASE:-http://127.0.0.1:8093/api_mobile}"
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

# call <méthode> <fichier?action=…> [corps-json]
call() {
  local method="$1" route="$2" body="${3:-}"
  local args=(-s -X "$method" "$BASE/$route" -H 'Content-Type: application/json')
  [ -n "$TOKEN" ] && args+=(-H "Authorization: Bearer $TOKEN")
  [ -n "$body" ] && args+=(-d "$body")
  curl "${args[@]}"
}

STAMP="$(date +%s | tail -c 6)"

say ''
say '— Accueil et diagnostic —'
HOME_JSON=$(curl -s "$BASE/index.php")
check "l'API répond"                '"success":true'     "$HOME_JSON"
check 'la base est joignable'       '"connectee":true'   "$HOME_JSON"
check 'le dossier uploads est inscriptible' '"accessible":true' "$HOME_JSON"
# L'URL des fichiers doit suivre le dossier : construite sur le domaine seul,
# chaque photo téléversée renverrait un 404.
check 'l’URL des fichiers pointe dans api_mobile' 'api_mobile/uploads' "$HOME_JSON"

say ''
say '— Connexion —'
check 'mot de passe faux refusé' '"success":false' \
  "$(call POST 'api/login.php?action=login' '{"identifiant":"admin@cargo-star.com","password":"faux"}')"
check 'identifiant inconnu refusé' '"success":false' \
  "$(call POST 'api/login.php?action=login' '{"identifiant":"personne@nulle.part","password":"Admin@2026"}')"
check 'champs manquants refusés' '"success":false' \
  "$(call POST 'api/login.php?action=login' '{}')"

LOGIN=$(call POST 'api/login.php?action=login' '{"identifiant":"admin@cargo-star.com","password":"Admin@2026"}')
check 'connexion par e-mail'           '"message":"Connexion réussie."' "$LOGIN"
check 'le mot de passe ne revient pas' '^0$' \
  "$(printf '%s' "$LOGIN" | grep -c 'password_hash')"
check 'le code d’accès ne revient pas' '^0$' \
  "$(printf '%s' "$LOGIN" | grep -c '"code_acces"')"

TOKEN=$(printf '%s' "$LOGIN" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')
REFRESH=$(printf '%s' "$LOGIN" | sed -n 's/.*"refresh_token":"\([^"]*\)".*/\1/p')
check 'jeton d’accès reçu'      '.' "$TOKEN"
check 'jeton de renouvellement' '.' "$REFRESH"

check 'connexion par téléphone' '"success":true' \
  "$(curl -s -X POST "$BASE/api/login.php?action=login" -H 'Content-Type: application/json' \
      -d '{"identifiant":"+2250700000000","password":"Admin@2026"}')"

say ''
say '— Jeton porté par l’en-tête Authorization —'
# Le point qui casse le plus souvent après un déménagement de dossier :
# Apache en CGI n'transmet pas l'en-tête, et tout répond 401.
check 'profil du porteur'          '"email":"admin@cargo-star.com"' "$(call GET 'api/auth.php?action=me')"
check 'jeton reconnu comme valide' '"valide":true'                  "$(call GET 'api/auth.php?action=verify')"
check 'sans jeton, rien ne passe'  '"code":"non_authentifie"' \
  "$(curl -s "$BASE/api/auth.php?action=me")"
check 'jeton falsifié refusé' '"code":"non_authentifie"' \
  "$(curl -s "$BASE/api/auth.php?action=me" -H 'Authorization: Bearer nimportequoi')"

say ''
say '— Renouvellement —'
NEW=$(curl -s -X POST "$BASE/api/auth.php?action=refresh" -H 'Content-Type: application/json' \
      -d "{\"refresh_token\":\"$REFRESH\"}")
check 'nouveau couple de jetons' '"access_token"' "$NEW"
check 'le nouveau jeton ouvre le profil' '"success":true' \
  "$(curl -s "$BASE/api/auth.php?action=me" \
      -H "Authorization: Bearer $(printf '%s' "$NEW" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')")"

say ''
say '— Inscription d’un client —'
MAIL="verif.mobile.$STAMP@cargostar.com"
REG=$(curl -s -X POST "$BASE/api/auth.php?action=register" -H 'Content-Type: application/json' \
      -d "{\"nom\":\"Verification\",\"prenom\":\"Mobile\",\"email\":\"$MAIL\",\"telephone\":\"+22509$STAMP\",\"password\":\"Mobile2026\",\"pays\":\"CI\",\"ville\":\"Abidjan\",\"langue\":\"fr\"}")
check 'inscription acceptée'    '"success":true'   "$REG"
check 'rôle client par défaut'  '"role":"client"'  "$REG"
check 'jeton délivré à l’inscription' '"access_token"' "$REG"
check 'e-mail en double refusé' 'déjà utilisée' \
  "$(curl -s -X POST "$BASE/api/auth.php?action=register" -H 'Content-Type: application/json' \
      -d "{\"nom\":\"X\",\"email\":\"$MAIL\",\"password\":\"Mobile2026\"}")"
check 'mot de passe trop court refusé' 'au moins 8 caractères' \
  "$(curl -s -X POST "$BASE/api/auth.php?action=register" -H 'Content-Type: application/json' \
      -d "{\"nom\":\"X\",\"email\":\"court.$STAMP@cargostar.com\",\"password\":\"abc\"}")"
# Sans jeton d'administrateur, demander le rôle « agent » ne l'accorde pas.
check 'rôle privilégié refusé sans administrateur' '"role":"client"' \
  "$(curl -s -X POST "$BASE/api/auth.php?action=register" -H 'Content-Type: application/json' \
      -d "{\"nom\":\"Y\",\"email\":\"role.$STAMP@cargostar.com\",\"password\":\"Mobile2026\",\"role\":\"agent\"}")"

CLIENT_TOKEN=$(printf '%s' "$REG" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')

say ''
say '— Profil et mot de passe —'
check 'mise à jour du profil' '"ville":"Bouaké"' \
  "$(curl -s -X POST "$BASE/api/auth.php?action=profile" -H 'Content-Type: application/json' \
      -H "Authorization: Bearer $CLIENT_TOKEN" -d '{"ville":"Bouaké","langue":"fr"}')"
check 'profil vide refusé' 'Aucune donnée' \
  "$(curl -s -X POST "$BASE/api/auth.php?action=profile" -H 'Content-Type: application/json' \
      -H "Authorization: Bearer $CLIENT_TOKEN" -d '{}')"

PASS=$(curl -s -X POST "$BASE/api/auth.php?action=password" -H 'Content-Type: application/json' \
       -H "Authorization: Bearer $CLIENT_TOKEN" \
       -d '{"ancien_password":"Mobile2026","nouveau_password":"Mobile2027"}')
check 'changement de mot de passe' '"success":true' "$PASS"
check 'de nouveaux jetons sont rendus' '"access_token"' "$PASS"
check 'l’ancien mot de passe ne marche plus' '"success":false' \
  "$(curl -s -X POST "$BASE/api/login.php?action=login" -H 'Content-Type: application/json' \
      -d "{\"identifiant\":\"$MAIL\",\"password\":\"Mobile2026\"}")"
check 'le nouveau mot de passe ouvre une session' '"success":true' \
  "$(curl -s -X POST "$BASE/api/login.php?action=login" -H 'Content-Type: application/json' \
      -d "{\"identifiant\":\"$MAIL\",\"password\":\"Mobile2027\"}")"
check 'ancien mot de passe faux refusé' '"success":false' \
  "$(curl -s -X POST "$BASE/api/auth.php?action=password" -H 'Content-Type: application/json' \
      -H "Authorization: Bearer $CLIENT_TOKEN" \
      -d '{"ancien_password":"faux","nouveau_password":"Mobile2028"}')"

say ''
say '— Connexion du personnel par code —'
check 'code d’accès valide' '"success":true' \
  "$(curl -s -X POST "$BASE/api/login.php?action=code" -H 'Content-Type: application/json' \
      -d '{"code":"482913"}')"
check 'code inconnu refusé' '"success":false' \
  "$(curl -s -X POST "$BASE/api/login.php?action=code" -H 'Content-Type: application/json' \
      -d '{"code":"000001"}')"

say ''
say '— Comptes (personnel) —'
LIST=$(call GET 'api/auth.php?action=users&per_page=100')
check 'liste des comptes'  '"success":true'  "$LIST"
check 'pagination jointe'  '"pagination"'    "$LIST"
check 'recherche'          "$MAIL"           "$(call GET "api/auth.php?action=users&search=verif.mobile.$STAMP")"
check 'filtre par rôle'    '"role":"client"' "$(call GET 'api/auth.php?action=users&role=client')"

NEW_ID=$(printf '%s' "$REG" | sed -n 's/.*"user":{"id":\([0-9]*\).*/\1/p')
check 'identifiant du compte créé' '[0-9]' "$NEW_ID"
check 'changement de statut' '"statut":"suspendu"' \
  "$(call POST 'api/auth.php?action=statut' "{\"id\":$NEW_ID,\"statut\":\"suspendu\"}")"
check 'un compte suspendu ne se connecte plus' '"success":false' \
  "$(curl -s -X POST "$BASE/api/login.php?action=login" -H 'Content-Type: application/json' \
      -d "{\"identifiant\":\"$MAIL\",\"password\":\"Mobile2027\"}")"
check 'retour au statut actif' '"statut":"actif"' \
  "$(call POST 'api/auth.php?action=statut' "{\"id\":$NEW_ID,\"statut\":\"actif\"}")"
check 'changement de rôle' '"role":"agent"' \
  "$(call POST 'api/auth.php?action=role' "{\"id\":$NEW_ID,\"role\":\"agent\"}")"
check 'statut inconnu refusé' '"success":false' \
  "$(call POST 'api/auth.php?action=statut' "{\"id\":$NEW_ID,\"statut\":\"licorne\"}")"
check 'agir sur son propre compte refusé' 'votre propre statut' \
  "$(call POST 'api/auth.php?action=statut' '{"id":1,"statut":"suspendu"}')"

# Deux rôles, et deux seulement : « superviseur » ne doit plus pouvoir être
# attribué, ni à l'inscription ni par un changement de rôle.
check 'rôle superviseur refusé au changement de rôle' 'rôle valides requis' \
  "$(call POST 'api/auth.php?action=role' "{\"id\":$NEW_ID,\"role\":\"supervisor\"}")"
check 'superviseur absent de la liste des rôles' '^0$' \
  "$(call POST 'api/auth.php?action=role' "{\"id\":$NEW_ID,\"role\":\"licorne\"}" | grep -c 'supervisor')"
check 'rôle superviseur refusé à l’inscription' '"role":"client"' \
  "$(curl -s -X POST "$BASE/api/auth.php?action=register" -H 'Content-Type: application/json' \
      -H "Authorization: Bearer $TOKEN" \
      -d "{\"nom\":\"Z\",\"email\":\"sup.$STAMP@cargostar.com\",\"password\":\"Mobile2026\",\"role\":\"supervisor\"}")"
check 'aucun compte superviseur ne subsiste' '^0$' \
  "$(call GET 'api/auth.php?action=users&per_page=100' | grep -c '"role":"supervisor"')"

say ''
say '— Fichiers —'
TMP="$(mktemp -d)"
printf 'CARGO STAR — fichier de vérification %s\n' "$STAMP" > "$TMP/preuve.txt"

UP=$(curl -s -X POST "$BASE/api/upload.php?action=upload" \
     -H "Authorization: Bearer $TOKEN" \
     -F "fichier=@$TMP/preuve.txt;type=text/plain" \
     -F "reference=VERIF-$STAMP")
check 'téléversement accepté' '"success":true' "$UP"
check 'l’URL rendue pointe dans api_mobile' 'api_mobile/uploads' "$UP"
FILE_UUID=$(printf '%s' "$UP" | sed -n 's/.*"uuid":"\([^"]*\)".*/\1/p')
check 'identifiant du fichier' '.' "$FILE_UUID"

check 'liste des fichiers'    '"success":true' "$(call GET 'api/upload.php?action=list')"
check 'liste par référence'   "VERIF-$STAMP"   "$(call GET "api/upload.php?action=list&reference=VERIF-$STAMP")"
check 'détail du fichier'     '"success":true' "$(call GET "api/upload.php?action=get&uuid=$FILE_UUID")"
check 'le fichier se télécharge' 'fichier de vérification' \
  "$(curl -s "$BASE/api/upload.php?action=download&uuid=$FILE_UUID" -H "Authorization: Bearer $TOKEN")"
check 'téléversement refusé sans jeton' '"code":"non_authentifie"' \
  "$(curl -s -X POST "$BASE/api/upload.php?action=upload" -F "fichier=@$TMP/preuve.txt;type=text/plain")"
check 'suppression du fichier' '"success":true' \
  "$(call POST 'api/upload.php?action=delete' "{\"uuid\":\"$FILE_UUID\"}")"
rm -rf "$TMP"

say ''
say '— Routes inconnues —'
check 'action inconnue signalée sur login'  'Action inconnue' "$(call GET 'api/login.php?action=licorne')"
check 'action inconnue signalée sur auth'   'Action inconnue' "$(call GET 'api/auth.php?action=licorne')"
check 'action inconnue signalée sur upload' 'Action inconnue' "$(call GET 'api/upload.php?action=licorne')"

say ''
say '— Déconnexion —'
CLIENT_TOKEN=$(curl -s -X POST "$BASE/api/login.php?action=login" -H 'Content-Type: application/json' \
  -d "{\"identifiant\":\"$MAIL\",\"password\":\"Mobile2027\"}" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')
check 'déconnexion' '"success":true' \
  "$(curl -s -X POST "$BASE/api/login.php?action=logout" -H "Authorization: Bearer $CLIENT_TOKEN")"
check 'le jeton est invalidé sur-le-champ' '"code":"non_authentifie"' \
  "$(curl -s "$BASE/api/auth.php?action=me" -H "Authorization: Bearer $CLIENT_TOKEN")"

# Ménage : le compte de vérification ne doit pas rester en base.
if [ -n "${NEW_ID:-}" ]; then
  call POST 'api/auth.php?action=statut' "{\"id\":$NEW_ID,\"statut\":\"inactif\"}" >/dev/null
fi

say ''
say "$OK contrôle(s) réussi(s), $KO échec(s)."
[ "$KO" -eq 0 ]

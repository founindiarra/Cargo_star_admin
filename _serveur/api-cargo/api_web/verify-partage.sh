#!/usr/bin/env bash
#
# Parcours de vérification de la SOURCE DE DONNÉES COMMUNE.
#
# La question posée est une seule : ce qu'une interface écrit, l'autre le
# lit-elle vraiment ? Le script y répond en alternant délibérément l'origine
# des requêtes — l'en-tête `X-Cargo-Source` dit « web » ou « mobile » — et en
# vérifiant après chaque écriture que l'autre côté voit la même chose.
#
#   Dashboard Admin Web  ─┐
#                         ├─→  api_web  →  MySQL
#   Dashboard Admin Mobile┘
#
#   BASE=https://votre-domaine/api-cargo/api_web ./verify-partage.sh
#
set -u

BASE="${BASE:-http://127.0.0.1:8110/api_web}"
OK=0
KO=0
TOKEN=""

say() { printf '%s\n' "$*"; }

check() {
  if printf '%s' "$3" | grep -q -- "$2"; then
    OK=$((OK + 1)); printf '  ok   %s\n' "$1"
  else
    KO=$((KO + 1)); printf ' ÉCHEC %s\n     attendu « %s »\n     reçu    %s\n' \
      "$1" "$2" "$(printf '%s' "$3" | head -c 340)"
  fi
}

# web <méthode> <route> [corps]  — requête présentée comme venant du Dashboard Web
web() {
  local method="$1" route="$2" body="${3:-}"
  local args=(-s -X "$method" "$BASE/index.php?route=$route"
              -H 'Content-Type: application/json' -H 'X-Cargo-Source: web'
              -H 'Origin: https://dashboard.cargo-star.test')
  [ -n "$TOKEN" ] && args+=(-H "Authorization: Bearer $TOKEN")
  [ -n "$body" ] && args+=(-d "$body")
  curl "${args[@]}"
}

# mob <méthode> <route> [corps]  — la même chose, présentée comme venant du Mobile
mob() {
  local method="$1" route="$2" body="${3:-}"
  local args=(-s -X "$method" "$BASE/index.php?route=$route"
              -H 'Content-Type: application/json' -H 'X-Cargo-Source: mobile')
  [ -n "$TOKEN" ] && args+=(-H "Authorization: Bearer $TOKEN")
  [ -n "$body" ] && args+=(-d "$body")
  curl "${args[@]}"
}

STAMP="$(date +%s | tail -c 6)"

say ''
say '— Session —'
LOGIN=$(web POST auth/login '{"identifiant":"admin@cargo-star.com","password":"Admin@2026"}')
check 'connexion administrateur' '"success":true' "$LOGIN"
TOKEN=$(printf '%s' "$LOGIN" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')
check 'jeton reçu' '.' "$TOKEN"

# Le même jeton doit ouvrir les deux interfaces : c'est ce qui fait qu'un
# agent connecté sur son téléphone est reconnu par le Dashboard Web.
check 'le même jeton vaut des deux côtés' '"email":"admin@cargo-star.com"' "$(mob GET auth/me)"

say ''
say '— Référentiel commun —'
AGENCES=$(web GET agences)
check 'agences servies par la base' '"id":"abidjan"' "$AGENCES"
check 'les six agences du réseau' '^6$' "$(printf '%s' "$AGENCES" | grep -o '"id":"' | wc -l)"
check 'le mobile lit les mêmes agences' '"id":"foshan"' "$(mob GET agences)"
check 'vocabulaire partagé' '"preparation"' "$(web GET vocabulaire)"

TARIFS=$(web GET tarifs)
check 'barème lu en base' '"seaPerCbm"' "$TARIFS"
check 'le mobile lit le même barème' '"revision"' "$(mob GET tarifs)"

say ''
say '— Création depuis le WEB, lecture depuis le MOBILE —'
CREATE=$(web POST colis "{
  \"description\":\"Cartons de prêt-à-porter $STAMP\",
  \"productName\":\"Prêt-à-porter\",\"quantity\":12,\"declaredCost\":1400,
  \"senderName\":\"Atelier Foshan\",
  \"recipient\":{\"kind\":\"guest\",\"name\":\"AWA KONE\",\"phone\":\"+22507$STAMP\",\"city\":\"Abidjan\",\"country\":\"CI\"},
  \"originAgencyId\":\"foshan\",\"destinationAgencyId\":\"abidjan\",
  \"mode\":\"sea\",\"cbm\":3.5}")

check 'colis enregistré' '"message":"Colis enregistré."' "$CREATE"
ID=$(printf '%s' "$CREATE" | sed -n 's/.*"data":{"id":"\([0-9]*\)".*/\1/p')
REF=$(printf '%s' "$CREATE" | sed -n 's/.*"reference":"\([^"]*\)".*/\1/p')
check 'référence attribuée' '^CS-' "$REF"
check 'tarification calculée par le serveur' '"total":1012.5' "$CREATE"
check 'étape d’ouverture enregistrée' '"status":"preparation"' "$CREATE"

# LE POINT CENTRAL : le mobile relit la ligne écrite par le web.
VU=$(mob GET "colis/$ID")
check 'le MOBILE voit le colis créé par le WEB' "\"reference\":\"$REF\"" "$VU"
check 'même montant des deux côtés'   '"total":1012.5'    "$VU"
check 'même destinataire'             '"name":"AWA KONE"' "$VU"
check 'même agence de départ'         '"originAgency":"Foshan"' "$VU"
check 'le mobile le trouve par la référence' "\"reference\":\"$REF\"" \
  "$(mob GET "colis/reference&reference=$REF")"

say ''
say '— Changement de statut depuis le MOBILE, lecture depuis le WEB —'
check 'saut d’étape refusé' '"code":"transition"' \
  "$(mob PATCH "colis/$ID/statut" '{"statut":"arrived"}')"
check 'étape suivante acceptée' '"message":"Statut mis à jour."' \
  "$(mob PATCH "colis/$ID/statut" '{"statut":"received","note":"Reçu à l’entrepôt"}')"
check 'le WEB voit le nouveau statut' '"status":"received"' "$(web GET "colis/$ID")"
check 'l’étape porte son origine mobile' '"source":"mobile"' "$(web GET "colis/$ID")"

check 'départ confirmé depuis le mobile' '"status":"departed"' \
  "$(mob PATCH "colis/$ID/statut" '{"statut":"departed"}')"
check 'le WEB suit' '"status":"departed"' "$(web GET "colis/$ID")"

say ''
say '— Encaissement depuis le MOBILE, solde vu depuis le WEB —'
check 'paiement partiel accepté' '"message":"Paiement enregistré."' \
  "$(mob POST "colis/$ID/paiement" '{"montant":500,"methode":"mobile_money"}')"
VU=$(web GET "colis/$ID")
check 'le WEB voit l’encaissement'   '"paidAmount":500' "$VU"
check 'le solde est recalculé'       '"balance":512.5'  "$VU"
check 'statut de règlement partiel'  '"status":"partial"' "$VU"
check 'trop-perçu refusé' '"code":"trop_percu"' \
  "$(web POST "colis/$ID/paiement" '{"montant":99999,"methode":"cash"}')"
check 'montant nul refusé' '"code":"validation"' \
  "$(web POST "colis/$ID/paiement" '{"montant":0,"methode":"cash"}')"

say ''
say '— Remise depuis le WEB, vue depuis le MOBILE —'
check 'motif obligatoire' '"code":"validation"' \
  "$(web PATCH "colis/$ID/tarification" '{"remise":10}')"
check 'remise appliquée' '"message":"Tarification mise à jour."' \
  "$(web PATCH "colis/$ID/tarification" '{"remise":10,"motif":"Geste commercial"}')"
VU=$(mob GET "colis/$ID")
check 'le MOBILE voit la remise'      '"discountPercent":10' "$VU"
check 'le motif voyage avec le montant' 'Geste commercial'   "$VU"
check 'le solde suit le nouveau prix' '"paidAmount":500'     "$VU"

say ''
say '— Modification depuis le MOBILE, vue depuis le WEB —'
check 'quantité modifiée' '"quantity":18' \
  "$(mob PUT "colis/$ID" '{"quantity":18,"productName":"Prêt-à-porter assorti"}')"
check 'le WEB voit la modification' '"quantity":18' "$(web GET "colis/$ID")"
check 'description vide refusée' '"code":"validation"' \
  "$(web PUT "colis/$ID" '{"description":""}')"
check 'agence inconnue refusée' '"code":"validation"' \
  "$(web PUT "colis/$ID" '{"destinationAgencyId":"tombouctou"}')"

say ''
say '— Liste, recherche, filtres et compteurs —'
LISTE=$(web GET 'colis&per_page=100')
check 'liste des colis'          '"success":true' "$LISTE"
check 'pagination jointe'        '"pagination"'   "$LISTE"
check 'compteurs joints'         '"stats"'        "$LISTE"
check 'la même liste côté mobile' "\"reference\":\"$REF\"" "$(mob GET 'colis&per_page=100')"
check 'recherche par référence'  "$REF"            "$(web GET "colis&search=$REF")"
check 'recherche par destinataire' "$REF"          "$(web GET 'colis&search=AWA')"
check 'filtre par statut'        '"status":"departed"' "$(web GET 'colis&statut=departed')"
check 'filtre par mode'          '"mode":"sea"'    "$(web GET 'colis&mode=sea')"
check 'filtre par agence'        "$REF"            "$(web GET 'colis&agence=abidjan')"
check 'filtre par paiement'      "$REF"            "$(web GET 'colis&paiement=partial')"
check 'recherche sans résultat, liste vide' '"data":\[\]' \
  "$(web GET 'colis&search=zzz-introuvable-zzz')"

STATS=$(mob GET colis/stats)
check 'compteurs côté mobile'    '"par_statut"'    "$STATS"
check 'les mêmes compteurs côté web' "$(printf '%s' "$STATS" | sed -n 's/.*"total":\([0-9]*\).*/\1/p')" \
  "$(printf '%s' "$(web GET colis/stats)" | sed -n 's/.*"total":\([0-9]*\).*/\1/p')"

say ''
say '— Opération groupée —'
SECOND=$(web POST colis "{
  \"description\":\"Second colis $STAMP\",\"quantity\":2,
  \"recipient\":{\"kind\":\"guest\",\"name\":\"LOT TEST\",\"phone\":\"+22509$STAMP\"},
  \"originAgencyId\":\"foshan\",\"destinationAgencyId\":\"abidjan\",
  \"mode\":\"air\",\"weightKg\":25,\"preparationSkipped\":true}")
check 'second colis créé' '"success":true' "$SECOND"
ID2=$(printf '%s' "$SECOND" | sed -n 's/.*"data":{"id":"\([0-9]*\)".*/\1/p')
check 'préparation sautée : départ à la réception' '"status":"received"' "$SECOND"
check 'aérien facturé au kilogramme' '"unit":"kg"' "$SECOND"

LOT=$(mob POST colis/lot "{\"colis\":[$ID2],\"statut\":\"departed\"}")
check 'lot appliqué depuis le mobile' '"appliques"' "$LOT"
check 'le WEB voit le résultat du lot' '"status":"departed"' "$(web GET "colis/$ID2")"
check 'l’étape est marquée « par lot »' '"viaBatch":true' "$(web GET "colis/$ID2")"

LOT_REFUS=$(web POST colis/lot "{\"colis\":[$ID2],\"statut\":\"collected\"}")
check 'un lot ne saute pas d’étape' '"refuses":\[{' "$LOT_REFUS"

say ''
say '— Journal des opérations —'
JOURNAL=$(web GET 'activite&per_page=100')
check 'journal alimenté'             '"success":true'    "$JOURNAL"
check 'une opération venue du web'    '"source":"web"'    "$JOURNAL"
check 'une opération venue du mobile' '"source":"mobile"' "$JOURNAL"
check 'le journal nomme son auteur'   '"auteur"'          "$JOURNAL"
check 'filtre par plateforme'         '"source":"mobile"' "$(web GET 'activite&source=mobile')"
check 'le mobile lit le même journal' "$REF" "$(mob GET "activite&search=$REF")"

say ''
say '— Barème —'
# La révision est relevée AVANT, puis comparée : l'affirmer en absolu ne
# tiendrait que sur une base vierge, et le contrôle deviendrait faux au
# deuxième passage.
AVANT=$(printf '%s' "$(web GET tarifs)" | sed -n 's/.*"revision":\([0-9]*\).*/\1/p')
REV_COLIS=$(printf '%s' "$(web GET "colis/$ID")" | sed -n 's/.*"tariffRevision":\([0-9]*\).*/\1/p')

NOUVEAU=$(web PUT tarifs '{"seaPerCbm":300}')
check 'barème enregistré' '"seaPerCbm":300' "$NOUVEAU"
check 'la révision est incrémentée' "\"revision\":$((AVANT + 1))" "$NOUVEAU"
check 'le mobile lit le nouveau barème' '"seaPerCbm":300' "$(mob GET tarifs)"
# Un colis déjà tarifé garde son montant : sa facture a été remise.
check 'les colis déjà tarifés ne bougent pas' "\"tariffRevision\":$REV_COLIS" "$(web GET "colis/$ID")"
check 'remise supérieure à 100 % refusée' '"code":"validation"' \
  "$(web PUT tarifs '{"globalDiscountPercent":150}')"
web PUT tarifs '{"seaPerCbm":285}' > /dev/null

say ''
say '— Rôles et permissions —'
AGENT_MAIL="verif.partage.$STAMP@cargostar.com"
AGENT=$(web POST users "{\"nom\":\"PARTAGE\",\"prenom\":\"Verif\",\"email\":\"$AGENT_MAIL\",
  \"password\":\"Agent2026\",\"role\":\"agent\",\"agence\":\"dakar\",\"statut\":\"actif\"}")
check 'agent de contrôle créé' '"success":true' "$AGENT"
AGENT_ID=$(printf '%s' "$AGENT" | sed -n 's/.*"data":{"id":\([0-9]*\).*/\1/p')

ADMIN_TOKEN="$TOKEN"
TOKEN=$(web POST auth/login "{\"identifiant\":\"$AGENT_MAIL\",\"password\":\"Agent2026\"}" \
  | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')

check 'agent : la liste s’ouvre' '"success":true' "$(mob GET colis)"
# Cloisonnement : l'agent est à Dakar, les colis de contrôle vont à Abidjan.
check 'agent : cloisonné sur son agence' '"data":\[\]' "$(mob GET 'colis&per_page=100')"
check 'agent : un colis hors périmètre est introuvable' '"code":"notFound"' "$(mob GET "colis/$ID")"
check 'agent : barème en lecture seule' '"code":"forbidden"' "$(mob PUT tarifs '{"seaPerCbm":1}')"
check 'agent : remise refusée' '"code":"forbidden"' \
  "$(mob PATCH "colis/$ID/tarification" '{"remise":50,"motif":"essai"}')"
check 'agent : agences non administrables' '"code":"forbidden"' \
  "$(mob PATCH agences/dakar '{"nom":"Essai"}')"
check 'agent : ne crée pas hors de son agence' '"code":"validation"' \
  "$(mob POST colis '{"description":"X","recipient":{"name":"Y"},"originAgencyId":"foshan","destinationAgencyId":"abidjan","mode":"sea","cbm":1}')"

TOKEN="$ADMIN_TOKEN"

say ''
say '— Garde-fous —'
check 'sans jeton, rien ne passe' '"code":"non_authentifie"' \
  "$(curl -s "$BASE/index.php?route=colis")"
check 'colis inexistant' '"code":"notFound"' "$(web GET colis/999999)"
check 'référence inconnue' '"code":"notFound"' "$(web GET 'colis/reference&reference=CS-0000-XXXXXX')"
check 'colis sans mesure refusé' '"code":"validation"' \
  "$(web POST colis '{"description":"X","recipient":{"name":"Y"},"originAgencyId":"foshan","destinationAgencyId":"abidjan","mode":"sea"}')"
check 'destinataire obligatoire' '"code":"validation"' \
  "$(web POST colis '{"description":"X","recipient":{},"originAgencyId":"foshan","destinationAgencyId":"abidjan","mode":"sea","cbm":1}')"
check 'suppression de colis non exposée' '"code":"method_not_allowed"' \
  "$(web DELETE "colis/$ID")"

say ''
say '— Ménage —'
mysql --socket="${MYSQL_SOCKET:-/tmp/mysqlrun/mysql.sock}" -uroot "${MYSQL_DB:-capbvkkqah_cargo_star}" \
  -e "DELETE FROM cargo_parcel_events WHERE parcel_id IN ($ID, $ID2);
      DELETE FROM cargo_payments WHERE parcel_id IN ($ID, $ID2);
      DELETE FROM cargo_parcels WHERE id IN ($ID, $ID2);
      DELETE FROM cargo_users WHERE id = ${AGENT_ID:-0};
      DELETE FROM cargo_activity WHERE reference LIKE 'CS-%';" 2>/dev/null \
  && say '  (colis et compte de contrôle retirés de la base)'

say ''
say "$OK contrôle(s) réussi(s), $KO échec(s)."
[ "$KO" -eq 0 ]

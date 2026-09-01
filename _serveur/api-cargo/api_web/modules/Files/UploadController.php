<?php
/**
 * PHOTOS DES COLIS — DÉPÔT SUR LE SERVEUR
 *
 * Le fichier part sur le disque, l'API ne rend qu'une URL, et c'est cette
 * URL que le colis stocke.
 *
 * Les photos étaient auparavant encodées en `data:` URL directement dans la
 * fiche du colis. Le procédé tient tant qu'on regarde un colis à la fois,
 * puis s'effondre : base64 gonfle un fichier d'un tiers, trois photos de
 * 2 Mo font 8 Mo de texte dans la colonne `photos`, et cette colonne est
 * relue à CHAQUE affichage de la liste — y compris quand personne ne
 * regarde les photos. Une URL, elle, se met en cache par le navigateur et
 * ne voyage qu'une fois.
 *
 * Trois règles de sûreté, dans cet ordre :
 *   • le type est lu dans le CONTENU du fichier, jamais dans ce que le
 *     navigateur annonce — cet en-tête est falsifiable ;
 *   • le nom de stockage est tiré au sort : aucun nom fourni par le client
 *     n'atteint le système de fichiers ;
 *   • le dossier reçoit un `.htaccess` qui y interdit l'exécution de PHP,
 *     sans quoi une image contenant du code deviendrait un script.
 */

declare(strict_types=1);

namespace Modules\Files;

use Core\Auth;
use Core\Response;
use finfo;

final class UploadController
{
    /**
     * Types acceptés, et l'extension qu'on leur donne.
     *
     * La table va du type RÉEL vers l'extension, et non l'inverse : c'est
     * ce qui garantit qu'un fichier nommé `photo.jpg` mais contenant autre
     * chose ne sera jamais enregistré avec cette extension.
     */
    private const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
    ];

    private string $dir;
    private string $url;
    private int $maxSize;
    private int $maxFiles;

    public function __construct(array $config = [])
    {
        $this->dir      = (string) ($config['dir'] ?? dirname(__DIR__, 3) . '/uploads');
        $this->url      = rtrim((string) ($config['url'] ?? ''), '/');
        $this->maxSize  = (int) ($config['max_size'] ?? 8 * 1024 * 1024);
        $this->maxFiles = (int) ($config['max_files'] ?? 6);
    }

    /* ═══════════════════════ Dépôt ═════════════════════════════════════ */

    /**
     * Reçoit une ou plusieurs photos et rend leurs adresses.
     *
     * Le résultat est un tableau d'objets `{ url, name, size }`, dans
     * l'ordre d'envoi. Un fichier refusé n'interrompt pas les autres : il
     * revient dans `rejected` avec sa raison, pour que l'agent sache
     * laquelle de ses photos n'est pas passée — un échec silencieux lui
     * ferait croire qu'elles y sont toutes.
     */
    public function store(): never
    {
        Auth::requirePermission('parcel.create');

        $fichiers = $this->normalize($_FILES['photos'] ?? $_FILES['photo'] ?? null);

        if ($fichiers === []) {
            Response::invalid(['photos' => 'Aucun fichier reçu.']);
        }

        if (count($fichiers) > $this->maxFiles) {
            Response::invalid(['photos' => 'Maximum ' . $this->maxFiles . ' photos par envoi.']);
        }

        $this->ensureDir();

        $acceptees = [];
        $refusees  = [];

        foreach ($fichiers as $fichier) {
            $resultat = $this->save($fichier);

            if ($resultat['ok']) {
                $acceptees[] = $resultat['photo'];
            } else {
                $refusees[] = ['name' => $fichier['name'] ?? '', 'reason' => $resultat['message']];
            }
        }

        if ($acceptees === []) {
            Response::invalid(
                ['photos' => $refusees[0]['reason'] ?? 'Aucune photo n’a pu être enregistrée.'],
                'Aucune photo n’a pu être enregistrée.',
            );
        }

        Response::created(
            ['photos' => $acceptees, 'rejected' => $refusees],
            count($refusees) === 0
                ? 'Photos enregistrées.'
                : count($acceptees) . ' photo(s) enregistrée(s), ' . count($refusees) . ' refusée(s).',
        );
    }

    /**
     * Ramène `$_FILES` à une liste, quelle que soit sa forme.
     *
     * PHP présente `photos[]` comme un tableau de colonnes parallèles
     * (`name[0]`, `tmp_name[0]`…) et un champ unique comme un tableau plat.
     * Les deux formes arrivent ici — l'interface envoie parfois une seule
     * photo — et les traiter séparément plus loin dupliquerait toute la
     * validation.
     */
    private function normalize(mixed $entree): array
    {
        if (!is_array($entree) || !isset($entree['tmp_name'])) {
            return [];
        }

        if (!is_array($entree['tmp_name'])) {
            return [$entree];
        }

        $liste = [];

        foreach (array_keys($entree['tmp_name']) as $i) {
            $liste[] = [
                'name'     => $entree['name'][$i] ?? '',
                'type'     => $entree['type'][$i] ?? '',
                'tmp_name' => $entree['tmp_name'][$i] ?? '',
                'error'    => $entree['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $entree['size'][$i] ?? 0,
            ];
        }

        return $liste;
    }

    /**
     * Crée le dossier de stockage et le protège.
     *
     * Le `.htaccess` n'est pas une précaution théorique : sans lui, une
     * image portant du code PHP dans ses métadonnées devient un script
     * exécutable dès qu'on l'appelle par son URL.
     */
    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            Response::fail('stockage', 'Le dossier des photos n’a pas pu être créé.', 500);
        }

        if (!is_writable($this->dir)) {
            Response::fail('stockage', 'Le dossier des photos n’est pas accessible en écriture.', 500);
        }

        $htaccess = $this->dir . '/.htaccess';

        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, implode("\n", [
                '# Dossier de fichiers reçus : aucun script ne s’y exécute.',
                'php_flag engine off',
                '<FilesMatch "\.(php|phtml|phar|cgi|pl|py|sh)$">',
                '    <IfModule mod_authz_core.c>',
                '        Require all denied',
                '    </IfModule>',
                '</FilesMatch>',
                '',
            ]));
        }
    }

    /** @return array{ok: bool, photo?: array, message?: string} */
    private function save(array $fichier): array
    {
        if (($fichier['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'message' => $this->uploadError((int) $fichier['error'])];
        }

        $taille = (int) ($fichier['size'] ?? 0);

        if ($taille <= 0) {
            return ['ok' => false, 'message' => 'Fichier vide.'];
        }

        if ($taille > $this->maxSize) {
            return [
                'ok'      => false,
                'message' => 'Image trop lourde (' . round($taille / 1048576, 1) . ' Mo). '
                    . 'Maximum : ' . round($this->maxSize / 1048576) . ' Mo.',
            ];
        }

        $temporaire = (string) ($fichier['tmp_name'] ?? '');

        // La vérification n'a de sens que sur un fichier réellement téléversé :
        // sans elle, un chemin forgé ferait lire un fichier du serveur.
        if ($temporaire === '' || !is_uploaded_file($temporaire)) {
            return ['ok' => false, 'message' => 'Fichier invalide.'];
        }

        $mime = $this->mimeOf($temporaire);

        if (!isset(self::TYPES[$mime])) {
            return ['ok' => false, 'message' => 'Ce fichier n’est pas une image (' . $mime . ').'];
        }

        $nom     = date('Y/m') . '/' . bin2hex(random_bytes(12)) . '.' . self::TYPES[$mime];
        $chemin  = $this->dir . '/' . $nom;
        $dossier = dirname($chemin);

        // Un dossier par mois : au bout d'un an, un `uploads/` à plat compte
        // des dizaines de milliers d'entrées et devient pénible à parcourir,
        // y compris pour le serveur.
        if (!is_dir($dossier) && !@mkdir($dossier, 0755, true) && !is_dir($dossier)) {
            return ['ok' => false, 'message' => 'Dossier de stockage indisponible.'];
        }

        if (!move_uploaded_file($temporaire, $chemin)) {
            return ['ok' => false, 'message' => 'Enregistrement du fichier impossible.'];
        }

        @chmod($chemin, 0644);

        return [
            'ok'    => true,
            'photo' => [
                'url'  => $this->publicUrl($nom),
                'name' => basename((string) ($fichier['name'] ?? '')),
                'size' => $taille,
            ],
        ];
    }

    /** Type réel, lu dans le contenu — pas celui annoncé par le navigateur. */
    private function mimeOf(string $chemin): string
    {
        if (class_exists('finfo')) {
            return (string) (new finfo(FILEINFO_MIME_TYPE))->file($chemin);
        }

        // `finfo` manque sur quelques hébergements mutualisés. `getimagesize`
        // lit l'en-tête binaire et suffit pour une image ; il ne reconnaît
        // pas HEIC, qui sera simplement refusé sur ces serveurs-là.
        $info = @getimagesize($chemin);

        return is_array($info) && isset($info['mime']) ? (string) $info['mime'] : 'application/octet-stream';
    }

    /**
     * L'adresse publique de la photo.
     *
     * Sans `CARGO_UPLOAD_URL` configurée, elle est déduite de l'adresse par
     * laquelle l'API vient d'être appelée : le dossier `uploads/` est à
     * côté de `api_web/`, donc deux niveaux au-dessus du point d'entrée.
     * Cette déduction couvre l'installation par défaut ; toute autre
     * disposition se règle par la configuration plutôt que par une devinette
     * plus savante.
     */
    private function publicUrl(string $nom): string
    {
        if ($this->url !== '') {
            return $this->url . '/' . $nom;
        }

        $https  = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;
        $schema = $https ? 'https' : 'http';
        $hote   = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

        $base = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        $base = rtrim(dirname($base), '/');

        return $schema . '://' . $hote . $base . '/uploads/' . $nom;
    }

    private function uploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Image trop lourde pour le serveur.',
            UPLOAD_ERR_PARTIAL   => 'Envoi interrompu : la photo n’est arrivée qu’en partie.',
            UPLOAD_ERR_NO_FILE   => 'Aucun fichier reçu.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Le serveur n’a pas pu écrire le fichier.',
            UPLOAD_ERR_EXTENSION => 'Envoi bloqué par une extension du serveur.',
            default              => 'Envoi impossible.',
        };
    }
}

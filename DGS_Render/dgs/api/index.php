<?php
/* =====================================================================
   API - Grille d'évaluation DGS
   Relie la page index.html à la base MySQL/MariaDB.
   Tous les droits sont vérifiés ICI, côté serveur.

   Appels : api/index.php?action=...
     POST login        {u, p}                    connexion (journalisée)
     POST logout                                   déconnexion
     GET  me                                       utilisateur connecté
     GET  fiches&grille=DGS|DEF                    fiches visibles selon le rôle et la grille
     POST fiche_save   {numero, grille, donnees, modifies}  créer / modifier une fiche
     POST fiche_delete {numero}                    supprimer (admin)
     POST fiche_delete_multi {numeros:[...]}       supprimer plusieurs fiches (admin)
     GET  notifications                            cloche de l'administrateur
     POST notifications_lues {ids:[...]|tout}      marquer comme lues
     GET  users                                    liste des comptes (admin)
     POST user_save    {u, nom, role, p, edit, actif}
     POST user_actif   {u, actif}                activer / désactiver un compte (admin)
     POST user_delete  {u}
     GET  connexions                               journal des connexions (admin)
   ===================================================================== */

declare(strict_types=1);

/* ---------- Robustesse : jamais d'erreur PHP brute dans la réponse JSON ---------- */
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();
function local(): bool { return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true); }
function reponse_erreur(string $msg, int $code, string $detail = ''): void {
    while (ob_get_level() > 0) ob_end_clean();
    if (!headers_sent()) { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); }
    $j = ['ok' => false, 'erreur' => $msg];
    if ($detail !== '' && local()) $j['detail'] = $detail;   // détail technique visible seulement sur le PC serveur
    echo json_encode($j, JSON_UNESCAPED_UNICODE);
}
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($str, 0, $no, $file, $line);
});
set_exception_handler(function (Throwable $e): void {
    error_log('DGS API : ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    reponse_erreur('Erreur du serveur. Ouvrez http://localhost/dgs/diagnostic pour voir la cause.', 500,
                   $e->getMessage() . ' - ' . basename($e->getFile()) . ':' . $e->getLine());
});
register_shutdown_function(function (): void {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        reponse_erreur('Erreur grave du serveur. Ouvrez http://localhost/dgs/diagnostic pour voir la cause.', 500,
                       $e['message'] . ' - ' . basename($e['file']) . ':' . $e['line']);
    }
});
if (PHP_VERSION_ID < 70400) { reponse_erreur('PHP 7.4 ou plus récent est nécessaire (version installée : ' . PHP_VERSION . '). Mettez XAMPP à jour.', 500); exit; }
if (!extension_loaded('pdo_mysql')) { reponse_erreur("L'extension PHP « pdo_mysql » n'est pas activée. Dans C:\\xampp\\php\\php.ini, retirez le ; devant extension=pdo_mysql puis redémarrez Apache.", 500); exit; }

// config.php (réglages locaux, non versionné) ; sinon les réglages XAMPP par défaut de config.example.php
$CFG = require __DIR__ . (is_readable(__DIR__ . '/config.php') ? '/config.php' : '/config.example.php');
date_default_timezone_set($CFG['fuseau'] ?? 'America/Port-au-Prince');
if (!function_exists('mb_substr')) {            // si l'extension mbstring n'est pas activée
    function mb_substr(string $s, int $d, ?int $l = null): string { return (string)substr($s, $d, $l ?? strlen($s)); }
    function mb_strlen(string $s): int { return strlen($s); }
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/* ---------- Session ---------- */
session_name('DGSSESS');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Strict',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

/* ---------- Outils ---------- */
function out($data, int $code = 200): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['ok' => false, 'erreur' => $msg], $code); }

/* v90 : la plateforme fonctionne avec MySQL / MariaDB (XAMPP) OU avec PostgreSQL (Supabase).
   Avec PostgreSQL ('db_type' => 'pgsql'), chaque requête écrite pour MySQL est traduite au vol par sql_pg() ;
   avec MySQL rien ne change. */
function est_pg(): bool { global $CFG; return ($CFG['db_type'] ?? 'mysql') === 'pgsql'; }
function sql_pg(string $q): string {
    static $memo = [];
    if (isset($memo[$q])) return $memo[$q];
    $s = str_replace('`', '"', $q);
    $s = preg_replace('/\bCURDATE\(\)/i', 'CURRENT_DATE', $s);
    $s = preg_replace('/INTERVAL\s+\?\s+(SECOND|MINUTE|HOUR|DAY)\b/i', "(CAST(? AS integer) * INTERVAL '1 $1')", $s);
    $s = preg_replace('/INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY)\b/i', "INTERVAL '$1 $2'", $s);
    $s = preg_replace("/JSON_UNQUOTE\(JSON_EXTRACT\(([\w.]+),\s*'\\$\.(\w+)'\)\)/i", "($1->>'$2')", $s);
    $s = preg_replace('/\bdonnees\s+(NOT\s+)?LIKE\b/i', 'donnees::text $1LIKE', $s);
    if (preg_match('/^\s*INSERT\s+IGNORE\s+INTO\b/i', $s))
        $s = rtrim(preg_replace('/^\s*INSERT\s+IGNORE\s+INTO\b/i', 'INSERT INTO', $s), " \t\r\n;") . ' ON CONFLICT DO NOTHING';
    if (stripos($s, 'ON DUPLICATE KEY UPDATE') !== false) {            // presence et positions : clé = utilisateur_id
        $s = preg_replace('/ON DUPLICATE KEY UPDATE/i', 'ON CONFLICT (utilisateur_id) DO UPDATE SET', $s);
        $s = preg_replace('/\bVALUES\((\w+)\)/', 'EXCLUDED.$1', $s);
    }
    // verrou d'une requête avec LEFT JOIN : PostgreSQL veut savoir quelle table verrouiller
    if (preg_match('/\bfiches f\b.*\bLEFT JOIN\b/is', $s)) $s = preg_replace('/\bFOR UPDATE\s*$/i', 'FOR UPDATE OF f', $s);
    // SUM(condition) de MySQL : PostgreSQL ne fait pas la somme de vrai / faux
    $s = preg_replace_callback('/\bSUM\(((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)/i', function ($m) {
        return preg_match('/(=|<|>|\bAND\b|\bOR\b|\bIS\b)/i', $m[1]) ? 'SUM(CASE WHEN ' . $m[1] . ' THEN 1 ELSE 0 END)' : $m[0];
    }, $s);
    return $memo[$q] = $s;
}
final class BasePg extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare(sql_pg($query), $options); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false {
        return $fetchMode === null ? parent::query(sql_pg($query)) : parent::query(sql_pg($query), $fetchMode, ...$args);
    }
    public function exec(string $statement): int|false { return parent::exec(sql_pg($statement)); }
}
/* colonnes d'une table (SHOW COLUMNS n'existe pas en PostgreSQL) */
function colonnes_table(string $t): array {
    if (!est_pg()) return array_column(db()->query('SHOW COLUMNS FROM ' . $t)->fetchAll(), 'Field');
    $st = db()->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position');
    $st->execute([$t]); return $st->fetchAll(PDO::FETCH_COLUMN);
}
function db(): PDO {
    static $pdo = null;
    global $CFG;
    if ($pdo) return $pdo;
    if (est_pg()) {
        try {
            $ssl = $CFG['db_ssl'] ?? '';
            $pdo = new BasePg(sprintf('pgsql:host=%s;port=%d;dbname=%s%s', $CFG['db_host'], (int)($CFG['db_port'] ?? 5432), $CFG['db_name'],
                    $ssl ? ';sslmode=' . ($ssl === true ? 'require' : $ssl) : ''),
                $CFG['db_user'], $CFG['db_pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
            $sch = preg_replace('/[^A-Za-z0-9_]/', '', (string)($CFG['db_schema'] ?? 'dgs')) ?: 'dgs';
            $pdo->exec("SET search_path TO $sch, public, extensions");
            $pdo->exec("SET TIME ZONE '" . str_replace("'", '', date_default_timezone_get()) . "'");
        } catch (PDOException $e) {
            error_log('DGS : connexion PostgreSQL impossible : ' . $e->getMessage());
            fail('La base de données (PostgreSQL / Supabase) est injoignable. Vérifiez les réglages DB_HOST, DB_USER, DB_PASSWORD.', 500);
        }
        return $pdo;
    }
    try {
        $pdo = new PDO(
            "mysql:host={$CFG['db_host']};port={$CFG['db_port']};dbname={$CFG['db_name']};charset=utf8mb4",
            $CFG['db_user'], $CFG['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
            // v89 : base distante qui exige une connexion chiffrée (hébergeur en ligne) : 'db_ssl' => true dans config.php
            + (!empty($CFG['db_ssl']) ? [PDO::MYSQL_ATTR_SSL_CA => ($CFG['db_ssl_ca'] ?? '') ?: '/etc/ssl/certs/ca-certificates.crt',
                                         PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false] : [])
        );
        $pdo->exec("SET time_zone = '" . date('P') . "'");   // même heure que PHP
    } catch (PDOException $e) {
        $m = $e->getMessage();
        if (strpos($m, '1049') !== false || stripos($m, 'Unknown database') !== false)
            $txt = "La base « {$CFG['db_name']} » n'existe pas. Importez sql/dgs_evaluation.sql dans phpMyAdmin.";
        elseif (strpos($m, '1045') !== false || stripos($m, 'Access denied') !== false)
            $txt = 'MySQL refuse la connexion (utilisateur ou mot de passe). Corrigez db_user / db_pass dans api/config.php.';
        elseif (strpos($m, '2002') !== false || stripos($m, 'refused') !== false || stripos($m, 'actively refused') !== false)
            $txt = 'MySQL ne répond pas. Démarrez MySQL dans le XAMPP Control Panel.';
        else $txt = 'Impossible de se connecter à la base de données.';
        reponse_erreur($txt, 503, $m); exit;
    }
    return $pdo;
}
/* v86 : mot de passe FORT (même règle que la page, fichier mdp.js) */
function mdp_faible(string $p, int $min = 8): ?string {
    $m = [];
    if (strlen($p) < $min) $m[] = "au moins $min caractères";
    if (!preg_match('/[A-Z]/', $p)) $m[] = 'une lettre majuscule';
    if (!preg_match('/[a-z]/', $p)) $m[] = 'une lettre minuscule';
    if (!preg_match('/[0-9]/', $p)) $m[] = 'un chiffre';
    if (!preg_match('/[^A-Za-z0-9]/', $p)) $m[] = 'un caractère spécial (! @ # $ % * ?)';
    return $m ? 'Mot de passe pas assez fort : il manque ' . implode(', ', $m) . ". Un mot de passe fort a au moins $min caractères, avec une majuscule, une minuscule, un chiffre et un caractère spécial." : null;
}
function body(): array {
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return [];
    if (strlen($raw) > 4 * 1024 * 1024) fail('Données trop volumineuses.', 413);
    $j = json_decode($raw, true);
    if (!is_array($j)) fail('Requête invalide.');
    return $j;
}
function ip(): string {
    global $CFG;
    // v89 : derrière le proxy d'un hébergeur (Render...), l'adresse du visiteur est la DERNIÈRE de X-Forwarded-For
    // (ajoutée par le proxy lui-même, donc pas falsifiable). Activé seulement avec 'derriere_proxy' => true.
    if (!empty($CFG['derriere_proxy']) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $l = array_map('trim', explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']));
        $d = end($l); if (filter_var($d, FILTER_VALIDATE_IP)) return substr($d, 0, 45);
    }
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}
function ua(): string { return substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255); }

/* Droits : nom utilisé par la page  →  colonne de la table roles */
const DROITS = [
    'tout_voir' => 'voir_tout', 'creer' => 'peut_creer', 'modifier' => 'peut_modifier',
    'importer'  => 'peut_importer', 'supprimer' => 'peut_supprimer',
    'exporter'  => 'peut_exporter', 'comptes' => 'gerer_comptes',
];
function charger_utilisateur(int $id): ?array {
    $st = db()->prepare('SELECT u.id, u.nom_utilisateur, u.nom_complet, u.actif, r.* , u.id AS uid, r.code AS role
                         FROM utilisateurs u JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
    $st->execute([$id]);
    $u = $st->fetch();
    return $u ?: null;
}
/* Langue choisie par l'utilisateur (fr = français, kr = kreyòl ayisyen) ; null tant qu'il n'a rien choisi */
function langue_compte(int $uid): ?string {
    if (!$uid) return null;
    try {
        $st = db()->prepare('SELECT langue FROM utilisateurs WHERE id = ?');
        $st->execute([$uid]);
        $l = $st->fetchColumn();
        return in_array($l, ['fr', 'kr'], true) ? $l : null;
    } catch (PDOException $e) { return null; }       // colonne pas encore créée
}
function public_user(array $u): array {
    $droits = ['lire'];
    foreach (DROITS as $nom => $col) if (!empty($u[$col])) $droits[] = $nom;
    $r = ['u' => $u['nom_utilisateur'], 'nom' => $u['nom_complet'], 'role' => $u['role'], 'droits' => $droits, 'grilles' => grilles($u),
          'inactivite' => minutes_inactivite($u), 'langue' => langue_compte((int)($u['uid'] ?? $u['id'] ?? 0)),
          'position_obligatoire' => position_obligatoire($u) ? 1 : 0, 'position_ok' => empty($_SESSION['position_ok']) ? 0 : 1,
          'mdp_a_changer' => empty($_SESSION['mdp_a_changer']) ? 0 : 1];     // 0 = pas de déconnexion automatique (superadmin)
    if (($u['role'] ?? '') === 'directeur') { try { $r['ecoles'] = ecoles_de((int)$u['uid']); } catch (PDOException $e) { $r['ecoles'] = []; } }
    return $r;
}
function can(array $u, string $droit): bool {
    if ($droit === 'lire') return true;
    return !empty($u[DROITS[$droit] ?? '']);
}
/* Déconnexion après inactivité : tous les comptes sauf le superadmin (administrateur).
   Durée réglable dans api/config.php ('inactivite_minutes', 0 = désactivé). */
function minutes_inactivite(array $u): int {
    global $CFG;
    // administrateur : délai plus long (60 min par défaut, 0 = jamais) au lieu d'aucune déconnexion
    if (($u['role'] ?? '') === 'admin') return max(0, (int)($CFG['inactivite_admin_minutes'] ?? 60));
    return max(0, (int)($CFG['inactivite_minutes'] ?? 15));
}
function moi(): array {
    global $CFG;
    if (empty($_SESSION['uid'])) fail('Session expirée : reconnectez-vous.', 401);
    if (time() - (int)($_SESSION['debut'] ?? 0) > $CFG['session_heures'] * 3600) {
        session_destroy(); fail('Session expirée : reconnectez-vous.', 401);
    }
    $u = charger_utilisateur((int)$_SESSION['uid']);
    if (!$u || !(int)$u['actif']) { session_destroy(); fail('Compte désactivé ou supprimé.', 401); }
    // inactivité : seules les vraies actions (requêtes autres que GET : enregistrement, signal d'activité de la page)
    // remettent le compteur à zéro ; les appels automatiques en arrière-plan (GET) ne comptent pas
    $min = minutes_inactivite($u);
    $der = (int)($_SESSION['activite'] ?? $_SESSION['debut'] ?? time());
    if ($min > 0 && time() - $der > $min * 60 + 120) {     // + 2 min de marge : la page avertit et déconnecte d'abord
        journal((int)$u['uid'], $u['nom_utilisateur'], true, 'déconnexion (inactivité)');
        presence_fin((int)$u['uid']);
        $_SESSION = []; session_destroy();
        fail("Session fermée après $min minutes d'inactivité : reconnectez-vous.", 401);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') $_SESSION['activite'] = time();
    // position obligatoire : vérifiée une seule fois par connexion. Tant que la position n'a pas été partagée
    // depuis l'ouverture de la session, aucun enregistrement n'est accepté ; ensuite, plus aucun contrôle.
    $act = (string)($_GET['action'] ?? '');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && !empty($_SESSION['mdp_a_changer'])
        && !in_array($act, ['mon_mdp', 'position', 'activite', 'langue', 'logout'], true)) {
        fail('Changez d\'abord votre mot de passe pour continuer.', 423);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && position_obligatoire($u) && empty($_SESSION['position_ok'])
        && !in_array($act, ['position', 'activite', 'langue', 'logout', 'mon_mdp'], true)) {
        fail('Compte suspendu tant que vous ne partagez pas votre position : partagez votre position pour continuer.', 428);
    }
    if (empty($_SESSION['migre_v68'])) { migrer_directeur(); migrer_v67(); migrer_v68(); migrer_v76(); $_SESSION['migre_v68'] = 1; }
    presence((int)$u['uid']);
    return $u;
}
/* ----- Présence « en ligne » : table presence (créée automatiquement si elle manque) ----- */
const EN_LIGNE_MINUTES = 2;          // un compte est « en ligne » s'il a été actif dans les 2 dernières minutes
function table_presence(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    db()->exec('CREATE TABLE IF NOT EXISTS presence (
        utilisateur_id    INT UNSIGNED NOT NULL,
        derniere_activite DATETIME     NOT NULL,
        PRIMARY KEY (utilisateur_id),
        CONSTRAINT fk_presence_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
function presence(int $uid, bool $force = false): void {
    if (!$force && time() - (int)($_SESSION['vu'] ?? 0) < 30) return;   // au plus une écriture toutes les 30 s
    $_SESSION['vu'] = time();
    $sql = 'INSERT INTO presence (utilisateur_id, derniere_activite) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE derniere_activite = NOW()';
    try { db()->prepare($sql)->execute([$uid]); }
    catch (PDOException $e) { table_presence(); db()->prepare($sql)->execute([$uid]); }
}
/* ----- Carte des comptes connectés (administrateur) ----- */
function table_positions(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    db()->exec('CREATE TABLE IF NOT EXISTS positions (
        utilisateur_id INT UNSIGNED NOT NULL,
        latitude       DECIMAL(9,6) NOT NULL,
        longitude      DECIMAL(9,6) NOT NULL,
        precision_m    INT UNSIGNED NULL,
        maj_le         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (utilisateur_id),
        CONSTRAINT fk_positions_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
/* position obligatoire pour tous les comptes sauf l'administrateur (réglage « position_obligatoire » de config.php, oui par défaut) */
function position_obligatoire(array $u): bool {
    global $CFG;
    return ($CFG['position_obligatoire'] ?? true) && ($u['role'] ?? '') !== 'admin';
}
function presence_fin(int $uid): void {
    try { db()->prepare('DELETE FROM presence WHERE utilisateur_id = ?')->execute([$uid]); } catch (PDOException $e) { }
}
/* liste des comptes en ligne : [uid => date de dernière activité] */
function en_ligne(): array {
    try { $rows = db()->query('SELECT utilisateur_id, derniere_activite, derniere_activite >= NOW() - INTERVAL ' . EN_LIGNE_MINUTES . ' MINUTE AS actif FROM presence')->fetchAll(); }
    catch (PDOException $e) { table_presence(); return []; }
    $r = [];
    foreach ($rows as $x) $r[(int)$x['utilisateur_id']] = ['actif' => (int)$x['actif'], 'vu' => $x['derniere_activite']];
    return $r;
}
function exiger(array $u, string $droit): void {
    $noms = ['tout_voir' => 'voir toutes les fiches', 'creer' => 'saisir', 'modifier' => 'modifier',
             'importer' => 'importer', 'supprimer' => 'supprimer', 'exporter' => 'exporter', 'comptes' => 'gérer les comptes'];
    if (!can($u, $droit)) fail('Action refusée : votre rôle ne permet pas de ' . ($noms[$droit] ?? $droit) . '.', 403);
}
function journal(?int $uid, string $nom, bool $ok, ?string $motif): void {
    $st = db()->prepare('INSERT INTO connexions (utilisateur_id, nom_saisi, reussie, motif, adresse_ip, navigateur) VALUES (?,?,?,?,?,?)');
    $st->execute([$uid, substr($nom, 0, 60), $ok ? 1 : 0, $motif, ip(), ua()]);
}
function ts(?string $dt): int { return $dt ? (int)(strtotime($dt) * 1000) : 0; }

/* Champs obligatoires pour qu'une fiche soit « Terminée » (même liste que la page) */
const REQ_TERMINEE = ['departement', 'commune', 'nom_etab'];
// Signatures : au moins UNE des deux (directeur OU évaluateur) doit être complète (nom + date)
/* ----- Rôle « directeur d'école » (travail en binôme avec l'évaluateur) -----
   Le directeur voit seulement les fiches de SON ou SES écoles (codes école liés à son compte)
   et ne peut modifier que les informations générales de l'école et sa propre signature. */
const CHAMPS_DIRECTEUR = ['departement','commune','commune_autre','section_communale','section_autre','adresse','district','milieu',
    'nom_etab','annee_fondation','annee_construction','annees_fonct','vacation','secteur','type_etab','subvention','niv_scol',   // niv_interv : réservé à l'évaluateur
    'nb_niveaux','nb_salles','eff_el_g','eff_el_f','eff_pr_h','eff_pr_f','eff_pers','dir_nom','dir_tel',   // insp_nom, insp_tel : réservés à l'évaluateur (v86)
    'sig_dir_nom','sig_dir_date','sig_dir_img','sig_dir_signe_le','cloture'];          // le code école n'est PAS modifiable par le directeur
function migrer_directeur(): void {          // ajoute le rôle et la table si la base est plus ancienne
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    db()->exec("INSERT IGNORE INTO roles (code, libelle, voir_tout, peut_creer, peut_modifier, peut_importer, peut_supprimer, peut_exporter, gerer_comptes)
                VALUES ('directeur', 'Directeur d''école', 0, 0, 1, 0, 0, 0, 0)");
    db()->exec('CREATE TABLE IF NOT EXISTS directeur_ecoles (
        utilisateur_id INT UNSIGNED NOT NULL,
        code_ecole     VARCHAR(40)  NOT NULL,
        PRIMARY KEY (utilisateur_id, code_ecole),
        KEY idx_de_code (code_ecole),
        CONSTRAINT fk_de_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
/* v84 : un directeur n'a qu'UNE école. Si un ancien compte en a plusieurs, seule la première compte
   (l'administrateur corrige le compte dans Gestion des comptes). */
function ecoles_de(int $uid): array {
    $st = db()->prepare('SELECT code_ecole FROM directeur_ecoles WHERE utilisateur_id = ? ORDER BY code_ecole LIMIT 1');
    $st->execute([$uid]);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}
function est_directeur(array $u): bool { return ($u['role'] ?? '') === 'directeur'; }
/* Agents qui complètent les fiches partagées d'une grille : pédagogues (DEF), évaluateurs et ingénieurs DGS (DGS) */
function agent_grille(array $u, string $grille): bool {
    $r = $u['role'] ?? '';
    return $grille === 'DEF' ? $r === 'pedagogue' : in_array($r, ['evaluateur', 'dgs'], true);
}
function est_contributeur(int $fiche, int $uid): bool {
    try {
        $st = db()->prepare('SELECT 1 FROM fiche_contributeurs WHERE fiche_id = ? AND utilisateur_id = ?');
        $st->execute([$fiche, $uid]);
        return (bool)$st->fetchColumn();
    } catch (PDOException $e) { return false; }
}
function signature_ok(array $d): bool {
    $v = function ($k) use ($d) { return trim((string)($d[$k] ?? '')) !== ''; };
    return ($v('sig_dir_nom') && $v('sig_dir_date')) || ($v('sig_ev_nom') && $v('sig_ev_date'));
}

/* ----- v67 : rôles DGS et Pédagogue, deux grilles (DGS / DEF) ----- */
const GRILLES_ROLE = [
    'admin'      => ['DGS', 'DEF'],
    'evaluateur' => ['DGS'],
    'dgs'        => ['DGS'],            // partie Infrastructure de la grille DGS
    'directeur'  => ['DGS', 'DEF'],     // UNE école par directeur : fiche DGS (informations générales + signature, recopiées
                                        // automatiquement dans la fiche DEF) et fiche DEF (section A seulement)
    'pedagogue'  => ['DEF'],            // grille DEF (diagnostic EFACAP) uniquement
];
function grilles(array $u): array { return GRILLES_ROLE[$u['role'] ?? ''] ?? ['DGS']; }
function grille_demandee($g): string { $g = strtoupper((string)$g); return in_array($g, ['DGS', 'DEF'], true) ? $g : 'DGS'; }
// Champs de la partie Infrastructure (Terrain, Description, Fondations, État des lieux, Environnement)
const RE_INFRA = '/^(accessibilite|moyen_acces|titre_propriete|plan_arpentage|superficie_(dispo|suff)|situation(_autre)?|topographie|topo_autre|sol(_autre)?|rem_(site|cour|fond|env)|loc_[a-z0-9_]+|cour_[a-z0-9_]+|fond_[a-z0-9_]+|b[a-l]_[a-z0-9_]+|env_[0-9]+)$/';
// Grille DEF : le directeur remplit l'identification de l'école, la section A et sa signature
// v84 : dans la fiche DEF, le directeur remplit la section A ; l'identification et sa signature viennent de la fiche commune (DGS)
const CHAMPS_DIRECTEUR_DEF = [];
/* Chaque rôle n'écrit que dans SA partie. La signature du directeur n'est modifiable que par le directeur
   (et l'administrateur) ; l'évaluateur et le pédagogue la voient en lecture seule. */
function champ_autorise(array $u, string $grille, string $k): bool {
    switch ($u['role'] ?? '') {
        case 'admin':      return true;
        case 'directeur':  return $grille === 'DEF' ? (in_array($k, CHAMPS_DIRECTEUR_DEF, true) || strpos($k, 'd_a_') === 0) : in_array($k, CHAMPS_DIRECTEUR, true);
        case 'dgs':        return (bool)preg_match(RE_INFRA, $k);
        case 'evaluateur':
        case 'pedagogue':  return strpos($k, 'sig_dir_') !== 0;
    }
    return false;
}
/* Validations (mêmes règles que la page et que les déclencheurs MySQL). Seules les valeurs changées sont contrôlées. */
function erreur_validation(array $d, ?array $avant): ?string {
    $chg = function ($k) use ($d, $avant) { return $avant === null || (string)($d[$k] ?? '') !== (string)($avant[$k] ?? ''); };
    $insp = trim((string)($d['insp_nom'] ?? ''));
    if ($insp !== '' && $chg('insp_nom') && (!preg_match("/^[\\p{L} '’-]+$/u", $insp) || !preg_match('/\\p{L}/u', $insp)))
        return "Nom de l'inspecteur de zone : lettres uniquement (accents, espaces, tirets et apostrophes acceptés).";
    $sect = (string)($d['secteur'] ?? '');
    if ($sect !== '' && $chg('secteur') && !in_array($sect, ['Public', 'Congréganiste', 'Privé'], true))
        return 'Secteur : un seul choix possible (Public, Congréganiste ou Privé).';
    $af = trim((string)($d['annee_fondation'] ?? '')); $ac = trim((string)($d['annee_construction'] ?? ''));
    if (preg_match('/^\\d{4}$/', $af) && preg_match('/^\\d{4}$/', $ac) && ($chg('annee_fondation') || $chg('annee_construction')) && (int)$af > (int)$ac)
        return "L'année de fondation ($af) doit être inférieure ou égale à l'année de construction ($ac).";
    return null;
}
/* Notifications de l'administrateur : qui, quoi, quand. Les enregistrements successifs d'une même fiche
   (saisie continue) sont regroupés pendant 15 minutes. Les actions de l'administrateur lui-même ne sont pas notifiées. */
function notifier(array $u, string $type, string $message, ?string $fiche = null): void {
    if (($u['role'] ?? '') === 'admin') return;
    try {
        if ($type === 'fiche' && $fiche !== null) {
            $st = db()->prepare("SELECT id FROM notifications WHERE type = 'fiche' AND fiche = ? AND utilisateur_id = ? AND lu = 0
                                 AND maj_le >= NOW() - INTERVAL 15 MINUTE ORDER BY id DESC LIMIT 1");
            $st->execute([$fiche, $u['uid']]);
            if ($id = $st->fetchColumn()) {
                db()->prepare('UPDATE notifications SET nombre = nombre + 1, maj_le = NOW(), message = ? WHERE id = ?')->execute([mb_substr($message, 0, 255), $id]);
                return;
            }
        }
        db()->prepare('INSERT INTO notifications (type, utilisateur_id, nom, message, fiche) VALUES (?,?,?,?,?)')
            ->execute([$type, $u['uid'], mb_substr((string)$u['nom_complet'], 0, 100), mb_substr($message, 0, 255), $fiche]);
    } catch (PDOException $e) { error_log('DGS notification : ' . $e->getMessage()); }
}
const ROLE_LIBELLE = ['admin' => 'Administrateur', 'evaluateur' => 'Évaluateur DGS', 'directeur' => "Directeur d'école", 'dgs' => 'Ingénieur DGS', 'pedagogue' => 'Pédagogue'];
/* Mise à jour automatique de la base (v67) : rien n'est effacé. */
function migrer_v67(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    $pdo = db();
    $pdo->exec("INSERT IGNORE INTO roles (code, libelle, voir_tout, peut_creer, peut_modifier, peut_importer, peut_supprimer, peut_exporter, gerer_comptes) VALUES
        ('dgs', 'Ingénieur DGS', 1, 0, 1, 0, 0, 0, 0), ('pedagogue', 'Pédagogue (DEF)', 0, 1, 1, 0, 0, 0, 0)");
    $pdo->exec("UPDATE roles SET peut_creer = 1 WHERE code = 'directeur'");
    $pdo->exec("UPDATE roles SET libelle = 'Ingénieur DGS' WHERE code = 'dgs'");
    $n = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fiches' AND COLUMN_NAME = 'grille'")->fetchColumn();
    if (!$n) $pdo->exec("ALTER TABLE fiches ADD COLUMN grille VARCHAR(10) NOT NULL DEFAULT 'DGS' AFTER numero, ADD KEY idx_fiches_grille (grille)");
    $pdo->exec('CREATE TABLE IF NOT EXISTS notifications (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, type VARCHAR(20) NOT NULL, utilisateur_id INT UNSIGNED NULL,
        nom VARCHAR(100) NOT NULL DEFAULT \'\', message VARCHAR(255) NOT NULL, fiche VARCHAR(40) NULL,
        nombre INT UNSIGNED NOT NULL DEFAULT 1, cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, lu TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (id), KEY idx_notif_lu (lu, maj_le),
        CONSTRAINT fk_notif_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    if (!(int)$pdo->query("SELECT COUNT(*) FROM utilisateurs WHERE nom_utilisateur = 'superadmin'")->fetchColumn())
        $pdo->exec("UPDATE utilisateurs SET nom_utilisateur = 'superadmin', nom_complet = IF(nom_complet = 'DGSAdmin', 'Super administrateur', nom_complet) WHERE nom_utilisateur = 'dgsadmin'");
    try {   // ancien secteur « Non public » (seulement avant la création des déclencheurs)
        if (!(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_fiche_valid_upd'")->fetchColumn())
            $pdo->exec("UPDATE fiches SET donnees = JSON_SET(donnees, '$.secteur', IF(JSON_UNQUOTE(JSON_EXTRACT(donnees, '$.type_etab')) = 'Congréganiste', 'Congréganiste', 'Privé'))
                        WHERE JSON_UNQUOTE(JSON_EXTRACT(donnees, '$.secteur')) = 'Non public'");
    } catch (PDOException $e) { error_log('DGS migration v67 secteur : ' . $e->getMessage()); }
}

/* Mise à jour automatique v68 : statut « En attente », contributeurs des fiches partagées,
   fiche DEF créée pour chaque fiche commune déjà signée par un directeur. Rien n'est effacé. */
/* v76 (sécurité) : compte directeur en attente de validation, changement de mot de passe obligatoire */
// Empreintes SHA-256 des mots de passe de départ connus (non publiés en clair) : à changer dès la connexion
const MDP_DEFAUT_SHA = ['1d95a4c6d681ede5b18c89b21ceb46bfea7b8e4d8f824107615a2ee297493710', 'd055f09770f03116933078abc0d3dd4282c7e0e9be8e402486ed339bafbb0810'];
function mdp_par_defaut($p) { return in_array(hash('sha256', (string)$p), MDP_DEFAUT_SHA, true); }
function migrer_v76(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    static $fait = false; if ($fait) return; $fait = true;
    $pdo = db();
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utilisateurs'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('en_attente', $cols, true)) $pdo->exec("ALTER TABLE utilisateurs ADD COLUMN en_attente TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'directeur inscrit, en attente de validation par l''administrateur'");
    if (!in_array('doit_changer_mdp', $cols, true)) $pdo->exec("ALTER TABLE utilisateurs ADD COLUMN doit_changer_mdp TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'mot de passe à changer à la prochaine connexion'");
}
/* ----- v78 : activation des comptes directeurs -----
   1) code d'activation secret par école (remis par l'administrateur) → compte validé tout de suite ;
   2) code à 6 chiffres envoyé par SMS ou e-mail au contact de vérification enregistré par l'administrateur ;
   3) sans code : validation automatique après « validation_auto_heures » (48 h par défaut) si l'administrateur n'a pas refusé. */
function migrer_v78(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    static $fait = false; if ($fait) return; $fait = true;
    migrer_v76();
    db()->exec("CREATE TABLE IF NOT EXISTS ecoles_activation (
        code_norm VARCHAR(40) NOT NULL PRIMARY KEY, code_ecole VARCHAR(40) NOT NULL,
        code_secret VARCHAR(12) NULL COMMENT 'code d''activation remis au directeur (usage unique)',
        secret_cree_le DATETIME NULL, secret_utilise_le DATETIME NULL, secret_utilise_par INT UNSIGNED NULL,
        tel_verif VARCHAR(30) NULL, email_verif VARCHAR(120) NULL,
        otp_hash VARCHAR(255) NULL, otp_expire DATETIME NULL, otp_essais TINYINT UNSIGNED NOT NULL DEFAULT 0,
        otp_dernier_envoi DATETIME NULL, otp_envois_fenetre DATETIME NULL, otp_nb_envois TINYINT UNSIGNED NOT NULL DEFAULT 0,
        maj_le DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function heures_validation_auto(): int { global $CFG; return max(0, (int)($CFG['validation_auto_heures'] ?? 48)); }
/* comptes directeurs en attente depuis plus longtemps que le délai : validés automatiquement (l'administrateur ne les a pas refusés) */
function valider_auto_echus(): void {
    $h = heures_validation_auto(); if ($h <= 0) return;
    try {
        migrer_v76();
        $st = db()->prepare("SELECT u.id, u.nom_utilisateur, u.nom_complet FROM utilisateurs u JOIN roles r ON r.id = u.role_id
                             WHERE r.code = 'directeur' AND u.en_attente = 1 AND u.cree_le <= (NOW() - INTERVAL ? HOUR)");
        $st->execute([$h]);
        foreach ($st->fetchAll() as $c) {
            db()->prepare('UPDATE utilisateurs SET en_attente = 0 WHERE id = ? AND en_attente = 1')->execute([(int)$c['id']]);
            journal((int)$c['id'], $c['nom_utilisateur'], true, "compte validé automatiquement après {$h} h");
            $cu = charger_utilisateur((int)$c['id']);
            if ($cu) notifier($cu, 'compte', 'Compte directeur validé automatiquement (' . $h . ' h sans refus) : ' . $c['nom_complet']);
        }
    } catch (PDOException $e) { error_log('DGS validation auto : ' . $e->getMessage()); }
}
function date_validation_auto(string $cree_le): ?string {
    $h = heures_validation_auto(); if ($h <= 0) return null;
    return date('d/m/Y, H:i', strtotime($cree_le) + $h * 3600);
}
function activation_ligne(string $norm, string $code = ''): array {
    migrer_v78();
    $st = db()->prepare('SELECT * FROM ecoles_activation WHERE code_norm = ?'); $st->execute([$norm]);
    $r = $st->fetch();
    if (!$r) {
        db()->prepare('INSERT IGNORE INTO ecoles_activation (code_norm, code_ecole, maj_le) VALUES (?, ?, NOW())')->execute([$norm, $code !== '' ? $code : $norm]);
        $st->execute([$norm]); $r = $st->fetch();
    }
    return $r;
}
function nouveau_code_secret(): string {
    $a = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; $s = '';
    for ($i = 0; $i < 8; $i++) $s .= $a[random_int(0, strlen($a) - 1)];
    return substr($s, 0, 4) . '-' . substr($s, 4);
}
function code_secret_norm(string $c): string { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)); }
/* numéro haïtien : 8 chiffres → +509XXXXXXXX ; sinon le numéro international tel quel */
function tel_norm(string $t): string {
    $d = preg_replace('/[^0-9+]/', '', $t);
    if ($d === '') return '';
    if ($d[0] !== '+') { $d = preg_replace('/\D/', '', $d); if (strlen($d) === 8) $d = '509' . $d; $d = '+' . $d; }
    return preg_match('/^\+\d{8,15}$/', $d) ? $d : '';
}
function masque_tel(string $t): string { return substr($t, 0, 4) . ' •••• ••' . substr($t, -2); }
function masque_email(string $e): string { $p = explode('@', $e, 2); return mb_substr($p[0], 0, 1) . '•••@' . ($p[1] ?? ''); }
function canal_actif(string $canal): bool {
    global $CFG;
    if ($canal === 'sms')   { $m = (string)($CFG['sms']['fournisseur'] ?? ''); return $m === 'journal' || ($m === 'twilio' && !empty($CFG['sms']['twilio_sid']) && !empty($CFG['sms']['twilio_jeton']) && !empty($CFG['sms']['twilio_numero'])); }
    if ($canal === 'email') { $m = (string)($CFG['email']['mode'] ?? ''); return $m === 'journal' || ($m === 'smtp' && !empty($CFG['email']['smtp_hote']) && !empty($CFG['email']['expediteur'])); }
    return false;
}
/* mode « journal » (essai sans fournisseur) : le message est écrit dans outils/envois_essai.log (dossier fermé au navigateur) */
function envoi_journal(string $canal, string $dest, string $texte): void {
    $f = dirname(__DIR__) . '/outils/envois_essai.log';
    if (@file_put_contents($f, date('Y-m-d H:i:s') . " [$canal] $dest : " . str_replace(["\r", "\n"], ' ', $texte) . "\n", FILE_APPEND | LOCK_EX) === false)
        throw new RuntimeException("Mode essai : impossible d'écrire dans outils/envois_essai.log.");
}
function envoyer_sms(string $tel, string $texte): void {
    global $CFG; $c = $CFG['sms'] ?? [];
    if (($c['fournisseur'] ?? '') === 'journal') { envoi_journal('sms', $tel, $texte); return; }
    if (($c['fournisseur'] ?? '') !== 'twilio') throw new RuntimeException("L'envoi de SMS n'est pas configuré.");
    if (!function_exists('curl_init')) throw new RuntimeException("Extension PHP cURL absente : activez « extension=curl » dans php.ini.");
    $url = rtrim((string)($c['api'] ?? 'https://api.twilio.com'), '/') . '/2010-04-01/Accounts/' . rawurlencode($c['twilio_sid']) . '/Messages.json';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_USERPWD => $c['twilio_sid'] . ':' . $c['twilio_jeton'],
        CURLOPT_POSTFIELDS => http_build_query(['To' => $tel, 'From' => $c['twilio_numero'], 'Body' => $texte])]);
    $rep = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($rep === false) throw new RuntimeException('SMS non envoyé (connexion Internet du serveur ?) : ' . $err);
    if ($code < 200 || $code >= 300) { $j = json_decode((string)$rep, true); throw new RuntimeException('SMS refusé par le fournisseur : ' . (($j['message'] ?? '') ?: 'code ' . $code)); }
}
/* petit client SMTP (SSL port 465, STARTTLS port 587, ou sans chiffrement pour un serveur local) */
function envoyer_email(string $dest, string $sujet, string $texte): void {
    global $CFG; $c = $CFG['email'] ?? [];
    if (($c['mode'] ?? '') === 'journal') { envoi_journal('email', $dest, $sujet . ' - ' . $texte); return; }
    if (($c['mode'] ?? '') !== 'smtp') throw new RuntimeException("L'envoi d'e-mails n'est pas configuré.");
    $sec = strtolower((string)($c['smtp_securite'] ?? 'ssl')); $port = (int)($c['smtp_port'] ?? ($sec === 'ssl' ? 465 : 587));
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $s = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $c['smtp_hote'] . ':' . $port, $en, $es, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) throw new RuntimeException("Serveur d'e-mail injoignable ({$c['smtp_hote']}:$port) : $es");
    stream_set_timeout($s, 20);
    $lire = function () use ($s) { $t = ''; while (($l = fgets($s, 1024)) !== false) { $t .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $t; };
    $cmd = function ($x, $ok) use ($s, $lire) { if ($x !== null) fwrite($s, $x . "\r\n"); $r = $lire();
        $c3 = (int)substr($r, 0, 3);
        if (!in_array($c3, (array)$ok, true)) throw new RuntimeException('Serveur e-mail : ' . (in_array($c3, [534, 535], true)
            ? "identifiant ou mot de passe refusé (Gmail : utilisez un « mot de passe d'application »)"
            : (trim($r) !== '' ? trim($r) : 'connexion interrompue (identifiant ou mot de passe refusé ?)')));
        return $r; };
    try {
        $cmd(null, 220); $hote = 'dgs.local';
        $cmd("EHLO $hote", 250);
        if ($sec === 'tls') { $cmd('STARTTLS', 220);
            if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('STARTTLS impossible.');
            $cmd("EHLO $hote", 250); }
        if (!empty($c['smtp_utilisateur'])) { $cmd('AUTH LOGIN', 334); $cmd(base64_encode($c['smtp_utilisateur']), 334);
            $cmd(base64_encode((string)($c['smtp_mot_de_passe'] ?? '')), 235); }
        $de = (string)$c['expediteur'];
        $cmd("MAIL FROM:<$de>", 250); $cmd("RCPT TO:<$dest>", [250, 251]); $cmd('DATA', 354);
        $nomExp = '=?UTF-8?B?' . base64_encode((string)($c['nom_expediteur'] ?? 'Plateforme DGS / DEF')) . '?=';
        $msg = "From: $nomExp <$de>\r\nTo: <$dest>\r\nSubject: =?UTF-8?B?" . base64_encode($sujet) . "?=\r\nDate: " . date('r') .
               "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
               chunk_split(base64_encode($texte)) . "\r\n.";
        $cmd($msg, 250); fwrite($s, "QUIT\r\n");
    } finally { fclose($s); }
}
function canaux_ecole(array $a): array {
    $r = [];
    if (canal_actif('sms') && tel_norm((string)$a['tel_verif']) !== '') $r['sms'] = masque_tel(tel_norm((string)$a['tel_verif']));
    if (canal_actif('email') && filter_var((string)$a['email_verif'], FILTER_VALIDATE_EMAIL)) $r['email'] = masque_email((string)$a['email_verif']);
    return $r;
}
/* ----- v83 : corbeille des fiches -----
   Une fiche supprimée n'est plus effacée : elle est copiée entière (réponses, signatures, contributeurs) dans
   fiches_corbeille, puis retirée de la table fiches (elle disparaît donc des listes, rapports et statistiques).
   L'administrateur peut la restaurer ou la supprimer définitivement. Pas d'effacement automatique,
   sauf si 'corbeille_jours' > 0 dans config.php. */
function migrer_v83(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    static $fait = false; if ($fait) return; $fait = true;
    db()->exec("CREATE TABLE IF NOT EXISTS fiches_corbeille (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        fiche_id INT UNSIGNED NOT NULL, numero VARCHAR(40) NOT NULL, grille VARCHAR(10) NOT NULL,
        code_ecole VARCHAR(40) NULL, nom_etablissement VARCHAR(200) NULL, departement VARCHAR(40) NULL, commune VARCHAR(80) NULL,
        statut VARCHAR(20) NULL, auteur VARCHAR(100) NULL,
        fiche_json LONGTEXT NOT NULL COMMENT 'ligne complète de la table fiches',
        contributeurs_json TEXT NULL,
        supprime_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, supprime_par INT UNSIGNED NULL, supprime_par_nom VARCHAR(100) NULL,
        KEY idx_corbeille_numero (numero), KEY idx_corbeille_date (supprime_le)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function corbeille_jours(): int { global $CFG; return max(0, (int)($CFG['corbeille_jours'] ?? 0)); }
/* déplace des fiches dans la corbeille ; retourne le nombre de fiches déplacées */
function mettre_en_corbeille(array $numeros, array $u): int {
    migrer_v83();
    if (!$numeros) return 0;
    $pdo = db(); $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT f.*, a.nom_complet AS auteur_nom FROM fiches f LEFT JOIN utilisateurs a ON a.id = f.utilisateur_id
                             WHERE f.numero IN (' . implode(',', array_fill(0, count($numeros), '?')) . ') FOR UPDATE');
        $st->execute(array_values($numeros));
        $ins = $pdo->prepare('INSERT INTO fiches_corbeille (fiche_id, numero, grille, code_ecole, nom_etablissement, departement, commune, statut, auteur,
                              fiche_json, contributeurs_json, supprime_par, supprime_par_nom) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $ct = $pdo->prepare('SELECT utilisateur_id FROM fiche_contributeurs WHERE fiche_id = ?');
        $del = $pdo->prepare('DELETE FROM fiches WHERE id = ?');
        $n = 0;
        foreach ($st->fetchAll() as $f) {
            $auteur = $f['auteur_nom']; unset($f['auteur_nom']);
            $ct->execute([(int)$f['id']]);
            $contrib = array_map('intval', $ct->fetchAll(PDO::FETCH_COLUMN));
            $ins->execute([(int)$f['id'], $f['numero'], $f['grille'], $f['code_ecole'], $f['nom_etablissement'], $f['departement'], $f['commune'],
                $f['statut'], $auteur, json_encode($f, JSON_UNESCAPED_UNICODE), json_encode($contrib), (int)$u['uid'], $u['nom_complet'] ?? $u['nom_utilisateur']]);
            $del->execute([(int)$f['id']]);
            $n++;
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if ($n) journal((int)$u['uid'], $u['nom_utilisateur'], true, "corbeille : $n fiche(s) supprimée(s)");
    return $n;
}
function purger_corbeille(): void {
    $j = corbeille_jours(); if ($j <= 0) return;
    try { migrer_v83(); db()->prepare('DELETE FROM fiches_corbeille WHERE supprime_le < (NOW() - INTERVAL ? DAY)')->execute([$j]); }
    catch (PDOException $e) { error_log('DGS corbeille : ' . $e->getMessage()); }
}
function migrer_v68(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    $pdo = db();
    $type = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fiches' AND COLUMN_NAME = 'statut'")->fetchColumn();
    $pdo->exec('CREATE TABLE IF NOT EXISTS fiche_contributeurs (
        fiche_id INT UNSIGNED NOT NULL, utilisateur_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (fiche_id, utilisateur_id), KEY idx_contrib_user (utilisateur_id),
        CONSTRAINT fk_contrib_fiche FOREIGN KEY (fiche_id) REFERENCES fiches (id) ON DELETE CASCADE,
        CONSTRAINT fk_contrib_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("UPDATE roles SET libelle = 'Évaluateur DGS' WHERE code = 'evaluateur' AND libelle <> 'Évaluateur DGS'");
    // règle des deux signatures : une fiche « Terminée » sans les deux signatures est remise à son vrai statut
    $up2 = $pdo->prepare('UPDATE fiches SET statut = ? WHERE id = ?');
    foreach ($pdo->query("SELECT id, donnees FROM fiches WHERE statut = 'Terminée'")->fetchAll() as $f) {
        $d = json_decode((string)$f['donnees'], true);
        if (is_array($d) && ($st = colonnes_fiche($d)['statut']) !== 'Terminée') $up2->execute([$st, $f['id']]);
    }
    // langue de l'interface choisie par chaque utilisateur (v69)
    $col = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utilisateurs' AND COLUMN_NAME = 'langue'")->fetchColumn();
    if (!$col) $pdo->exec("ALTER TABLE utilisateurs ADD COLUMN langue CHAR(2) NULL DEFAULT NULL COMMENT 'fr = français, kr = kreyòl ayisyen'");
    if (strpos($type, 'En attente') === false) {               // une seule fois
        $pdo->exec("ALTER TABLE fiches MODIFY statut ENUM('Brouillon','En attente','Terminée') NOT NULL DEFAULT 'Brouillon'");
        // recalcul des statuts existants (une fiche signée seulement par le directeur n'est plus « Terminée »)
        $up = $pdo->prepare('UPDATE fiches SET statut = ? WHERE id = ?');
        foreach ($pdo->query('SELECT id, donnees FROM fiches')->fetchAll() as $f) {
            $d = json_decode((string)$f['donnees'], true);
            if (is_array($d)) $up->execute([colonnes_fiche($d)['statut'], $f['id']]);
        }
    }
    // fiches DGS des directeurs : on crée la fiche DEF de l'école si elle manque
    $dirs = $pdo->query("SELECT f.utilisateur_id, f.donnees FROM fiches f JOIN utilisateurs u ON u.id = f.utilisateur_id JOIN roles r ON r.id = u.role_id
                         WHERE f.grille = 'DGS' AND r.code = 'directeur'")->fetchAll();
    foreach ($dirs as $f) {
        $d = json_decode((string)$f['donnees'], true);
        if (is_array($d)) creer_def_soeur((int)$f['utilisateur_id'], $d);
    }
}
/* Numéro libre pour une nouvelle fiche créée par le serveur */
function numero_libre(string $grille): string {
    $st = db()->prepare('SELECT COUNT(*) FROM fiches WHERE numero = ?');
    $base = $grille . '-' . date('Ymd-His');
    for ($i = 0; $i < 100; $i++) {
        $n = $i ? $base . '-' . $i : $base;
        $st->execute([$n]);
        if (!(int)$st->fetchColumn()) return $n;
    }
    return $grille . '-' . bin2hex(random_bytes(6));
}
/* Fiche commune du directeur : si l'école n'a pas encore de fiche DEF, on la crée avec ses informations
   générales et sa signature, pour que le pédagogue la retrouve avec « Rechercher un brouillon ». */
function creer_def_soeur(int $uid, array $p): ?string {
    $code = trim((string)($p['code_ecole'] ?? ''));
    if ($code === '') return null;
    foreach (fiches_soeurs($code, 'DGS') as $f) if ($f['grille'] === 'DEF') return null;
    $d = ['code_ecole' => $code];
    foreach (CHAMPS_COMMUNS as $k) if (isset($p[$k]) && (string)$p[$k] !== '') $d[$k] = $p[$k];
    if (count($d) < 2) return null;                                 // rien d'autre que le code : pas encore utile
    $c = colonnes_fiche($d);
    $num = numero_libre('DEF');
    db()->prepare('INSERT INTO fiches (numero, grille, utilisateur_id, modifie_par, statut, departement, commune, section_communale,
                   nom_etablissement, code_ecole, donnees) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$num, 'DEF', $uid, $uid, ...array_values($c)]);
    return $num;
}

/* ----- Fiche commune du directeur (DGS + DEF) ----- */
const CHAMPS_COMMUNS = ['departement','commune','commune_autre','section_communale','section_autre','adresse','nom_etab',
    'sig_dir_nom','sig_dir_date','sig_dir_img','sig_dir_signe_le'];
/* v86 : ce que l'agent doit avoir rempli avant de signer (DGS : informations générales + sa partie ; DEF : identification du diagnostic + au moins 5 réponses) */
const SIG_EV_DGS = ['departement' => 'département', 'commune' => 'commune', 'adresse' => 'adresse', 'milieu' => 'milieu', 'nom_etab' => "nom de l'établissement",
    'code_ecole' => 'code école', 'annee_fondation' => 'année de fondation', 'vacation' => 'vacation', 'secteur' => 'secteur', 'type_etab' => "type d'établissement",
    'subvention' => 'subvention', 'niv_scol' => 'niveau scolaire', 'nb_niveaux' => 'nombre de niveaux', 'nb_salles' => 'nombre de salles',
    'eff_el_g' => 'élèves garçons', 'eff_el_f' => 'élèves filles', 'eff_pr_h' => 'professeurs hommes', 'eff_pr_f' => 'professeurs femmes',
    'dir_nom' => 'nom du directeur', 'dir_tel' => 'téléphone du directeur',
    'niv_interv' => "niveau d'intervention", 'insp_nom' => "nom de l'inspecteur de zone", 'insp_tel' => "téléphone de l'inspecteur"];
const SIG_EV_DEF = ['d_0_1' => 'numéro sur la liste des 101 EFACAP', 'd_0_2_date' => 'date du diagnostic', 'd_0_2_equipe' => 'équipe de diagnostic'];
function signature_agent_manque(string $grille, array $p): array {
    $v = function ($k) use ($p) { return trim((string)($p[$k] ?? '')) !== ''; };
    $m = [];
    foreach ($grille === 'DEF' ? SIG_EV_DEF : SIG_EV_DGS as $k => $l) if (!$v($k)) $m[] = $l;
    if ($grille === 'DEF') {
        $n = 0;
        foreach ($p as $k => $x) if (preg_match('/^d_[b-z]/', $k) && !preg_match('/_src$/', $k) && trim((string)$x) !== '') $n++;
        if ($n < 5) $m[] = 'au moins 5 réponses du diagnostic (sections B et suivantes ; ' . $n . ' pour l\'instant)';
    }
    return $m;
}
/* v87 : ce qui manque pour pouvoir « Terminer la fiche » */
function cloture_manque(string $grille, array $p): array {
    $v = function ($k) use ($p) { return trim((string)($p[$k] ?? '')) !== ''; };
    $m = [];
    foreach (['departement' => 'département', 'commune' => 'commune', 'nom_etab' => "nom de l'établissement"] as $k => $l) if (!$v($k)) $m[] = $l;
    if (!$v('sig_dir_nom') || !$v('sig_dir_date')) $m[] = 'signature du directeur ou de la directrice';
    if (!$v('sig_ev_nom') || !$v('sig_ev_date')) $m[] = $grille === 'DEF' ? 'signature du pédagogue' : "signature de l'évaluateur";
    if ($a = signature_agent_manque($grille, $p)) $m[] = ($grille === 'DEF' ? 'partie du pédagogue : ' : "partie de l'évaluateur : ") . implode(', ', $a);
    if ($grille === 'DGS') {
        $eff = ['eff_el_g' => 'élèves garçons', 'eff_el_f' => 'élèves filles', 'eff_pr_h' => 'professeurs hommes', 'eff_pr_f' => 'professeurs femmes', 'eff_pers' => 'personnel'];
        $x = []; foreach ($eff as $k => $l) if (!$v($k)) $x[] = $l;
        if ($x) $m[] = 'effectifs : ' . implode(', ', $x);
    }
    return $m;
}
/* v87 : les fiches déjà « Terminée » avant cette version gardent leur statut (on leur ajoute cloture = 1) */
function migrer_v87(): void {
    if (est_pg()) return;   // PostgreSQL (Supabase) : la structure complète est créée par sql/postgresql/*.sql
    static $fait = false; if ($fait) return; $fait = true;
    try {
        $st = db()->query("SELECT id, donnees FROM fiches WHERE statut = 'Terminée' AND donnees NOT LIKE '%\"cloture\"%'");
        $up = db()->prepare('UPDATE fiches SET donnees = ? WHERE id = ?');
        foreach ($st->fetchAll() as $f) { $d = json_decode((string)$f['donnees'], true); if (!is_array($d)) continue; $d['cloture'] = '1';
            $up->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $f['id']]); }
    } catch (PDOException $e) { error_log('DGS migration v87 : ' . $e->getMessage()); }
}
function colonnes_fiche(array $p): array {
    /* Statut v68 :
       - « Terminée »   : informations obligatoires + LES DEUX signatures : celle du directeur (sig_dir_*)
                          et celle de l'agent de la grille (évaluateur pour la DGS, pédagogue pour la DEF : sig_ev_*) ;
       - « En attente » : le directeur a signé, l'agent de la grille n'a pas encore terminé ;
       - « Brouillon »  : sinon. */
    $v = function ($k) use ($p) { return trim((string)($p[$k] ?? '')) !== ''; };
    $req = true;
    foreach (REQ_TERMINEE as $k) if (!$v($k)) { $req = false; break; }
    $sigDir = $v('sig_dir_nom') && $v('sig_dir_date');
    // « Terminée » exige LES DEUX signatures (directeur + agent de la grille), pour tous les comptes sans exception
    // v87 : « Terminée » seulement si quelqu'un a cliqué sur « Terminer la fiche » (cloture = 1) ; signer ne suffit plus
    $statut = ($req && $sigDir && $v('sig_ev_nom') && $v('sig_ev_date') && (string)($p['cloture'] ?? '') === '1') ? 'Terminée'
            : (($v('sig_dir_nom') && $v('sig_dir_date')) ? 'En attente' : 'Brouillon');
    $commune = ($p['commune'] ?? '') === 'Autre (à préciser)' ? ($p['commune_autre'] ?? '') : ($p['commune'] ?? '');
    $section = ($p['section_communale'] ?? '') === 'Autre (à préciser)' ? ($p['section_autre'] ?? '') : ($p['section_communale'] ?? '');
    return [
        'statut' => $statut,
        'departement' => mb_substr($p['departement'] ?? '', 0, 40) ?: null,
        'commune' => mb_substr($commune, 0, 80) ?: null,
        'section_communale' => mb_substr($section, 0, 120) ?: null,
        'nom_etablissement' => mb_substr($p['nom_etab'] ?? '', 0, 200) ?: null,
        'code_ecole' => mb_substr($p['code_ecole'] ?? '', 0, 40) ?: null,
        'donnees' => json_encode($p, JSON_UNESCAPED_UNICODE),
    ];
}
/* Fiches de la même école (même code) dans une autre grille */
function fiches_soeurs(string $code, string $grille): array {
    if (trim($code) === '') return [];
    $st = db()->prepare("SELECT id, grille, statut, donnees FROM fiches WHERE grille <> ? AND LOWER(REPLACE(code_ecole, ' ', '')) = ?");
    $st->execute([$grille, strtolower(preg_replace('/\s+/', '', $code))]);
    return $st->fetchAll();
}
/* Le directeur saisit une seule fois : ses informations générales et sa signature sont recopiées
   dans la ou les fiches de la même école dans l'autre grille (DEF). */
function synchroniser_directeur(array $u, string $grille, array $p): int {
    $n = 0;
    foreach (fiches_soeurs((string)($p['code_ecole'] ?? ''), $grille) as $f) {
        if (($f['statut'] ?? '') === 'Terminée') continue;          // v85 : une fiche sœur terminée n'est plus modifiée par la recopie
        $d = json_decode((string)$f['donnees'], true); if (!is_array($d)) $d = [];
        $chg = false;
        foreach (CHAMPS_COMMUNS as $k) {
            $v = $p[$k] ?? '';
            if ((string)($d[$k] ?? '') !== (string)$v) { if ($v === '' ) unset($d[$k]); else $d[$k] = $v; $chg = true; }
        }
        if (!$chg) continue;
        $c = colonnes_fiche($d);
        db()->prepare('UPDATE fiches SET statut=?, departement=?, commune=?, section_communale=?, nom_etablissement=?, code_ecole=?, donnees=?, modifie_par=? WHERE id=?')
            ->execute([...array_values($c), $u['uid'], $f['id']]);
        $n++;
    }
    return $n;
}
/* Nouvelle fiche créée par l'évaluateur ou le pédagogue : on reprend ce que le directeur a déjà saisi pour cette école */
function reprendre_directeur(string $grille, array $p): array {
    foreach (fiches_soeurs((string)($p['code_ecole'] ?? ''), $grille) as $f) {
        $d = json_decode((string)$f['donnees'], true); if (!is_array($d)) continue;
        if (trim((string)($d['sig_dir_nom'] ?? '')) === '' && trim((string)($d['sig_dir_img'] ?? '')) === '') continue;
        foreach (CHAMPS_COMMUNS as $k) {
            $vide = trim((string)($p[$k] ?? '')) === '';
            if ($vide && isset($d[$k]) && (string)$d[$k] !== '') $p[$k] = $d[$k];
        }
        break;
    }
    return $p;
}

/* ----- Inscription des directeurs : fonctions utilitaires ----- */
function code_norm(string $c): string { return strtolower(preg_replace('/\s+/', '', $c)); }
function ecole_par_code(string $norm): ?array {
    $st = db()->prepare("SELECT code_ecole, nom_etablissement, commune, section_communale, departement FROM fiches
                         WHERE code_ecole IS NOT NULL AND code_ecole <> '' AND LOWER(REPLACE(code_ecole, ' ', '')) = ?
                         ORDER BY (nom_etablissement IS NULL OR nom_etablissement = ''), modifie_le DESC LIMIT 1");
    $st->execute([$norm]);
    $r = $st->fetch();
    return $r ?: null;
}
function directeur_existe(string $norm): bool {
    $st = db()->prepare("SELECT COUNT(*) FROM directeur_ecoles WHERE LOWER(REPLACE(code_ecole, ' ', '')) = ?");
    $st->execute([$norm]);
    return (int)$st->fetchColumn() > 0;
}

/* Lit les réponses (JSON) d'une fiche. Si le JSON est abîmé (accents mal encodés,
   antislashs en trop…), on le répare ; en dernier recours on reprend les colonnes
   principales pour que la fiche ne s'ouvre jamais vide. */
function fiche_donnees(array $r) {
    $brut = (string)($r['donnees'] ?? '');
    $essais = [$brut];
    if (function_exists('mb_convert_encoding') && !mb_check_encoding($brut, 'UTF-8')) $essais[] = mb_convert_encoding($brut, 'UTF-8', 'ISO-8859-1');
    $essais[] = stripslashes($brut);
    $d = null;
    foreach ($essais as $t) {
        $d = json_decode($t, true, 512, defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0);
        if (is_string($d)) $d = json_decode($d, true);          // JSON enregistré deux fois
        if (is_array($d) && $d) break;
        $d = null;
    }
    if (!$d) $d = [];
    $col = ['departement' => 'departement', 'commune' => 'commune', 'section_communale' => 'section_communale',
            'nom_etab' => 'nom_etablissement', 'code_ecole' => 'code_ecole'];
    foreach ($col as $k => $c) if (($d[$k] ?? '') === '' && !empty($r[$c])) $d[$k] = $r[$c];
    return $d ?: new stdClass();
}
function fiche_out(array $r): array {
    return [
        'id'     => $r['numero'],
        'grille' => $r['grille'] ?? 'DGS',
        'statut' => $r['statut'],
        'owner'  => $r['utilisateur'],
        'auteur' => $r['evaluateur'],
        'meta'   => ['fiche' => $r['numero'], 'cree' => date('d/m/Y H:i:s', strtotime($r['cree_le']))],
        'data'   => fiche_donnees($r),
        'ts'     => ts($r['modifie_le']),
        'par'    => $r['modifie_par_nom'] ?? null,
    ];
}
const SQL_FICHE = 'SELECT f.*, u.nom_utilisateur AS utilisateur, u.nom_complet AS evaluateur, m.nom_complet AS modifie_par_nom
                   FROM fiches f JOIN utilisateurs u ON u.id = f.utilisateur_id LEFT JOIN utilisateurs m ON m.id = f.modifie_par';

/* ---------- Protection : les requêtes POST doivent venir de la page ---------- */
$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action  = (string)($_GET['action'] ?? '');
if ($methode === 'POST' && ($_SERVER['HTTP_X_DGS'] ?? '') !== '1') fail('Requête refusée.', 403);

try {
switch ("$methode $action") {

/* ================= CONNEXION ================= */
case 'POST login': {
    $b = body();
    try { migrer_directeur(); migrer_v67(); migrer_v68(); migrer_v76(); migrer_v78(); migrer_v87(); } catch (PDOException $e) { error_log('DGS migration : ' . $e->getMessage()); }
    valider_auto_echus();
    $nom = strtolower(preg_replace('/\s+/', '', (string)($b['u'] ?? '')));
    $mdp = trim((string)($b['p'] ?? ''));
    if ($nom === '' || $mdp === '') fail("Saisissez le nom d'utilisateur et le mot de passe.");

    // Blocage après trop d'échecs récents pour ce nom
    // le verrou porte sur le nom ET le poste qui se trompe : un inconnu ne peut pas bloquer le compte
    // de quelqu'un d'autre depuis son propre ordinateur ; et un même poste est limité tous comptes confondus
    $st = db()->prepare('SELECT COUNT(*) FROM connexions WHERE adresse_ip = ? AND reussie = 0
                         AND date_connexion > (NOW() - INTERVAL ? MINUTE)');
    $st->execute([ip(), $CFG['fenetre_minutes']]);
    if ((int)$st->fetchColumn() >= max(10, (int)($CFG['max_echecs_poste'] ?? 20))) {
        journal(null, $nom, false, 'poste bloqué (trop de tentatives)');
        fail("Trop de tentatives échouées depuis cet ordinateur. Réessayez dans {$CFG['fenetre_minutes']} minutes.", 429);
    }
    $st = db()->prepare('SELECT COUNT(*) FROM connexions WHERE nom_saisi = ? AND adresse_ip = ? AND reussie = 0
                         AND date_connexion > (NOW() - INTERVAL ? MINUTE)');
    $st->execute([$nom, ip(), $CFG['fenetre_minutes']]);
    if ((int)$st->fetchColumn() >= $CFG['max_echecs']) {
        journal(null, $nom, false, 'bloqué (trop de tentatives)');
        fail("Trop de tentatives échouées. Réessayez dans {$CFG['fenetre_minutes']} minutes.", 429);
    }

    $st = db()->prepare('SELECT id, mot_de_passe_hash, actif, en_attente, doit_changer_mdp, cree_le FROM utilisateurs WHERE nom_utilisateur = ?');
    $st->execute([$nom]);
    $row = $st->fetch();
    if (!$row) {   // directeur : il peut aussi se connecter avec le CODE de son école
        $st = db()->prepare("SELECT u.id, u.mot_de_passe_hash, u.actif, u.en_attente, u.doit_changer_mdp, u.cree_le FROM utilisateurs u JOIN roles r ON r.id = u.role_id
                             JOIN directeur_ecoles d ON d.utilisateur_id = u.id
                             WHERE r.code = 'directeur' AND LOWER(REPLACE(d.code_ecole, ' ', '')) = ? ORDER BY u.id");
        $st->execute([$nom]);
        foreach ($st->fetchAll() as $c) { if (password_verify($mdp, $c['mot_de_passe_hash'])) { $row = $c; break; } }
        if (!$row) { journal(null, $nom, false, 'code école ou mot de passe incorrect'); fail("Nom d'utilisateur (ou code de l'école) ou mot de passe incorrect.", 401); }
    }
    if (!$row || !password_verify($mdp, $row['mot_de_passe_hash'])) {
        journal($row ? (int)$row['id'] : null, $nom, false, $row ? 'mot de passe incorrect' : 'utilisateur inconnu');
        fail("Nom d'utilisateur (ou code de l'école) ou mot de passe incorrect.", 401);
    }
    if (!(int)$row['actif']) { journal((int)$row['id'], $nom, false, 'compte désactivé'); fail('Ce compte est désactivé. Contactez un administrateur.', 403); }
    if ((int)$row['en_attente']) { journal((int)$row['id'], $nom, false, 'compte en attente de validation');
        $auto = date_validation_auto((string)$row['cree_le']);
        fail("Votre compte a bien été créé, mais il attend la validation de l'administrateur. Vous pourrez vous connecter dès qu'il l'aura validé"
             . ($auto ? " (au plus tard le $auto, s'il n'est pas refusé)." : '.'), 403); }

    if (password_needs_rehash($row['mot_de_passe_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE utilisateurs SET mot_de_passe_hash = ? WHERE id = ?')->execute([password_hash($mdp, PASSWORD_DEFAULT), $row['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$row['id']; unset($_SESSION['position_ok'], $_SESSION['mdp_a_changer']);
    // mot de passe de départ connu, ou attribué par l'administrateur : à changer avant de travailler
    if ((int)$row['doit_changer_mdp'] || mdp_par_defaut($mdp)) $_SESSION['mdp_a_changer'] = 1;
    $_SESSION['debut'] = time(); $_SESSION['activite'] = time();
    db()->prepare('UPDATE utilisateurs SET derniere_connexion = NOW() WHERE id = ?')->execute([$row['id']]);
    journal((int)$row['id'], $nom, true, null);
    presence((int)$row['id'], true);
    $_SESSION['migre_v67'] = 1;
    $cu = charger_utilisateur((int)$row['id']);
    notifier($cu, 'connexion', 'Connexion de ' . $cu['nom_complet'] . ' (' . (ROLE_LIBELLE[$cu['role']] ?? $cu['role']) . ')');
    out(['ok' => true, 'user' => public_user($cu)]);
}
/* ================= INSCRIPTION DES DIRECTEURS (sans connexion) =================
   Étape 1 « Code »         : le directeur saisit le code de son établissement.
   Étape 2 « Vérification » : le serveur vérifie que ce code existe dans la base (fiches DGS ou DEF)
                              et qu'aucun compte directeur n'existe déjà pour cette école.
   Étape 3 « Mot de passe » : nom + mot de passe -> compte « Directeur d'école » rattaché à l'école,
                              connexion automatique, notification à l'administrateur.          */
case 'POST inscription_code': {
    try { migrer_directeur(); migrer_v67(); migrer_v68(); migrer_v76(); } catch (PDOException $e) { error_log('DGS migration : ' . $e->getMessage()); }
    $echecs = array_values(array_filter($_SESSION['insc_echecs'] ?? [], function ($t) { return $t > time() - 600; }));
    // limite par poste, gardée sur le serveur (effacer les cookies ne la remet pas à zéro)
    $st = db()->prepare("SELECT COUNT(*) FROM connexions WHERE adresse_ip = ? AND reussie = 0 AND nom_saisi LIKE 'inscription:%'
                         AND date_connexion > (NOW() - INTERVAL 10 MINUTE)");
    $st->execute([ip()]);
    if (count($echecs) >= 5 || (int)$st->fetchColumn() >= 5) fail('Trop de codes incorrects. Réessayez dans 10 minutes ou contactez l\'administrateur.', 429);
    $code = trim((string)(body()['code'] ?? ''));
    $norm = code_norm($code);
    if ($norm === '' || strlen($norm) > 40) fail("Saisissez le code de confirmation de votre établissement.");
    $e = ecole_par_code($norm);
    if (!$e) {
        $echecs[] = time(); $_SESSION['insc_echecs'] = $echecs; usleep(600000);
        journal(null, 'inscription:' . $norm, false, 'code école introuvable');
        fail("Ce code ne correspond à aucun établissement enregistré. Vérifiez le code ou contactez l'administrateur.", 404);
    }
    if (directeur_existe($norm)) fail("Un compte directeur existe déjà pour cet établissement. Connectez-vous avec le code de l'école et votre mot de passe, ou contactez l'administrateur.", 409);
    $_SESSION['insc'] = ['code' => $e['code_ecole'], 't' => time()];
    $canaux = []; try { $canaux = canaux_ecole(activation_ligne($norm, (string)$e['code_ecole'])); } catch (PDOException $x) { error_log('DGS activation : ' . $x->getMessage()); }
    out(['ok' => true, 'ecole' => ['code' => $e['code_ecole'], 'nom' => $e['nom_etablissement'], 'commune' => $e['commune'],
        'section' => $e['section_communale'], 'departement' => $e['departement']], 'canaux' => (object)$canaux, 'auto_heures' => heures_validation_auto()]);
}
/* Code à 6 chiffres envoyé au contact de vérification de l'école (enregistré par l'administrateur, jamais saisi par le directeur) */
case 'POST inscription_envoyer': {
    $i = $_SESSION['insc'] ?? null;
    if (!$i || time() - (int)$i['t'] > 900) fail('La vérification a expiré. Recommencez à l\'étape 1 (code de l\'établissement).', 409);
    $canal = (string)(body()['canal'] ?? '');
    if (!in_array($canal, ['sms', 'email'], true)) fail('Choisissez SMS ou e-mail.');
    $norm = code_norm((string)$i['code']); $a = activation_ligne($norm, (string)$i['code']);
    $dispo = canaux_ecole($a);
    if (!isset($dispo[$canal])) fail($canal === 'sms' ? "Aucun numéro de vérification n'est enregistré pour cette école, ou l'envoi de SMS n'est pas configuré." : "Aucune adresse de vérification n'est enregistrée pour cette école, ou l'envoi d'e-mails n'est pas configuré.", 409);
    if ($a['otp_dernier_envoi'] && strtotime($a['otp_dernier_envoi']) > time() - 60) fail('Un code vient d\'être envoyé. Attendez une minute avant d\'en demander un autre.', 429);
    $fen = $a['otp_envois_fenetre'] && strtotime($a['otp_envois_fenetre']) > time() - 1800;
    if ($fen && (int)$a['otp_nb_envois'] >= 3) fail('Trois codes ont déjà été envoyés. Réessayez dans 30 minutes ou contactez l\'administrateur.', 429);
    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $txt = "Plateforme DGS / DEF (MENFP) : votre code d'activation est $otp. Il est valable 15 minutes. Ne le donnez à personne.";
    try {
        if ($canal === 'sms') envoyer_sms(tel_norm((string)$a['tel_verif']), $txt);
        else envoyer_email((string)$a['email_verif'], "Code d'activation - Plateforme DGS / DEF", $txt . "\n\nSi vous n'avez pas demandé ce code, ignorez ce message.");
    } catch (RuntimeException $x) {
        error_log('DGS envoi code : ' . $x->getMessage());
        fail("Le code n'a pas pu être envoyé. Réessayez plus tard ou contactez l'administrateur.", 502);
    }
    db()->prepare('UPDATE ecoles_activation SET otp_hash = ?, otp_expire = (NOW() + INTERVAL 15 MINUTE), otp_essais = 0, otp_dernier_envoi = NOW(),
                   otp_envois_fenetre = ?, otp_nb_envois = ?, maj_le = NOW() WHERE code_norm = ?')
        ->execute([password_hash($otp, PASSWORD_DEFAULT), $fen ? $a['otp_envois_fenetre'] : date('Y-m-d H:i:s'), $fen ? (int)$a['otp_nb_envois'] + 1 : 1, $norm]);
    journal(null, 'inscription:' . $norm, true, 'code envoyé par ' . $canal);
    out(['ok' => true, 'vers' => $dispo[$canal]]);
}
case 'POST inscription_creer': {
    $i = $_SESSION['insc'] ?? null;
    if (!$i || time() - (int)$i['t'] > 900) { unset($_SESSION['insc']); fail('La vérification a expiré. Recommencez à l\'étape 1 (code de l\'établissement).', 409); }
    $b = body();
    $nomc = trim(preg_replace('/\s+/', ' ', (string)($b['nom'] ?? '')));
    $mdp = (string)($b['p'] ?? '');
    if (mb_strlen($nomc) < 3 || mb_strlen($nomc) > 100 || !preg_match("/^[\\p{L} '’.-]+$/u", $nomc)) fail('Nom et prénom : lettres uniquement (3 à 100 caractères).');
    if ($e = mdp_faible($mdp)) fail($e);
    $code = (string)$i['code']; $norm = code_norm($code);
    if (directeur_existe($norm)) { unset($_SESSION['insc']); fail("Un compte directeur existe déjà pour cet établissement.", 409); }
    // code d'activation facultatif : code secret de l'école OU code à 6 chiffres reçu par SMS / e-mail
    $act = code_secret_norm((string)($b['activation'] ?? '')); $voie = null;
    if ($act !== '') {
        $st = db()->prepare("SELECT COUNT(*) FROM connexions WHERE adresse_ip = ? AND reussie = 0 AND nom_saisi LIKE 'inscription:%'
                             AND date_connexion > (NOW() - INTERVAL 10 MINUTE)");
        $st->execute([ip()]);
        if ((int)$st->fetchColumn() >= 5) fail('Trop de codes incorrects. Réessayez dans 10 minutes ou contactez l\'administrateur.', 429);
        $a = activation_ligne($norm, $code);
        if ($a['code_secret'] && !$a['secret_utilise_le'] && hash_equals(code_secret_norm((string)$a['code_secret']), $act)) $voie = 'secret';
        elseif (preg_match('/^\d{6}$/', $act) && $a['otp_hash'] && strtotime((string)$a['otp_expire']) > time() && (int)$a['otp_essais'] < 5) {
            if (password_verify($act, $a['otp_hash'])) $voie = 'otp';
            else db()->prepare('UPDATE ecoles_activation SET otp_essais = otp_essais + 1 WHERE code_norm = ?')->execute([$norm]);
        }
        if (!$voie) {
            journal(null, 'inscription:' . $norm, false, "code d'activation incorrect"); usleep(600000);
            fail("Code d'activation incorrect ou expiré. Vérifiez-le, ou laissez la case vide : votre compte sera alors validé par l'administrateur.", 400);
        }
    }
    $base = substr('dir.' . trim(preg_replace('/[^a-z0-9]+/', '-', $norm), '-'), 0, 26);
    $nom_u = $base; $k = 2;
    $chk = db()->prepare('SELECT COUNT(*) FROM utilisateurs WHERE nom_utilisateur = ?');
    while (true) { $chk->execute([$nom_u]); if (!(int)$chk->fetchColumn()) break; $nom_u = $base . '-' . $k++; }
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO utilisateurs (nom_utilisateur, nom_complet, mot_de_passe_hash, role_id, actif, en_attente)
                   SELECT ?, ?, ?, id, 1, ? FROM roles WHERE code = 'directeur'")->execute([$nom_u, $nomc, password_hash($mdp, PASSWORD_DEFAULT), $voie ? 0 : 1]);
    $uid = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO directeur_ecoles (utilisateur_id, code_ecole) VALUES (?, ?)')->execute([$uid, $code]);
    if ($voie === 'secret') $pdo->prepare('UPDATE ecoles_activation SET secret_utilise_le = NOW(), secret_utilise_par = ?, maj_le = NOW() WHERE code_norm = ?')->execute([$uid, $norm]);
    if ($voie === 'otp') $pdo->prepare('UPDATE ecoles_activation SET otp_hash = NULL, otp_expire = NULL, maj_le = NOW() WHERE code_norm = ?')->execute([$norm]);
    $pdo->commit();
    unset($_SESSION['insc'], $_SESSION['insc_echecs']);
    // sécurité : le code d'une école n'est pas secret ; le compte reste donc en attente jusqu'à ce que
    // l'administrateur vérifie que c'est bien le directeur de cette école (Gestion des comptes → Valider)
    $cu = charger_utilisateur($uid);
    $e = ecole_par_code($norm);
    $ecole = (($e['nom_etablissement'] ?? '') ?: 'école') . ' (code ' . $code . ')';
    if ($voie) {
        journal($uid, $nom_u, true, $voie === 'secret' ? "inscription directeur (code d'activation)" : 'inscription directeur (code SMS / e-mail)');
        notifier($cu, 'compte', 'Compte directeur activé (' . ($voie === 'secret' ? "code d'activation" : 'code reçu par SMS / e-mail') . ') : ' . $nomc . ' - ' . $ecole);
        out(['ok' => true, 'en_attente' => 0, 'identifiant' => $nom_u, 'code' => $code]);
    }
    journal($uid, $nom_u, true, 'inscription directeur (en attente)');
    $auto = date_validation_auto(date('Y-m-d H:i:s'));
    notifier($cu, 'compte', 'Compte directeur à valider : ' . $nomc . ' - ' . $ecole . ($auto ? " - validé automatiquement le $auto sauf refus" : ''));
    out(['ok' => true, 'en_attente' => 1, 'identifiant' => $nom_u, 'code' => $code, 'auto_le' => $auto]);
}

case 'POST logout': {
    if (!empty($_SESSION['uid'])) {
        $u = charger_utilisateur((int)$_SESSION['uid']);
        if ($u) { journal((int)$u['uid'], $u['nom_utilisateur'], true, 'déconnexion'); presence_fin((int)$u['uid']); }
    }
    $_SESSION = [];
    session_destroy();
    out(['ok' => true]);
}
case 'GET me': {
    out(['ok' => true, 'user' => public_user(moi())]);
}
/* Langue de l'interface choisie par l'utilisateur (bouton FR / KR) : elle le suit sur tous les ordinateurs */
case 'POST langue': {
    $u = moi();
    $l = (string)(body()['langue'] ?? '');
    if (!in_array($l, ['fr', 'kr'], true)) fail('Langue inconnue.');
    try { db()->prepare('UPDATE utilisateurs SET langue = ? WHERE id = ?')->execute([$l, $u['uid']]); }
    catch (PDOException $e) {                                   // colonne absente : on la crée puis on réessaie
        db()->exec("ALTER TABLE utilisateurs ADD COLUMN langue CHAR(2) NULL DEFAULT NULL COMMENT 'fr = français, kr = kreyòl ayisyen'");
        db()->prepare('UPDATE utilisateurs SET langue = ? WHERE id = ?')->execute([$l, $u['uid']]);
    }
    out(['ok' => true, 'langue' => $l]);
}
/* Signal d'activité envoyé par la page quand l'utilisateur clique ou tape (au plus une fois par minute) */
case 'POST activite': {
    moi();
    out(['ok' => true]);
}

/* ================= FICHES ================= */
case 'GET fiches': {
    $u = moi();
    $g = grille_demandee($_GET['grille'] ?? 'DGS');
    if (!in_array($g, grilles($u), true)) fail("Accès refusé : votre rôle n'a pas accès à la grille $g.", 403);
    if (can($u, 'tout_voir')) {
        $st = db()->prepare(SQL_FICHE . ' WHERE f.grille = ? ORDER BY f.modifie_le DESC');
        $st->execute([$g]);
    } elseif (est_directeur($u)) {             // directeur : fiches de ses écoles seulement
        $mon = ecoles_de((int)$u['uid']);
        $st = db()->prepare(SQL_FICHE . " WHERE f.grille = ? AND LOWER(REPLACE(f.code_ecole, ' ', '')) = ? ORDER BY f.modifie_le DESC LIMIT 1");
        $st->execute([$g, $mon ? code_norm($mon[0]) : '-']);
        // la fiche DGS indique aussi la fiche DEF de la même école (numéro, statut, pédagogue), pour ses propres boutons
        $L = array_map('fiche_out', $st->fetchAll());
        $q = db()->prepare("SELECT f.numero, f.statut, f.modifie_le, u.nom_complet FROM fiches f JOIN utilisateurs u ON u.id = f.utilisateur_id
                            WHERE f.grille = 'DEF' AND LOWER(REPLACE(f.code_ecole, ' ', '')) = ? ORDER BY f.modifie_le DESC LIMIT 1");
        foreach ($L as &$f) {
            $q->execute([code_norm((string)($f['data']['code_ecole'] ?? ''))]);
            $x = $q->fetch();
            $f['statut_def'] = $x ? $x['statut'] : null;
            $f['def'] = $x ? ['numero' => $x['numero'], 'statut' => $x['statut'], 'auteur' => $x['nom_complet'], 'ts' => ts($x['modifie_le'])] : null;
        }
        unset($f);
        out(['ok' => true, 'fiches' => $L]);
    } else {
        // ses fiches + les fiches partagées qu'il a complétées
        $st = db()->prepare(SQL_FICHE . ' WHERE f.grille = ? AND (f.utilisateur_id = ? OR f.id IN (SELECT fiche_id FROM fiche_contributeurs WHERE utilisateur_id = ?)) ORDER BY f.modifie_le DESC');
        $st->execute([$g, $u['uid'], $u['uid']]);
    }
    out(['ok' => true, 'fiches' => array_map('fiche_out', $st->fetchAll())]);
}
case 'POST fiche_save': {
    $u = moi();
    $b = body();
    $numero = (string)($b['numero'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{3,40}$/', $numero)) fail('Numéro de fiche invalide.');
    $d = $b['donnees'] ?? null;
    if (!is_array($d)) fail('Données de la fiche invalides.');
    $propres = [];
    foreach ($d as $k => $v) {                       // seulement des textes simples
        if (!is_string($k) || !preg_match('/^[a-z0-9_]{1,80}$/', $k)) continue;
        if (is_array($v) || is_object($v)) continue;
        if ($k === 'sig_dir_img' || $k === 'sig_ev_img') {                  // signature électronique : image PNG (data URL) de 300 Ko au plus
            $v = (string)$v;
            $propres[$k] = ($v === '' || (strlen($v) <= 300000 && preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $v))) ? $v : '';
            continue;
        }
        $propres[$k] = mb_substr((string)$v, 0, 5000);
    }
    /* Fiche existante : on fusionne champ par champ (travail en binôme : chaque rôle saisit SA partie
       en même temps que les autres sans effacer ce qu'ils ont écrit). */
    $st = db()->prepare('SELECT id, grille, statut, utilisateur_id, code_ecole, donnees FROM fiches WHERE numero = ?');
    $st->execute([$numero]);
    $avant = $st->fetch();
    $dir = est_directeur($u);
    $grille = $avant ? (string)$avant['grille'] : grille_demandee($b['grille'] ?? 'DGS');
    if (!in_array($grille, grilles($u), true)) fail("Accès refusé : votre rôle n'a pas accès à la grille $grille.", 403);
    $mes_ecoles = $dir ? ecoles_de((int)$u['uid']) : [];
    $ancien = null;
    if ($avant) {
        exiger($u, 'modifier');
        if ($dir && !in_array((string)$avant['code_ecole'], $mes_ecoles, true)) fail('Accès refusé : cette fiche ne concerne pas votre école.', 403);
        // directeur : une fiche « Terminée » ne se modifie plus (consultation seulement, bouton « Voir les détails »)
        if ($dir && $avant['statut'] === 'Terminée') fail('Cette fiche est terminée : vous pouvez seulement la consulter (bouton « Voir les détails »).', 403);
        // v85 : une fiche « Terminée » (les deux signatures) est verrouillée pour tous ; seul l'administrateur peut encore la corriger
        if (!$dir && ($u['role'] ?? '') !== 'admin' && $avant['statut'] === 'Terminée')
            fail('Cette fiche est terminée (signée par le directeur et par l\'agent) : elle ne se modifie plus. Demandez à l\'administrateur si une correction est nécessaire.', 403);
        // Fiches partagées : tant qu'une fiche n'est pas « Terminée », les agents de sa grille peuvent la compléter
        // (pédagogues pour la DEF, évaluateurs et ingénieurs DGS pour la DGS). Ceux qui y ont déjà travaillé la gardent.
        $partage = (agent_grille($u, $grille) && $avant['statut'] !== 'Terminée') || est_contributeur((int)$avant['id'], (int)$u['uid']);
        if (!$dir && !$partage && !can($u, 'tout_voir') && (int)$avant['utilisateur_id'] !== (int)$u['uid'])
            fail('Accès refusé : cette fiche appartient à un autre utilisateur.', 403);
        $base = json_decode((string)$avant['donnees'], true);
        if (!is_array($base)) $base = [];
        $ancien = $base;
        $admin = ($u['role'] ?? '') === 'admin';
        if (!isset($b['modifies']) && $admin) {
            $base = $propres;                                        // ancien fonctionnement : remplacement complet
        } else {
            $cles = isset($b['modifies']) && is_array($b['modifies']) ? $b['modifies'] : array_keys($propres);
            foreach ($cles as $k) {
                if (!is_string($k) || !preg_match('/^[a-z0-9_]{1,80}$/', $k)) continue;
                if (!champ_autorise($u, $grille, $k)) continue;     // chaque rôle ne touche qu'à sa partie
                if (array_key_exists($k, $propres)) $base[$k] = $propres[$k]; else unset($base[$k]);
            }
        }
        $propres = $base;
    } else {
        if (!can($u, 'creer')) exiger($u, 'creer');
        $code = trim((string)($propres['code_ecole'] ?? ''));
        $libres = [];
        foreach ($propres as $k => $v) if (champ_autorise($u, $grille, $k)) $libres[$k] = $v;
        if ($dir) {                                                  // directeur : seulement une fiche de SON école
            if ($code === '' && count($mes_ecoles) === 1) $code = $mes_ecoles[0];
            if (!in_array($code, $mes_ecoles, true)) fail("Le code école doit être celui de votre école (" . implode(', ', $mes_ecoles) . ').', 403);
            $dbl = db()->prepare("SELECT numero FROM fiches WHERE grille = ? AND LOWER(REPLACE(code_ecole, ' ', '')) = ? LIMIT 1");
            $dbl->execute([$grille, strtolower(preg_replace('/\s+/', '', $code))]);
            if ($deja = $dbl->fetchColumn())
                fail("Une fiche existe déjà pour l'école de code « $code » (fiche N° $deja) : ouvrez-la dans votre liste pour la compléter. Un directeur ne peut faire qu'une fiche par code école.", 409);
            $libres['code_ecole'] = $code;
        }
        $propres = $libres;
        if (!$dir) $propres = reprendre_directeur($grille, $propres);
        if (agent_grille($u, $grille) && $code !== '') {   // une seule fiche par code école et par grille
            $dbl = db()->prepare("SELECT numero, statut FROM fiches WHERE grille = ? AND LOWER(REPLACE(code_ecole, ' ', '')) = ? LIMIT 1");
            $dbl->execute([$grille, strtolower(preg_replace('/\s+/', '', $code))]);
            if ($d = $dbl->fetch())
                fail("Une fiche $grille existe déjà pour le code « $code » (fiche N° {$d['numero']}, " . mb_strtolower($d['statut']) . ")" .
                     ($d['statut'] !== 'Terminée' ? ' : utilisez « Rechercher » avec ce code pour la compléter.' : '.'), 409);
        }
    }
    if ($err = erreur_validation($propres, $ancien)) fail($err, 422);
    // Directeur : les effectifs sont obligatoires avant sa signature
    $sigChange = false;
    foreach (['sig_dir_date', 'sig_dir_img'] as $k)
        if ((string)($propres[$k] ?? '') !== '' && (string)($propres[$k] ?? '') !== (string)(($ancien ?? [])[$k] ?? '')) $sigChange = true;
    /* v87 : « Terminer la fiche » (cloture = 1) est une action volontaire, acceptée seulement si TOUTES les règles sont respectées */
    if (array_key_exists('cloture', $propres) && !in_array((string)$propres['cloture'], ['', '1'], true)) unset($propres['cloture']);
    $cloAvant = (string)(($ancien ?? [])['cloture'] ?? '') === '1';
    if ((string)($propres['cloture'] ?? '') === '1' && !$cloAvant) {
        if ($m = cloture_manque($grille, $propres)) fail('Impossible de terminer la fiche : ' . implode(' ; ', $m) . '. Elle reste enregistrée en brouillon.', 422);
    }
    $vs = function ($k) use ($propres) { return trim((string)($propres[$k] ?? '')) !== ''; };
    if (!($vs('sig_dir_nom') && $vs('sig_dir_date') && $vs('sig_ev_nom') && $vs('sig_ev_date'))) unset($propres['cloture']);   // une signature retirée : la fiche n'est plus terminée
    /* v86 : l'agent (évaluateur / pédagogue) ne peut signer que s'il a rempli SA partie de la fiche */
    $sigEvChange = false;
    foreach (['sig_ev_nom', 'sig_ev_date', 'sig_ev_img'] as $k)
        if (trim((string)($propres[$k] ?? '')) !== '' && (string)($propres[$k] ?? '') !== (string)(($ancien ?? [])[$k] ?? '')) $sigEvChange = true;
    if ($sigEvChange && !$dir && ($u['role'] ?? '') !== 'admin' && trim((string)($propres['sig_ev_date'] ?? '')) !== '') {
        if ($manque = signature_agent_manque($grille, $propres))
            fail('Signature refusée : remplissez d\'abord votre partie de la fiche. Il manque : ' . implode(', ', $manque) . '.', 422);
    }
    if ($dir && $grille === 'DGS' && $sigChange) {                 // au moment où il signe
        $eff = ['eff_el_g' => 'élèves garçons', 'eff_el_f' => 'élèves filles', 'eff_pr_h' => 'professeurs hommes', 'eff_pr_f' => 'professeurs femmes',
                'eff_pers' => 'personnel administratif et de soutien', 'dir_nom' => 'nom du directeur ou de la directrice'];
        $manque = [];
        foreach ($eff as $k => $l) if (trim((string)($propres[$k] ?? '')) === '') $manque[] = $l;
        if ($manque) fail('Champs obligatoires avant de signer : ' . implode(', ', $manque) . '.', 422);
    }
    $cols = colonnes_fiche($propres);

    if ($avant) {
        $st = db()->prepare('UPDATE fiches SET statut=?, departement=?, commune=?, section_communale=?, nom_etablissement=?,
                             code_ecole=?, donnees=?, modifie_par=? WHERE id=?');
        $st->execute([...array_values($cols), $u['uid'], $avant['id']]);
    } else {
        $st = db()->prepare('INSERT INTO fiches (numero, grille, utilisateur_id, modifie_par, statut, departement, commune, section_communale,
                             nom_etablissement, code_ecole, donnees) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([$numero, $grille, $u['uid'], $u['uid'], ...array_values($cols)]);
    }
    if ($dir) {                                                  // fiche commune : même saisie pour DGS et DEF
        // v84 : la recopie va seulement de la fiche DGS vers la fiche DEF (dans la DEF, le directeur ne remplit que la section A)
        if ($grille === 'DGS') { synchroniser_directeur($u, $grille, $propres); creer_def_soeur((int)$u['uid'], $propres); }
    }
    if (!$dir) {                                                 // l'agent garde l'accès à la fiche partagée qu'il a complétée
        $fid = $avant ? (int)$avant['id'] : (int)db()->lastInsertId();
        if ($fid) db()->prepare('INSERT IGNORE INTO fiche_contributeurs (fiche_id, utilisateur_id) VALUES (?,?)')->execute([$fid, $u['uid']]);
    }
    $nom_e = trim((string)($propres['nom_etab'] ?? ''));
    notifier($u, 'fiche', $u['nom_complet'] . ($avant ? ' a enregistré' : ' a créé') . " la fiche $grille $numero" . ($nom_e !== '' ? " ($nom_e)" : ''), $numero);
    $st = db()->prepare(SQL_FICHE . ' WHERE f.numero = ?');
    $st->execute([$numero]);
    $fo = fiche_out($st->fetch());
    if ($dir) {                                                  // statut de la fiche DEF de la même école
        $q = db()->prepare("SELECT statut FROM fiches WHERE grille = 'DEF' AND LOWER(REPLACE(code_ecole, ' ', '')) = ? ORDER BY modifie_le DESC LIMIT 1");
        $q->execute([code_norm((string)($propres['code_ecole'] ?? ''))]);
        $fo['statut_def'] = $q->fetchColumn() ?: null;
    }
    out(['ok' => true, 'fiche' => $fo]);
}
case 'POST fiche_delete': {
    $u = moi();
    exiger($u, 'supprimer');
    $numero = (string)(body()['numero'] ?? '');
    if (!mettre_en_corbeille([$numero], $u)) fail('Fiche introuvable.', 404);
    out(['ok' => true, 'corbeille' => true]);
}

/* Agents : retrouver une fiche NON TERMINÉE (brouillon ou en attente) à partir du code de l'école
   (accès seulement par le code exact). Pédagogue → DEF ; évaluateur / ingénieur DGS → DGS. */
case 'GET brouillons_code': {
    $u = moi();
    $role = $u['role'] ?? '';
    $grille = $role === 'pedagogue' ? 'DEF' : (in_array($role, ['evaluateur', 'dgs'], true) ? 'DGS' : ($role === 'admin' ? grille_demandee($_GET['grille'] ?? 'DEF') : ''));
    if ($grille === '') fail('Accès refusé : recherche réservée aux évaluateurs, ingénieurs DGS et pédagogues.', 403);
    $norm = strtolower(preg_replace('/\s+/', '', (string)($_GET['code'] ?? '')));
    if (strlen($norm) < 2 || strlen($norm) > 40) fail("Saisissez le code de l'école (au moins 2 caractères).");
    $st = db()->prepare(SQL_FICHE . " WHERE f.grille = ? AND f.statut IN ('Brouillon', 'En attente') AND LOWER(REPLACE(f.code_ecole, ' ', '')) = ? ORDER BY f.modifie_le DESC");
    $st->execute([$grille, $norm]);
    out(['ok' => true, 'fiches' => array_map('fiche_out', $st->fetchAll())]);
}

case 'POST fiche_delete_multi': {
    $u = moi();
    exiger($u, 'supprimer');
    $ns = body()['numeros'] ?? [];
    if (!is_array($ns)) fail('Liste de fiches invalide.');
    $ns = array_values(array_unique(array_filter(array_map('strval', $ns), function ($n) { return (bool)preg_match('/^[A-Za-z0-9_-]{3,40}$/', $n); })));
    if (!$ns) fail('Aucune fiche sélectionnée.');
    if (count($ns) > 1000) fail('Trop de fiches à la fois (1000 au plus).');
    $n = mettre_en_corbeille($ns, $u);
    out(['ok' => true, 'supprimees' => $n, 'corbeille' => true]);
}

/* ================= CORBEILLE DES FICHES (administrateur) ================= */
case 'GET corbeille': {
    exiger(moi(), 'comptes'); migrer_v83(); purger_corbeille();
    $rows = db()->query('SELECT id, numero, grille, code_ecole, nom_etablissement, departement, commune, statut, auteur, supprime_le, supprime_par_nom
                         FROM fiches_corbeille ORDER BY supprime_le DESC, id DESC')->fetchAll();
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['supprime_le'] = ts($r['supprime_le']); }
    unset($r);
    header('Cache-Control: no-store');
    out(['ok' => true, 'fiches' => $rows, 'jours' => corbeille_jours()]);
}
case 'POST corbeille_restaurer': {   // {ids:[...]} : remet les fiches à leur place, avec leurs réponses et contributeurs
    $moi = moi(); exiger($moi, 'comptes'); migrer_v83();
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)(body()['ids'] ?? [])), function ($x) { return $x > 0; })));
    if (!$ids) fail('Aucune fiche choisie.');
    $pdo = db(); $cols = colonnes_table('fiches');
    $ok = []; $refus = [];
    foreach ($ids as $id) {
        $st = $pdo->prepare('SELECT * FROM fiches_corbeille WHERE id = ?'); $st->execute([$id]); $c = $st->fetch();
        if (!$c) continue;
        $f = json_decode((string)$c['fiche_json'], true);
        if (!is_array($f)) { $refus[] = $c['numero'] . ' : contenu illisible'; continue; }
        $q = $pdo->prepare('SELECT COUNT(*) FROM fiches WHERE numero = ?'); $q->execute([$f['numero']]);
        if ((int)$q->fetchColumn()) { $refus[] = $f['numero'] . ' : une fiche avec ce numéro existe déjà'; continue; }
        if (!empty($f['code_ecole'])) {
            $q = $pdo->prepare("SELECT numero FROM fiches WHERE grille = ? AND LOWER(REPLACE(code_ecole, ' ', '')) = ? LIMIT 1");
            $q->execute([$f['grille'], strtolower(preg_replace('/\s+/', '', (string)$f['code_ecole']))]);
            if ($autre = $q->fetchColumn()) { $refus[] = $f['numero'] . ' : l\'école ' . $f['code_ecole'] . ' a déjà une autre fiche ' . $f['grille'] . ' (' . $autre . ')'; continue; }
        }
        $existe = function ($uid) use ($pdo) { if (!$uid) return false; $q = $pdo->prepare('SELECT COUNT(*) FROM utilisateurs WHERE id = ?'); $q->execute([(int)$uid]); return (bool)$q->fetchColumn(); };
        if (!$existe($f['utilisateur_id'] ?? 0)) $f['utilisateur_id'] = (int)$moi['uid'];      // auteur supprimé entre-temps
        if (!$existe($f['modifie_par'] ?? 0)) $f['modifie_par'] = null;
        $q = $pdo->prepare('SELECT COUNT(*) FROM fiches WHERE id = ?'); $q->execute([(int)$f['id']]);
        if ((int)$q->fetchColumn()) unset($f['id']);                                              // identifiant repris entre-temps
        $f = array_intersect_key($f, array_flip($cols));
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO fiches (' . implode(', ', array_map(function ($k) { return "`$k`"; }, array_keys($f))) . ') VALUES ('
                . implode(', ', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
            $fid = isset($f['id']) ? (int)$f['id'] : (int)$pdo->lastInsertId();
            foreach ((array)json_decode((string)$c['contributeurs_json'], true) as $cu)
                if ($existe($cu)) $pdo->prepare('INSERT IGNORE INTO fiche_contributeurs (fiche_id, utilisateur_id) VALUES (?, ?)')->execute([$fid, (int)$cu]);
            $pdo->prepare('DELETE FROM fiches_corbeille WHERE id = ?')->execute([$id]);
            $pdo->commit(); $ok[] = $f['numero'];
        } catch (PDOException $e) {
            $pdo->rollBack(); error_log('DGS restauration : ' . $e->getMessage());
            $refus[] = $f['numero'] . ' : restauration impossible (' . (strpos($e->getMessage(), '45000') !== false ? 'règle de la grille' : 'erreur de la base') . ')';
        }
    }
    if ($ok) journal((int)$moi['uid'], $moi['nom_utilisateur'], true, 'corbeille : ' . count($ok) . ' fiche(s) restaurée(s)');
    out(['ok' => true, 'restaurees' => $ok, 'refus' => $refus]);
}
case 'POST corbeille_supprimer': {   // {ids:[...]} ou {tout:1} : suppression définitive
    $moi = moi(); exiger($moi, 'comptes'); migrer_v83();
    if (($moi['role'] ?? '') !== 'admin') fail("Seul l'administrateur peut vider la corbeille.", 403);
    $b = body();
    if (!empty($b['tout'])) $n = db()->exec('DELETE FROM fiches_corbeille');
    else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($b['ids'] ?? [])), function ($x) { return $x > 0; })));
        if (!$ids) fail('Aucune fiche choisie.');
        $st = db()->prepare('DELETE FROM fiches_corbeille WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids); $n = $st->rowCount();
    }
    journal((int)$moi['uid'], $moi['nom_utilisateur'], true, "corbeille : $n fiche(s) supprimée(s) définitivement");
    out(['ok' => true, 'supprimees' => (int)$n]);
}
/* ================= NOTIFICATIONS (administrateur) ================= */
case 'GET notifications': {
    exiger(moi(), 'comptes');
    $nl = (int)db()->query('SELECT COUNT(*) FROM notifications WHERE lu = 0')->fetchColumn();
    $rows = db()->query('SELECT n.id, n.type, n.nom, n.message, n.fiche, n.nombre, n.cree_le, n.maj_le, n.lu, r.code AS role
                         FROM notifications n LEFT JOIN utilisateurs u ON u.id = n.utilisateur_id LEFT JOIN roles r ON r.id = u.role_id
                         ORDER BY n.maj_le DESC, n.id DESC LIMIT 40')->fetchAll();
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['nombre'] = (int)$r['nombre']; $r['lu'] = (int)$r['lu']; }
    unset($r);
    out(['ok' => true, 'non_lues' => $nl, 'liste' => $rows]);
}
case 'POST notifications_lues': {
    exiger(moi(), 'comptes');
    $b = body();
    if (!empty($b['tout'])) db()->exec('UPDATE notifications SET lu = 1 WHERE lu = 0');
    else {
        $ids = array_values(array_filter(array_map('intval', is_array($b['ids'] ?? null) ? $b['ids'] : [])));
        if ($ids) db()->prepare('UPDATE notifications SET lu = 1 WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
    }
    out(['ok' => true]);
}

/* ================= COMPTES (administrateur) ================= */
case 'GET users': {
    exiger(moi(), 'comptes');
    migrer_v76(); valider_auto_echus();
    $rows = db()->query('SELECT u.id, u.nom_utilisateur AS u, u.nom_complet AS nom, r.code AS role, u.actif, u.en_attente, u.cree_le,
                                u.derniere_connexion, (SELECT COUNT(*) FROM fiches f WHERE f.utilisateur_id = u.id) AS nb_fiches
                         FROM utilisateurs u JOIN roles r ON r.id = u.role_id ORDER BY r.id, u.nom_complet')->fetchAll();
    $el = en_ligne();
    $ec = [];
    try { foreach (db()->query('SELECT utilisateur_id, code_ecole FROM directeur_ecoles ORDER BY code_ecole') as $x) $ec[(int)$x['utilisateur_id']][] = $x['code_ecole']; } catch (PDOException $e) { }
    foreach ($rows as &$r) {
        $r['ecoles'] = $ec[(int)$r['id']] ?? [];
        $p = $el[(int)$r['id']] ?? null;
        $r['en_ligne'] = $p && $p['actif'] && (int)$r['actif'] ? 1 : 0;
        $r['vu'] = $p['vu'] ?? null;
        $r['auto_le'] = (int)$r['en_attente'] ? date_validation_auto((string)$r['cree_le']) : null;
        $r['actif'] = (int)$r['actif']; $r['en_attente'] = (int)$r['en_attente']; $r['nb_fiches'] = (int)$r['nb_fiches']; unset($r['id'], $r['cree_le']);
    }
    out(['ok' => true, 'users' => $rows]);
}
case 'POST position': {     // position GPS partagée volontairement par l'utilisateur (ou arrêt du partage)
    $moi = moi();
    $b = body();
    table_positions();
    if (!empty($b['stop'])) { db()->prepare('DELETE FROM positions WHERE utilisateur_id = ?')->execute([$moi['uid']]); out(['ok' => true]); }
    $lat = (float)($b['lat'] ?? 0); $lon = (float)($b['lon'] ?? 0); $acc = max(0, min(100000, (int)($b['acc'] ?? 0)));
    if ($lat < 17.5 || $lat > 20.5 || $lon < -75 || $lon > -71) fail("Position en dehors d'Haïti : elle n'a pas été enregistrée.");
    db()->prepare('INSERT INTO positions (utilisateur_id, latitude, longitude, precision_m, maj_le) VALUES (?,?,?,?,NOW())
                   ON DUPLICATE KEY UPDATE latitude=VALUES(latitude), longitude=VALUES(longitude), precision_m=VALUES(precision_m), maj_le=NOW()')
        ->execute([$moi['uid'], round($lat, 6), round($lon, 6), $acc]);
    $_SESSION['position_ok'] = 1;      // position partagée pour cette connexion : plus de contrôle jusqu'à la déconnexion
    out(['ok' => true]);
}
case 'GET carte_comptes': {  // où travaillent les comptes : GPS partagé, sinon fiche en cours, sinon école du directeur
    global $CFG;
    $moi = moi();
    exiger($moi, 'comptes');
    table_positions(); migrer_directeur();
    $U = db()->query("SELECT u.id, u.nom_utilisateur AS u, u.nom_complet AS nom, r.code AS role, r.libelle AS role_lib, u.actif
                      FROM utilisateurs u JOIN roles r ON r.id = u.role_id WHERE u.actif = 1")->fetchAll();
    $el = en_ligne();
    $pos = [];
    foreach (db()->query('SELECT utilisateur_id, latitude, longitude, precision_m, maj_le FROM positions WHERE maj_le >= NOW() - INTERVAL 30 MINUTE') as $r) $pos[(int)$r['utilisateur_id']] = $r;
    $fic = [];               // dernière fiche touchée par chaque compte (créée ou modifiée)
    foreach (db()->query('SELECT utilisateur_id, modifie_par, numero, grille, departement, commune, nom_etablissement, code_ecole, modifie_le FROM fiches ORDER BY modifie_le DESC') as $f) {
        foreach (array_unique([(int)$f['modifie_par'], (int)$f['utilisateur_id']]) as $id) if ($id && !isset($fic[$id])) $fic[$id] = $f;
    }
    $eco = [];               // école du directeur → département et commune (d'après les fiches de cette école)
    foreach (db()->query('SELECT de.utilisateur_id, de.code_ecole, f.departement, f.commune, f.nom_etablissement
                          FROM directeur_ecoles de LEFT JOIN fiches f ON f.code_ecole = de.code_ecole
                          ORDER BY f.modifie_le DESC') as $r) if (!isset($eco[(int)$r['utilisateur_id']]) || (!$eco[(int)$r['utilisateur_id']]['departement'] && $r['departement'])) $eco[(int)$r['utilisateur_id']] = $r;
    $out = [];
    foreach ($U as $u) {
        $id = (int)$u['id']; $p = $el[$id] ?? null;
        $r = ['u' => $u['u'], 'nom' => $u['nom'], 'role' => $u['role'], 'role_lib' => $u['role_lib'],
              'en_ligne' => $p && $p['actif'] ? 1 : 0, 'activite' => $p ? ts($p['vu']) : 0,
              'src' => '', 'dep' => '', 'commune' => '', 'fiche' => '', 'lat' => null, 'lon' => null, 'precision' => null];
        if (isset($fic[$id])) { $f = $fic[$id]; $r['fiche'] = trim($f['numero'] . ' · ' . ($f['nom_etablissement'] ?: $f['code_ecole'] ?: ''), ' ·'); }
        if (isset($pos[$id])) { $q = $pos[$id]; $r['src'] = 'gps'; $r['lat'] = (float)$q['latitude']; $r['lon'] = (float)$q['longitude']; $r['precision'] = (int)$q['precision_m'];
            if (isset($fic[$id])) { $r['dep'] = (string)$fic[$id]['departement']; $r['commune'] = (string)$fic[$id]['commune']; } }
        elseif ($u['role'] === 'directeur' && isset($eco[$id]) && $eco[$id]['departement']) { $e = $eco[$id]; $r['src'] = 'ecole'; $r['dep'] = $e['departement']; $r['commune'] = (string)$e['commune'];
            $r['fiche'] = trim($e['code_ecole'] . ' · ' . ($e['nom_etablissement'] ?: ''), ' ·'); }
        elseif (isset($fic[$id]) && $fic[$id]['departement']) { $r['src'] = 'fiche'; $r['dep'] = $fic[$id]['departement']; $r['commune'] = (string)$fic[$id]['commune']; }
        $out[] = $r;
    }
    header('Cache-Control: no-store');
    out(['ok' => true, 'comptes' => $out, 'en_ligne_minutes' => EN_LIGNE_MINUTES, 'google_cle' => (string)($CFG['google_maps_cle'] ?? ''), 'genere' => ts(date('Y-m-d H:i:s'))]);
}
/* ================= CODES D'ACTIVATION DES ÉCOLES (administrateur) ================= */
case 'GET activation_liste': {
    exiger(moi(), 'comptes'); migrer_v78();
    $ecoles = [];
    foreach (db()->query("SELECT code_ecole, nom_etablissement, commune, departement, grille, donnees, modifie_le FROM fiches
                          WHERE code_ecole IS NOT NULL AND code_ecole <> '' ORDER BY modifie_le DESC") as $f) {
        $n = code_norm((string)$f['code_ecole']);
        if (!isset($ecoles[$n])) $ecoles[$n] = ['code' => $f['code_ecole'], 'nom' => '', 'commune' => '', 'departement' => '', 'tel_fiche' => ''];
        $e = &$ecoles[$n];
        foreach (['nom' => 'nom_etablissement', 'commune' => 'commune', 'departement' => 'departement'] as $k => $c) if ($e[$k] === '' && $f[$c]) $e[$k] = $f[$c];
        if ($e['tel_fiche'] === '') { $d = json_decode((string)$f['donnees'], true); if (is_array($d) && !empty($d['dir_tel'])) $e['tel_fiche'] = (string)$d['dir_tel']; }
        unset($e);
    }
    $act = []; foreach (db()->query('SELECT * FROM ecoles_activation') as $a) $act[$a['code_norm']] = $a;
    $dir = [];
    foreach (db()->query("SELECT LOWER(REPLACE(d.code_ecole, ' ', '')) AS n, u.nom_complet, u.en_attente FROM directeur_ecoles d JOIN utilisateurs u ON u.id = d.utilisateur_id") as $x)
        $dir[$x['n']] = ['nom' => $x['nom_complet'], 'en_attente' => (int)$x['en_attente']];
    $out = [];
    foreach ($ecoles as $n => $e) {
        $a = $act[$n] ?? [];
        $out[] = $e + ['secret' => $a['code_secret'] ?? null, 'secret_cree' => !empty($a['secret_cree_le']) ? ts($a['secret_cree_le']) : null,
            'secret_utilise' => !empty($a['secret_utilise_le']) ? ts($a['secret_utilise_le']) : null,
            'tel' => (string)($a['tel_verif'] ?? ''), 'email' => (string)($a['email_verif'] ?? ''), 'directeur' => $dir[$n] ?? null];
    }
    usort($out, function ($x, $y) { return strcmp((string)$x['departement'], (string)$y['departement']) ?: strcmp((string)$x['commune'], (string)$y['commune']) ?: strcmp((string)$x['nom'], (string)$y['nom']); });
    header('Cache-Control: no-store');
    out(['ok' => true, 'ecoles' => $out, 'sms' => canal_actif('sms') ? ($CFG['sms']['fournisseur'] ?? '') : '', 'email' => canal_actif('email') ? ($CFG['email']['mode'] ?? '') : '',
         'auto_heures' => heures_validation_auto()]);
}
case 'POST activation_generer': {   // {codes:[...]} ou {tous:1} ; regenerer:1 remplace un code existant (l'ancien ne marche plus)
    $moi = moi(); exiger($moi, 'comptes'); migrer_v78();
    $b = body(); $codes = [];
    if (!empty($b['tous'])) { foreach (db()->query("SELECT DISTINCT code_ecole FROM fiches WHERE code_ecole IS NOT NULL AND code_ecole <> ''") as $x) $codes[code_norm($x['code_ecole'])] = $x['code_ecole']; }
    else foreach ((array)($b['codes'] ?? []) as $c) { $c = trim((string)$c); if ($c !== '' && ($e = ecole_par_code(code_norm($c)))) $codes[code_norm($c)] = $e['code_ecole']; }
    if (!$codes) fail('Aucune école choisie.');
    $n = 0;
    foreach ($codes as $norm => $code) {
        $a = activation_ligne($norm, $code);
        if ($a['code_secret'] && empty($b['regenerer'])) continue;
        if (directeur_existe($norm) && empty($b['regenerer'])) continue;      // l'école a déjà son compte directeur
        db()->prepare('UPDATE ecoles_activation SET code_secret = ?, secret_cree_le = NOW(), secret_utilise_le = NULL, secret_utilise_par = NULL, maj_le = NOW() WHERE code_norm = ?')
            ->execute([nouveau_code_secret(), $norm]);
        $n++;
    }
    journal((int)$moi['uid'], $moi['nom_utilisateur'], true, "codes d'activation générés : $n");
    out(['ok' => true, 'generes' => $n]);
}
case 'POST activation_contact': {   // contact de vérification (SMS / e-mail) d'une école, saisi par l'administrateur
    exiger(moi(), 'comptes'); migrer_v78();
    $b = body(); $code = trim((string)($b['code'] ?? '')); $e = ecole_par_code(code_norm($code));
    if (!$e) fail('École introuvable.', 404);
    $tel = trim((string)($b['tel'] ?? '')); $mail = trim((string)($b['email'] ?? ''));
    if ($tel !== '' && tel_norm($tel) === '') fail('Téléphone : 8 chiffres pour un numéro haïtien (ex. 3712 3456), ou le numéro complet avec + et l\'indicatif.');
    if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) fail('Adresse e-mail invalide.');
    activation_ligne(code_norm($code), (string)$e['code_ecole']);
    db()->prepare('UPDATE ecoles_activation SET tel_verif = ?, email_verif = ?, maj_le = NOW() WHERE code_norm = ?')
        ->execute([$tel !== '' ? tel_norm($tel) : null, $mail !== '' ? $mail : null, code_norm($code)]);
    out(['ok' => true, 'tel' => $tel !== '' ? tel_norm($tel) : '', 'email' => $mail]);
}
case 'POST activation_essai': {     // l'administrateur vérifie que l'envoi SMS / e-mail fonctionne
    $moi = moi(); exiger($moi, 'comptes');
    $b = body(); $canal = (string)($b['canal'] ?? ''); $dest = trim((string)($b['dest'] ?? ''));
    try {
        if ($canal === 'sms') { if (!canal_actif('sms')) fail("L'envoi de SMS n'est pas configuré dans api/config.php."); $t = tel_norm($dest); if ($t === '') fail('Numéro de téléphone invalide.');
            envoyer_sms($t, 'Plateforme DGS / DEF : message d\'essai. L\'envoi de SMS fonctionne.'); }
        elseif ($canal === 'email') { if (!canal_actif('email')) fail("L'envoi d'e-mails n'est pas configuré dans api/config.php."); if (!filter_var($dest, FILTER_VALIDATE_EMAIL)) fail('Adresse e-mail invalide.');
            envoyer_email($dest, 'Essai - Plateforme DGS / DEF', "Message d'essai : l'envoi d'e-mails de la plateforme fonctionne."); }
        else fail('Choisissez SMS ou e-mail.');
    } catch (RuntimeException $x) { fail('Échec : ' . $x->getMessage(), 502); }
    out(['ok' => true, 'journal' => ($canal === 'sms' ? ($CFG['sms']['fournisseur'] ?? '') : ($CFG['email']['mode'] ?? '')) === 'journal']);
}
case 'POST user_valider': {   // administrateur : valider ou refuser un compte directeur inscrit lui-même
    $moi = moi(); exiger($moi, 'comptes'); migrer_v76();
    $b = body();
    $nom_u = strtolower(trim((string)($b['u'] ?? '')));
    $st = db()->prepare('SELECT id, nom_complet, en_attente FROM utilisateurs WHERE nom_utilisateur = ?'); $st->execute([$nom_u]);
    $c = $st->fetch();
    if (!$c) fail('Compte introuvable.', 404);
    if (!(int)$c['en_attente']) fail("Ce compte n'est pas en attente de validation.", 409);
    if (($b['decision'] ?? '') === 'valider') {
        db()->prepare('UPDATE utilisateurs SET en_attente = 0 WHERE id = ?')->execute([(int)$c['id']]);
        journal((int)$c['id'], $nom_u, true, mb_substr('compte validé par ' . $moi['nom_utilisateur'], 0, 60));
        out(['ok' => true, 'valide' => 1]);
    }
    if (($b['decision'] ?? '') === 'refuser') {
        journal(null, $nom_u, false, mb_substr('inscription refusée par ' . $moi['nom_utilisateur'], 0, 60));
        db()->prepare('DELETE FROM directeur_ecoles WHERE utilisateur_id = ?')->execute([(int)$c['id']]);
        db()->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([(int)$c['id']]);
        out(['ok' => true, 'refuse' => 1]);
    }
    fail('Décision inconnue.');
}
case 'POST mon_mdp': {        // chaque utilisateur change son propre mot de passe (obligatoire après un mot de passe de départ)
    $moi = moi(); migrer_v76();
    $b = body();
    $ancien = (string)($b['ancien'] ?? ''); $nouv = (string)($b['nouveau'] ?? '');
    $st = db()->prepare('SELECT mot_de_passe_hash FROM utilisateurs WHERE id = ?'); $st->execute([(int)$moi['uid']]);
    if (!password_verify($ancien, (string)$st->fetchColumn())) { journal((int)$moi['uid'], $moi['nom_utilisateur'], false, 'changement de mot de passe : ancien incorrect'); fail('Mot de passe actuel incorrect.', 403); }
    if ($e = mdp_faible($nouv, ($moi['role'] ?? '') === 'admin' ? 12 : 8)) fail($e);
    if ($nouv === $ancien) fail("Le nouveau mot de passe doit être différent de l'ancien.");
    if (mdp_par_defaut($nouv) || stripos($nouv, $moi['nom_utilisateur']) !== false) fail('Ce mot de passe est trop facile à deviner : choisissez-en un autre.');
    db()->prepare('UPDATE utilisateurs SET mot_de_passe_hash = ?, doit_changer_mdp = 0 WHERE id = ?')->execute([password_hash($nouv, PASSWORD_DEFAULT), (int)$moi['uid']]);
    unset($_SESSION['mdp_a_changer']);
    journal((int)$moi['uid'], $moi['nom_utilisateur'], true, 'mot de passe changé');
    out(['ok' => true]);
}
case 'POST user_save': {
    $moi = moi();
    exiger($moi, 'comptes');
    $b = body();
    $nom_u = strtolower(trim((string)($b['u'] ?? '')));
    $nom   = trim((string)($b['nom'] ?? ''));
    $role  = (string)($b['role'] ?? 'evaluateur');
    $mdp   = (string)($b['p'] ?? '');
    $edit  = !empty($b['edit']);
    // modification : « ancien » = nom d'utilisateur actuel du compte ; « u » peut être un nouveau nom (renommage par l'administrateur)
    $ancien = $edit ? strtolower(trim((string)($b['ancien'] ?? $nom_u))) : '';
    $actif = array_key_exists('actif', $b) ? (int)!empty($b['actif']) : 1;
    $ecoles = $b['ecoles'] ?? [];
    if (is_string($ecoles)) $ecoles = preg_split('/[,;\n]+/', $ecoles);
    $ecoles = array_values(array_unique(array_filter(array_map(function ($c) { return mb_substr(trim((string)$c), 0, 40); }, is_array($ecoles) ? $ecoles : []), 'strlen')));
    if ($role === 'directeur' && !$ecoles) fail("Indiquez le code de l'école du directeur.");
    if ($role === 'directeur' && count($ecoles) > 1) fail("Un directeur n'a qu'une seule école : indiquez un seul code école.");
    if ($role === 'directeur') {   // un seul compte directeur par école
        $st = db()->prepare("SELECT u.nom_complet FROM directeur_ecoles d JOIN utilisateurs u ON u.id = d.utilisateur_id
                             WHERE LOWER(REPLACE(d.code_ecole, ' ', '')) = ? AND u.nom_utilisateur <> ? LIMIT 1");
        $st->execute([code_norm($ecoles[0]), $edit ? $ancien : $nom_u]);
        if ($autre = $st->fetchColumn()) fail("L'école " . $ecoles[0] . " a déjà un compte directeur : " . $autre . '.', 409);
    }
    migrer_directeur();

    if (!preg_match('/^[a-z0-9._-]{3,30}$/', $nom_u)) fail("Nom d'utilisateur : 3 à 30 caractères (lettres minuscules, chiffres, point, tiret).");
    if ($nom === '' || mb_strlen($nom) > 100) fail('Saisissez le nom complet.');
    $st = db()->prepare('SELECT id FROM roles WHERE code = ?'); $st->execute([$role]);
    $role_id = $st->fetchColumn();
    if (!$role_id) fail('Rôle inconnu.');
    if ((!$edit || $mdp !== '') && ($e = mdp_faible($mdp, $role === 'admin' ? 12 : 8))) fail($e);

    $st = db()->prepare('SELECT u.id, r.code AS role FROM utilisateurs u JOIN roles r ON r.id=u.role_id WHERE nom_utilisateur = ?');
    $st->execute([$edit ? $ancien : $nom_u]);
    $ex = $st->fetch();
    if ($edit && $ex && $nom_u !== $ancien) {                    // renommage : le nouveau nom doit être libre
        $st = db()->prepare('SELECT COUNT(*) FROM utilisateurs WHERE nom_utilisateur = ? AND id <> ?');
        $st->execute([$nom_u, $ex['id']]);
        if ((int)$st->fetchColumn()) fail("Le nom d'utilisateur « $nom_u » est déjà pris par un autre compte. Choisissez-en un autre.", 409);
    }
    $admins_actifs = (int)db()->query("SELECT COUNT(*) FROM utilisateurs u JOIN roles r ON r.id=u.role_id WHERE r.code='admin' AND u.actif=1")->fetchColumn();
    // Un seul administrateur dans la base : on refuse d'en créer un deuxième (ou de nommer un évaluateur administrateur)
    if ($role === 'admin') {
        $st = db()->prepare("SELECT u.nom_complet FROM utilisateurs u JOIN roles r ON r.id=u.role_id WHERE r.code='admin' AND u.id <> ? LIMIT 1");
        $st->execute([$ex ? (int)$ex['id'] : 0]);
        $autre = $st->fetchColumn();
        if ($autre !== false) fail("Un seul administrateur est autorisé : « $autre » est déjà administrateur. Choisissez un autre rôle (Évaluateur, Directeur, DGS ou Pédagogue).", 409);
    }

    if ($edit) {
        if (!$ex) fail('Compte introuvable.', 404);
        if ((int)$ex['id'] === (int)$moi['uid'] && ($role !== 'admin' || !$actif)) fail('Vous ne pouvez pas retirer votre propre rôle d\'administrateur ni désactiver votre compte.');
        if ($ex['role'] === 'admin' && ($role !== 'admin' || !$actif) && $admins_actifs <= 1) fail('Il doit rester au moins un administrateur actif.');
        $soi = (int)$ex['id'] === (int)$moi['uid'];
        $sql = 'UPDATE utilisateurs SET nom_utilisateur=?, nom_complet=?, role_id=?, actif=?' . ($mdp !== '' ? ', mot_de_passe_hash=?, doit_changer_mdp=' . ($soi ? '0' : '1') : '') . ' WHERE id=?';
        $p = [$nom_u, $nom, $role_id, $actif];
        if ($mdp !== '') $p[] = password_hash($mdp, PASSWORD_DEFAULT);
        $p[] = $ex['id'];
        db()->prepare($sql)->execute($p);
        if ($nom_u !== $ancien) journal((int)$ex['id'], $nom_u, true, mb_substr("nom changé, ancien : $ancien", 0, 60));   // trace dans l'historique des connexions
    } else {
        if ($ex) fail("Ce nom d'utilisateur existe déjà.", 409);
        db()->prepare('INSERT INTO utilisateurs (nom_utilisateur, nom_complet, mot_de_passe_hash, role_id, actif, doit_changer_mdp) VALUES (?,?,?,?,?,1)')
            ->execute([$nom_u, $nom, password_hash($mdp, PASSWORD_DEFAULT), $role_id, $actif]);
    }
    // écoles du directeur (vidées pour les autres rôles)
    $st = db()->prepare('SELECT id FROM utilisateurs WHERE nom_utilisateur = ?'); $st->execute([$nom_u]); $uid = (int)$st->fetchColumn();
    db()->prepare('DELETE FROM directeur_ecoles WHERE utilisateur_id = ?')->execute([$uid]);
    if ($role === 'directeur') { $ins = db()->prepare('INSERT IGNORE INTO directeur_ecoles (utilisateur_id, code_ecole) VALUES (?, ?)'); foreach ($ecoles as $c) $ins->execute([$uid, $c]); }
    out(['ok' => true]);
}
case 'POST user_actif': {
    $moi = moi();
    exiger($moi, 'comptes');
    $b = body();
    $nom_u = strtolower(trim((string)($b['u'] ?? '')));
    $actif = !empty($b['actif']) ? 1 : 0;
    $st = db()->prepare('SELECT u.id, u.nom_complet, r.code AS role FROM utilisateurs u JOIN roles r ON r.id=u.role_id WHERE nom_utilisateur = ?');
    $st->execute([$nom_u]);
    $ex = $st->fetch();
    if (!$ex) fail('Compte introuvable.', 404);
    if ((int)$ex['id'] === (int)$moi['uid']) fail('Vous ne pouvez pas désactiver le compte avec lequel vous êtes connecté.');
    if (!$actif && $ex['role'] === 'admin'
        && (int)db()->query("SELECT COUNT(*) FROM utilisateurs u JOIN roles r ON r.id=u.role_id WHERE r.code='admin' AND u.actif=1")->fetchColumn() <= 1)
        fail('Il doit rester au moins un administrateur actif.');
    db()->prepare('UPDATE utilisateurs SET actif = ? WHERE id = ?')->execute([$actif, $ex['id']]);
    // trace dans le journal des connexions
    journal((int)$ex['id'], $nom_u, true, ($actif ? 'compte activé' : 'compte désactivé') . ' par ' . $moi['nom_utilisateur']);
    out(['ok' => true, 'actif' => $actif]);
}
case 'POST user_delete': {
    $moi = moi();
    exiger($moi, 'comptes');
    $nom_u = strtolower(trim((string)(body()['u'] ?? '')));
    $st = db()->prepare('SELECT u.id, r.code AS role, (SELECT COUNT(*) FROM fiches f WHERE f.utilisateur_id=u.id) AS nb
                         FROM utilisateurs u JOIN roles r ON r.id=u.role_id WHERE nom_utilisateur = ?');
    $st->execute([$nom_u]);
    $ex = $st->fetch();
    if (!$ex) fail('Compte introuvable.', 404);
    if ((int)$ex['id'] === (int)$moi['uid']) fail('Vous ne pouvez pas supprimer le compte avec lequel vous êtes connecté.');
    if ($ex['role'] === 'admin' && (int)db()->query("SELECT COUNT(*) FROM utilisateurs u JOIN roles r ON r.id=u.role_id WHERE r.code='admin'")->fetchColumn() <= 1)
        fail('Il doit rester au moins un administrateur.');
    if ((int)$ex['nb'] > 0) fail('Ce compte possède ' . $ex['nb'] . ' fiche(s) : il ne peut pas être supprimé. Désactivez-le plutôt (bouton « Modifier »).', 409);
    db()->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$ex['id']]);
    out(['ok' => true]);
}
case 'GET connexions': {
    exiger(moi(), 'comptes');
    $rows = db()->query('SELECT c.date_connexion, c.nom_saisi, u.nom_complet, c.reussie, c.motif, c.adresse_ip
                         FROM connexions c LEFT JOIN utilisateurs u ON u.id = c.utilisateur_id
                         ORDER BY c.id DESC LIMIT 100')->fetchAll();
    foreach ($rows as &$r) $r['reussie'] = (int)$r['reussie'];
    out(['ok' => true, 'connexions' => $rows]);
}

case 'GET stats_accueil': {      // statistiques publiques de la page d'accueil : totaux seulement (aucun nom, aucun code d'école)
    $q = db()->query("SELECT grille, statut, COALESCE(TRIM(departement),'') AS dep, COALESCE(TRIM(commune),'') AS com,
               COALESCE(NULLIF(TRIM(code_ecole),''), NULLIF(TRIM(nom_etablissement),''), CONCAT('#', id)) AS cle,
               JSON_UNQUOTE(JSON_EXTRACT(donnees, '$.secteur'))   AS secteur,
               JSON_UNQUOTE(JSON_EXTRACT(donnees, '$.milieu'))    AS milieu,
               JSON_UNQUOTE(JSON_EXTRACT(donnees, '$.type_etab')) AS type
        FROM fiches");
    $L = $q->fetchAll(PDO::FETCH_ASSOC);
    $net = function ($v) { $v = trim((string)$v); return ($v === '' || $v === 'null' || $v[0] === '[' || $v[0] === '{') ? '' : mb_substr($v, 0, 60); };
    $dgs = [];                                                   // la fiche DEF reprend secteur / milieu / catégorie de la fiche DGS de la même école
    foreach ($L as $r) if ($r['grille'] === 'DGS') $dgs[$r['cle']] = [$net($r['secteur']), $net($r['milieu']), $net($r['type'])];
    $g = []; $ec = [];
    $ajoute = function (array $x) use (&$g) { $k = implode('|', $x); $g[$k] = ($g[$k] ?? 0) + 1; };
    foreach ($L as $r) {
        $v = [$net($r['secteur']), $net($r['milieu']), $net($r['type'])];
        if (isset($dgs[$r['cle']])) foreach ($v as $i => $x) if ($x === '') $v[$i] = $dgs[$r['cle']][$i];
        $ajoute([$r['grille'], $r['dep'], $r['com'], $r['statut'], $v[0], $v[1], $v[2]]);
        $e = $ec[$r['cle']] ?? ['d' => '', 'c' => '', 'v' => ['', '', ''], 's' => []];   // une ligne par école (grilles DGS et DEF réunies)
        if ($e['d'] === '' || $r['grille'] === 'DGS') { $e['d'] = $r['dep']; $e['c'] = $r['com']; }
        foreach ($v as $i => $x) if ($e['v'][$i] === '') $e['v'][$i] = $x;
        $e['s'][$r['statut']] = 1; $ec[$r['cle']] = $e;
    }
    foreach ($ec as $e) { $st = array_keys($e['s']); sort($st); $ajoute(['ENS', $e['d'], $e['c'], implode(',', $st), $e['v'][0], $e['v'][1], $e['v'][2]]); }
    $lignes = [];
    foreach ($g as $k => $n) { $x = explode('|', $k); $lignes[] = ['g' => $x[0], 'd' => $x[1], 'c' => $x[2], 's' => $x[3], 'se' => $x[4], 'mi' => $x[5], 'ty' => $x[6], 'n' => $n]; }
    header('Cache-Control: no-store');
    out(['ok' => true, 'lignes' => $lignes, 'genere' => date('Y-m-d H:i')]);
}
case 'GET ecoles_departements': {  // nombre d'écoles inscrites par département (administrateur)
    $u = moi();
    exiger($u, 'comptes');
    $st = db()->prepare("SELECT departement,
               COUNT(DISTINCT COALESCE(NULLIF(TRIM(code_ecole),''), NULLIF(TRIM(nom_etablissement),''), numero)) AS ecoles,
               COUNT(*) AS fiches,
               SUM(statut = 'Terminée') AS terminees,
               SUM(utilisateur_id = ?) AS miennes
        FROM fiches WHERE grille = 'DGS' GROUP BY departement");
    $st->execute([(int)$u['uid']]);
    $r = [];
    foreach ($st as $x) $r[] = ['departement' => (string)$x['departement'], 'ecoles' => (int)$x['ecoles'], 'fiches' => (int)$x['fiches'],
                                'terminees' => (int)$x['terminees'], 'miennes' => (int)$x['miennes']];
    out(['ok' => true, 'departements' => $r]);
}

/* Suppression d'événements de l'historique (administrateur). La suppression elle-même reste tracée dans le journal. */
case 'POST hist_supprimer': {
    $moi = moi(); exiger($moi, 'comptes');
    if (($moi['role'] ?? '') !== 'admin') fail("Seul l'administrateur peut supprimer l'historique.", 403);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)(body()['ids'] ?? [])), function ($x) { return $x > 0; })));
    if (!$ids) fail('Aucun événement choisi.');
    if (count($ids) > 5000) fail('Trop d\'événements à la fois (5 000 au plus).');
    $n = 0;
    foreach (array_chunk($ids, 500) as $lot) {
        $st = db()->prepare('DELETE FROM connexions WHERE id IN (' . implode(',', array_fill(0, count($lot), '?')) . ')');
        $st->execute($lot); $n += $st->rowCount();
    }
    journal((int)$moi['uid'], $moi['nom_utilisateur'], true, "historique : $n événement(s) supprimé(s)");
    out(['ok' => true, 'supprimes' => $n]);
}
case 'GET historique': {          // tableau de bord des connexions (administrateur)
    exiger(moi(), 'comptes');
    $type = "CASE WHEN c.reussie = 0 THEN 'echec'
                  WHEN c.motif IS NULL OR c.motif = '' THEN 'connexion'
                  WHEN c.motif LIKE 'déconnexion%' OR c.motif LIKE 'deconnexion%' THEN 'deconnexion'
                  ELSE 'action' END";
    $s = db()->query("SELECT
            SUM(c.reussie = 1 AND (c.motif IS NULL OR c.motif = ''))                                   AS connexions,
            SUM(c.reussie = 0)                                                                         AS echecs,
            SUM(c.reussie = 1 AND (c.motif IS NULL OR c.motif = '') AND DATE(c.date_connexion) = CURDATE()) AS aujourdhui,
            SUM(c.reussie = 0 AND DATE(c.date_connexion) = CURDATE())                                  AS echecs_aujourdhui,
            COUNT(DISTINCT CASE WHEN c.reussie = 1 AND c.date_connexion >= NOW() - INTERVAL 7 DAY THEN c.utilisateur_id END) AS actifs_7j,
            MIN(c.date_connexion) AS depuis
        FROM connexions c")->fetch();
    foreach (['connexions', 'echecs', 'aujourdhui', 'echecs_aujourdhui', 'actifs_7j'] as $k) $s[$k] = (int)$s[$k];
    $s['comptes'] = (int)db()->query('SELECT COUNT(*) FROM utilisateurs')->fetchColumn();
    $s['comptes_actifs'] = (int)db()->query('SELECT COUNT(*) FROM utilisateurs WHERE actif = 1')->fetchColumn();

    $jours = db()->query("SELECT DATE(c.date_connexion) AS jour,
                                 SUM(c.reussie = 1 AND (c.motif IS NULL OR c.motif = '')) AS connexions,
                                 SUM(c.reussie = 0) AS echecs
                          FROM connexions c
                          WHERE c.date_connexion >= CURDATE() - INTERVAL 13 DAY
                          GROUP BY DATE(c.date_connexion)")->fetchAll();
    $par = [];
    foreach ($jours as $j) $par[$j['jour']] = ['connexions' => (int)$j['connexions'], 'echecs' => (int)$j['echecs']];
    $j14 = [];
    for ($i = 13; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i day"));
        $j14[] = ['jour' => $d] + ($par[$d] ?? ['connexions' => 0, 'echecs' => 0]);
    }

    $users = db()->query("SELECT u.id, u.nom_complet, u.nom_utilisateur AS u, r.code AS role, u.actif,
                                 SUM(c.reussie = 1 AND (c.motif IS NULL OR c.motif = '')) AS connexions,
                                 SUM(c.reussie = 0) AS echecs,
                                 MAX(CASE WHEN c.reussie = 1 AND (c.motif IS NULL OR c.motif = '') THEN c.date_connexion END) AS derniere
                          FROM utilisateurs u JOIN roles r ON r.id = u.role_id
                          LEFT JOIN connexions c ON c.utilisateur_id = u.id
                          GROUP BY u.id, u.nom_complet, u.nom_utilisateur, r.code, u.actif
                          ORDER BY MAX(CASE WHEN c.reussie = 1 AND (c.motif IS NULL OR c.motif = '') THEN c.date_connexion END) IS NULL,
                                   MAX(CASE WHEN c.reussie = 1 AND (c.motif IS NULL OR c.motif = '') THEN c.date_connexion END) DESC")->fetchAll();
    $el = en_ligne();
    foreach ($users as &$u) { $p = $el[(int)$u['id']] ?? null; $u['en_ligne'] = $p && $p['actif'] && (int)$u['actif'] ? 1 : 0; unset($u['id']);
        $u['actif'] = (int)$u['actif']; $u['connexions'] = (int)$u['connexions']; $u['echecs'] = (int)$u['echecs']; }
    $s['en_ligne'] = count(array_filter($users, function ($u) { return $u['en_ligne']; }));
    unset($u);

    $log = db()->query("SELECT c.id, c.date_connexion, c.nom_saisi, u.nom_complet, c.reussie, c.motif, c.adresse_ip, c.navigateur, $type AS type
                        FROM connexions c LEFT JOIN utilisateurs u ON u.id = c.utilisateur_id
                        ORDER BY c.id DESC LIMIT 2000")->fetchAll();
    foreach ($log as &$r) $r['reussie'] = (int)$r['reussie'];
    unset($r);
    out(['ok' => true, 'stats' => $s, 'jours' => $j14, 'utilisateurs' => $users, 'journal' => $log]);
}

default:
    fail('Action inconnue.', 404);
}
} catch (PDOException $e) {
    error_log('DGS API : ' . $e->getMessage());
    $m = $e->getMessage();
    if (strpos($m, '1644') !== false || strpos($m, '45000') !== false) {   // refus d'un déclencheur (trigger) MySQL
        $t = preg_replace('/^.*?1644\s*/', '', $m);
        reponse_erreur('Enregistrement refusé par la base : ' . $t, 422, $m);
    }
    elseif (strpos($m, '1146') !== false) reponse_erreur("Une table de la base est absente. Réimportez sql/dgs_evaluation.sql dans phpMyAdmin.", 500, $m);
    else reponse_erreur('Erreur de la base de données. Ouvrez http://localhost/dgs/diagnostic pour voir la cause.', 500, $m);
}

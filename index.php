<?php
/*
 * CopyShare — copier-coller partagé (texte, images, fichiers), en un seul fichier.
 * Déposer index.php, app.css, app.js, qrcode.js et fonts/ dans un dossier du site (PHP 8.0+, aucune base de données).
 * Au premier passage, un dossier data-xxxxxxxx (nom aléatoire, protégé) est créé à côté avec la base,
 * la clé de chiffrement et les fichiers chiffrés. Le dossier doit être accessible en écriture par PHP.
 */
declare(strict_types=1);

// ------------------------------------------------------------------ réglages
const MAX_TEXT    = 1 * 1024 * 1024;          // texte
const MAX_IMAGE   = 10 * 1024 * 1024;         // image
const MAX_UPLOAD  = 100 * 1024 * 1024;        // total d'un envoi de fichiers
const MAX_FILES   = 20;
const QUOTA       = 5 * 1024 * 1024 * 1024;   // espace disque total
const STRIP_EXIF  = true;                     // ré-encode les images (GD) pour retirer EXIF/GPS
const PURGE_PROBA = 0.02;                     // purge des expirés à 2 % des requêtes
const RATE_CREATE = [30, 3600];               // 30 partages / heure / IP
const RATE_PWD    = [10, 900];                // 10 mauvais mots de passe / 15 min / IP
const VERSION     = '1.1';
const DEBUG       = false;                    // true : affiche le détail des erreurs (à remettre à false ensuite)

const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const TTL = ['1h' => 3600, '24h' => 86400, '7d' => 604800, '30d' => 2592000, 'never' => null];
const CHUNK = 1048576;

final class UserError extends RuntimeException {}

// ------------------------------------------------------------------ démarrage
$https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
ini_set('session.use_strict_mode', '1');
session_name('cs_sess');
session_set_cookie_params(['path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

// Vérifications d'installation : message clair plutôt qu'une erreur 500 muette.
$problems = [];
if (PHP_VERSION_ID < 80000) $problems[] = 'PHP 8.0 minimum requis (version actuelle : ' . PHP_VERSION . ').';
foreach (['openssl' => 'OpenSSL', 'mbstring' => 'mbstring', 'fileinfo' => 'fileinfo'] as $ext => $label) {
    if (!extension_loaded($ext)) $problems[] = "Extension PHP manquante : $label. Active-la dans le panneau de ton hébergeur.";
}
if (extension_loaded('openssl') && !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) $problems[] = 'OpenSSL ne propose pas AES-256-GCM.';
if (!(glob(__DIR__ . '/data-*', GLOB_ONLYDIR) ?: []) && !is_writable(__DIR__)) {
    $problems[] = 'PHP ne peut pas écrire dans le dossier ' . basename(__DIR__) . '/ : donne-lui les droits d’écriture (chmod 755 ou 775 via ton client FTP).';
}
if (!$problems) {
    try {
        data_dir();
        key32();
    } catch (Throwable $e) {
        $problems[] = 'Initialisation impossible : ' . $e->getMessage();
    }
}
if ($problems) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><meta charset="utf-8"><title>CopyShare – installation</title><h1>CopyShare : problème d’installation</h1><ul>';
    foreach ($problems as $p) echo '<li>' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</li>';
    echo '</ul>';
    exit;
}

try {
    if (mt_rand() / mt_getrandmax() < PURGE_PROBA) purge();
    route();
} catch (Throwable $e) {
    error_log('[CopyShare] ' . $e);
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); }
    echo DEBUG ? 'Erreur : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
        : 'Erreur interne du serveur. Mets DEBUG à true en haut de index.php pour voir le détail.';
}

function route(): void
{
    $id = is_string($_GET['s'] ?? null) && preg_match('/^[0-9A-Za-z]{8}$/', $_GET['s']) ? $_GET['s'] : null;
    $a = $_GET['a'] ?? '';
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    match (true) {
        $id !== null && isset($_GET['f']) => send_one($id, (int)$_GET['f'], isset($_GET['inline'])),
        $id !== null && isset($_GET['zip']) => send_zip_route($id),
        $id !== null && isset($_GET['raw']) => raw($id),
        $id !== null && $post => unlock($id),
        $id !== null => show($id),
        isset($_GET['s']) => not_found(),
        $a === 'share' && $post => create(),
        $a === 'delete' && $post => delete_route(),
        $a === 'history' => history(),
        $a === 'settings' => settings(),
        default => home(),
    };
}

// ------------------------------------------------------------------ stockage
function data_dir(): string
{
    static $d = null;
    if ($d !== null) return $d;
    $d = (glob(__DIR__ . '/data-*', GLOB_ONLYDIR) ?: [])[0] ?? __DIR__ . '/data-' . bin2hex(random_bytes(12));
    foreach ([$d, "$d/files", "$d/shares", "$d/hits", "$d/tmp"] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Impossible de créer $dir : le dossier de CopyShare doit être accessible en écriture.");
        }
    }
    if (!is_file("$d/.htaccess")) {
        file_put_contents("$d/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        file_put_contents("$d/index.html", '');
    }
    return $d;
}



/** Clé AES-256 générée au premier lancement, dans un .php (rien n'est affiché s'il est appelé par le web). */
function key32(): string
{
    static $k = null;
    if ($k !== null) return $k;
    $f = data_dir() . '/key.php';
    if (!is_file($f)) {
        $h = @fopen($f, 'x');  // 'x' : jamais d'écrasement d'une clé existante
        if ($h) { fwrite($h, "<?php return '" . base64_encode(random_bytes(32)) . "';\n"); fclose($h); chmod($f, 0600); }
    }
    $k = base64_decode((string)(require $f), true);
    if ($k === false || strlen($k) !== 32) throw new RuntimeException('Clé de chiffrement invalide dans ' . $f);
    return $k;
}

// ------------------------------------------------------------------ chiffrement AES-256-GCM : nonce(12) | tag(16) | données
function enc(string $plain, string $aad): string
{
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', key32(), OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($ct === false) throw new RuntimeException('Échec du chiffrement');
    return $iv . $tag . $ct;
}

function dec(string $blob, string $aad): string
{
    $pt = strlen($blob) < 28 ? false : openssl_decrypt(substr($blob, 28), 'aes-256-gcm', key32(), OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16), $aad);
    if ($pt === false) throw new RuntimeException('Échec du déchiffrement');
    return $pt;
}

/** Fichiers : blocs de 1 Mio ; l'AAD porte le n° de bloc et « dernier bloc » (anti-réordonnancement et troncature). */
function store_file(string $src): array
{
    $storage = bin2hex(random_bytes(16));
    $dst = data_dir() . '/files/' . $storage;
    $in = fopen($src, 'rb');
    $out = fopen($dst, 'xb');
    $written = 0;
    try {
        $chunk = (string)stream_get_contents($in, CHUNK);
        for ($i = 0; ; $i++) {
            $next = (string)stream_get_contents($in, CHUNK);
            $last = $next === '' ? 1 : 0;
            $blob = enc($chunk, $storage . pack('NC', $i, $last));
            if (fwrite($out, pack('N', strlen($blob)) . $blob) !== 4 + strlen($blob)) throw new RuntimeException('Disque plein ?');
            $written += 4 + strlen($blob);
            if ($last) break;
            $chunk = $next;
        }
    } catch (Throwable $e) {
        fclose($out); @unlink($dst);
        throw $e;
    } finally {
        fclose($in);
        if (is_resource($out)) fclose($out);
    }
    chmod($dst, 0600);
    return ['storage' => $storage, 'stored_size' => $written];
}

function output_file(string $storage, $out): void
{
    if (!preg_match('/^[0-9a-f]{32}$/', $storage)) throw new InvalidArgumentException('stockage');
    $in = fopen(data_dir() . '/files/' . $storage, 'rb');
    if (!$in) throw new RuntimeException('Fichier chiffré introuvable');
    try {
        $head = fread($in, 4);
        for ($i = 0; ; $i++) {
            if (strlen((string)$head) !== 4) throw new RuntimeException('Fichier tronqué');
            $len = unpack('N', $head)[1];
            if ($len < 28 || $len > CHUNK + 28) throw new RuntimeException('Bloc invalide');
            $blob = (string)stream_get_contents($in, $len);
            $head = fread($in, 4);
            $last = ($head === '' || $head === false) ? 1 : 0;
            fwrite($out, dec($blob, $storage . pack('NC', $i, $last)));
            if ($last) return;
        }
    } finally {
        fclose($in);
    }
}

function read_file(string $storage): string
{
    $m = fopen('php://temp', 'w+b');
    output_file($storage, $m);
    rewind($m);
    return (string)stream_get_contents($m);
}

// ------------------------------------------------------------------ partages
/** Un partage = un fichier JSON (métadonnées + texte chiffré). Pas de base de données. */
function meta_path(string $id, string $suffix = ''): string
{
    if (!preg_match('/^[0-9A-Za-z]{8}$/', $id)) throw new InvalidArgumentException('id');
    return data_dir() . "/shares/$id.json$suffix";
}

function load_meta(string $id, string $suffix = ''): ?array
{
    $raw = @file_get_contents(meta_path($id, $suffix));
    $m = $raw === false ? null : json_decode($raw, true);
    return is_array($m) ? $m : null;
}

/** Écriture atomique : fichier temporaire puis rename. */
function save_meta(array $m): void
{
    $tmp = meta_path($m['id'], '.' . bin2hex(random_bytes(6)) . '.tmp');
    if (file_put_contents($tmp, json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) throw new RuntimeException('Écriture impossible (disque plein ?)');
    chmod($tmp, 0600);
    rename($tmp, meta_path($m['id']));
}

function new_id(): string
{
    $abc = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    do {
        $id = '';
        while (strlen($id) < 8) {
            foreach (str_split(random_bytes(16)) as $b) {
                if (ord($b) < 248 && strlen($id) < 8) $id .= $abc[ord($b) % 62];  // < 248 : pas de biais modulo
            }
        }
    } while (is_file(meta_path($id)));
    return $id;
}

function create_share(string $kind, string $title, ?string $text, array $files, array $o): string
{
    $id = new_id();
    if ($title === '') {
        $title = $kind === 'text'
            ? (mb_substr(trim((string)strtok(ltrim((string)$text), "\r\n")), 0, 60) ?: 'Texte')
            : $files[0]['name'] . (count($files) > 1 ? ' +' . (count($files) - 1) : '');
    }
    $stored = [];
    try {
        foreach ($files as $i => $f) {
            unset($f['path']);
            $stored[] = ['id' => $i + 1] + $f + store_file($files[$i]['path']);
        }
        save_meta([
            'id' => $id, 'kind' => $kind, 'title' => $title,
            'content' => $text === null ? null : base64_encode(enc($text, $id)),
            'text_length' => $text === null ? 0 : mb_strlen($text),
            'password_hash' => $o['password'] !== '' ? password_hash($o['password'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT) : null,
            'burn' => $o['burn'], 'owner' => $o['owner'], 'views' => 0,
            'created_at' => time(), 'expires_at' => $o['expires_at'], 'files' => $stored,
        ]);
    } catch (Throwable $e) {
        foreach ($stored as $f) @unlink(data_dir() . '/files/' . $f['storage']);
        throw $e;
    }
    return $id;
}

/** Partage lisible (ni expiré, ni consommé) ou null. */
function find(string $id): ?array
{
    $m = load_meta($id);
    return $m && ($m['expires_at'] === null || $m['expires_at'] > time()) ? $m : null;
}

function text_of(array $s): string
{
    return dec((string)base64_decode((string)$s['content']), $s['id']);
}

function files_of(string $id): array
{
    return load_meta($id)['files'] ?? [];
}

/** Supprime les fichiers chiffrés puis les métadonnées (y compris un partage déjà réservé). */
function delete_share(array $m): void
{
    foreach ($m['files'] as $f) @unlink(data_dir() . '/files/' . $f['storage']);
    @unlink(meta_path($m['id']));
    @unlink(meta_path($m['id'], '.burned'));
}

/** Tous les partages encore valides. */
function all_shares(): array
{
    $out = [];
    foreach (glob(data_dir() . '/shares/*.json') ?: [] as $p) {
        $m = find(basename($p, '.json'));
        if ($m) $out[] = $m;
    }
    return $out;
}

function purge(): void
{
    $d = data_dir();
    foreach (glob("$d/shares/*.json") ?: [] as $p) {
        $m = load_meta(basename($p, '.json'));
        if ($m && $m['expires_at'] !== null && $m['expires_at'] <= time()) delete_share($m);
    }
    // restes d'une lecture unique interrompue, temporaires, compteurs anti-abus
    foreach (glob("$d/shares/*.burned") ?: [] as $p) {
        if (filemtime($p) < time() - 3600 && ($m = json_decode((string)file_get_contents($p), true))) delete_share($m);
    }
    foreach ([...(glob("$d/shares/*.tmp") ?: []), ...(glob("$d/tmp/*") ?: [])] as $p) if (filemtime($p) < time() - 3600) @unlink($p);
    foreach (glob("$d/hits/*") ?: [] as $p) if (filemtime($p) < time() - 86400) @unlink($p);
}

function storage_used(): int
{
    $n = 0;
    foreach ([...(glob(data_dir() . '/files/*') ?: []), ...(glob(data_dir() . '/shares/*') ?: [])] as $p) $n += (int)@filesize($p);
    return $n;
}

// ------------------------------------------------------------------ sécurité
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function csrf_ok(): bool { return isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], post('csrf')); }
function post(string $k): string { return is_string($_POST[$k] ?? null) ? $_POST[$k] : ''; }

function rate_key(string $action): string { return $action . ':' . substr(hash('sha256', $_SERVER['REMOTE_ADDR'] ?? ''), 0, 32); }
/** Limitation de débit : un petit fichier d'horodatages par (action, IP hachée). */
function hits_path(string $key): string { return data_dir() . '/hits/' . hash('sha256', $key); }
function too_many(string $key, array $lim): bool
{
    $t = json_decode((string)@file_get_contents(hits_path($key)), true) ?: [];
    return count(array_filter($t, fn($x) => $x > time() - $lim[1])) >= $lim[0];
}

function hit(string $key): void
{
    $h = fopen(hits_path($key), 'c+');
    flock($h, LOCK_EX);
    $t = json_decode((string)stream_get_contents($h), true) ?: [];
    $t = array_values(array_filter($t, fn($x) => $x > time() - 86400));
    $t[] = time();
    ftruncate($h, 0); rewind($h); fwrite($h, json_encode($t));
    fclose($h);
}

/** Jeton de gestion (cookie) : seul le navigateur créateur peut supprimer son partage. */
function owner(bool $create): ?string
{
    global $https;
    $t = $_COOKIE['cs_manage'] ?? '';
    if (!is_string($t) || !preg_match('/^[0-9a-f]{64}$/', $t)) {
        if (!$create) return null;
        $t = bin2hex(random_bytes(32));
        setcookie('cs_manage', $t, ['expires' => time() + 400 * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE['cs_manage'] = $t;
    }
    return hash('sha256', $t);
}

function unlocked(array $s): bool { return $s['password_hash'] === null || ($_SESSION['unlocked'][$s['id']] ?? false) === true; }
function accessible(array $s): bool { return !$s['burn'] && unlocked($s); }

// ------------------------------------------------------------------ helpers d'affichage
function e(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function fmt_size(int|float $b): string
{
    $u = ['o', 'Ko', 'Mo', 'Go', 'To']; $i = 0;
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return str_replace('.', ',', (string)round($b, ($i === 0 || $b >= 100) ? 0 : 1)) . ' ' . $u[$i];
}

function fmt_date(int $ts): string
{
    if (date('Y-m-d', $ts) === date('Y-m-d')) return "Aujourd'hui";
    if (date('Y-m-d', $ts) === date('Y-m-d', time() - 86400)) return 'Hier';
    $m = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'][(int)date('n', $ts) - 1];
    return date('j', $ts) . ' ' . $m . (date('Y', $ts) === date('Y') ? '' : ' ' . date('Y', $ts));
}

function fmt_expiry(?int $at): string
{
    if ($at === null) return 'Jamais';
    $left = $at - time();
    return match (true) {
        $left <= 0 => 'Expiré',
        $left < 3600 => max(1, intdiv($left, 60)) . ' min',
        $left < 172800 => (int)ceil($left / 3600) . ' h',
        default => (int)ceil($left / 86400) . ' j',
    };
}

function badge(string $name): string
{
    $x = strtoupper(pathinfo($name, PATHINFO_EXTENSION));
    return $x !== '' && strlen($x) <= 4 ? $x : 'FIC';
}

function clean_filename(string $n): string
{
    if (!mb_check_encoding($n, 'UTF-8')) $n = mb_convert_encoding($n, 'UTF-8', 'ISO-8859-1');
    $n = str_replace('\\', '/', $n);
    $n = substr($n, (int)strrpos('/' . $n, '/'));
    $n = trim(preg_replace('/[\x00-\x1F\x7F"<>:|?*]+/u', '', $n) ?? '', " .\t");
    return mb_substr($n, 0, 180) ?: 'fichier';
}

function base_url(): string
{
    global $https;
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/';
}
function share_url(string $id): string { return base_url() . '?s=' . $id; }

function redirect(string $to): void { header('Location: ' . $to, true, 303); }

// ------------------------------------------------------------------ création
function create(): void
{
    $json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    try {
        if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) throw new UserError('Envoi trop volumineux pour le serveur (post_max_size de PHP).');
        if (!csrf_ok()) throw new UserError('Session expirée : recharge la page et réessaie.');
        if (too_many(rate_key('create'), RATE_CREATE)) throw new UserError('Trop de partages créés, réessaie plus tard.', 429);
        hit(rate_key('create'));
        $_SESSION['created'] = create_from_request();
        if ($json) { header('Content-Type: application/json'); echo json_encode(['redirect' => base_url()]); }
        else redirect(base_url());
    } catch (UserError $e) {
        http_response_code($e->getCode() ?: 422);
        if ($json) { header('Content-Type: application/json'); echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); }
        else home($_POST, $e->getMessage());
    }
}

function create_from_request(): string
{
    $title = trim(mb_substr(post('title'), 0, 120));
    $ttl = array_key_exists(post('expire'), TTL) ? TTL[post('expire')] : TTL['24h'];
    $pwd = post('protect') === '1' ? post('password') : '';
    if (post('protect') === '1' && $pwd === '') throw new UserError('Saisis un mot de passe ou désactive l’option.');
    if (strlen($pwd) > 200) throw new UserError('Mot de passe trop long.');
    $o = ['expires_at' => $ttl === null ? null : time() + $ttl, 'password' => $pwd, 'burn' => post('burn') === '1', 'owner' => owner(true)];

    switch (post('kind')) {
        case 'text':
            $text = post('text');
            if (trim($text) === '') throw new UserError('Le texte est vide.');
            if (strlen($text) > MAX_TEXT) throw new UserError('Texte trop long (' . fmt_size(MAX_TEXT) . ' max).');
            if (!mb_check_encoding($text, 'UTF-8')) throw new UserError('Texte invalide (UTF-8 attendu).');
            return create_share('text', $title, $text, [], $o);
        case 'image':
            $files = uploads('image');
            if (count($files) !== 1) throw new UserError('Choisis ou colle une image.');
            if ($files[0]['size'] > MAX_IMAGE) throw new UserError('Image trop lourde (' . fmt_size(MAX_IMAGE) . ' max).');
            $files[0] = prepare_image($files[0]);
            check_quota($files[0]['size']);
            return create_share('image', $title, null, $files, $o);
        case 'file':
            $files = uploads('files');
            if ($files === []) throw new UserError('Ajoute au moins un fichier.');
            if (count($files) > MAX_FILES) throw new UserError('Trop de fichiers (' . MAX_FILES . ' max).');
            $total = array_sum(array_column($files, 'size'));
            if ($total > MAX_UPLOAD) throw new UserError('Envoi trop lourd (' . fmt_size(MAX_UPLOAD) . ' max).');
            if ($o['burn'] && count($files) > 1 && !class_exists('ZipArchive')) throw new UserError('Lecture unique avec plusieurs fichiers impossible (extension zip absente).');
            check_quota($total);
            return create_share('file', $title, null, $files, $o);
    }
    throw new UserError('Type de contenu inconnu.');
}

function uploads(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || !isset($f['error'])) return [];
    $out = [];
    foreach ((array)$f['error'] as $i => $err) {
        $g = fn(string $k) => is_array($f[$k]) ? ($f[$k][$i] ?? '') : $f[$k];
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new UserError('Fichier trop volumineux pour le serveur (upload_max_filesize de PHP).');
        $tmp = (string)$g('tmp_name');
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) throw new UserError('Échec de l’envoi, réessaie.');
        $out[] = ['path' => $tmp, 'name' => clean_filename((string)$g('name')), 'size' => (int)filesize($tmp),
            'mime' => (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream'];
    }
    return $out;
}

/** Vrai type via finfo (liste blanche) puis ré-encodage GD pour supprimer les métadonnées. */
function prepare_image(array $f): array
{
    $mime = $f['mime'];
    if (!isset(IMAGE_TYPES[$mime])) throw new UserError('Format d’image non pris en charge (PNG, JPG, GIF, WebP).');
    $info = @getimagesize($f['path']);
    if (!$info || $info[0] * $info[1] > 40_000_000) throw new UserError('Image illisible ou trop grande (40 mégapixels max).');
    // GIF : pas d'EXIF, et GD casserait l'animation. Sans GD, l'image est gardée telle quelle (voir Paramètres).
    if (STRIP_EXIF && $mime !== 'image/gif' && extension_loaded('gd')) {
        $img = @imagecreatefromstring((string)file_get_contents($f['path']));
        if (!$img) throw new UserError('Image illisible.');
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {  // appliquer l'orientation avant de la perdre
            $o = (int)(@exif_read_data($f['path'])['Orientation'] ?? 1);
            if (in_array($o, [5, 6], true)) $img = imagerotate($img, 270, 0);
            if (in_array($o, [7, 8], true)) $img = imagerotate($img, 90, 0);
            if ($o === 3) $img = imagerotate($img, 180, 0);
            if (in_array($o, [2, 5, 7], true)) imageflip($img, IMG_FLIP_HORIZONTAL);
            if ($o === 4) imageflip($img, IMG_FLIP_VERTICAL);
        }
        imagesavealpha($img, true);
        $ok = match ($mime) { 'image/jpeg' => imagejpeg($img, $f['path'], 90), 'image/png' => imagepng($img, $f['path'], 6), 'image/webp' => imagewebp($img, $f['path'], 90) };
        if (!$ok) throw new RuntimeException('Ré-encodage impossible');
        clearstatcache(true, $f['path']);
        $info = [imagesx($img), imagesy($img)];
    }
    return ['size' => (int)filesize($f['path']), 'width' => $info[0], 'height' => $info[1],
        'name' => pathinfo($f['name'], PATHINFO_FILENAME) . '.' . IMAGE_TYPES[$mime]] + $f;
}

function check_quota(int $n): void
{
    if (storage_used() + (int)($n * 1.01) > QUOTA) throw new UserError('Quota de stockage du serveur atteint : supprime d’anciens partages.');
}

// ------------------------------------------------------------------ lecture
function show(string $id): void
{
    $s = find($id);
    if (!$s) { not_found(); return; }
    if (!accessible($s)) { gate($s, null); return; }
    $s['views']++;
    save_meta($s);  // deux vues simultanées peuvent n'en compter qu'une : sans importance
    $files = $s['files'];
    view_page($s, $files, false, $s['kind'] === 'text' ? text_of($s) : null,
        $s['kind'] === 'image' ? '?s=' . $id . '&f=' . $files[0]['id'] . '&inline' : null);
}

function unlock(string $id): void
{
    $s = find($id);
    if (!$s) { not_found(); return; }
    if (!csrf_ok()) { gate($s, 'Session expirée : réessaie.'); return; }
    if (!unlocked($s)) {
        if (too_many(rate_key('pwd'), RATE_PWD)) { http_response_code(429); gate($s, 'Trop d’essais : réessaie dans quelques minutes.'); return; }
        if (!password_verify(post('password'), $s['password_hash'])) { hit(rate_key('pwd')); http_response_code(403); gate($s, 'Mot de passe incorrect.'); return; }
        $_SESSION['unlocked'][$id] = true;
    }
    $s['burn'] ? reveal($s) : redirect('?s=' . $id);
}

/** Lecture unique : réservation atomique, envoi, puis suppression des données et fichiers. */
function reveal(array $s): void
{
    // rename est atomique : un seul visiteur peut réserver le partage
    if (!@rename(meta_path($s['id']), meta_path($s['id'], '.burned'))) { not_found(); return; }
    ignore_user_abort(true);
    try {
        $files = $s['files'];
        if ($s['kind'] === 'file') { count($files) === 1 ? send_file($files[0]) : send_zip($s, $files); return; }
        view_page($s, $files, true, $s['kind'] === 'text' ? text_of($s) : null,
            $s['kind'] === 'image' ? 'data:' . $files[0]['mime'] . ';base64,' . base64_encode(read_file($files[0]['storage'])) : null);
    } finally {
        delete_share($s);
    }
}

function raw(string $id): void
{
    $s = find($id);
    if (!$s || $s['kind'] !== 'text' || !accessible($s)) { not_found(); return; }
    header('Content-Type: text/plain; charset=utf-8');
    echo text_of($s);
}

function send_one(string $id, int $fid, bool $inline): void
{
    $s = find($id);
    $f = $s && accessible($s) ? (array_values(array_filter($s['files'], fn($f) => (int)$f['id'] === $fid))[0] ?? null) : null;
    if (!$f) { not_found(); return; }
    if ($inline && isset(IMAGE_TYPES[$f['mime']])) {  // aperçu d'image : type de la liste blanche uniquement
        stream_headers($f['mime'], (int)$f['size'], null);
        output_file($f['storage'], fopen('php://output', 'wb'));
    } else {
        send_file($f);
    }
}

function send_file(array $f): void
{
    stream_headers('application/octet-stream', (int)$f['size'], $f['name']);
    output_file($f['storage'], fopen('php://output', 'wb'));
}

function send_zip_route(string $id): void
{
    $s = find($id);
    if (!$s || $s['kind'] !== 'file' || !accessible($s) || !class_exists('ZipArchive')) { not_found(); return; }
    send_zip($s, $s['files']);
}

function send_zip(array $s, array $files): void
{
    $tmp = data_dir() . '/tmp/' . bin2hex(random_bytes(16));
    $paths = [$tmp . '.zip'];
    try {
        $zip = new ZipArchive();
        if ($zip->open($tmp . '.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException('ZIP impossible');
        $used = [];
        foreach ($files as $i => $f) {
            $p = $paths[] = "$tmp.$i";
            $h = fopen($p, 'xb'); output_file($f['storage'], $h); fclose($h);
            $name = $f['name'];
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            for ($n = 2; isset($used[mb_strtolower($name)]); $n++) $name = pathinfo($f['name'], PATHINFO_FILENAME) . " ($n)" . ($ext !== '' ? ".$ext" : '');
            $used[mb_strtolower($name)] = true;
            $zip->addFile($p, $name);
        }
        if (!$zip->close()) throw new RuntimeException('ZIP impossible');
        stream_headers('application/zip', (int)filesize($tmp . '.zip'), clean_filename($s['title']) . '.zip');
        readfile($tmp . '.zip');
    } finally {
        foreach ($paths as $p) if (is_file($p)) unlink($p);
    }
}

/** $name !== null : téléchargement forcé (jamais affiché ni exécuté dans le navigateur). */
function stream_headers(string $mime, int $len, ?string $name): void
{
    set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $len);
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: ' . ($name === null ? 'inline' :
        'attachment; filename="' . preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name)));
}

// ------------------------------------------------------------------ historique
function list_shares(string $q, int $page, int $per): array
{
    $rows = array_filter(all_shares(), fn($m) => ($q === '' || $m['id'] === $q || mb_stripos($m['title'] . ' ' . implode(' ', array_column($m['files'], 'name')), $q) !== false));
    usort($rows, fn($a, $b) => $b['created_at'] <=> $a['created_at']);
    return [array_map('summarize', array_slice($rows, ($page - 1) * $per, $per)), count($rows)];
}

function summarize(array $h): array
{
    $h['fc'] = count($h['files']);
    $h['fs'] = array_sum(array_column($h['files'], 'size'));
    $h['fname'] = $h['files'][0]['name'] ?? '';
    $h['dims'] = isset($h['files'][0]['width']) ? $h['files'][0]['width'] . ' × ' . $h['files'][0]['height'] : '';
    $h['type'] = ['text' => 'Texte', 'image' => 'Image', 'file' => 'Fichier'][$h['kind']];
    $h['ext'] = match ($h['kind']) { 'text' => 'TXT', 'image' => 'IMG', default => $h['fc'] > 1 ? '×' . $h['fc'] : badge((string)$h['fname']) };
    $h['prot'] = $h['password_hash'] ? ($h['burn'] ? 'Mot de passe · unique' : 'Mot de passe') : ($h['burn'] ? 'Lecture unique' : 'Aucune');
    $h['preview'] = match (true) {
        $h['password_hash'] !== null => 'Protégé par mot de passe',
        $h['kind'] === 'text' && $h['burn'] => 'Lecture unique · ' . $h['text_length'] . ' caractères',
        $h['kind'] === 'text' => mb_substr(text_of($h), 0, 140),
        $h['kind'] === 'image' => 'Image · ' . $h['dims'] . ' · ' . fmt_size((int)$h['fs']),
        default => ($h['fc'] > 1 ? $h['fc'] . ' fichiers' : 'Fichier') . ' · ' . fmt_size((int)$h['fs']),
    };
    unset($h['content'], $h['password_hash']);
    return $h;
}

function delete_route(): void
{
    $id = post('id');
    $m = preg_match('/^[0-9A-Za-z]{8}$/', $id) ? load_meta($id) : null;
    $me = owner(false);
    if (!csrf_ok() || !$m || $me === null || !is_string($m['owner']) || !hash_equals($m['owner'], $me)) {
        http_response_code(403); not_found('Suppression impossible : partage introuvable ou non autorisé.'); return;
    }
    delete_share($m);
    redirect('?a=history');
}

function page(string $title, string $nav, callable $body): void
{
    header('Content-Type: text/html; charset=utf-8');
    $used = storage_used();
    $cur = fn(string $n) => $nav === $n ? ' aria-current="page"' : '';
    ?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> – CopyShare</title>
<link rel="icon" href="icon.svg?v=<?= VERSION ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="apple-touch-icon.png?v=<?= VERSION ?>">
<meta name="theme-color" content="#0F0D13">
<link rel="stylesheet" href="app.css?v=<?= VERSION ?>">
<script src="qrcode.js?v=<?= VERSION ?>" defer></script>
<script src="app.js?v=<?= VERSION ?>" defer></script>
</head>
<body>
<div class="app">
  <nav class="sidebar" aria-label="Navigation principale">
    <a class="brand" href="./">CopyShare</a>
    <div class="nav">
      <a href="./"<?= $cur('new') ?>><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>Nouveau partage</a>
      <a href="?a=history"<?= $cur('history') ?>><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>Partages</a>
      <a href="?a=settings"<?= $cur('settings') ?>><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>Paramètres</a>
    </div>
    <div class="storage">
      <div class="storage-head"><span>Stockage serveur</span><strong><?= e(fmt_size($used)) ?> / <?= e(fmt_size(QUOTA)) ?></strong></div>
      <progress class="bar<?= $used >= QUOTA ? ' full' : '' ?>" max="<?= QUOTA ?>" value="<?= min($used, QUOTA) ?>" aria-label="Stockage utilisé"></progress>
      <div class="status"><span class="dot" aria-hidden="true"></span>Self-hosted · v<?= VERSION ?></div>
    </div>
  </nav>
  <main class="main">
    <div class="topbar">
      <form class="search" role="search" method="get" action="./">
        <input type="hidden" name="a" value="history">
        <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#B8B2C2" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <label class="sr-only" for="q">Rechercher</label>
        <input id="q" type="search" name="q" value="<?= e(is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>" placeholder="Rechercher un partage, un lien…">
      </form>
    </div>
<?php $body(); ?>
  </main>
</div>
</body>
</html>
<?php
}

function not_found(string $msg = 'Ce partage n’existe pas, a expiré ou a déjà été lu.'): void
{
    if (http_response_code() === 200) http_response_code(404);
    page('Introuvable', '', function () use ($msg) { ?>
    <div class="page-head"><h1>Introuvable</h1><p class="lead"><?= e($msg) ?></p></div>
    <div><a class="btn" href="./">+ Nouveau partage</a></div>
<?php });
}

/** Lien + copier + QR + résumé des options. */
function link_block(array $s): void
{
    $url = share_url($s['id']); ?>
            <div class="linkbox">
              <a class="url" href="<?= e($url) ?>"><?= e(preg_replace('#^https?://#', '', $url)) ?></a>
              <button type="button" class="btn light js-only" data-copy="<?= e($url) ?>">Copier</button>
            </div>
            <div class="qr-row">
              <div class="qr js-only" role="img" aria-label="QR code du lien" data-qr="<?= e($url) ?>"></div>
              <div class="facts">
                <?php if ($s['expires_at'] === null): ?><span>Expiration : <strong>jamais</strong></span>
                <?php else: ?><span>Expire dans <strong><?= e(fmt_expiry((int)$s['expires_at'])) ?></strong></span><?php endif; ?>
                <span>Mot de passe : <strong><?= $s['password_hash'] ? 'oui' : 'non' ?></strong></span>
                <span>Lecture unique : <strong><?= $s['burn'] ? 'oui' : 'non' ?></strong></span>
              </div>
            </div>
<?php }

function home(array $old = [], ?string $error = null): void
{
    $created = isset($_SESSION['created']) ? find($_SESSION['created']) : null;
    unset($_SESSION['created']);
    $recent = list_shares('', 1, 4)[0];
    $kind = in_array($old['kind'] ?? '', ['text', 'image', 'file'], true) ? $old['kind'] : 'text';
    $exp = array_key_exists($old['expire'] ?? '', TTL) ? $old['expire'] : '24h';
    page('Nouveau partage', 'new', function () use ($old, $error, $created, $recent, $kind, $exp) { ?>
    <div class="page-head">
      <h1>Nouveau partage</h1>
      <p class="lead">Colle un texte, une image ou un fichier, règle les options, partage le lien.</p>
    </div>
    <form class="new-form" id="new-form" method="post" action="?a=share" enctype="multipart/form-data"
          data-max-image="<?= MAX_IMAGE ?>" data-max-upload="<?= MAX_UPLOAD ?>" data-max-files="<?= MAX_FILES ?>">
      <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
      <div class="columns">
        <section class="card editor" aria-label="Contenu">
          <div class="editor-head">
            <fieldset class="segmented">
              <legend class="sr-only">Type de contenu</legend>
              <?php foreach (['text' => 'Texte', 'image' => 'Image', 'file' => 'Fichier'] as $k => $l): ?>
              <label><input class="pill-input" type="radio" name="kind" id="kind-<?= $k ?>" value="<?= $k ?>"<?= $kind === $k ? ' checked' : '' ?>><span><?= $l ?></span></label>
              <?php endforeach; ?>
            </fieldset>
            <label class="sr-only" for="cs-title">Titre</label>
            <input class="field" id="cs-title" name="title" type="text" maxlength="120" placeholder="Titre (optionnel)" value="<?= e($old['title'] ?? '') ?>">
          </div>
          <div class="panel panel-text">
            <label class="sr-only" for="cs-body">Texte à partager</label>
            <textarea class="textarea" id="cs-body" name="text" placeholder="Colle ton texte ici (Ctrl+V)…"><?= e($old['text'] ?? '') ?></textarea>
          </div>
          <div class="panel panel-image">
            <label class="dropzone" data-drop="image">
              <svg aria-hidden="true" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#C99BFF" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/></svg>
              <strong>Colle une image (Ctrl+V) ou glisse-la ici</strong>
              <small>PNG, JPG, GIF, WebP · <?= fmt_size(MAX_IMAGE) ?> max</small>
              <input type="file" name="image" id="cs-image" accept="image/png,image/jpeg,image/gif,image/webp">
            </label>
            <div class="item img" id="image-item" hidden>
              <img class="thumb" id="image-thumb" alt="">
              <div class="item-text"><span class="item-name" id="image-name"></span><span class="item-meta" id="image-meta"></span></div>
              <button type="button" class="icon-btn danger" id="image-remove" aria-label="Retirer l'image"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </div>
          </div>
          <div class="panel panel-file">
            <label class="dropzone" data-drop="files">
              <svg aria-hidden="true" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#C99BFF" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>
              <strong>Glisse tes fichiers ici ou <span class="accent">parcours</span></strong>
              <small>Tous formats · <?= fmt_size(MAX_UPLOAD) ?> max par envoi</small>
              <input type="file" name="files[]" id="cs-files" multiple>
            </label>
            <div class="item-list" id="file-list"></div>
          </div>
          <div class="editor-foot">
            <span class="foot-info">
              <span data-for="text" id="info-text">Texte brut · <?= fmt_size(MAX_TEXT) ?> max</span>
              <span data-for="image" id="info-image">Aucune image</span>
              <span data-for="file" id="info-file">Aucun fichier</span>
            </span>
            <span>Chiffré sur ton serveur</span>
          </div>
        </section>

        <div class="side">
          <section class="card pad" aria-label="Options de partage">
            <h2>Options</h2>
            <div class="alert" role="alert" id="form-error"<?= $error ? '' : ' hidden' ?>><?= e($error) ?></div>
            <div class="stack">
              <span class="label-caps" id="exp-label">Expiration</span>
              <div class="chips" role="radiogroup" aria-labelledby="exp-label">
                <?php foreach (['1h' => '1 heure', '24h' => '24 heures', '7d' => '7 jours', '30d' => '30 jours', 'never' => 'Jamais'] as $k => $l): ?>
                <label><input class="pill-input" type="radio" name="expire" value="<?= $k ?>"<?= $exp === $k ? ' checked' : '' ?>><span><?= $l ?></span></label>
                <?php endforeach; ?>
              </div>
            </div>
            <label class="option">
              <span class="option-text"><strong>Mot de passe</strong><small>Requis pour ouvrir le lien</small></span>
              <span class="switch"><input type="checkbox" name="protect" value="1" id="opt-pwd"<?= !empty($old['protect']) ? ' checked' : '' ?>><span></span></span>
            </label>
            <label class="field-label pwd-field">Mot de passe
              <input class="field tall" type="password" name="password" autocomplete="new-password" maxlength="200">
            </label>
            <label class="option">
              <span class="option-text"><strong>Lecture unique</strong><small>Supprimé après la 1re ouverture</small></span>
              <span class="switch"><input type="checkbox" name="burn" value="1"<?= !empty($old['burn']) ? ' checked' : '' ?>><span></span></span>
            </label>
            <div class="progress" id="upload-progress" hidden>
              <span id="upload-label">Envoi…</span>
              <progress class="bar" id="upload-bar" max="100" value="0"></progress>
            </div>
            <button type="submit" class="btn big" id="submit-btn">
              <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/></svg>
              Créer le lien
            </button>
          </section>
          <section class="card pad tight" aria-label="Lien de partage">
            <?php if ($created): ?>
            <div class="ready"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5 9-10"/></svg>Lien prêt</div>
            <?php link_block($created); ?>
            <?php else: ?>
            <div class="empty">
              <svg aria-hidden="true" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#6E6878" stroke-width="1.8" stroke-linecap="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3M21 14v7h-7"/></svg>
              Ton lien et son QR code apparaîtront ici.
            </div>
            <?php endif; ?>
          </section>
        </div>
      </div>
    </form>
    <?php if ($recent): ?>
    <section class="section" aria-label="Partages récents">
      <div class="section-head"><h2 class="lg">Récents</h2><a href="?a=history">Tout voir</a></div>
      <div class="cards">
        <?php foreach ($recent as $r): ?>
        <a class="recent" href="?s=<?= e($r['id']) ?>">
          <span class="recent-preview"><span class="badge" aria-hidden="true"><?= e($r['ext']) ?></span><span><?= e($r['preview']) ?></span></span>
          <span class="recent-title"><strong><?= e($r['title']) ?></strong><span><?= e($r['type']) ?> · <?= $r['expires_at'] === null ? 'sans expiration' : 'expire ' . e(fmt_expiry((int)$r['expires_at'])) ?></span></span>
        </a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif;
    });
}

function gate(array $s, ?string $error): void
{
    $needPwd = !unlocked($s);
    page($needPwd ? 'Partage protégé' : 'Lecture unique', '', function () use ($s, $error, $needPwd) { ?>
    <div class="page-head">
      <h1><?= $needPwd ? 'Partage protégé' : 'Lecture unique' ?></h1>
      <p class="lead"><?= $needPwd ? 'Ce partage est protégé par un mot de passe.' : 'Ce partage ne peut être ouvert qu’une seule fois.' ?></p>
    </div>
    <form class="card pad gate" method="post" action="?s=<?= e($s['id']) ?>">
      <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
      <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
      <?php if ($s['burn']): ?><div class="alert ok">Le contenu sera supprimé du serveur juste après ouverture<?= $s['kind'] === 'file' ? ' (un seul téléchargement possible)' : '' ?>.</div><?php endif; ?>
      <?php if ($needPwd): ?>
      <label class="field-label">Mot de passe<input class="field tall" type="password" name="password" required autofocus autocomplete="current-password"></label>
      <?php endif; ?>
      <button type="submit" class="btn big"><?= $s['burn'] ? ['text' => 'Afficher le texte', 'image' => 'Afficher l’image', 'file' => 'Télécharger'][$s['kind']] : 'Déverrouiller' ?></button>
    </form>
<?php });
}

function view_page(array $s, array $files, bool $burnt, ?string $text, ?string $imageSrc): void
{
    page($s['title'], '', function () use ($s, $files, $burnt, $text, $imageSrc) {
        $id = $s['id'];
        $kind = ['text' => 'Texte', 'image' => 'Image', 'file' => 'Fichier'][$s['kind']]; ?>
    <div class="page-head">
      <h1><?= e($s['title']) ?></h1>
      <p class="lead"><?= $kind ?> · créé <?= e(mb_strtolower(fmt_date((int)$s['created_at']))) ?><?= $burnt ? '' : ' · ' . (int)$s['views'] . ' vue' . ($s['views'] > 1 ? 's' : '') ?></p>
    </div>
    <?php if ($burnt): ?><div class="alert ok" role="status">Lecture unique : ce partage vient d’être supprimé du serveur. Copie son contenu maintenant, le lien ne fonctionnera plus.</div><?php endif; ?>
    <div class="columns">
      <section class="card reader" aria-label="Contenu partagé">
        <?php if ($s['kind'] === 'text'): ?>
        <pre class="text-out" id="text-out"><?= e($text) ?></pre>
        <div class="editor-foot"><span><?= (int)$s['text_length'] ?> caractère<?= $s['text_length'] > 1 ? 's' : '' ?></span><span>Chiffré sur ton serveur</span></div>
        <?php elseif ($s['kind'] === 'image'): $f = $files[0]; ?>
        <div class="image-out"><img id="img-out" src="<?= e($imageSrc) ?>" alt="<?= e($f['name']) ?>" width="<?= (int)$f['width'] ?>" height="<?= (int)$f['height'] ?>"></div>
        <div class="editor-foot"><span><?= e($f['name']) ?> · <?= (int)$f['width'] ?> × <?= (int)$f['height'] ?> · <?= fmt_size((int)$f['size']) ?></span><span>Chiffré sur ton serveur</span></div>
        <?php else: ?>
        <div class="file-out item-list">
          <?php foreach ($files as $f): ?>
          <div class="item">
            <span class="badge" aria-hidden="true"><?= e(badge($f['name'])) ?></span>
            <div class="item-text"><span class="item-name"><?= e($f['name']) ?></span><span class="item-meta"><?= fmt_size((int)$f['size']) ?></span></div>
            <a class="icon-btn" href="?s=<?= e($id) ?>&amp;f=<?= (int)$f['id'] ?>" aria-label="Télécharger <?= e($f['name']) ?>"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v12M7 11l5 5 5-5"/><path d="M4 20h16"/></svg></a>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="editor-foot"><span><?= count($files) ?> fichier<?= count($files) > 1 ? 's' : '' ?> · <?= fmt_size(array_sum(array_column($files, 'size'))) ?></span><span>Chiffré sur ton serveur</span></div>
        <?php endif; ?>
      </section>
      <div class="side">
        <section class="card pad" aria-label="Actions">
          <h2>Actions</h2>
          <div class="btn-row">
            <?php if ($s['kind'] === 'text'): ?>
            <button type="button" class="btn js-only" data-copy-from="text-out">Copier le texte</button>
            <?php if (!$burnt): ?><a class="btn ghost" href="?s=<?= e($id) ?>&amp;raw">Texte brut</a><?php endif; ?>
            <?php elseif ($s['kind'] === 'image'): ?>
            <a class="btn" href="<?= e($burnt ? $imageSrc : '?s=' . $id . '&f=' . $files[0]['id']) ?>" download="<?= e($files[0]['name']) ?>">Télécharger</a>
            <button type="button" class="btn ghost js-only" data-copy-image="img-out">Copier l’image</button>
            <?php elseif (count($files) > 1 && class_exists('ZipArchive')): ?>
            <a class="btn" href="?s=<?= e($id) ?>&amp;zip">Tout télécharger (ZIP)</a>
            <?php elseif (count($files) === 1): ?>
            <a class="btn" href="?s=<?= e($id) ?>&amp;f=<?= (int)$files[0]['id'] ?>">Télécharger</a>
            <?php endif; ?>
          </div>
        </section>
        <?php if (!$burnt): ?><section class="card pad tight" aria-label="Lien de partage"><?php link_block($s); ?></section><?php endif; ?>
      </div>
    </div>
<?php });
}

function history(): void
{
    $q = trim(mb_substr(is_string($_GET['q'] ?? null) ? $_GET['q'] : '', 0, 100));
    $page = max(1, (int)($_GET['p'] ?? 1));
    [$rows, $total] = list_shares($q, $page, 20);
    $me = owner(false);
    $pages = max(1, (int)ceil($total / 20));
    page('Partages', 'history', function () use ($q, $page, $rows, $total, $pages, $me) {
        $pageUrl = fn(int $p) => '?' . http_build_query(array_filter(['a' => 'history', 'q' => $q, 'p' => $p > 1 ? $p : null])); ?>
    <div class="page-head-row">
      <div class="page-head">
        <h1>Partages</h1>
        <p class="lead"><?php if ($q !== ''): ?><?= $total ?> résultat<?= $total > 1 ? 's' : '' ?> pour « <?= e($q) ?> ». <a href="?a=history">Tout afficher</a>
          <?php else: ?><?= $total ?> partage<?= $total > 1 ? 's' : '' ?> actif<?= $total > 1 ? 's' : '' ?>.<?php endif; ?></p>
      </div>
      <a class="btn" href="./">+ Nouveau partage</a>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Titre</th><th>Type</th><th>Créé</th><th>Expire</th><th>Vues</th><th>Protection</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($rows as $h): $url = share_url($h['id']); ?>
          <tr>
            <td><div class="title-cell"><span class="badge dark" aria-hidden="true"><?= e($h['ext']) ?></span>
              <div><a href="?s=<?= e($h['id']) ?>"><?= e($h['title']) ?></a><small>?s=<?= e($h['id']) ?></small></div></div></td>
            <td class="dim"><?= e($h['type']) ?></td>
            <td class="dim"><?= e(fmt_date((int)$h['created_at'])) ?></td>
            <td><?= e(fmt_expiry($h['expires_at'] === null ? null : (int)$h['expires_at'])) ?></td>
            <td><?= (int)$h['views'] ?></td>
            <td><span class="chip"><?= e($h['prot']) ?></span></td>
            <td><div class="actions">
              <button type="button" class="icon-btn js-only" data-copy="<?= e($url) ?>" aria-label="Copier le lien"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/></svg></button>
              <button type="button" class="icon-btn js-only" data-qr-open="<?= e($url) ?>" aria-label="Afficher le QR code"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3M21 14v7h-7"/></svg></button>
              <?php if ($me !== null && is_string($h['owner']) && hash_equals($h['owner'], $me)): ?><form method="post" action="?a=delete"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="id" value="<?= e($h['id']) ?>">
                <button type="submit" class="icon-btn danger" aria-label="Supprimer <?= e($h['title']) ?>"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg></button></form><?php endif; ?>
            </div></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$rows): ?><tr><td colspan="7" class="dim">Aucun partage<?= $q !== '' ? ' ne correspond à cette recherche' : ' pour le moment' ?>.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Pagination">
      <?php if ($page > 1): ?><a href="<?= e($pageUrl($page - 1)) ?>">← Précédent</a><?php endif; ?>
      <span>Page <?= $page ?> sur <?= $pages ?></span>
      <?php if ($page < $pages): ?><a href="<?= e($pageUrl($page + 1)) ?>">Suivant →</a><?php endif; ?>
    </nav>
    <?php endif; ?>
    <dialog class="dialog" id="qr-dialog" aria-label="QR code du lien">
      <div class="qr" id="qr-dialog-code"></div>
      <p class="mono" id="qr-dialog-url"></p>
      <form method="dialog"><button class="btn ghost" type="submit">Fermer</button></form>
    </dialog>
<?php });
}

function settings(): void
{
    page('Paramètres', 'settings', function () {
        $rows = [
            'Texte max' => fmt_size(MAX_TEXT), 'Image max' => fmt_size(MAX_IMAGE),
            'Envoi de fichiers max' => fmt_size(MAX_UPLOAD) . ' · ' . MAX_FILES . ' fichiers', 'Quota disque' => fmt_size(QUOTA),
            'Suppression EXIF' => STRIP_EXIF ? (extension_loaded('gd') ? 'oui' : 'non, extension GD absente (photos gardées avec leurs métadonnées)') : 'non',
            'Téléchargement ZIP' => class_exists('ZipArchive') ? 'disponible' : 'indisponible',
            'PHP upload_max_filesize / post_max_size' => ini_get('upload_max_filesize') . ' / ' . ini_get('post_max_size'),
        ]; ?>
    <div class="page-head"><h1>Paramètres</h1><p class="lead">Réglages modifiables en haut de <span class="mono">index.php</span>.</p></div>
    <section class="card pad gate" aria-label="Réglages">
      <?php foreach ($rows as $k => $v): ?><div class="kv"><span><?= e($k) ?></span><strong><?= e($v) ?></strong></div><?php endforeach; ?>
    </section>
<?php });
}

<?php
/**
 * Simple folder gallery
 *
 * Drop this file into any directory on a PHP web server.
 *  - index.php                  -> an alphabetical index (0-9, A-Z, #) of the subdirectories
 *  - index.php?letter=A         -> the subdirectories starting with that letter (case-insensitive),
 *                                  each with a thumbnail of its first image
 *  - index.php?dir=NAME         -> a gallery: its subfolders (as cards) followed by thumbnails of its images
 *  - index.php?dir=NAME/SUB/... -> galleries can be nested to any depth
 *  - clicking a thumbnail       -> the image at full size (lightbox; works as a plain link without JS)
 *
 * Thumbnails keep the real aspect ratio of each image. They are generated with PHP's GD
 * extension and cached in a hidden ".thumbs" folder. If GD is not available, or the folder
 * isn't writable, it still works (it serves the original image / generates thumbnails on the fly).
 */

// ---------------------------------------------------------------- settings
const THUMB_SIZE   = 240;                       // height of generated thumbnails, in px (width follows the image)
const ROW_HEIGHT   = 180;                       // target height of each row of thumbnails on screen, in px
const ROW_STRETCH  = 1.35;                      // how much taller than ROW_HEIGHT a row may grow to fill the width
const THUMB_DIR    = '.thumbs';                 // cache folder (created next to this file)
const IMAGE_EXTS   = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
const PAGE_TITLE   = 'Gallery';
const COVER_DEPTH  = 3;                         // how many folder levels deep to look for a cover image
const COVER_BUDGET = 40;                        // max folders examined when looking for a cover image
const RECENT_COUNT = 24;                        // how many galleries the "Recent" page shows

// Administration page: index.php?admin   (profiles and thumbnails; leave the password empty to disable it)
// Thumbnails can also be managed from a terminal:  php index.php thumbs:status | thumbs:missing | thumbs:clean | thumbs:all | thumbs:delete
const ADMIN_PASSWORD = '';
const BATCH_SECONDS  = 5;                       // web page: seconds of work per request when building thumbnails

// Profiles and their favorites are saved here (created next to this file; the web server must be able to write to it)
const DATA_DIR       = '.gallery-data';

$BASE = __DIR__;

// Letter groups, in the order they appear in the index bar.
// '#' collects folders whose name starts with anything else (symbols, other alphabets...).
$LETTERS = array_merge(['0-9'], range('A', 'Z'), ['#']);

// ---------------------------------------------------------------- helpers
function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A single path component that is safe to use: no slashes, no "..", not hidden. */
function safe_name(?string $name): ?string {
    if ($name === null || $name === '') return null;
    if (strpbrk($name, "/\\\0") !== false) return null;
    if ($name[0] === '.') return null;
    return $name;
}

/**
 * A relative folder path such as "Viajes/2024/Playa" that is safe to use: every part must pass
 * safe_name(), so ".." and hidden folders are impossible and nothing outside this directory
 * can be reached. Returns the cleaned path, or null if it is invalid or not an existing folder.
 */
function safe_path(?string $path, string $base): ?string {
    if ($path === null) return null;
    $parts = explode('/', trim($path, '/'));
    foreach ($parts as $p) {
        if (safe_name($p) === null) return null;
    }
    $rel = implode('/', $parts);
    return is_dir("$base/$rel") ? $rel : null;
}

function is_image(string $file): bool {
    return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), IMAGE_EXTS, true);
}

/** Removes accents (Á -> A, ñ -> n) so names can be grouped and sorted naturally. */
function fold(string $s): string {
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_D);
        if ($n !== false) return preg_replace('/\p{Mn}+/u', '', $n) ?? $s;
    }
    return strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ä'=>'a','ã'=>'a','å'=>'a','Á'=>'A','À'=>'A','Â'=>'A','Ä'=>'A','Ã'=>'A','Å'=>'A',
                        'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E',
                        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','Í'=>'I','Ì'=>'I','Î'=>'I','Ï'=>'I',
                        'ó'=>'o','ò'=>'o','ô'=>'o','ö'=>'o','õ'=>'o','Ó'=>'O','Ò'=>'O','Ô'=>'O','Ö'=>'O','Õ'=>'O',
                        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','Ú'=>'U','Ù'=>'U','Û'=>'U','Ü'=>'U',
                        'ñ'=>'n','Ñ'=>'N','ç'=>'c','Ç'=>'C','ý'=>'y','Ý'=>'Y']);
}

/** Case- and accent-insensitive natural sort. */
function name_sort(array $names): array {
    usort($names, fn($a, $b) => strnatcasecmp(fold($a), fold($b)) ?: strcmp($a, $b));
    return $names;
}

/** The index group a name belongs to: '0-9', 'A'..'Z' or '#'. Accents are ignored (Á -> A, Ñ -> N). */
function letter_of(string $name): string {
    $c = function_exists('mb_substr') ? mb_substr($name, 0, 1, 'UTF-8') : substr($name, 0, 1);
    $c = strtoupper(fold($c));
    if ($c >= '0' && $c <= '9' && strlen($c) === 1) return '0-9';
    if ($c >= 'A' && $c <= 'Z' && strlen($c) === 1) return $c;
    return '#';
}

/** Visible subdirectories of a folder, sorted. */
function list_dirs(string $dir): array {
    $out = [];
    foreach (scandir($dir) ?: [] as $e) {
        if ($e[0] === '.' || !is_dir("$dir/$e")) continue;
        $out[] = $e;
    }
    return name_sort($out);
}

/** Image files inside a folder, sorted. */
function list_images(string $dir): array {
    $out = [];
    foreach (scandir($dir) ?: [] as $e) {
        if ($e[0] === '.' || !is_file("$dir/$e") || !is_image($e)) continue;
        $out[] = $e;
    }
    return name_sort($out);
}

/**
 * Cover image for a folder card: its first image, or else the first image found in its
 * subfolders (depth-first, in name order). Bounded by COVER_DEPTH and COVER_BUDGET so huge
 * trees stay fast; symbolic links are not followed during the search, so it can't loop.
 * Returns the image path relative to $base, or null.
 */
function find_cover(string $base, string $rel, int $depth = 0, ?int &$budget = null): ?string {
    if ($budget === null) $budget = COVER_BUDGET;
    if ($budget-- <= 0) return null;
    $abs  = "$base/$rel";
    $imgs = list_images($abs);
    if ($imgs) return "$rel/$imgs[0]";
    if ($depth >= COVER_DEPTH) return null;
    foreach (list_dirs($abs) as $sub) {
        if (is_link("$abs/$sub")) continue;
        $found = find_cover($base, "$rel/$sub", $depth + 1, $budget);
        if ($found !== null || $budget <= 0) return $found;
    }
    return null;
}

/**
 * The most recently added or updated galleries (folders at any depth that contain pictures),
 * newest first, as [relative path => timestamp].
 *
 * The date is the folder's own date, the one "ls -l" shows: it is set when the folder is created
 * and changes whenever pictures are added to it, removed from it or renamed in it.
 * A folder reached both directly and through a symbolic link is listed once, under its direct path.
 */
function recent_galleries(string $base, int $limit): array {
    $found = [];                                    // real path => [rel, time, reached through a link]
    $stack = [['', [], false]];
    while ($stack) {
        [$rel, $parents, $viaLink] = array_pop($stack);
        $abs  = $rel === '' ? $base : "$base/$rel";
        $real = realpath($abs);
        if ($real === false || isset($parents[$real])) continue;
        $parents[$real] = true;
        if ($rel !== '' && list_images($abs) && (!isset($found[$real]) || ($found[$real][2] && !$viaLink))) {
            $found[$real] = [$rel, (int) @filemtime($abs), $viaLink];
        }
        foreach (array_reverse(list_dirs($abs)) as $d) {
            $child = $rel === '' ? $d : "$rel/$d";
            $stack[] = [$child, $parents, $viaLink || is_link("$abs/$d")];
        }
    }
    $out = [];
    foreach ($found as [$rel, $time]) $out[$rel] = $time;
    uksort($out, fn($a, $b) => ($out[$b] <=> $out[$a]) ?: strnatcasecmp(fold($a), fold($b)));
    return array_slice($out, 0, $limit, true);
}

/** "today", "yesterday", "5 days ago", or a date for anything older than a month. */
function time_ago(int $t): string {
    $days = (int) floor((strtotime('today') - strtotime(date('Y-m-d', $t))) / 86400);
    if ($days <= 0) return 'today';
    if ($days === 1) return 'yesterday';
    if ($days < 31) return "$days days ago";
    return date('j M Y', $t);
}

/** Width / height of an image as it is displayed (honours EXIF rotation). Falls back to 1. */
function image_ratio(string $path): float {
    $info = @getimagesize($path);
    if (!$info || !$info[0] || !$info[1]) return 1.0;
    [$w, $h] = $info;
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (@exif_read_data($path)['Orientation'] ?? 1);
        if ($o >= 5 && $o <= 8) [$w, $h] = [$h, $w];   // rotated 90°: swap sides
    }
    return max(0.25, min(4.0, $w / $h));               // keep extreme panoramas usable
}

/** Inline style that sizes a card in a justified row according to its image ratio. */
function card_style(float $r): string {
    return sprintf('--r:%.4F;flex-grow:%d', $r, (int) round($r * 1000));
}

/** URL-encodes each part of a relative path, keeping the slashes. */
function encode_path(string $rel): string {
    return implode('/', array_map('rawurlencode', explode('/', $rel)));
}

function thumb_url(string $relFile): string {
    return '?thumb=' . encode_path($relFile);
}

function dir_url(string $self, string $rel): string {
    return $self . '?dir=' . encode_path($rel);
}

function letter_url(string $self, string $letter): string {
    return $self . '?letter=' . rawurlencode($letter);
}

function plural(int $n, string $word): string {
    if ($n === 1) return "1 $word";
    return $n . ' ' . (preg_match('/[^aeiou]y$/', $word) ? substr($word, 0, -1) . 'ies' : $word . 's');
}

function mime_for(string $file): string {
    $map = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp'];
    return $map[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
}

// ---------------------------------------------------------------- profiles & favorites
/*
 * Profiles only keep each person's favorites apart: there are no passwords. Visitors pick a name,
 * which is remembered in a cookie. Data is stored as small JSON files in DATA_DIR; every file
 * begins with a PHP "exit" line, so opening one in a browser shows nothing.
 */
const DATA_GUARD = "<?php exit; ?>\n";
const PROFILE_COOKIE = 'gallery_profile';

function data_dir(string $base): string {
    return "$base/" . DATA_DIR;
}

function data_writable(string $base): bool {
    $d = data_dir($base);
    return is_dir($d) ? is_writable($d) : is_writable($base);
}

function data_read(string $base, string $name): array {
    $raw = @file_get_contents(data_dir($base) . "/$name");
    if ($raw === false) return [];
    if (strncmp($raw, DATA_GUARD, strlen(DATA_GUARD)) === 0) $raw = substr($raw, strlen(DATA_GUARD));
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

/**
 * Reads a data file, lets $change modify it and saves it, all while holding a lock so that
 * two clicks at the same moment can't overwrite each other. Returns the new data, or null on failure.
 */
function data_update(string $base, string $name, callable $change): ?array {
    $dir = data_dir($base);
    if (!is_dir($dir)) @mkdir($dir, 0755);
    $fp = @fopen("$dir/$name", 'c+');
    if (!$fp) return null;
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    if (strncmp($raw, DATA_GUARD, strlen(DATA_GUARD)) === 0) $raw = substr($raw, strlen(DATA_GUARD));
    $data = json_decode($raw, true);
    $data = $change(is_array($data) ? $data : []);
    ftruncate($fp, 0);
    rewind($fp);
    $ok = fwrite($fp, DATA_GUARD . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $ok ? $data : null;
}

/** All profiles as [id => name], sorted by name. */
function load_profiles(string $base): array {
    $out = [];
    foreach ((data_read($base, 'profiles.php')['profiles'] ?? []) as $id => $name) {
        if (preg_match('/^p[0-9a-f]{10}$/', (string) $id) && is_string($name)) $out[(string) $id] = $name;
    }
    uasort($out, fn($a, $b) => strnatcasecmp(fold($a), fold($b)));
    return $out;
}

function fav_file(string $id): string {
    return "favorites-$id.php";
}

/** A profile's favorites: ['galleries' => [paths...], 'pictures' => [paths...]], newest first. */
function load_favorites(string $base, string $id): array {
    $d = data_read($base, fav_file($id));
    return ['galleries' => array_values(array_filter($d['galleries'] ?? [], 'is_string')),
            'pictures'  => array_values(array_filter($d['pictures'] ?? [], 'is_string'))];
}

/** Validates a picture path like "Viajes/2024/p1.jpg"; returns it, or null. */
function safe_picture(string $rel, string $base): ?string {
    $rel = trim($rel, '/');
    if (strpos($rel, '/') === false) return null;
    $dir  = safe_path(dirname($rel), $base);
    $file = safe_name(basename($rel));
    if ($dir === null || $file === null || "$dir/$file" !== $rel) return null;
    return is_file("$base/$rel") && is_image($file) ? $rel : null;
}

/** HTML for a ☆/★ button. */
function star_button(string $type, string $path, bool $on, string $class = ''): string {
    $what = $type === 'gallery' ? 'gallery' : 'picture';
    return sprintf('<button type="button" class="star%s%s" data-type="%s" data-path="%s" aria-pressed="%s" title="%s">%s</button>',
        $on ? ' on' : '', $class ? " $class" : '', $type, h($path), $on ? 'true' : 'false',
        $on ? "Remove this $what from favorites" : "Add this $what to favorites", $on ? '★' : '☆');
}

/**
 * Prints the card for one folder: cover thumbnail, name, and how many images / subfolders it holds.
 * $fav: null = no star button (no profile chosen), otherwise whether it is a favorite.
 * $sub: replaces the "images · folders" line under the name (used on the "Recent" page).
 */
function folder_card(string $self, string $base, string $rel, ?bool $fav = null, ?string $sub = null): void {
    $abs   = "$base/$rel";
    $cover = find_cover($base, $rel);
    $r     = $cover ? image_ratio("$base/$cover") : 1.0;
    $info  = [];
    if ($sub !== null) {
        $info[] = $sub;
    } else {
        $nImg = count(list_images($abs));
        $nDir = count(list_dirs($abs));
        if ($nImg) $info[] = plural($nImg, 'image');
        if ($nDir) $info[] = plural($nDir, 'folder');
        if (!$info) $info[] = 'Empty';
    }
    $name  = basename($rel); ?>
    <div class="item" style="<?= card_style($r) ?>">
        <a class="card" href="<?= h(dir_url($self, $rel)) ?>">
            <div class="thumb">
                <?php if ($cover): ?>
                    <img src="<?= h(thumb_url($cover)) ?>" alt="" loading="lazy">
                <?php else: ?>
                    <span class="empty">📁</span>
                <?php endif; ?>
            </div>
            <div class="label" title="<?= h($rel) ?>">
                <?= h($name) ?>
                <div class="sub"><?= h(implode(' · ', $info)) ?></div>
            </div>
        </a>
        <?= $fav === null ? '' : star_button('gallery', $rel, $fav) ?>
    </div>
<?php }

/** Prints the card for one picture. $sub: optional second line (used on the favorites page). */
function photo_card(string $base, string $rel, ?bool $fav = null, ?string $sub = null): void {
    $name = basename($rel); ?>
    <div class="item" style="<?= card_style(image_ratio("$base/$rel")) ?>">
        <a class="card photo" href="<?= h(encode_path($rel)) ?>" data-path="<?= h($rel) ?>">
            <div class="thumb"><img src="<?= h(thumb_url($rel)) ?>" alt="<?= h($name) ?>" loading="lazy"></div>
            <div class="label" title="<?= h($rel) ?>">
                <?= h($name) ?>
                <?php if ($sub !== null): ?><div class="sub"><?= h($sub) ?></div><?php endif; ?>
            </div>
        </a>
        <?= $fav === null ? '' : star_button('picture', $rel, $fav) ?>
    </div>
<?php }

// ---------------------------------------------------------------- thumbnail cache
/** Path of the cached thumbnail for an image (relative path like "Viajes/2024/p1.jpg"). */
function thumb_cache_path(string $base, string $rel): string {
    return "$base/" . THUMB_DIR . '/' . md5("$rel|" . @filemtime("$base/$rel") . '|h' . THUMB_SIZE) . '.jpg';
}

/** Creates the cached thumbnail for one image. Returns false if the image can't be read or the cache can't be written. */
function create_thumb(string $base, string $rel): bool {
    $img = make_thumbnail("$base/$rel");
    if (!$img) return false;
    $dir = "$base/" . THUMB_DIR;
    if (!is_dir($dir)) @mkdir($dir, 0755);
    $ok = is_dir($dir) && is_writable($dir) && @imagejpeg($img, thumb_cache_path($base, $rel), 82);
    imagedestroy($img);
    return $ok;
}

/** Every image in every gallery folder (any depth), as relative paths. Each real folder is visited once. */
function all_images(string $base): array {
    // Every folder is listed under each path the gallery can show it at (a symbolic link to another
    // folder counts as its own gallery). A link back to one of its own parent folders is skipped,
    // so the walk can't loop forever.
    $out = []; $stack = [['', []]];
    while ($stack) {
        [$rel, $parents] = array_pop($stack);
        $abs  = $rel === '' ? $base : "$base/$rel";
        $real = realpath($abs);
        if ($real === false || isset($parents[$real])) continue;
        $parents[$real] = true;
        if ($rel !== '') foreach (list_images($abs) as $f) $out[] = "$rel/$f";
        foreach (array_reverse(list_dirs($abs)) as $d) $stack[] = [$rel === '' ? $d : "$rel/$d", $parents];
    }
    return $out;
}

/** Files currently in the thumbnail cache (only the ones this app creates). */
function cached_files(string $base): array {
    $dir = "$base/" . THUMB_DIR;
    $out = [];
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $e) {
        if (preg_match('/^[0-9a-f]{32}\.jpg$/', $e)) $out[] = "$dir/$e";
    }
    return $out;
}

function thumb_stats(string $base): array {
    $images = all_images($base);
    $valid  = [];
    foreach ($images as $rel) $valid[thumb_cache_path($base, $rel)] = true;
    $files  = cached_files($base);
    $have = 0; $size = 0;
    foreach ($files as $f) { $size += (int) @filesize($f); if (isset($valid[$f])) $have++; }
    return ['images' => count($images), 'thumbs' => $have, 'missing' => count($images) - $have,
            'obsolete' => count($files) - $have, 'bytes' => $size];
}

function delete_thumbs(string $base): int {
    $n = 0;
    foreach (cached_files($base) as $f) if (@unlink($f)) $n++;
    return $n;
}

/**
 * Deletes only obsolete thumbnails: those whose image was deleted, renamed, moved or changed
 * (a changed image gets a new thumbnail, and the old one is left behind). Returns how many were deleted.
 */
function clean_thumbs(string $base): int {
    $valid = [];
    foreach (all_images($base) as $rel) $valid[thumb_cache_path($base, $rel)] = true;
    $n = 0;
    foreach (cached_files($base) as $f) {
        if (!isset($valid[$f]) && @unlink($f)) $n++;
    }
    return $n;
}

/**
 * Creates missing thumbnails, starting at position $offset of all_images(), for at most $seconds.
 * Returns where to continue, so a long job can be split into several short requests.
 */
function build_thumbs(string $base, int $offset, float $seconds, ?callable $progress = null): array {
    @set_time_limit(0);
    $images = all_images($base);
    $total  = count($images);
    $start  = microtime(true);
    $created = 0; $failed = [];
    $i = max(0, $offset);
    for (; $i < $total; $i++) {
        if (microtime(true) - $start >= $seconds) break;
        $rel = $images[$i];
        if (!is_file(thumb_cache_path($base, $rel))) {
            if (create_thumb($base, $rel)) $created++; else $failed[] = $rel;
        }
        if ($progress) $progress($i + 1, $total, $rel);
    }
    return ['next' => $i, 'total' => $total, 'done' => $i >= $total, 'created' => $created, 'failed' => $failed];
}

function human_size(int $b): string {
    foreach (['B', 'KB', 'MB', 'GB'] as $u) { if ($b < 1024 || $u === 'GB') break; $b /= 1024; }
    return ($u === 'B' ? $b : number_format($b, 1)) . " $u";
}

// ---------------------------------------------------------------- command line: php index.php thumbs:...
if (PHP_SAPI === 'cli') {
    $cmd = $argv[1] ?? '';
    $printStats = function () use ($BASE) {
        $s = thumb_stats($BASE);
        echo "Images:            {$s['images']}\nThumbnails:        {$s['thumbs']}\nMissing:           {$s['missing']}\n",
             "Obsolete files:    {$s['obsolete']}\nCache size:        ", human_size($s['bytes']), "\n";
    };
    $build = function () use ($BASE) {
        $last = 0;
        $r = build_thumbs($BASE, 0, INF, function ($i, $total) use (&$last) {
            if ($i === $total || microtime(true) - $last > 1) { $last = microtime(true); echo "\r  checked $i / $total"; }
        });
        echo "\nCreated {$r['created']} thumbnail(s).\n";
        foreach ($r['failed'] as $f) echo "  could not create: $f\n";
    };
    switch ($cmd) {
        case 'thumbs:status':  $printStats(); break;
        case 'thumbs:delete':  echo 'Deleted ', delete_thumbs($BASE), " thumbnail(s).\n"; break;
        case 'thumbs:clean':   echo 'Deleted ', clean_thumbs($BASE), " obsolete thumbnail(s).\n"; break;
        case 'thumbs:missing': $build(); break;
        case 'thumbs:all':     echo 'Deleted ', delete_thumbs($BASE), " thumbnail(s).\n"; $build(); break;
        default:
            echo "Usage: php index.php <command>\n",
                 "  thumbs:status    show how many thumbnails exist and are missing\n",
                 "  thumbs:clean     delete only obsolete thumbnails (of images that were deleted, moved or changed)\n",
                 "  thumbs:delete    delete all thumbnails\n",
                 "  thumbs:missing   create only the missing thumbnails\n",
                 "  thumbs:all       delete and recreate all thumbnails\n";
            exit($cmd === '' ? 0 : 1);
    }
    exit;
}

// ---------------------------------------------------------------- admin page: index.php?admin
if (isset($_GET['admin'])) {
    admin_page($BASE);
    exit;
}

// ---------------------------------------------------------------- profile picker: index.php?profile
if (isset($_GET['profile'])) {
    profile_page($BASE, basename($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    exit;
}

// ---------------------------------------------------------------- favorite on/off: POST index.php?fav
if (isset($_GET['fav'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $profiles = load_profiles($BASE);
    $id   = (string) ($_COOKIE[PROFILE_COOKIE] ?? '');
    $type = (string) ($_POST['type'] ?? '');
    $path = trim((string) ($_POST['path'] ?? ''), '/');
    $valid = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($profiles[$id]) && (
        ($type === 'gallery' && safe_path($path, $BASE) === $path) ||
        ($type === 'picture' && safe_picture($path, $BASE) === $path));
    if (!$valid) {
        http_response_code(400);
        echo json_encode(['error' => isset($profiles[$id]) ? 'Could not save the favorite.' : 'Choose a profile first (reload the page).']);
        exit;
    }
    $on  = ($_POST['on'] ?? '') === '1';
    $key = $type === 'gallery' ? 'galleries' : 'pictures';
    $saved = data_update($BASE, fav_file($id), function (array $d) use ($key, $path, $on) {
        $list = array_values(array_filter($d[$key] ?? [], fn($p) => $p !== $path));
        if ($on) array_unshift($list, $path);           // newest first
        $d[$key] = $list;
        return $d;
    });
    if ($saved === null) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not save: the server can’t write to the “' . DATA_DIR . '” folder.']);
        exit;
    }
    echo json_encode(['on' => $on]);
    exit;
}

function admin_page(string $base): void {
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $self = h(basename($_SERVER['SCRIPT_NAME'] ?? 'index.php'));

    if (ADMIN_PASSWORD === '') {
        admin_html('Administration', '<p>The administration page is disabled. To enable it, open <code>index.php</code> and set a password in <code>ADMIN_PASSWORD</code> near the top.</p>', $self);
        return;
    }

    session_name('gallery_admin');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict',
                               'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    session_start();
    $logged = !empty($_SESSION['gallery_admin']);
    $isApi  = $_GET['admin'] === 'api';

    // log out
    if (isset($_GET['logout'])) {
        $_SESSION = [];
        session_destroy();
        header("Location: $self?admin");
        return;
    }

    // log in
    if (!$logged && $_SERVER['REQUEST_METHOD'] === 'POST' && !$isApi) {
        if (hash_equals(ADMIN_PASSWORD, (string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['gallery_admin'] = true;
            $_SESSION['token'] = bin2hex(random_bytes(16));
            header("Location: $self?admin");
            return;
        }
        sleep(2);   // slows down password guessing
        $error = '<p class="err">Wrong password.</p>';
    }

    if (!$logged) {
        if ($isApi) { http_response_code(403); header('Content-Type: application/json'); echo '{"error":"Your session has expired. Reload the page and log in again."}'; return; }
        admin_html('Administration', ($error ?? '') . '
            <form method="post" class="login">
                <label>Password <input type="password" name="password" autofocus required></label>
                <button>Log in</button>
            </form>', $self);
        return;
    }

    // profile forms (add / rename / delete)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isApi && isset($_POST['profile_action'])) {
        $_SESSION['flash'] = hash_equals($_SESSION['token'] ?? '', (string) ($_POST['token'] ?? ''))
            ? profile_admin_action($base, $_POST)
            : 'Invalid request. Please try again.';
        header("Location: $self?admin");
        return;
    }

    // JSON actions used by the page's buttons
    if ($isApi) {
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['token'] ?? '', (string) ($_POST['token'] ?? ''))) {
            http_response_code(403);
            echo '{"error":"Invalid request. Reload the page and try again."}';
            return;
        }
        session_write_close();   // don't block other requests while working
        switch ($_POST['action'] ?? '') {
            case 'stats':  echo json_encode(thumb_stats($base)); break;
            case 'delete': echo json_encode(['deleted' => delete_thumbs($base)]); break;
            case 'clean':  echo json_encode(['deleted' => clean_thumbs($base)]); break;
            case 'build':  echo json_encode(build_thumbs($base, (int) ($_POST['offset'] ?? 0), BATCH_SECONDS)); break;
            default:       http_response_code(400); echo '{"error":"Unknown action"}';
        }
        return;
    }

    $s = thumb_stats($base);
    $token = h($_SESSION['token']);
    $flash = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);

    $rows = '';
    foreach (load_profiles($base) as $id => $name) {
        $f = load_favorites($base, $id);
        $rows .= '<li>
            <form method="post" class="inline">
                <input type="hidden" name="token" value="' . $token . '">
                <input type="hidden" name="id" value="' . h($id) . '">
                <input name="name" value="' . h($name) . '" maxlength="40" required aria-label="Profile name">
                <button name="profile_action" value="rename" class="quiet">Rename</button>
                <button name="profile_action" value="delete" class="danger"
                        onclick="return confirm(\'Delete this profile and its favorites?\')">Delete</button>
            </form>
            <span class="muted">' . plural(count($f['galleries']), 'gallery') . ' · ' . plural(count($f['pictures']), 'picture') . '</span>
        </li>';
    }
    $profilesHtml = '
        <h2>Profiles</h2>
        <p class="hint">Visitors pick one of these names to keep their own favorites. There are no passwords;
           profiles only keep each person’s favorites apart.</p>
        ' . ($flash !== '' ? '<p class="flash">' . h($flash) . '</p>' : '') . '
        ' . (data_writable($base) ? '' : '<p class="err">The web server can’t write to the “' . h(DATA_DIR) . '” folder, so profiles and favorites can’t be saved. Check its permissions.</p>') . '
        ' . ($rows !== '' ? '<ul class="profiles">' . $rows . '</ul>' : '<p class="muted">No profiles yet. While there are none, the gallery works without favorites.</p>') . '
        <form method="post" class="inline add">
            <input type="hidden" name="token" value="' . $token . '">
            <input name="name" maxlength="40" required placeholder="New profile name" aria-label="New profile name">
            <button name="profile_action" value="add">Add profile</button>
        </form>
        <h2>Thumbnails</h2>';

    admin_html('Administration', $profilesHtml . '
        <table class="stats">
            <tr><th>Images</th><td id="s-images">' . $s['images'] . '</td></tr>
            <tr><th>Thumbnails</th><td id="s-thumbs">' . $s['thumbs'] . '</td></tr>
            <tr><th>Missing</th><td id="s-missing">' . $s['missing'] . '</td></tr>
            <tr><th>Obsolete files</th><td id="s-obsolete">' . $s['obsolete'] . '</td></tr>
            <tr><th>Cache size</th><td id="s-bytes">' . human_size($s['bytes']) . '</td></tr>
        </table>
        <div class="actions">
            <button data-mode="missing">Create missing thumbnails</button>
            <button data-mode="clean">Delete obsolete thumbnails</button>
            <button data-mode="all">Recreate all thumbnails</button>
            <button data-mode="delete" class="danger">Delete all thumbnails</button>
        </div>
        <div id="progress" hidden><div class="bar"><span></span></div><p class="msg"></p></div>
        <ul id="failed"></ul>
        <p class="hint">“Obsolete files” are thumbnails of images that were changed, moved or deleted.
           “Delete obsolete thumbnails” removes only those and keeps every thumbnail that is still in use.</p>
        <script>
        (function () {
            var token = ' . json_encode($_SESSION['token']) . ';
            var buttons = document.querySelectorAll(".actions button");
            var box = document.getElementById("progress"), bar = box.querySelector(".bar span"), msg = box.querySelector(".msg");
            var failedList = document.getElementById("failed");
            function api(action, extra) {
                var body = new URLSearchParams(Object.assign({ action: action, token: token }, extra || {}));
                return fetch("?admin=api", { method: "POST", body: body, credentials: "same-origin" })
                    .then(function (r) { return r.json().then(function (j) { if (!r.ok || j.error) throw new Error(j.error || r.statusText); return j; }); });
            }
            function size(b) { var u = ["B","KB","MB","GB"], i = 0; while (b >= 1024 && i < 3) { b /= 1024; i++; } return (i ? b.toFixed(1) : b) + " " + u[i]; }
            function refresh() {
                return api("stats").then(function (s) {
                    ["images","thumbs","missing","obsolete"].forEach(function (k) { document.getElementById("s-" + k).textContent = s[k]; });
                    document.getElementById("s-bytes").textContent = size(s.bytes);
                });
            }
            async function run(mode) {
                var labels = { delete: "Delete all thumbnails?", all: "Delete and recreate all thumbnails? This can take a while." };
                if (labels[mode] && !confirm(labels[mode])) return;
                buttons.forEach(function (b) { b.disabled = true; });
                box.hidden = false; bar.style.width = "0"; failedList.innerHTML = "";
                try {
                    if (mode === "clean") {
                        msg.textContent = "Looking for obsolete thumbnails…";
                        var c = await api("clean");
                        msg.textContent = c.deleted ? "Deleted " + c.deleted + " obsolete thumbnail(s)." : "There were no obsolete thumbnails.";
                        bar.style.width = "100%";
                    } else if (mode !== "missing") {
                        msg.textContent = "Deleting…";
                        var d = await api("delete");
                        msg.textContent = "Deleted " + d.deleted + " thumbnail(s).";
                        bar.style.width = mode === "delete" ? "100%" : "0";
                    }
                    if (mode === "missing" || mode === "all") {
                        var off = 0, created = 0, failed = [], r;
                        do {
                            r = await api("build", { offset: off });
                            off = r.next; created += r.created; failed = failed.concat(r.failed);
                            bar.style.width = (r.total ? 100 * off / r.total : 100) + "%";
                            msg.textContent = "Checked " + off + " of " + r.total + " images · created " + created;
                        } while (!r.done);
                        msg.textContent = "Done. Created " + created + " thumbnail(s)" + (failed.length ? ", " + failed.length + " failed:" : ".");
                        failed.forEach(function (f) { var li = document.createElement("li"); li.textContent = f; failedList.appendChild(li); });
                    }
                    await refresh();
                } catch (e) {
                    msg.textContent = "Error: " + e.message;
                }
                buttons.forEach(function (b) { b.disabled = false; });
            }
            buttons.forEach(function (b) { b.addEventListener("click", function () { run(b.dataset.mode); }); });
        })();
        </script>', $self, true);
}

/** Handles the add / rename / delete profile forms. Returns the message to show. */
function profile_admin_action(string $base, array $p): string {
    $action = (string) ($p['profile_action'] ?? '');
    $id     = (string) ($p['id'] ?? '');
    $name   = trim(preg_replace('/\s+/u', ' ', (string) ($p['name'] ?? '')) ?? '');
    $profiles = load_profiles($base);

    if (!in_array($action, ['add', 'rename', 'delete'], true)) return 'Unknown action.';
    if ($action !== 'add' && !isset($profiles[$id])) return 'That profile no longer exists.';
    if ($action !== 'delete') {
        $len = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($len < 1 || $len > 40) return 'Profile names must have between 1 and 40 characters.';
        foreach ($profiles as $pid => $pn) {
            if ($pid !== $id && strcasecmp(fold($pn), fold($name)) === 0) return "There is already a profile called “{$pn}”.";
        }
    }

    $saved = data_update($base, 'profiles.php', function (array $d) use ($action, $id, $name) {
        $list = is_array($d['profiles'] ?? null) ? $d['profiles'] : [];
        if ($action === 'add')    $list['p' . bin2hex(random_bytes(5))] = $name;
        if ($action === 'rename') $list[$id] = $name;
        if ($action === 'delete') unset($list[$id]);
        $d['profiles'] = (object) $list;
        return $d;
    });
    if ($saved === null) return 'Could not save: the web server can’t write to the “' . DATA_DIR . '” folder.';

    if ($action === 'delete') {
        @unlink(data_dir($base) . '/' . fav_file($id));
        return "Profile “{$profiles[$id]}” deleted.";
    }
    return $action === 'add' ? "Profile “{$name}” created." : "Profile renamed to “{$name}”.";
}

/** "Who's browsing?" page: index.php?profile  (POST chooses a profile and goes back to where the visitor was). */
function profile_page(string $base, string $self): void {
    header('Cache-Control: no-store');
    $profiles = load_profiles($base);
    $return   = (string) ($_REQUEST['return'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_.~%&=+\-\/]*$/', $return) || strpos($return, 'profile') !== false) $return = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $id = (string) ($_POST['id'] ?? '');
        if ($id === 'guest' || isset($profiles[$id])) {
            $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
            setcookie(PROFILE_COOKIE, $id, ['expires' => time() + 10 * 365 * 86400, 'path' => $path,
                                             'samesite' => 'Lax', 'httponly' => true]);
        }
        header('Location: ' . $self . ($return !== '' ? "?$return" : ''));
        return;
    }

    $current = (string) ($_COOKIE[PROFILE_COOKIE] ?? '');
    if (!$profiles) {
        admin_html("Who’s browsing?", '<p class="muted">There are no profiles yet. An administrator can create them on the administration page.</p>', $self);
        return;
    }
    $buttons = '';
    foreach ($profiles as $id => $name) {
        $initial = function_exists('mb_substr') ? mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8') : strtoupper($name[0]);
        $hue = hexdec(substr(md5($id), 0, 2)) * 360 / 256;
        $buttons .= '<button name="id" value="' . h($id) . '"' . ($id === $current ? ' class="current"' : '') . '>
            <span class="avatar" style="background:hsl(' . round($hue) . ' 55% 45%)">' . h($initial) . '</span>
            <span class="who-name">' . h($name) . '</span></button>';
    }
    admin_html("Who’s browsing?", '
        <form method="post" class="who">
            <input type="hidden" name="return" value="' . h($return) . '">
            <div class="who-grid">' . $buttons . '</div>
            <button name="id" value="guest" class="quiet guest">Browse without a profile</button>
        </form>
        <p class="hint">Your choice is remembered on this device. Favorites are saved for each profile,
           so you’ll see the same ones on any device where you choose the same name.</p>', $self);
}

function admin_html(string $title, string $body, string $self, bool $logout = false): void { ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title) ?> · <?= h(PAGE_TITLE) ?></title>
<style>
    :root { --bg: #f4f4f2; --card: #fff; --text: #222; --muted: #777; --line: #ddd; --accent: #2a6df4; --danger: #c62828; }
    @media (prefers-color-scheme: dark) {
        :root { --bg: #161616; --card: #222; --text: #eee; --muted: #999; --line: #333; --accent: #7aa7ff; --danger: #ef6c6c; }
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--bg); color: var(--text); font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
    .wrap { max-width: 640px; margin: 0 auto; padding: 24px 16px 40px; }
    .top { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; font-size: .9rem; }
    .top a { color: var(--accent); text-decoration: none; }
    h1 { font-size: 1.5rem; font-weight: 600; margin: 8px 0 20px; }
    .stats { border-collapse: collapse; background: var(--card); border: 1px solid var(--line); border-radius: 8px; margin-bottom: 20px; min-width: 260px; }
    .stats th, .stats td { padding: 8px 14px; border-bottom: 1px solid var(--line); text-align: left; }
    .stats tr:last-child th, .stats tr:last-child td { border-bottom: 0; }
    .stats th { font-weight: 500; color: var(--muted); }
    .stats td { text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; }
    .actions { display: flex; flex-wrap: wrap; gap: 10px; }
    button { font: inherit; padding: 9px 16px; border-radius: 6px; border: 1px solid var(--accent); background: var(--accent); color: #fff; cursor: pointer; }
    button.danger { background: transparent; border-color: var(--danger); color: var(--danger); }
    button:disabled { opacity: .5; cursor: default; }
    #progress { margin-top: 20px; }
    .bar { height: 8px; background: var(--line); border-radius: 4px; overflow: hidden; }
    .bar span { display: block; height: 100%; width: 0; background: var(--accent); transition: width .2s; }
    .msg { margin: 8px 0 0; }
    #failed { color: var(--danger); font-size: .85rem; }
    .hint { color: var(--muted); font-size: .85rem; margin-top: 24px; }
    .err { color: var(--danger); }
    .login { display: flex; gap: 10px; align-items: end; flex-wrap: wrap; }
    .login input { font: inherit; padding: 8px 10px; border: 1px solid var(--line); border-radius: 6px; background: var(--card); color: var(--text); display: block; margin-top: 4px; }
    code { background: var(--card); border: 1px solid var(--line); border-radius: 4px; padding: 1px 5px; }
    h2 { font-size: 1.1rem; font-weight: 600; margin: 32px 0 8px; }
    h1 + h2 { margin-top: 0; }
    .muted { color: var(--muted); font-size: .85rem; }
    .flash { background: var(--card); border: 1px solid var(--accent); border-radius: 6px; padding: 8px 12px; }
    button.quiet { background: transparent; color: var(--accent); }
    .inline { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .inline input { font: inherit; padding: 7px 10px; border: 1px solid var(--line); border-radius: 6px;
                    background: var(--card); color: var(--text); flex: 1 1 160px; min-width: 0; }
    .inline button { padding: 7px 12px; }
    .profiles { list-style: none; padding: 0; margin: 12px 0 16px; }
    .profiles li { background: var(--card); border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; margin-bottom: 8px; }
    .profiles .muted { display: block; margin-top: 6px; }
    .add { margin: 12px 0 4px; }
    .who-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 14px; margin-bottom: 20px; }
    .who-grid button { display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 18px 10px;
                       background: var(--card); color: var(--text); border: 1px solid var(--line); border-radius: 10px; }
    .who-grid button:hover, .who-grid button:focus-visible { border-color: var(--accent); outline: none; }
    .who-grid button.current { border: 2px solid var(--accent); }
    .avatar { width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
              color: #fff; font-size: 1.6rem; font-weight: 600; }
    .who-name { font-weight: 500; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .guest { border-color: var(--line); }
</style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <a href="<?= $self ?>">← <?= h(PAGE_TITLE) ?></a>
        <?php if ($logout): ?><a href="<?= $self ?>?admin&amp;logout">Log out</a><?php endif; ?>
    </div>
    <h1><?= h($title) ?></h1>
    <?= $body ?>
</div>
</body>
</html>
<?php }

// ---------------------------------------------------------------- thumbnail endpoint
if (isset($_GET['thumb'])) {
    $relFile = (string) $_GET['thumb'];
    $dir     = safe_path(dirname($relFile), $BASE);
    $file    = safe_name(basename($relFile));
    $src     = ($dir !== null && $file !== null && strpos($relFile, '/') !== false) ? "$BASE/$dir/$file" : null;

    if (!$src || !is_file($src) || !is_image($file)) {
        http_response_code(404);
        exit;
    }

    header('Cache-Control: public, max-age=604800');

    $cacheDir  = "$BASE/" . THUMB_DIR;
    $cacheFile = thumb_cache_path($BASE, "$dir/$file");

    if (is_file($cacheFile)) {
        header('Content-Type: image/jpeg');
        readfile($cacheFile);
        exit;
    }

    $img = make_thumbnail($src);
    if (!$img) {                       // GD missing or format unsupported: send the original
        header('Content-Type: ' . mime_for($file));
        readfile($src);
        exit;
    }

    if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755);
    header('Content-Type: image/jpeg');
    if (is_dir($cacheDir) && is_writable($cacheDir) && imagejpeg($img, $cacheFile, 82)) {
        readfile($cacheFile);
    } else {
        imagejpeg($img, null, 82);
    }
    imagedestroy($img);
    exit;
}

/** Returns a GD image scaled to THUMB_SIZE height (aspect ratio kept), or null if it can't be done. */
function make_thumbnail(string $src) {
    if (!function_exists('imagecreatetruecolor')) return null;
    @ini_set('memory_limit', '512M');   // big photos need room to be decoded

    $info = @getimagesize($src);
    if (!$info) return null;
    [$w, $h, $type] = $info;

    switch ($type) {
        case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($src); break;
        case IMAGETYPE_PNG:  $im = @imagecreatefrompng($src);  break;
        case IMAGETYPE_GIF:  $im = @imagecreatefromgif($src);  break;
        case IMAGETYPE_WEBP: $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false; break;
        case IMAGETYPE_BMP:  $im = function_exists('imagecreatefrombmp')  ? @imagecreatefrombmp($src)  : false; break;
        default: $im = false;
    }
    if (!$im) return null;

    // Respect camera rotation stored in EXIF (JPEG photos from phones).
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($src);
        $rot  = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($rot) {
            $r = imagerotate($im, $rot, 0);
            if ($r) { imagedestroy($im); $im = $r; $w = imagesx($im); $h = imagesy($im); }
        }
    }

    // Fixed height, width follows the image (capped for very wide panoramas); never upscale.
    $scale = min(THUMB_SIZE / $h, (THUMB_SIZE * 4) / $w, 1);
    $tw = max(1, (int) round($w * $scale));
    $th = max(1, (int) round($h * $scale));

    $thumb = imagecreatetruecolor($tw, $th);
    imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255)); // white behind transparency
    imagecopyresampled($thumb, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
    imagedestroy($im);
    return $thumb;
}

// ---------------------------------------------------------------- page data
$selfRaw = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
$self    = h($selfRaw);
$query   = (string) ($_SERVER['QUERY_STRING'] ?? '');

// Profile: once profiles exist, visitors choose one (or "without a profile") before browsing.
$profiles = load_profiles($BASE);
$cookieId = (string) ($_COOKIE[PROFILE_COOKIE] ?? '');
$me       = isset($profiles[$cookieId]) ? ['id' => $cookieId, 'name' => $profiles[$cookieId]] : null;
if ($profiles && !$me && $cookieId !== 'guest') {
    header('Location: ' . $selfRaw . '?profile' . ($query !== '' ? '&return=' . rawurlencode($query) : ''));
    exit;
}
$profileUrl = $self . '?profile' . ($query !== '' ? '&amp;return=' . h(rawurlencode($query)) : '');

// Favorites of the current profile (paths that no longer exist are dropped).
$favG = $favP = null;               // null = no profile, so no star buttons
if ($me) {
    $favs = load_favorites($BASE, $me['id']);
    $liveG = array_values(array_filter($favs['galleries'], fn($p) => safe_path($p, $BASE) === $p));
    $liveP = array_values(array_filter($favs['pictures'],  fn($p) => safe_picture($p, $BASE) === $p));
    if (count($liveG) !== count($favs['galleries']) || count($liveP) !== count($favs['pictures'])) {
        data_update($BASE, fav_file($me['id']), function (array $d) use ($BASE) {
            $d['galleries'] = array_values(array_filter($d['galleries'] ?? [], fn($p) => is_string($p) && safe_path($p, $BASE) === $p));
            $d['pictures']  = array_values(array_filter($d['pictures'] ?? [],  fn($p) => is_string($p) && safe_picture($p, $BASE) === $p));
            return $d;
        });
    }
    $favG = array_flip($liveG);
    $favP = array_flip($liveP);
}
$isFav = fn(?array $set, string $p): ?bool => $set === null ? null : isset($set[$p]);

$showFavs   = $me !== null && isset($_GET['favs']);
$showRecent = !$showFavs && isset($_GET['recent']);
$current    = !$showFavs && !$showRecent && isset($_GET['dir']) ? safe_path((string) $_GET['dir'], $BASE) : null;
$recent     = $showRecent ? recent_galleries($BASE, RECENT_COUNT) : [];

$letter = $_GET['letter'] ?? null;
if ($showFavs || $showRecent || !in_array($letter, $LETTERS, true)) $letter = null;

// Group the top-level folders by letter (needed for the quick-links bar shown on every page).
$groups = [];
foreach (list_dirs($BASE) as $d) $groups[letter_of($d)][] = $d;
$totalDirs = array_sum(array_map('count', $groups));

if ($showFavs)             $title = 'Favorites · ' . $me['name'];
elseif ($showRecent)       $title = 'Recent · ' . PAGE_TITLE;
elseif ($current !== null) $title = basename($current);
elseif ($letter !== null)  $title = PAGE_TITLE . ' · ' . $letter;
else                       $title = PAGE_TITLE;
$hasPhotos = false;   // set below; the full-size viewer is only added to pages with pictures

/** Profile name at the top right, linking to the "Who's browsing?" page. */
$profileChip = function () use ($me, $profiles, $profileUrl): string {
    if (!$profiles) return '';
    return '<a class="who-chip" href="' . $profileUrl . '" title="Change profile">'
         . ($me ? '<span class="dot"></span>' . h($me['name']) : 'Choose profile') . ' <span aria-hidden="true">▾</span></a>';
};

/**
 * Quick-links bar (★ Favorites, Recent, 0-9, A-Z, #). It stays at the top of the screen while
 * scrolling; on phones it is a single row that scrolls sideways. $active: the letter to highlight.
 */
$letterBar = function (?string $active) use ($me, $favG, $favP, $showFavs, $showRecent, $totalDirs, $LETTERS, $groups, $self): string {
    $html = '<div id="bar-top" aria-hidden="true"></div><nav class="letters" aria-label="Quick links">';
    if ($me) {
        $nf = count($favG) + count($favP);
        $html .= '<a class="favs' . ($showFavs ? ' active" aria-current="page' : '') . '" href="' . $self . '?favs"'
               . ' title="Your favorite galleries and pictures"><b>★</b> Favorites' . ($nf ? " ($nf)" : '') . '</a>';
    }
    if ($totalDirs) {
        $html .= '<a class="recent' . ($showRecent ? ' active" aria-current="page' : '') . '" href="' . $self . '?recent"'
               . ' title="Recently added or updated galleries"><b>●</b> Recent</a>';
    }
    foreach ($LETTERS as $L) {
        $n = count($groups[$L] ?? []);
        $html .= $n === 0
            ? '<span title="No folders">' . h($L) . '</span>'
            : '<a href="' . h(letter_url($self, $L)) . '"' . ($L === $active ? ' class="active" aria-current="page"' : '')
              . ' title="' . plural($n, 'folder') . '">' . h($L) . '</a>';
    }
    return $html . '</nav>';
};

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?></title>
<style>
    :root {
        --bg: #f4f4f2; --card: #fff; --text: #222; --muted: #777; --line: #ddd; --accent: #2a6df4; --gold: #f5b301;
        --row: <?= (int) ROW_HEIGHT ?>px;
    }
    @media (prefers-color-scheme: dark) {
        :root { --bg: #161616; --card: #222; --text: #eee; --muted: #999; --line: #333; --accent: #7aa7ff; }
    }
    @media (max-width: 600px) { :root { --row: <?= (int) round(ROW_HEIGHT * 0.66) ?>px; } }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--bg); color: var(--text);
           font: 15px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
    header { padding: 20px 24px 8px; display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
    header > div { min-width: 0; }
    h1 { margin: 0; font-size: 1.5rem; font-weight: 600; display: flex; align-items: center; gap: 8px; }
    h1 a { color: inherit; text-decoration: none; }
    h2 { margin: 0 0 12px; font-size: .8rem; font-weight: 600; letter-spacing: .06em;
         text-transform: uppercase; color: var(--muted); }
    .crumbs { margin: 0 0 4px; font-size: .9rem; color: var(--muted); }
    .crumbs a { color: var(--accent); text-decoration: none; }
    .crumbs a:hover { text-decoration: underline; }
    .count { color: var(--muted); font-size: .9rem; margin-top: 4px; }
    main { padding: 8px 24px 40px; }
    section + section { margin-top: 28px; }
    .none { color: var(--muted); }

    /* current profile */
    .who-chip { flex: none; display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px;
                border: 1px solid var(--line); background: var(--card); color: var(--text); text-decoration: none; font-size: .85rem;
                max-width: 45vw; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .who-chip:hover { border-color: var(--accent); }
    .who-chip .dot { width: 8px; height: 8px; border-radius: 50%; background: var(--accent); flex: none; }

    /* letter index */
    /* the bar sticks to the top of the screen; a shadow appears once the page scrolls under it */
    .letters { display: flex; flex-wrap: wrap; gap: 6px; padding: 8px 24px;
               position: sticky; top: 0; z-index: 5; background: var(--bg); transition: box-shadow .15s; }
    .letters.stuck { box-shadow: 0 1px 0 var(--line), 0 6px 14px rgba(0,0,0,.12); }
    .letters > * { flex: none; }
    @media (max-width: 600px) {
        /* phones: one row that scrolls sideways, so it doesn't cover half the screen */
        .letters { flex-wrap: nowrap; overflow-x: auto; padding: 8px 16px; scrollbar-width: none;
                   -webkit-mask-image: linear-gradient(to right, #000 calc(100% - 28px), transparent);
                           mask-image: linear-gradient(to right, #000 calc(100% - 28px), transparent); }
        .letters::-webkit-scrollbar { display: none; }
        .letters.at-end { -webkit-mask-image: none; mask-image: none; }
    }
    .letters a, .letters span {
        min-width: 2.4em; padding: 6px 8px; text-align: center; border-radius: 6px;
        border: 1px solid var(--line); background: var(--card); font-weight: 600; text-decoration: none; }
    .letters a { color: var(--accent); }
    .letters a:hover, .letters a:focus-visible { border-color: var(--accent); outline: none; }
    .letters a.active { background: var(--accent); border-color: var(--accent); color: var(--card); }
    .letters span { color: var(--muted); opacity: .45; }
    .letters .favs, .letters .recent { color: var(--text); padding-inline: 12px; }
    .letters .recent { margin-right: 8px; }
    .letters .favs b { color: var(--gold); }
    .letters .recent b { color: var(--accent); }
    .letters .active b { color: inherit; }

    /* justified rows: every card in a row has the same height, widths follow each image's ratio */
    .grid { display: flex; flex-wrap: wrap; gap: 12px; }
    .grid::after { content: ""; flex-grow: 1000000; }      /* keeps the last row from stretching */
    .item { position: relative; flex-basis: calc(var(--r) * var(--row)); flex-shrink: 1; min-width: 0;
            max-width: min(100%, calc(var(--r) * var(--row) * <?= (float) ROW_STRETCH ?>));
            transition: transform .12s; }
    .item:hover, .item:focus-within { transform: translateY(-2px); }
    .card { display: block; height: 100%; background: var(--card); border: 1px solid var(--line); border-radius: 8px;
            overflow: hidden; color: inherit; text-decoration: none; transition: box-shadow .12s; }
    .item:hover .card, .card:focus-visible { box-shadow: 0 6px 18px rgba(0,0,0,.15); outline: none; }
    .thumb { aspect-ratio: var(--r); display: flex; align-items: center; justify-content: center;
             background: var(--line); overflow: hidden; }
    .thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .thumb .empty { color: var(--muted); font-size: 2.5rem; }
    .label { padding: 6px 10px; font-size: .85rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .label .sub { color: var(--muted); font-size: .75rem; overflow: hidden; text-overflow: ellipsis; }

    /* favorite stars */
    .star { border: 0; cursor: pointer; font: inherit; line-height: 1; padding: 0; }
    .item .star { position: absolute; top: 6px; right: 6px; width: 32px; height: 32px; border-radius: 50%;
                  background: rgba(0,0,0,.45); color: #fff; font-size: 19px; opacity: 0; transition: opacity .12s, transform .12s; }
    .item:hover .star, .item .star:focus-visible, .item .star.on { opacity: 1; }
    .item .star:hover { transform: scale(1.12); }
    .star.on { color: var(--gold); }
    @media (hover: none) { .item .star { opacity: .85; } }
    h1 .star { background: none; font-size: 1.5rem; color: var(--muted); }
    h1 .star.on { color: var(--gold); }
    #toast { position: fixed; left: 50%; bottom: 20px; transform: translateX(-50%); background: #333; color: #fff;
             padding: 10px 16px; border-radius: 8px; font-size: .9rem; z-index: 20; display: none; max-width: 90vw; }

    /* lightbox */
    #lb { position: fixed; inset: 0; background: rgba(0,0,0,.92); display: none;
          align-items: center; justify-content: center; z-index: 10; }
    #lb.open { display: flex; }
    #lb img { max-width: 100vw; max-height: 100vh; object-fit: contain; }
    #lb button { position: absolute; background: none; border: 0; color: #fff; font-size: 2.2rem;
                 cursor: pointer; padding: 12px 18px; opacity: .75; }
    #lb button:hover { opacity: 1; }
    #lb .close { top: 4px; right: 8px; }
    #lb .star { top: 10px; right: 64px; font-size: 1.8rem; }
    #lb .star.on { color: var(--gold); opacity: 1; }
    #lb .prev { left: 4px; top: 50%; transform: translateY(-50%); }
    #lb .next { right: 4px; top: 50%; transform: translateY(-50%); }
    #lb .cap { position: absolute; bottom: 10px; left: 0; right: 0; text-align: center;
               color: #ccc; font-size: .85rem; }
    #lb .cap a { color: #ccc; }
</style>
</head>
<body>

<?php if ($current === null): ?>
    <header>
        <div>
            <?php if ($showFavs): ?>
                <h1>★ Favorites</h1>
                <div class="count"><?= h($me['name']) ?> · <?= plural(count($favG), 'gallery') ?> · <?= plural(count($favP), 'picture') ?></div>
            <?php elseif ($showRecent): ?>
                <h1>Recent</h1>
                <div class="count">The most recently added or updated galleries, newest first</div>
            <?php else: ?>
                <h1><a href="<?= $self ?>"><?= h(PAGE_TITLE) ?></a></h1>
                <div class="count">
                    <?= plural($totalDirs, 'folder') ?>
                    <?php if ($letter !== null): $n = count($groups[$letter] ?? []); ?>
                        · <?= $n ?> under “<?= h($letter) ?>”
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?= $profileChip() ?>
    </header>

    <?= $letterBar($letter) ?>

    <main>
    <?php if ($showFavs): ?>
        <?php if (!$favG && !$favP): ?>
            <p class="none">No favorites yet. Use the ☆ button on any gallery or picture to add it here.</p>
        <?php endif; ?>
        <?php if ($favG): ?>
            <section>
                <h2>Galleries</h2>
                <div class="grid">
                <?php foreach (array_keys($favG) as $g) folder_card($self, $BASE, (string) $g, true); ?>
                </div>
            </section>
        <?php endif; ?>
        <?php if ($favP): $hasPhotos = true; ?>
            <section>
                <h2>Pictures</h2>
                <div class="grid">
                <?php foreach (array_keys($favP) as $p) photo_card($BASE, (string) $p, true, str_replace('/', ' › ', dirname((string) $p))); ?>
                </div>
            </section>
        <?php endif; ?>
    <?php elseif ($totalDirs === 0): ?>
        <p class="none">There are no subdirectories here.</p>
    <?php elseif ($showRecent): ?>
        <?php if (!$recent): ?>
            <p class="none">There are no galleries with pictures yet.</p>
        <?php else: ?>
            <div class="grid">
            <?php foreach ($recent as $g => $t):
                $g = (string) $g;
                $where = strpos($g, '/') !== false ? ' · ' . str_replace('/', ' › ', dirname($g)) : '';
                folder_card($self, $BASE, $g, $isFav($favG, $g), ucfirst(time_ago($t)) . $where);
            endforeach; ?>
            </div>
        <?php endif; ?>
    <?php elseif ($letter === null): ?>
        <p class="none">Choose a letter to see its galleries, <?= $me ? '★ Favorites to see yours, ' : '' ?>or Recent to see the newest.</p>
    <?php elseif (empty($groups[$letter])): ?>
        <p class="none">There are no folders under “<?= h($letter) ?>”.</p>
    <?php else: ?>
        <div class="grid">
        <?php foreach ($groups[$letter] as $d) folder_card($self, $BASE, $d, $isFav($favG, $d)); ?>
        </div>
    <?php endif; ?>
    </main>

<?php else: ?>
    <?php
    $abs   = "$BASE/$current";
    $subs  = list_dirs($abs);
    $imgs  = list_images($abs);
    $parts = explode('/', $current);
    $top   = letter_of($parts[0]);
    $hasPhotos = (bool) $imgs;
    ?>
    <header>
        <div>
            <p class="crumbs">
                <a href="<?= $self ?>"><?= h(PAGE_TITLE) ?></a> ›
                <a href="<?= h(letter_url($self, $top)) ?>"><?= h($top) ?></a>
                <?php for ($i = 0; $i < count($parts) - 1; $i++): ?>
                    › <a href="<?= h(dir_url($self, implode('/', array_slice($parts, 0, $i + 1)))) ?>"><?= h($parts[$i]) ?></a>
                <?php endfor; ?>
            </p>
            <h1><?= h(end($parts)) ?><?= $favG === null ? '' : star_button('gallery', $current, isset($favG[$current])) ?></h1>
            <div class="count">
                <?= implode(' · ', array_filter([$imgs || !$subs ? plural(count($imgs), 'image') : '',
                                                 $subs ? plural(count($subs), 'folder') : ''])) ?>
            </div>
        </div>
        <?= $profileChip() ?>
    </header>
    <?= $letterBar($top) ?>
    <main>
    <?php if (!$imgs && !$subs): ?>
        <p class="none">This folder has no images.</p>
    <?php endif; ?>

    <?php if ($subs): ?>
        <section>
            <?php if ($imgs): ?><h2>Folders</h2><?php endif; ?>
            <div class="grid">
            <?php foreach ($subs as $s) folder_card($self, $BASE, "$current/$s", $isFav($favG, "$current/$s")); ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($imgs): ?>
        <section>
            <?php if ($subs): ?><h2>Images</h2><?php endif; ?>
            <div class="grid">
            <?php foreach ($imgs as $f) photo_card($BASE, "$current/$f", $isFav($favP, "$current/$f")); ?>
            </div>
        </section>
    <?php endif; ?>
    </main>
<?php endif; ?>

<?php if ($hasPhotos): ?>
    <div id="lb" role="dialog" aria-modal="true" aria-label="Image viewer">
        <img alt="">
        <?= $favP === null ? '' : '<button type="button" class="star" data-type="picture" data-path="" aria-pressed="false" title="Add this picture to favorites">☆</button>' ?>
        <button class="close" aria-label="Close">×</button>
        <button class="prev" aria-label="Previous">‹</button>
        <button class="next" aria-label="Next">›</button>
        <div class="cap"></div>
    </div>
    <script>
    (function () {
        var links = Array.prototype.slice.call(document.querySelectorAll('a.photo'));
        if (!links.length) return;
        var lb = document.getElementById('lb'), img = lb.querySelector('img'), cap = lb.querySelector('.cap');
        var lbStar = lb.querySelector('.star');
        var cur = 0;
        function show(i) {
            cur = (i + links.length) % links.length;
            var a = links[cur];
            img.src = a.href;
            img.alt = a.querySelector('img').alt;
            cap.innerHTML = '';
            var t = document.createElement('a');
            t.href = a.href; t.target = '_blank'; t.textContent = img.alt;
            cap.appendChild(t);
            cap.appendChild(document.createTextNode('  ·  ' + (cur + 1) + ' / ' + links.length));
            if (lbStar) {
                var cardStar = a.parentNode.querySelector('.star');
                lbStar.dataset.path = a.dataset.path;
                window.galleryStar(lbStar, !!(cardStar && cardStar.classList.contains('on')));
            }
            lb.classList.add('open');
        }
        function close() { lb.classList.remove('open'); img.src = ''; }
        links.forEach(function (a, i) {
            a.addEventListener('click', function (e) {
                if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return; // allow "open in new tab"
                e.preventDefault(); show(i);
            });
        });
        lb.querySelector('.close').onclick = close;
        lb.querySelector('.prev').onclick = function (e) { e.stopPropagation(); show(cur - 1); };
        lb.querySelector('.next').onclick = function (e) { e.stopPropagation(); show(cur + 1); };
        lb.addEventListener('click', function (e) { if (e.target === lb) close(); });
        document.addEventListener('keydown', function (e) {
            if (!lb.classList.contains('open')) return;
            if (e.key === 'Escape') close();
            else if (e.key === 'ArrowLeft') show(cur - 1);
            else if (e.key === 'ArrowRight') show(cur + 1);
            else if ((e.key === 'f' || e.key === 'F') && lbStar) lbStar.click();
        });
    })();
    </script>
<?php endif; ?>

<?php if ($me): ?>
    <div id="toast" role="status"></div>
    <script>
    (function () {
        var toast = document.getElementById('toast'), timer;
        function say(msg) {
            toast.textContent = msg; toast.style.display = 'block';
            clearTimeout(timer); timer = setTimeout(function () { toast.style.display = 'none'; }, 4000);
        }
        // Shows one star button as on/off.
        window.galleryStar = function (b, on) {
            var what = b.dataset.type === 'gallery' ? 'gallery' : 'picture';
            b.classList.toggle('on', on);
            b.textContent = on ? '★' : '☆';
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.title = (on ? 'Remove this ' + what + ' from favorites' : 'Add this ' + what + ' to favorites');
        };
        // Updates every star for the same gallery/picture (card, page title, full-size viewer).
        function setAll(type, path, on) {
            document.querySelectorAll('button.star').forEach(function (b) {
                if (b.dataset.type === type && b.dataset.path === path) window.galleryStar(b, on);
            });
        }
        document.addEventListener('click', function (e) {
            var b = e.target.closest && e.target.closest('button.star');
            if (!b || !b.dataset.path) return;
            e.preventDefault(); e.stopPropagation();
            var type = b.dataset.type, path = b.dataset.path, on = !b.classList.contains('on');
            setAll(type, path, on);                     // show the change right away
            fetch('?fav', { method: 'POST', credentials: 'same-origin',
                            body: new URLSearchParams({ type: type, path: path, on: on ? '1' : '0' }) })
                .then(function (r) { return r.json(); })
                .then(function (j) { if (!j || j.error) throw new Error(j && j.error); })
                .catch(function (err) { setAll(type, path, !on); say(err && err.message ? err.message : 'Could not save the favorite.'); });
        }, true);
    })();
    </script>
<?php endif; ?>

<script>
(function () {
    var bar = document.querySelector('.letters'), top = document.getElementById('bar-top');
    if (!bar) return;
    // Shadow under the bar once the page scrolls beneath it.
    if (top && 'IntersectionObserver' in window) {
        new IntersectionObserver(function (e) { bar.classList.toggle('stuck', !e[0].isIntersecting); }).observe(top);
    }
    // Phones: show the highlighted link, and drop the fade on the right edge once the end is reached.
    function edge() { bar.classList.toggle('at-end', bar.scrollLeft + bar.clientWidth >= bar.scrollWidth - 2); }
    var on = bar.querySelector('.active');
    if (on && bar.scrollWidth > bar.clientWidth) bar.scrollLeft = on.offsetLeft - (bar.clientWidth - on.offsetWidth) / 2;
    bar.addEventListener('scroll', edge, { passive: true });
    window.addEventListener('resize', edge);
    edge();
})();
</script>

</body>
</html>

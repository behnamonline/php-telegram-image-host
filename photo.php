<?php
require __DIR__ . '/config.php';
require __DIR__ . '/transform.php';

/* ======================= توابع کمکی ======================= */

function fail(int $code, string $msg): void {
    header_remove('Cache-Control'); // خطا نباید کش شود
    header_remove('ETag');
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
}

// مقدار عددی با محدوده مجاز
function intParam(string $name, int $min, int $max): ?int {
    if (!isset($_GET[$name]) || $_GET[$name] === '') return null;
    $raw = (string)$_GET[$name];
    if (!ctype_digit($raw)) fail(400, "Invalid {$name}");
    $v = (int)$raw;
    if ($v < $min || $v > $max) fail(400, "{$name} must be between {$min} and {$max}");
    return $v;
}

/* ======================= کش دیسکی ======================= */
// هر فایل کش: <sha1>.<ext>
// حذف به روش LRU است: با هر استفاده زمان فایل به‌روز می‌شود
// و وقتی حجم کل از CACHE_MAX_BYTES بیشتر شد، قدیمی‌ترین‌ها پاک می‌شوند.

function cache_file(string $key, string $format): string {
    return CACHE_DIR . '/' . $key . '.' . $format;
}

// محتوای کش را برمی‌گرداند (و زمان استفاده را به‌روز می‌کند) یا null
function cache_read(string $file): ?string {
    $body = @file_get_contents($file);
    if ($body === false) return null;
    @touch($file);
    return $body;
}

// ذخیره اتمیک؛ فایل بزرگ‌تر از کل سقف اصلاً کش نمی‌شود
function cache_write(string $file, string $body): void {
    if (strlen($body) > CACHE_MAX_BYTES) return;
    if (!is_dir(CACHE_DIR) && !@mkdir(CACHE_DIR, 0755, true) && !is_dir(CACHE_DIR)) return;

    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $body) === false) {
        @unlink($tmp);
        return;
    }
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
    }
}

// پوشه را به سقف حجم برمی‌گرداند (قدیمی‌ترین فایل‌ها اول حذف می‌شوند)
function cache_trim(): void {
    if (!is_dir(CACHE_DIR)) return;
    ignore_user_abort(true);

    // قفل، تا چند درخواست هم‌زمان با هم پاک‌سازی نکنند
    $lock = @fopen(CACHE_DIR . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;

    clearstatcache();
    $files = [];
    $total = 0;

    foreach (new DirectoryIterator(CACHE_DIR) as $f) {
        if ($f->isDot() || !$f->isFile()) continue;
        $name = $f->getFilename();

        // فایل‌های موقتِ جامانده (قدیمی‌تر از ۱ ساعت)
        if (substr($name, -4) === '.tmp') {
            if ($f->getMTime() < time() - 3600) @unlink($f->getPathname());
            continue;
        }
        // فقط فایل‌های کش خودمان
        if (!preg_match('/^[a-f0-9]{40}\.[a-z0-9]+$/', $name)) continue;

        $files[] = ['path' => $f->getPathname(), 'mtime' => $f->getMTime(), 'size' => $f->getSize()];
        $total  += $f->getSize();
    }

    if ($total > CACHE_MAX_BYTES) {
        usort($files, fn($a, $b) => $a['mtime'] <=> $b['mtime']); // قدیمی‌ترین اول
        foreach ($files as $f) {
            if ($total <= CACHE_MAX_BYTES) break;
            if (@unlink($f['path'])) $total -= $f['size'];
        }
    }

    flock($lock, LOCK_UN);
    fclose($lock);
}

// پاسخ را کامل برای کاربر می‌فرستد تا پاک‌سازی کش او را معطل نکند
function finish_response(): void {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) @ob_end_flush();
        flush();
    }
}

/* ======================= شناسه و پسوند ======================= */
// از خود آدرس خوانده می‌شود (نه از query، تا قابل دستکاری نباشد)

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!preg_match('#/images/([A-Za-z0-9]+)\.([A-Za-z0-9]+)$#', (string)$path, $m)) {
    fail(404, 'Not found');
}
$id  = $m[1];
$ext = normalizeExt($m[2]);
if (!isset($MIMES[$ext])) fail(404, 'Not found');

// فرمت خروجی: پیش‌فرض همان پسوند آدرس، یا ?format=
$format = $ext;
if (!empty($_GET['format'])) {
    $format = normalizeExt((string)$_GET['format']);
    if (!isset($MIMES[$format])) fail(400, 'Invalid format. Allowed: ' . implode(', ', array_keys($MIMES)));
}

/* ======================= پارامترهای تبدیل ======================= */

$width  = intParam('width', 1, 4000);
$height = intParam('height', 1, 4000);

$quality = null;
if (isset($_GET['quality']) && $_GET['quality'] !== '') {
    $quality = ($_GET['quality'] === 'auto') ? 'auto' : intParam('quality', 1, 100);
}

$crop = null;
if (!empty($_GET['crop'])) {
    $crop = (string)$_GET['crop'];
    if (!in_array($crop, ['limit', 'fill', 'fit', 'scale', 'thumb', 'crop', 'pad'], true)) {
        fail(400, 'Invalid crop');
    }
} elseif ($width || $height) {
    $crop = 'limit'; // بزرگ‌نمایی نمی‌کند
}

$gravity = null;
if (!empty($_GET['gravity'])) {
    $gravity = (string)$_GET['gravity'];
    if (!in_array($gravity, ['auto', 'face', 'center', 'north', 'south', 'east', 'west'], true)) {
        fail(400, 'Invalid gravity');
    }
}

$parts = [];
if ($crop)    $parts[] = "c_{$crop}";
if ($width)   $parts[] = "w_{$width}";
if ($height)  $parts[] = "h_{$height}";
if ($gravity) $parts[] = "g_{$gravity}";
if ($quality !== null) $parts[] = "q_{$quality}";
$transform = implode(',', $parts);

/* ======================= دیتابیس ======================= */

$stmt = db()->prepare('SELECT file_id, bot_token, format FROM images WHERE id = ?');
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$row) fail(404, 'Image not found');

$origFormat = $row['format'];

/* ======================= هدرها و کش مرورگر ======================= */

$origKey = sha1("orig|{$id}");
$isOriginal = ($transform === '' && $format === $origFormat);
$variantKey = $isOriginal ? $origKey : sha1("{$id}|{$transform}|{$format}");

$etag = '"' . $variantKey . '"';
header('Content-Type: ' . $MIMES[$format]);
header('Cache-Control: public, max-age=31536000, immutable');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');

if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

/* ======================= دریافت از تلگرام ======================= */
// getFile -> file_path -> دانلود. file_path موقتی است، پس هر بار تازه گرفته می‌شود.

function fetch_original(array $row): string {
    $info = tg_call($row['bot_token'], 'getFile', ['file_id' => $row['file_id']]);
    $path = $info['result']['file_path'] ?? '';
    if (empty($info['ok']) || $path === '' || strpos($path, '..') !== false) {
        fail(502, 'Could not fetch image');
    }

    $url = TG_API_BASE . '/file/bot' . $row['bot_token'] . '/'
         . implode('/', array_map('rawurlencode', explode('/', $path)));
    $r = tg_http($url, null, 30);
    if ($r['body'] === false || $r['code'] !== 200) {
        fail($r['code'] === 404 ? 404 : 502, 'Could not fetch image');
    }
    return $r['body'];
}

/* ======================= کش سرور → تلگرام ======================= */

$useCache = CACHE_ENABLED && CACHE_MAX_BYTES > 0;
$variantFile = cache_file($variantKey, $format);

$body = $useCache ? cache_read($variantFile) : null;

if ($body === null) {
    // اول نسخه اصلی از کش، وگرنه از تلگرام
    $origFile = cache_file($origKey, $origFormat);
    $orig = $useCache ? cache_read($origFile) : null;
    if ($orig === null) {
        $orig = fetch_original($row);
        if ($useCache) cache_write($origFile, $orig);
    }

    if ($isOriginal) {
        $body = $orig;
    } else {
        $body = transform_image($orig, $format, $width, $height, $crop, $gravity, $quality);
        if ($useCache) cache_write($variantFile, $body);
    }
}

header('Content-Length: ' . strlen($body));
echo $body;

// بعد از ارسال پاسخ، حجم کش کنترل می‌شود
if ($useCache) {
    finish_response();
    cache_trim();
}

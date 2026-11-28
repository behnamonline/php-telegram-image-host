<?php
// ---- تنظیمات تلگرام ----
// بهتر است از متغیر محیطی بخوانید؛ اگر تنظیم نشده بود مقدار پایین استفاده می‌شود.

$botToken = getenv('TG_BOT_TOKEN') ?: 'your-bot-token';   // توکن ربات از @BotFather
$chatId   = getenv('TG_CHAT_ID')   ?: 'your-chat-id';     // چت/کانال/گروهی که فایل‌ها در آن ذخیره می‌شوند
                                                          // (ربات باید عضو باشد؛ در کانال ادمین)

define('TG_API_BASE', 'https://api.telegram.org');        // برای Local Bot API Server عوض کنید
define('TG_PROXY', '');                                   // اختیاری، مثل 'socks5://127.0.0.1:1080'

// ---- محدودیت‌ها ----

define('MAX_UPLOAD_BYTES', 20 * 1024 * 1024);   // سقف دانلود ربات‌ها از تلگرام ۲۰MB است
define('MAX_PIXELS', 40000000);                 // سقف ابعاد تصویر برای پردازش (۴۰ مگاپیکسل)

// ---- تنظیمات کش دیسکی ----

define('CACHE_ENABLED', true);                  // false = کش خاموش
define('CACHE_DIR', __DIR__ . '/cache');        // پوشه کش
define('CACHE_MAX_BYTES', 10 * 1024 * 1024);    // سقف حجم کل کش (۱۰ مگابایت)

// فرمت‌های مجاز و MIME هرکدام
$MIMES = [
    'jpg'  => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'avif' => 'image/avif',
];

function normalizeExt(string $ext): string {
    $ext = strtolower($ext);
    return $ext === 'jpeg' ? 'jpg' : $ext;
}

// ---- درخواست به API تلگرام ----
// خروجی: ['body' => string|false, 'code' => int, 'error' => string]
// توکن هیچ‌وقت در پیام خطا برگردانده نمی‌شود.
// ---- تشخیص آی‌پی از طریق DNS over HTTPS (برای هاست‌هایی که DNS داخلی‌شان خراب است) ----
// ابتدا dns.google با نام دامنه صدا زده می‌شود؛ اگر خود آن هم resolve نشد،
// مستقیماً به IP گوگل (8.8.8.8 و 8.8.4.4) وصل می‌شویم و با CURLOPT_RESOLVE
// نام dns.google را به آن IP نگاشت می‌کنیم تا گواهی SSL همچنان معتبر بماند.
function resolveDomainViaExternalDNS(string $domain, string $dnsServer = '8.8.8.8'): ?string {
    static $memo = [];
    if (isset($memo[$domain])) {
        return $memo[$domain];
    }

    // کش فایلی کوتاه‌مدت (۵ دقیقه) برای کم کردن تعداد درخواست‌ها
    $cacheFile = sys_get_temp_dir() . '/tgdns_' . md5($domain) . '.txt';
    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 300) {
        $cached = trim((string)@file_get_contents($cacheFile));
        if (filter_var($cached, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $memo[$domain] = $cached;
        }
    }

    $dohUrl = 'https://dns.google/resolve?name=' . urlencode($domain) . '&type=A';
    $attempts = [
        [],                                                  // تلاش عادی
        [CURLOPT_RESOLVE => ['dns.google:443:' . $dnsServer]], // تلاش با IP ثابت
        [CURLOPT_RESOLVE => ['dns.google:443:8.8.4.4']],
    ];

    foreach ($attempts as $extra) {
        $ch = curl_init($dohUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/dns-json'],
        ] + $extra);
        if (TG_PROXY !== '') {
            curl_setopt($ch, CURLOPT_PROXY, TG_PROXY);
        }
        $response = curl_exec($ch);
        curl_close($ch);

        if (!$response) {
            continue;
        }
        $data = json_decode($response, true);
        if (!empty($data['Answer'])) {
            foreach ($data['Answer'] as $record) {
                // type 1 = رکورد A (IPv4)
                if (($record['type'] ?? 0) === 1 && !empty($record['data'])
                    && filter_var($record['data'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    @file_put_contents($cacheFile, $record['data']);
                    return $memo[$domain] = $record['data'];
                }
            }
        }
    }

    return null;
}

function tg_http(string $url, ?array $post = null, int $timeout = 30): array {
    $build = function (?string $ip) use ($url, $post, $timeout) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if ($post !== null) {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = $post;
        }
        if (TG_PROXY !== '') {
            $opts[CURLOPT_PROXY] = TG_PROXY;
        } elseif ($ip !== null) {
            // نام دامنه را به IP پیدا شده نگاشت می‌کنیم؛ SNI و گواهی SSL دست‌نخورده می‌مانند
            $host = parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT)
                ?: (parse_url($url, PHP_URL_SCHEME) === 'http' ? 80 : 443);
            $opts[CURLOPT_RESOLVE] = ["$host:$port:$ip"];
        }
        curl_setopt_array($ch, $opts);
        $body  = curl_exec($ch);
        $errno = curl_errno($ch);
        $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        return ['body' => $body, 'code' => $code, 'error' => $error, 'errno' => $errno];
    };

    $r = $build(null);

    // خطای 6 یعنی Could not resolve host → با DNS خارجی دوباره تلاش می‌کنیم
    if ($r['errno'] === 6 && TG_PROXY === '') {
        $host = parse_url($url, PHP_URL_HOST);
        $ip = $host ? resolveDomainViaExternalDNS($host) : null;
        if ($ip !== null) {
            $r = $build($ip);
        } else {
            $r['error'] = 'DNS resolve failed (system DNS and DoH both failed)';
        }
    }

    return ['body' => $r['body'], 'code' => $r['code'], 'error' => $r['error']];
}

// فراخوانی متد Bot API و برگرداندن آرایه JSON (یا null در صورت خطا)
function tg_call(string $token, string $method, array $params = [], bool $post = false, int $timeout = 30): array {
    $url = TG_API_BASE . '/bot' . $token . '/' . $method;
    if (!$post && $params) {
        $url .= '?' . http_build_query($params);
    }
    $r = tg_http($url, $post ? $params : null, $timeout);
    $json = json_decode((string)$r['body'], true);
    if (!is_array($json)) {
        return ['ok' => false, 'description' => $r['error'] ?: 'Invalid response from Telegram'];
    }
    return $json;
}

// ---- اتصال به SQLite ----
function db(): PDO {
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $pdo = new PDO('sqlite:' . $dir . '/images.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE IF NOT EXISTS images (
        id         TEXT PRIMARY KEY,
        file_id    TEXT NOT NULL,
        bot_token  TEXT NOT NULL,
        format     TEXT NOT NULL,
        width      INTEGER,
        height     INTEGER,
        bytes      INTEGER,
        created_at INTEGER NOT NULL
    )');
    return $pdo;
}
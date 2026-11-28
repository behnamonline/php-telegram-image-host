<?php
require __DIR__ . '/config.php';

$message = '';
$link = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $file = $_FILES['image'] ?? null;

    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        $message = 'لطفاً یک تصویر انتخاب کنید.';
    } elseif ($file['size'] > MAX_UPLOAD_BYTES) {
        $message = 'حجم فایل بیشتر از ' . (MAX_UPLOAD_BYTES / 1024 / 1024) . ' مگابایت است.';
    } else {
        $mime = mime_content_type($file['tmp_name']);
        $ext  = array_search($mime, $MIMES, true);

        if ($ext === false) {
            $message = 'فقط jpg, png, gif, webp, avif مجاز است.';
        } else {
            $id   = bin2hex(random_bytes(5)); // شناسه ۱۰ کاراکتری
            $size = @getimagesize($file['tmp_name']);

            // ارسال به‌صورت document تا تلگرام فشرده‌سازی نکند
            $res = tg_call($botToken, 'sendDocument', [
                'chat_id'              => $chatId,
                'document'             => new CURLFile($file['tmp_name'], $mime, "{$id}.{$ext}"),
                'disable_notification' => 'true',
            ], true, 120);

            $msg = $res['result'] ?? null;

            // فایل با بزرگ‌ترین اندازه: document (اصلی)، در غیر این صورت animation یا آخرین عضو photo
            $tgFile = $msg['document'] ?? $msg['animation'] ?? null;
            if (!$tgFile && !empty($msg['photo']) && is_array($msg['photo'])) {
                $tgFile = end($msg['photo']);
            }

            if (!empty($res['ok']) && !empty($tgFile['file_id'])) {
                $stmt = db()->prepare('INSERT INTO images (id, file_id, bot_token, format, width, height, bytes, created_at)
                                       VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([
                    $id, $tgFile['file_id'], $botToken, $ext,
                    $size[0] ?? null, $size[1] ?? null,
                    $tgFile['file_size'] ?? $file['size'], time(),
                ]);

                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $base   = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
                $link   = "{$base}/images/{$id}.{$ext}";
                $message = 'آپلود موفق بود ✅';
            } else {
                $message = 'خطا: ' . ($res['description'] ?? 'نامشخص');
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>آپلود تصویر</title>
    <style>
        body { font-family: sans-serif; max-width: 560px; margin: 60px auto; padding: 0 16px; }
        button { padding: 8px 16px; margin-top: 12px; cursor: pointer; }
        img { max-width: 100%; margin-top: 16px; border-radius: 8px; }
        code { direction: ltr; display: block; background: #f3f3f3; padding: 6px 8px; margin: 6px 0; word-break: break-all; }
    </style>
</head>
<body>
    <h2>آپلود تصویر</h2>

    <form method="post" enctype="multipart/form-data">
        <input type="file" name="image" accept="image/*" required>
        <br>
        <button type="submit">آپلود</button>
    </form>

    <?php if ($message): ?>
        <p><?= htmlspecialchars($message) ?></p>
    <?php endif; ?>

    <?php if ($link): ?>
        <p>لینک تصویر:</p>
        <code><?= htmlspecialchars($link) ?></code>

        <p>نمونه با پارامتر:</p>
        <code><?= htmlspecialchars($link) ?>?width=250&amp;quality=80&amp;format=webp</code>

        <img src="<?= htmlspecialchars($link) ?>?width=500" alt="uploaded">
    <?php endif; ?>
</body>
</html>

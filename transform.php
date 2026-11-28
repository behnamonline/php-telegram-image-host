<?php
// تبدیل تصویر با GD (تلگرام خودش تبدیل تصویر ندارد، پس روی سرور انجام می‌شود)

// آفست برش/قرارگیری بر اساس gravity؛ $extraX/$extraY فضای اضافه در هر محور است
function gravity_offset(?string $gravity, int $extraX, int $extraY): array {
    $x = intdiv($extraX, 2);
    $y = intdiv($extraY, 2);
    if ($gravity === 'west')  $x = 0;
    if ($gravity === 'east')  $x = $extraX;
    if ($gravity === 'north') $y = 0;
    if ($gravity === 'south') $y = $extraY;
    return [$x, $y];
}

// چرخش بر اساس EXIF (عکس‌های موبایل)
function apply_exif_orientation($im, string $body) {
    if (!function_exists('exif_read_data')) return $im;
    $s = fopen('php://memory', 'r+');
    fwrite($s, $body);
    rewind($s);
    $exif = @exif_read_data($s);
    fclose($s);
    $o = $exif['Orientation'] ?? 1;
    $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
    if ($angle) {
        $rot = imagerotate($im, $angle, 0);
        if ($rot) return $rot;
    }
    return $im;
}

function new_canvas(int $w, int $h, bool $alpha) {
    $c = imagecreatetruecolor($w, $h);
    if ($alpha) {
        imagealphablending($c, false);
        imagesavealpha($c, true);
        imagefill($c, 0, 0, imagecolorallocatealpha($c, 0, 0, 0, 127));
    } else {
        imagefill($c, 0, 0, imagecolorallocate($c, 255, 255, 255));
    }
    return $c;
}

/**
 * @param string          $body    تصویر اصلی
 * @param string          $format  فرمت خروجی (jpg|png|gif|webp|avif)
 * @param int|null        $w,$h    ابعاد درخواستی
 * @param string|null     $crop    limit|fill|fit|scale|thumb|crop|pad
 * @param string|null     $gravity
 * @param int|string|null $quality عدد ۱ تا ۱۰۰ یا 'auto'
 */
function transform_image(string $body, string $format, ?int $w, ?int $h, ?string $crop, ?string $gravity, $quality): string {
    $encoders = ['jpg' => 'imagejpeg', 'png' => 'imagepng', 'gif' => 'imagegif', 'webp' => 'imagewebp', 'avif' => 'imageavif'];
    if (!function_exists($encoders[$format])) {
        fail(501, "Format {$format} is not supported by this server");
    }

    $info = @getimagesizefromstring($body);
    if (!$info) fail(502, 'Invalid image data');
    if ($info[0] * $info[1] > MAX_PIXELS) fail(413, 'Image is too large to process');

    $src = @imagecreatefromstring($body);
    if (!$src) fail(502, 'Could not decode image');
    if (!imageistruecolor($src)) imagepalettetotruecolor($src);
    $src = apply_exif_orientation($src, $body);

    $sw = imagesx($src);
    $sh = imagesy($src);
    $alpha = $format !== 'jpg';
    $hasBoth = $w && $h;

    // مقدار پیش‌فرض: همان اندازه
    $out = null;

    if (!$w && !$h) {
        $out = null; // فقط تغییر فرمت/کیفیت
    } elseif ($crop === 'crop') {
        $cw = min($w ?: $sw, $sw);
        $ch = min($h ?: $sh, $sh);
        [$x, $y] = gravity_offset($gravity, $sw - $cw, $sh - $ch);
        $out = new_canvas($cw, $ch, $alpha);
        imagealphablending($out, !$alpha);
        imagecopy($out, $src, 0, 0, $x, $y, $cw, $ch);
    } elseif (($crop === 'fill' || $crop === 'thumb') && $hasBoth) {
        // ناحیه‌ای از تصویر اصلی با نسبت w:h انتخاب و به w×h تبدیل می‌شود
        if ($sw * $h > $sh * $w) { $rh = $sh; $rw = max(1, (int)round($sh * $w / $h)); }
        else                     { $rw = $sw; $rh = max(1, (int)round($sw * $h / $w)); }
        [$x, $y] = gravity_offset($gravity, $sw - $rw, $sh - $rh);
        $out = new_canvas($w, $h, $alpha);
        imagealphablending($out, !$alpha);
        imagecopyresampled($out, $src, 0, 0, $x, $y, $w, $h, $rw, $rh);
    } else {
        // scale / limit / fit / pad (و fill/thumb با فقط یک بُعد)
        if ($crop === 'scale' && $hasBoth) {
            $tw = $w; $th = $h;
        } else {
            $ratio = $hasBoth ? min($w / $sw, $h / $sh) : ($w ? $w / $sw : $h / $sh);
            if ($crop === 'limit') $ratio = min($ratio, 1);
            $tw = max(1, (int)round($sw * $ratio));
            $th = max(1, (int)round($sh * $ratio));
        }
        if ($crop === 'pad' && $hasBoth) {
            $out = new_canvas($w, $h, $alpha);
            imagealphablending($out, !$alpha);
            imagecopyresampled($out, $src, intdiv($w - $tw, 2), intdiv($h - $th, 2), 0, 0, $tw, $th, $sw, $sh);
        } else {
            $out = new_canvas($tw, $th, $alpha);
            imagealphablending($out, !$alpha);
            imagecopyresampled($out, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);
        }
    }

    if ($out === null) {
        // فقط تبدیل فرمت: روی بوم جدید کپی می‌شود (برای پس‌زمینه سفید jpg)
        $out = new_canvas($sw, $sh, $alpha);
        imagealphablending($out, !$alpha);
        imagecopy($out, $src, 0, 0, 0, 0, $sw, $sh);
    }
    imagedestroy($src);

    // jpg بدون شفافیت است؛ در دیگر فرمت‌ها شفافیت حفظ می‌شود
    if ($alpha) imagesavealpha($out, true);

    $q = is_int($quality) ? $quality : ($quality === 'auto' ? 80 : 90);

    ob_start();
    switch ($format) {
        case 'jpg':  imagejpeg($out, null, $q); break;
        case 'png':  imagepng($out, null, 6);   break; // PNG بدون افت است؛ quality اثری ندارد
        case 'gif':  imagegif($out);            break;
        case 'webp': imagewebp($out, null, $q); break;
        case 'avif': imageavif($out, null, $q); break;
    }
    $data = ob_get_clean();
    imagedestroy($out);
    return (string)$data;
}

<?php
declare(strict_types=1);

/* Library for mls-image.php: smaller WebP copies of offer photos. */

const MAZUR_IMAGE_WIDTHS = ['600', '1000'];
const MAZUR_IMAGE_MAX_PIXELS = 24000000; // larger photos could exceed the PHP memory limit

/** Path of a WebP copy at most $width pixels wide, or null when the original should be sent. */
function mazur_resized_image(string $path, string $width, string $cacheDir): ?string
{
    if (!in_array($width, MAZUR_IMAGE_WIDTHS, true) || !function_exists('imagewebp')) return null;
    $target = $cacheDir . '/' . pathinfo($path, PATHINFO_FILENAME) . '-' . $width . '.webp';
    // Names are content hashes, so a stored copy never goes out of date.
    if (is_file($target)) return $target;
    $info = @getimagesize($path);
    if (!$info || $info[0] <= (int)$width || $info[0] * $info[1] > MAZUR_IMAGE_MAX_PIXELS) return null;
    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0750, true) && !is_dir($cacheDir)) return null;
    $source = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
        IMAGETYPE_PNG => @imagecreatefrompng($path),
        default => false,
    };
    if (!$source) return null;
    $height = max(1, (int)round($info[1] * (int)$width / $info[0]));
    $copy = imagecreatetruecolor((int)$width, $height);
    imagealphablending($copy, false);
    imagesavealpha($copy, true);
    imagecopyresampled($copy, $source, 0, 0, 0, 0, (int)$width, $height, $info[0], $info[1]);
    // Write to a temporary file first, so another request never reads a half-written copy.
    $temporary = @tempnam($cacheDir, '.tmp-');
    if ($temporary === false) return null;
    if (!@imagewebp($copy, $temporary, 74) || !filesize($temporary) || !@rename($temporary, $target)) {
        @unlink($temporary);
        return null;
    }
    return $target;
}

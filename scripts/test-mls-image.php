<?php
declare(strict_types=1);
require __DIR__ . '/../server/mls/public/api/image-resize.php';

function check(bool $ok, string $what): void
{
    if (!$ok) { fwrite(STDERR, "FAIL $what\n"); exit(1); }
    echo "ok   $what\n";
}

$dir = sys_get_temp_dir() . '/mazur-image-' . bin2hex(random_bytes(4));
mkdir($dir);
$cache = $dir . '/resized';
$make = function (string $name, int $w, int $h) use ($dir): string {
    $image = imagecreatetruecolor($w, $h);
    imagefilledrectangle($image, 0, 0, intdiv($w, 2), $h, imagecolorallocate($image, 200, 80, 40));
    str_ends_with($name, '.png') ? imagepng($image, "$dir/$name") : imagejpeg($image, "$dir/$name");
    return "$dir/$name";
};
$photo = $make('a.jpg', 1200, 800);
$copy = mazur_resized_image($photo, '600', $cache);
$info = $copy ? getimagesize($copy) : [0, 0, 0];
check([$info[0], $info[1], $info[2]] === [600, 400, IMAGETYPE_WEBP], 'a JPEG is scaled to a 600 px WebP');
$time = filemtime($copy);
touch($copy, $time - 100);
clearstatcache();
check(mazur_resized_image($photo, '600', $cache) === $copy && filemtime($copy) === $time - 100, 'the stored copy is used again');
check(getimagesize((string)mazur_resized_image($make('b.png', 1100, 550), '1000', $cache))[1] === 500, 'a PNG is scaled');
check(mazur_resized_image($photo, '', $cache) === null, 'no width: original');
foreach (['601', '0600', '600x', '99999', '../600'] as $bad) check(mazur_resized_image($photo, $bad, $cache) === null, "width $bad: original");
check(mazur_resized_image($make('c.jpg', 500, 300), '600', $cache) === null, 'a small photo is not enlarged');
file_put_contents("$dir/d.jpg", 'not an image');
check(mazur_resized_image("$dir/d.jpg", '600', $cache) === null, 'a damaged photo falls back to the original');
check(glob($cache . '/.tmp-*') === [], 'no temporary files are left');
array_map('unlink', [...glob("$cache/*"), ...glob("$dir/*.*")]);
rmdir($cache); rmdir($dir);

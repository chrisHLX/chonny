<?php

/*
 * League of Legends pictures for /lol and the home card (2026-12-29). Riot's own art from Data Dragon,
 * the library it gives third-party sites (docs/lol/plan.md): no logos, and Riot's notice stays on the page.
 * Run from the repo root: php tools/lol-art.php. Writes public/images/lol/*.webp.
 */

$from = 'https://ddragon.leagueoflegends.com/cdn/img/champion';
$to = __DIR__.'/../public/images/lol';
@mkdir($to, 0755, true);

$get = fn (string $path) => imagecreatefromstring(file_get_contents("$from/$path"));
$cut = function (GdImage $img, int $x, int $y, int $w, int $h, int $outW, int $outH) {
    $out = imagecreatetruecolor($outW, $outH);
    imagecopyresampled($out, $img, 0, 0, $x, $y, $outW, $outH, $w, $h);

    return $out;
};
$save = function (GdImage $img, string $name, int $quality = 78) use ($to) {
    imagewebp($img, "$to/$name.webp", $quality);
    printf("%-10s %4dx%-4d %d KB\n", $name, imagesx($img), imagesy($img), filesize("$to/$name.webp") / 1024);
};

// A champion for each role, cut inside the loading picture's dark frame.
$cover = imagecreatetruecolor(1000, 625);
foreach (['Garen' => 'top', 'LeeSin' => 'jungle', 'Ahri' => 'mid', 'Jinx' => 'bot', 'Thresh' => 'support'] as $i => $role) {
    $img = $get("loading/{$i}_0.jpg");
    $save($cut($img, 16, 20, 276, 368, 276, 368), $role);
    $n = array_search($role, ['top', 'jungle', 'mid', 'bot', 'support']);
    imagecopyresampled($cover, $img, $n * 200, 0, 24, 14, 200, 625, 160, 500);
}
$save($cover, 'card');

// The page's top, and a band for each thing that is coming.
$save($cut($get('splash/Thresh_0.jpg'), 0, 0, 1215, 717, 1215, 717), 'hero');
$save($cut($get('splash/Garen_0.jpg'), 0, 60, 1215, 456, 800, 300), 'reviews');
$save($cut($get('splash/Jinx_0.jpg'), 0, 40, 1215, 456, 800, 300), 'improve');

<?php

// Crop the screenshots (storage/app/app-pictures/out, taken at 2x) to the slider's shape and write them
// as WebP into public/images/app, where <x-app-showcase> reads them. Each: [screenshot, top edge in 2x
// pixels]. The tops follow the page's layout, so check them after a redesign. From the repo root:
//   php tools/app-pictures/crop.php            every picture
//   php tools/app-pictures/crop.php card plays only these
ini_set('memory_limit', '1G');   // the full card is a very tall picture
$crops = [
    'card' => ['card', 0],
    'death' => ['card', 4690],      // "The death"
    'basics' => ['basics', 780],    // from the tabs down
    'damage' => ['damage', 780],
    'improve' => ['improve', 0],
    'plays' => ['plays', 780],
    'comp' => ['comp', 0],
    'shuffle' => ['shuffle', 0],
];
foreach (array_intersect_key($crops, $argc > 1 ? array_flip(array_slice($argv, 1)) : $crops) as $key => [$src, $y]) {
    $in = imagecreatefrompng("storage/app/app-pictures/out/{$src}.png");
    $out = imagecreatetruecolor(1600, 1045);
    imagecopyresampled($out, $in, 0, 0, 0, $y, 1600, 1045, 1960, 1280);
    imagewebp($out, "public/images/app/{$key}.webp", 82);
    echo $key, ' ', intdiv(filesize("public/images/app/{$key}.webp"), 1024), " KB\n";
}

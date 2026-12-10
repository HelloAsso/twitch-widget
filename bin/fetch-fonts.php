<?php

/**
 * Télécharge les polices de la charte HelloAsso dans public/fonts/.
 *
 * Elles sont sous licence : on ne les committe pas (repo public), on les récupère à chaque `composer install`
 * (Clever Cloud compris). On les sert depuis l'app plutôt que depuis helloasso.com : les pages ne dépendent pas
 * de helloasso.com à l'affichage, et le CSS garde des noms de fichiers stables quand helloasso.com déplace ou
 * renomme ses polices (ce qui est déjà arrivé : seule la table ci-dessous est alors à mettre à jour).
 *
 * Un échec n'est pas bloquant : le CSS retombe sur Impact / Arial.
 */

const FONTS_BASE_URL = 'https://www.helloasso.com/public-documents/components-fonts/';

// Nom du fichier servi par l'app (référencé dans _app.scss et layout.html.twig) => nom du fichier sur helloasso.com
const FONTS = [
    'ITCFranklinGothic-700.ttf' => 'ITCFranklinGothic-LT-BookCp-Bold.ttf',
    'ABCDiatypeRounded-400.woff2' => 'ABCDiatypeRounded-Regular.woff2',
    'ABCDiatypeRounded-500.woff2' => 'ABCDiatypeRounded-Medium.woff2',
    'ABCDiatypeRounded-500-italic.woff2' => 'ABCDiatypeRounded-MediumItalic.woff2',
    'ABCDiatypeRounded-700.woff2' => 'ABCDiatypeRounded-Bold.woff2',
];

$targetDir = __DIR__ . '/../public/fonts';
if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
    fwrite(STDERR, "[fonts] Impossible de créer $targetDir\n");
    exit(0);
}

$context = stream_context_create(['http' => ['timeout' => 15]]);

foreach (FONTS as $font => $remoteFont) {
    $target = $targetDir . '/' . $font;
    if (is_file($target) && filesize($target) > 0) {
        continue;
    }

    $content = @file_get_contents(FONTS_BASE_URL . $remoteFont, false, $context);
    if ($content === false || $content === '') {
        fwrite(STDERR, "[fonts] Échec du téléchargement de $remoteFont (repli sur les polices système)\n");
        continue;
    }

    file_put_contents($target, $content);
    echo "[fonts] $font téléchargée\n";
}

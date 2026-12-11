<?php

namespace App\Services;

/**
 * Cache disque des images du compteur.
 *
 * Un email envoyé à plusieurs milliers de personnes provoque une rafale d'ouvertures : sans cache, chacune
 * redessinerait l'image. Le dossier est éphémère (dossier temporaire du système), ce qui suffit pour un
 * cache de quelques secondes. Une erreur d'écriture ou de lecture ne doit jamais bloquer l'affichage :
 * on redessine simplement l'image.
 */
class CounterImageCache
{
    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? sys_get_temp_dir() . '/helloasso-stream-counter';
    }

    /** Image en cache si elle a moins de `$ttl` secondes, sinon null. */
    public function get(string $key, int $ttl): ?string
    {
        if ($ttl <= 0) {
            return null;
        }

        $file = $this->path($key);
        $modifiedAt = @filemtime($file);
        if ($modifiedAt === false || time() - $modifiedAt >= $ttl) {
            return null;
        }

        $content = @file_get_contents($file);

        return ($content === false || $content === '') ? null : $content;
    }

    public function put(string $key, string $content): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            return;
        }

        // Écriture dans un fichier temporaire puis renommage : un lecteur ne voit jamais une image tronquée
        $temporary = @tempnam($this->directory, 'tmp');
        if ($temporary === false) {
            return;
        }

        if (@file_put_contents($temporary, $content) === false) {
            @unlink($temporary);
            return;
        }

        @chmod($temporary, 0644);
        if (!@rename($temporary, $this->path($key))) {
            @unlink($temporary);
        }
    }

    /** La clé est hachée : elle contient un identifiant venu de l'URL, jamais un chemin. */
    private function path(string $key): string
    {
        return $this->directory . '/' . sha1($key) . '.png';
    }
}

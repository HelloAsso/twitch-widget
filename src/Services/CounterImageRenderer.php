<?php

namespace App\Services;

use App\Models\WidgetCard;
use GdImage;
use RuntimeException;

/**
 * Dessine le compteur de collecte en PNG pour les emails.
 *
 * Un email ne peut pas embarquer le widget carte (ni iframe, ni JS) : il charge à la place une image dont
 * l'URL est servie par l'app, et qui est redessinée à chaque ouverture. Le rendu reprend le texte et les
 * couleurs du widget carte configuré (fond, barre, tag), sans la photo.
 *
 * Le PNG est livré en 2x (écrans retina) pour une largeur d'affichage de 600 px. Il est dessiné deux fois
 * plus grand puis réduit : GD ne lisse pas les formes, la réduction adoucit les arrondis.
 * Les coins arrondis sont transparents.
 */
class CounterImageRenderer
{
    /** Largeur d'affichage, en pixels CSS. */
    public const DISPLAY_WIDTH = 600;
    /** Le PNG livré fait DISPLAY_WIDTH x OUTPUT_SCALE de large. */
    private const OUTPUT_SCALE = 2;
    /** Facteur de suréchantillonnage avant réduction. */
    private const SUPERSAMPLE = 2;

    /** GD compte la taille des polices en points à 96 dpi : 1 px = 0,75 pt. */
    private const POINTS_PER_PIXEL = 0.75;

    private const PADDING = 32;
    private const RADIUS = 16;
    private const BAR_HEIGHT = 12;

    private string $fontDir;

    public function __construct(?string $fontDir = null)
    {
        $this->fontDir = $fontDir ?? dirname(__DIR__, 2) . '/resources/fonts';
    }

    /**
     * @param int|null $amountCents  Montant collecté en centimes (départ compris), null si inconnu : l'image
     *                               n'affiche alors ni montant ni jauge
     * @param int      $goalEuros    Objectif actif en euros, 0 si aucun objectif n'est défini (pas de jauge)
     * @param bool     $allGoalsReached Tous les objectifs sont atteints
     * @param string   $title        Titre affiché sous le tag
     * @param WidgetCard $style      Textes (tag) et couleurs du widget carte
     * @return string Contenu du fichier PNG
     */
    public function render(
        ?int $amountCents,
        int $goalEuros,
        int $donors,
        bool $allGoalsReached,
        string $title,
        WidgetCard $style,
    ): string {
        if (!function_exists('imagettftext')) {
            throw new RuntimeException('L\'extension GD avec FreeType est requise pour dessiner le compteur.');
        }

        $regular = $this->fontDir . '/DejaVuSans.ttf';
        $bold = $this->fontDir . '/DejaVuSans-Bold.ttf';
        foreach ([$regular, $bold] as $font) {
            if (!is_file($font)) {
                throw new RuntimeException("Police introuvable : $font");
            }
        }

        $background = $this->rgb($style->background_color, '#ffffff');
        $text = $this->rgb($style->text_color, '#101010');
        $muted = $this->mix($text, $background, 0.35);
        $border = $this->mix($text, $background, 0.12);
        $barFill = $this->rgb($style->bar_color, '#4a8100');
        $barTrack = $this->rgb($style->bar_background_color, '#cdced0');
        $tagText = $this->rgb($style->tag_color, '#572a37');
        $tagBackground = $this->rgb($style->tag_background_color, '#f1edff');

        $k = self::OUTPUT_SCALE * self::SUPERSAMPLE;
        $innerWidth = self::DISPLAY_WIDTH - 2 * self::PADDING;
        $tag = mb_strtoupper(trim($style->tag));
        $title = trim($title);
        $hasAmount = $amountCents !== null;
        $hasGoal = $hasAmount && $goalEuros > 0;

        // Hauteur : on additionne les blocs affichés
        $height = self::PADDING;
        $height += $tag !== '' ? 24 + 12 : 0;
        $height += $title !== '' ? 28 + 10 : 0;
        $height += $hasAmount ? 52 + ($hasGoal ? 14 : 0) : 20;
        $height += $hasGoal ? self::BAR_HEIGHT + 10 + 18 : 0;
        $height += self::PADDING;

        $canvas = imagecreatetruecolor(self::DISPLAY_WIDTH * $k, $height * $k);
        if ($canvas === false) {
            throw new RuntimeException('Impossible de créer l\'image.');
        }

        // Fond transparent, mais de la couleur de la carte : sans cela la réduction fait un liseré sombre aux coins
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefilledrectangle($canvas, 0, 0, self::DISPLAY_WIDTH * $k - 1, $height * $k - 1, $this->alloc($canvas, $background, 127));
        imagealphablending($canvas, true);

        // Carte : bordure puis fond, inset de 1 px
        $this->roundedRect($canvas, 0, 0, self::DISPLAY_WIDTH, $height, self::RADIUS, $this->alloc($canvas, $border), $k);
        $this->roundedRect($canvas, 1, 1, self::DISPLAY_WIDTH - 1, $height - 1, self::RADIUS - 1, $this->alloc($canvas, $background), $k);

        $left = self::PADDING;
        $right = self::DISPLAY_WIDTH - self::PADDING;
        $y = self::PADDING;

        if ($tag !== '') {
            $tagWidth = $this->textWidth(11, $bold, $tag) + 28;
            $this->roundedRect($canvas, $left, $y, $left + $tagWidth, $y + 24, 12, $this->alloc($canvas, $tagBackground), $k);
            $this->drawText($canvas, 11, $left + 14, $y + 16, $this->alloc($canvas, $tagText), $bold, $tag, $k);
            $y += 24 + 12;
        }

        if ($title !== '') {
            $this->drawText($canvas, 22, $left, $y + 22, $this->alloc($canvas, $text), $bold, $this->truncate($title, 22, $bold, $innerWidth), $k);
            $y += 28 + 10;
        }

        if (!$hasAmount) {
            $this->drawText($canvas, 15, $left, $y + 16, $this->alloc($canvas, $muted), $regular, 'Suivez l’avancement de la collecte', $k);

            return $this->export($canvas, $height, $background);
        }

        $amountBaseline = $y + 40;
        $this->drawText($canvas, 44, $left, $amountBaseline, $this->alloc($canvas, $text), $bold, $this->formatEuros($amountCents / 100), $k);

        if ($hasGoal) {
            $goalLabel = 'sur ' . $this->formatEuros($goalEuros);
            $this->drawText($canvas, 15, $right - $this->textWidth(15, $regular, $goalLabel), $amountBaseline, $this->alloc($canvas, $muted), $regular, $goalLabel, $k);
            $y += 52 + 14;

            $percentage = min(100, (int) round($amountCents / 100 / $goalEuros * 100));
            $fillWidth = max(self::BAR_HEIGHT, (int) round($innerWidth * $percentage / 100));
            $this->roundedRect($canvas, $left, $y, $right, $y + self::BAR_HEIGHT, self::BAR_HEIGHT / 2, $this->alloc($canvas, $barTrack), $k);
            $this->roundedRect($canvas, $left, $y, $left + $fillWidth, $y + self::BAR_HEIGHT, self::BAR_HEIGHT / 2, $this->alloc($canvas, $barFill), $k);
            $y += self::BAR_HEIGHT + 10;

            $caption = $allGoalsReached ? 'Objectif atteint, merci !' : "$percentage\u{00A0}% de l’objectif";
            $this->drawText($canvas, 13, $left, $y + 14, $this->alloc($canvas, $text), $bold, $caption, $k);

            if ($donors > 0) {
                $donorsLabel = number_format($donors, 0, ',', "\u{00A0}") . ($donors > 1 ? ' donateurs' : ' donateur');
                $this->drawText($canvas, 13, $right - $this->textWidth(13, $regular, $donorsLabel), $y + 14, $this->alloc($canvas, $muted), $regular, $donorsLabel, $k);
            }
        } elseif ($donors > 0) {
            $donorsLabel = number_format($donors, 0, ',', "\u{00A0}") . ($donors > 1 ? ' donateurs' : ' donateur');
            $this->drawText($canvas, 15, $right - $this->textWidth(15, $regular, $donorsLabel), $amountBaseline, $this->alloc($canvas, $muted), $regular, $donorsLabel, $k);
        }

        return $this->export($canvas, $height, $background);
    }

    /**
     * Réduit le canevas à la taille livrée et l'encode en PNG.
     *
     * @param array{int, int, int} $background
     */
    private function export(GdImage $canvas, int $height, array $background): string
    {
        $width = self::DISPLAY_WIDTH * self::OUTPUT_SCALE;
        $outHeight = $height * self::OUTPUT_SCALE;

        $out = imagecreatetruecolor($width, $outHeight);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefilledrectangle($out, 0, 0, $width - 1, $outHeight - 1, $this->alloc($out, $background, 127));
        imagecopyresampled($out, $canvas, 0, 0, 0, 0, $width, $outHeight, imagesx($canvas), imagesy($canvas));

        ob_start();
        imagepng($out, null, 9);
        $png = (string) ob_get_clean();

        if ($png === '') {
            throw new RuntimeException('Impossible d\'encoder l\'image en PNG.');
        }

        return $png;
    }

    /** Rectangle aux coins arrondis, coordonnées en pixels d'affichage. */
    private function roundedRect(GdImage $im, float $x1, float $y1, float $x2, float $y2, float $radius, int $color, int $k): void
    {
        [$x1, $y1, $x2, $y2, $radius] = [$x1 * $k, $y1 * $k, $x2 * $k - 1, $y2 * $k - 1, $radius * $k];
        $radius = (int) min($radius, ($x2 - $x1) / 2, ($y2 - $y1) / 2);
        $diameter = $radius * 2;

        imagefilledrectangle($im, (int) $x1 + $radius, (int) $y1, (int) $x2 - $radius, (int) $y2, $color);
        imagefilledrectangle($im, (int) $x1, (int) $y1 + $radius, (int) $x2, (int) $y2 - $radius, $color);
        imagefilledellipse($im, (int) $x1 + $radius, (int) $y1 + $radius, $diameter, $diameter, $color);
        imagefilledellipse($im, (int) $x2 - $radius, (int) $y1 + $radius, $diameter, $diameter, $color);
        imagefilledellipse($im, (int) $x1 + $radius, (int) $y2 - $radius, $diameter, $diameter, $color);
        imagefilledellipse($im, (int) $x2 - $radius, (int) $y2 - $radius, $diameter, $diameter, $color);
    }

    /** Écrit un texte ; `$baseline`, `$x` et `$size` (hauteur d'em) en pixels d'affichage. */
    private function drawText(GdImage $im, float $size, float $x, float $baseline, int $color, string $font, string $text, int $k): void
    {
        imagettftext($im, $size * $k * self::POINTS_PER_PIXEL, 0, (int) round($x * $k), (int) round($baseline * $k), $color, $font, $text);
    }

    /** Largeur d'un texte en pixels d'affichage. */
    private function textWidth(float $size, string $font, string $text): float
    {
        $k = self::OUTPUT_SCALE * self::SUPERSAMPLE;
        $box = imagettfbbox($size * $k * self::POINTS_PER_PIXEL, 0, $font, $text);

        return $box === false ? 0.0 : ($box[2] - $box[0]) / $k;
    }

    /** Coupe un texte trop long avec une ellipse. */
    private function truncate(string $text, float $size, string $font, float $maxWidth): string
    {
        if ($this->textWidth($size, $font, $text) <= $maxWidth) {
            return $text;
        }

        while ($text !== '' && $this->textWidth($size, $font, $text . '…') > $maxWidth) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text) . '…';
    }

    /** « 1 250 € », espace insécable pour ne pas casser le montant. */
    private function formatEuros(float|int $euros): string
    {
        return number_format((int) round($euros), 0, ',', "\u{00A0}") . "\u{00A0}€";
    }

    /**
     * Couleur CSS hexadécimale (#rgb ou #rrggbb) saisie dans l'admin. Une valeur invalide donne le repli.
     *
     * @return array{int, int, int}
     */
    private function rgb(string $hex, string $fallback): array
    {
        if (!preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', trim($hex), $matches)) {
            preg_match('/^#?([0-9a-f]{6})$/i', $fallback, $matches);
        }

        $digits = $matches[1];
        if (strlen($digits) === 3) {
            $digits = $digits[0] . $digits[0] . $digits[1] . $digits[1] . $digits[2] . $digits[2];
        }

        return [hexdec(substr($digits, 0, 2)), hexdec(substr($digits, 2, 2)), hexdec(substr($digits, 4, 2))];
    }

    /**
     * Mélange deux couleurs : `$weight` = part de `$from` dans le résultat.
     *
     * @param array{int, int, int} $from
     * @param array{int, int, int} $to
     * @return array{int, int, int}
     */
    private function mix(array $from, array $to, float $weight): array
    {
        return [
            (int) round($from[0] * $weight + $to[0] * (1 - $weight)),
            (int) round($from[1] * $weight + $to[1] * (1 - $weight)),
            (int) round($from[2] * $weight + $to[2] * (1 - $weight)),
        ];
    }

    /**
     * @param array{int, int, int} $rgb
     * @param int $alpha 0 = opaque, 127 = transparent
     */
    private function alloc(GdImage $im, array $rgb, int $alpha = 0): int
    {
        return (int) imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], $alpha);
    }
}

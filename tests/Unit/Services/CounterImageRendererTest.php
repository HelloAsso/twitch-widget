<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\WidgetCard;
use App\Services\CounterImageRenderer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests du dessin du compteur en PNG (images des emails).
 */
class CounterImageRendererTest extends TestCase
{
    private CounterImageRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CounterImageRenderer();
    }

    public function testRendersAValidPngAtDoubleResolution(): void
    {
        $png = $this->renderer->render(125000, 2000, 42, false, 'Zevent', new WidgetCard());

        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        [$width, $height, $type] = getimagesizefromstring($png);
        $this->assertSame(CounterImageRenderer::DISPLAY_WIDTH * 2, $width);
        $this->assertSame(IMAGETYPE_PNG, $type);
        $this->assertGreaterThan(0, $height);
    }

    public function testTheBarIsFilledInProportionToTheGoal(): void
    {
        $card = $this->buildCard();

        // Sans tag ni titre, la barre est à 98 px du haut (32 de marge + 52 de montant + 14 d'écart), 12 px de haut
        $image = $this->decode($this->renderer->render(50000, 1000, 0, false, '', $card));
        $barY = (98 + 6) * 2;

        // La zone intérieure fait 536 px, de x = 32 à x = 568 : à 25 % la barre est pleine, à 75 % elle est vide
        $this->assertSame($this->rgbOf('#ff0000'), $this->pixel($image, (32 + 134) * 2, $barY));
        $this->assertSame($this->rgbOf('#0000ff'), $this->pixel($image, (32 + 402) * 2, $barY));
    }

    public function testTheBarStopsAt100PercentWhenTheGoalIsExceeded(): void
    {
        $image = $this->decode($this->renderer->render(500000, 1000, 0, true, '', $this->buildCard()));

        $this->assertSame($this->rgbOf('#ff0000'), $this->pixel($image, (32 + 402) * 2, (98 + 6) * 2));
    }

    public function testCornersAreTransparentAndTheCardUsesItsBackgroundColor(): void
    {
        $image = $this->decode($this->renderer->render(1000, 2000, 0, false, '', $this->buildCard()));

        $this->assertSame(127, (imagecolorat($image, 0, 0) >> 24) & 0x7F, 'Le coin doit être transparent');
        $this->assertSame($this->rgbOf('#fafafa'), $this->pixel($image, 600, 12));
    }

    public function testWithoutGoalThereIsNoBarAndTheImageIsShorter(): void
    {
        $withGoal = getimagesizefromstring($this->renderer->render(8950, 2000, 3, false, 'Titre', new WidgetCard()))[1];
        $withoutGoal = getimagesizefromstring($this->renderer->render(8950, 0, 3, false, 'Titre', new WidgetCard()))[1];

        $this->assertLessThan($withGoal, $withoutGoal);
    }

    public function testWithoutAmountItDrawsAMessageInsteadOfFigures(): void
    {
        $png = $this->renderer->render(null, 0, 0, false, 'Titre', new WidgetCard());
        $withAmount = getimagesizefromstring($this->renderer->render(1000, 0, 0, false, 'Titre', new WidgetCard()))[1];

        $this->assertStringStartsWith("\x89PNG", $png);
        $this->assertLessThan($withAmount, getimagesizefromstring($png)[1]);
    }

    public function testTagAndTitleMakeTheImageTaller(): void
    {
        $card = new WidgetCard();
        $card->tag = 'Live caritatif';

        $bare = getimagesizefromstring($this->renderer->render(1000, 2000, 0, false, '', new WidgetCard()))[1];
        $titled = getimagesizefromstring($this->renderer->render(1000, 2000, 0, false, 'Titre', new WidgetCard()))[1];
        $tagged = getimagesizefromstring($this->renderer->render(1000, 2000, 0, false, 'Titre', $card))[1];

        $this->assertLessThan($titled, $bare);
        $this->assertLessThan($tagged, $titled);
    }

    public function testVeryLongTitleAndHugeAmountsStillRender(): void
    {
        $card = new WidgetCard();
        $card->tag = str_repeat('Très long tag ', 3);

        $png = $this->renderer->render(99999999999, 100000000, 1234567, false, str_repeat('Un titre interminable ', 20), $card);

        $this->assertStringStartsWith("\x89PNG", $png);
    }

    public function testInvalidColorsFallBackToTheDefaultOnes(): void
    {
        $card = new WidgetCard();
        $card->bar_color = 'javascript:alert(1)';
        $card->bar_background_color = '';
        $card->background_color = '#12';

        $image = $this->decode($this->renderer->render(50000, 1000, 0, false, '', $card));

        // Repli : barre #4a8100 sur fond #cdced0, carte blanche
        $this->assertSame($this->rgbOf('#4a8100'), $this->pixel($image, (32 + 134) * 2, (98 + 6) * 2));
        $this->assertSame($this->rgbOf('#cdced0'), $this->pixel($image, (32 + 402) * 2, (98 + 6) * 2));
        $this->assertSame($this->rgbOf('#ffffff'), $this->pixel($image, 600, 12));
    }

    public function testShortHexColorsAreExpanded(): void
    {
        $card = $this->buildCard();
        $card->bar_color = '#f00';

        $image = $this->decode($this->renderer->render(50000, 1000, 0, false, '', $card));

        $this->assertSame($this->rgbOf('#ff0000'), $this->pixel($image, (32 + 134) * 2, (98 + 6) * 2));
    }

    public function testThrowsWhenTheFontsAreMissing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Police introuvable');

        (new CounterImageRenderer('/chemin/inexistant'))->render(1000, 2000, 0, false, '', new WidgetCard());
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /** Carte aux couleurs franches, pour lire les pixels sans ambiguïté. */
    private function buildCard(): WidgetCard
    {
        $card = new WidgetCard();
        $card->background_color = '#fafafa';
        $card->bar_color = '#ff0000';
        $card->bar_background_color = '#0000ff';

        return $card;
    }

    private function decode(string $png): \GdImage
    {
        $image = imagecreatefromstring($png);
        $this->assertNotFalse($image);

        return $image;
    }

    /** @return array{int, int, int} */
    private function pixel(\GdImage $image, int $x, int $y): array
    {
        $color = imagecolorat($image, $x, $y);

        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
    }

    /** @return array{int, int, int} */
    private function rgbOf(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }
}

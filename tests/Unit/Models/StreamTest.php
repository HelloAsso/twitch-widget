<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Stream;
use PHPUnit\Framework\TestCase;

class StreamTest extends TestCase
{
    public function testGetStartDateTimeIsNullByDefault(): void
    {
        $this->assertNull((new Stream())->getStartDateTime());
    }

    public function testGetStartDateTimeIsNullWhenEmpty(): void
    {
        $stream = new Stream();
        $stream->start_date = '';

        $this->assertNull($stream->getStartDateTime());
    }

    public function testGetStartDateTimeIsInterpretedInParisTime(): void
    {
        $stream = new Stream();
        $stream->start_date = '2026-10-21 20:00:00';

        $date = $stream->getStartDateTime();

        $this->assertSame('Europe/Paris', $date->getTimezone()->getName());
        $this->assertSame('2026-10-21T18:00:00+00:00', $date->setTimezone(new \DateTimeZone('UTC'))->format('c'));
    }

    public function testGetCampaignUrlForDonationForm(): void
    {
        $stream = new Stream();
        $stream->organization_slug = 'mon-asso';
        $stream->form_slug = 'mon-formulaire';

        $this->assertSame(
            'https://www.helloasso.com/associations/mon-asso/formulaires/mon-formulaire',
            $stream->getCampaignUrl('https://www.helloasso.com')
        );
    }

    public function testGetCampaignUrlForCrowdFunding(): void
    {
        $stream = new Stream();
        $stream->organization_slug = 'mon-asso';
        $stream->form_slug = 'ma-collecte';
        $stream->form_type = 'CrowdFunding';

        $this->assertSame(
            'https://www.helloasso.com/associations/mon-asso/collectes/ma-collecte',
            $stream->getCampaignUrl('https://www.helloasso.com')
        );
    }

    public function testNormalizeSlugKeepsCleanSlug(): void
    {
        $this->assertSame('mon-formulaire', Stream::normalizeSlug('mon-formulaire'));
    }

    public function testNormalizeSlugRemovesTrackingQueryString(): void
    {
        $this->assertSame('yg', Stream::normalizeSlug('yg?_gl=1*3vyno6*_gcl_au*NTM3NzQzNTE0LjE3OTMxMTIzNjQ.'));
    }

    public function testNormalizeSlugRemovesFragment(): void
    {
        $this->assertSame('mon-formulaire', Stream::normalizeSlug('mon-formulaire#don'));
    }

    public function testNormalizeSlugTrimsSpacesAndSlashes(): void
    {
        $this->assertSame('mon-association', Stream::normalizeSlug(" /mon-association/ \n"));
    }
}

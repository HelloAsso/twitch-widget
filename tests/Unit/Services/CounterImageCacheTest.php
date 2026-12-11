<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CounterImageCache;
use PHPUnit\Framework\TestCase;

/**
 * Tests du cache disque des images du compteur.
 */
class CounterImageCacheTest extends TestCase
{
    private string $directory;
    private CounterImageCache $cache;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ha-stream-cache-test-' . bin2hex(random_bytes(4));
        $this->cache = new CounterImageCache($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testReturnsWhatWasStored(): void
    {
        $this->cache->put('stream:abc', 'PNG-1');

        $this->assertSame('PNG-1', $this->cache->get('stream:abc', 30));
    }

    public function testReturnsNullForAnUnknownKey(): void
    {
        $this->assertNull($this->cache->get('stream:unknown', 30));
    }

    public function testKeysAreIndependent(): void
    {
        $this->cache->put('stream:abc', 'STREAM');
        $this->cache->put('event:abc', 'EVENT');

        $this->assertSame('STREAM', $this->cache->get('stream:abc', 30));
        $this->assertSame('EVENT', $this->cache->get('event:abc', 30));
    }

    public function testExpiredEntriesAreIgnored(): void
    {
        $this->cache->put('stream:abc', 'PNG-1');
        $file = glob($this->directory . '/*.png')[0];
        touch($file, time() - 31);

        $this->assertNull($this->cache->get('stream:abc', 30));
        $this->assertSame('PNG-1', $this->cache->get('stream:abc', 60));
    }

    public function testANewValueReplacesTheOldOne(): void
    {
        $this->cache->put('stream:abc', 'PNG-1');
        $this->cache->put('stream:abc', 'PNG-2');

        $this->assertSame('PNG-2', $this->cache->get('stream:abc', 30));
        $this->assertCount(1, glob($this->directory . '/*'), 'Aucun fichier temporaire ne doit rester');
    }

    public function testNothingIsReturnedWhenTheTtlIsZero(): void
    {
        $this->cache->put('stream:abc', 'PNG-1');

        $this->assertNull($this->cache->get('stream:abc', 0));
    }

    public function testAKeyContainingAPathNeverEscapesTheDirectory(): void
    {
        $this->cache->put('stream:../../etc/passwd', 'PNG-1');

        $this->assertSame('PNG-1', $this->cache->get('stream:../../etc/passwd', 30));
        $this->assertCount(1, glob($this->directory . '/*'));
    }

    public function testAnUnwritableDirectoryNeverBreaksTheCaller(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'ha-blocker');
        $cache = new CounterImageCache($blocker . '/sous-dossier');

        $cache->put('stream:abc', 'PNG-1');

        $this->assertNull($cache->get('stream:abc', 30));
        unlink($blocker);
    }
}

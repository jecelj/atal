<?php

namespace Tests\Unit;

use App\Models\CharterYacht;
use App\Models\EuronauticYacht;
use App\Models\SyncSite;
use App\Services\QueuedWordPressSyncService;
use App\Services\WordPressSyncService;
use Tests\TestCase;

class CharterProviderRoutingTest extends TestCase
{
    public function test_charter_catalogs_use_separate_types_and_destinations(): void
    {
        $routing = app(WordPressSyncService::class);
        $queue = app(QueuedWordPressSyncService::class);
        $aventura = new SyncSite(['url' => 'https://aventuraboats.eu', 'sync_charter_yachts' => true, 'sync_euronautic_yachts' => true]);
        $atal = new SyncSite(['url' => 'https://atal.at', 'sync_charter_yachts' => true, 'sync_euronautic_yachts' => true]);
        $original = new CharterYacht(['state' => 'published']);
        $euronautic = new EuronauticYacht(['state' => 'published']);

        $this->assertSame('charter_yacht', $queue->typeFor($original));
        $this->assertSame('euronautic_charter', $queue->typeFor($euronautic));
        $this->assertFalse($routing->isFilteredOut($original, $aventura));
        $this->assertTrue($routing->isFilteredOut($original, $atal));
        $this->assertTrue($routing->isFilteredOut($euronautic, $aventura));
        $this->assertFalse($routing->isFilteredOut($euronautic, $atal));
        $atal->sync_euronautic_yachts = false;
        $this->assertTrue($routing->isFilteredOut($euronautic, $atal));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Announcement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AnnouncementTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_announcements_follow_the_calendar_day_in_wib(): void
    {
        $this->withoutVite();
        config(['visitor_statistics.enabled' => false]);
        $this->travelTo(Carbon::parse('2026-12-05 18:00:00', 'UTC'));
        try {
            $today = Announcement::create(['title' => 'Aktif WIB', 'content' => 'Contoh', 'is_active' => true, 'start_date' => '2026-12-06', 'end_date' => '2026-12-06']);
            $expired = Announcement::create(['title' => 'Sudah selesai WIB', 'content' => 'Contoh', 'is_active' => true, 'end_date' => '2026-12-05']);
            $future = Announcement::create(['title' => 'Besok WIB', 'content' => 'Contoh', 'is_active' => true, 'start_date' => '2026-12-07']);

            $this->get(route('announcements.index'))->assertOk()->assertSee('Aktif WIB')->assertDontSee('Sudah selesai WIB')->assertDontSee('Besok WIB');
            $this->get(route('home'))->assertOk()->assertSee('Aktif WIB')->assertDontSee('Sudah selesai WIB')->assertDontSee('Besok WIB');
            $this->get(route('announcements.show', $today))->assertOk();
            $this->get(route('announcements.show', $expired))->assertNotFound();
            $this->get(route('announcements.show', $future))->assertNotFound();
        } finally {
            $this->travelBack();
        }
    }
}

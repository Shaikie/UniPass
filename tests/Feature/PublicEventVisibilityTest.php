<?php

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

class PublicEventVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_listings_only_expose_public_published_events(): void
    {
        $this->withoutVite();
        $organization = DB::table('organizations')->insertGetId([
            'slug' => 'visibility-test',
            'name' => 'Visibility Test',
            'type' => 'college',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $expected = [];
        foreach ([
            ['public', 'published', true],
            ['public', 'registration_open', true],
            ['public', 'ongoing', true],
            ['private', 'published', false],
            ['restricted', 'registration_open', false],
            ['public', 'draft', false],
        ] as $index => [$visibility, $status, $visible]) {
            $event = Event::create([
                'organization_id' => $organization,
                'title' => 'Event '.$index,
                'slug' => 'visibility-event-'.$index,
                'visibility' => $visibility,
                'status' => $status,
                'starts_at' => now()->addDays($index + 1),
                'ends_at' => now()->addDays($index + 2),
                'currency' => 'TZS',
            ]);
            if ($visible) {
                $expected[] = $event->id;
            }
        }

        $response = $this->getJson('/api/events')->assertOk();
        $this->assertSame($expected, array_column($response->json('data'), 'id'));

        $this->get('/')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('Welcome')
                ->has('events', count($expected))
                ->where('events.0.id', $expected[0])
                ->where('events.1.id', $expected[1])
                ->where('events.2.id', $expected[2])
        );
    }
}

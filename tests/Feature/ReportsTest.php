<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

it('filters reporting by tenant and EAT dates and restricts financial totals to finance staff', function () {
    $this->travelTo(Carbon::parse('2026-12-15 20:30:00', 'UTC'));
    config(['unipass.demo_seed' => true, 'unipass.payment_mode' => 'sandbox']);
    $this->seed(DatabaseSeeder::class);
    $org = (int) Organization::where('slug', 'coict')->value('id');
    $other = (int) Organization::where('slug', 'udsm')->value('id');
    $student = User::where('email', 'demo@unipass.test')->firstOrFail();
    $organizer = User::where('email', 'organizer@unipass.test')->firstOrFail();
    $finance = User::where('email', 'finance@unipass.test')->firstOrFail();
    $event = Event::where('organization_id', $org)->firstOrFail();
    $category = $event->ticketCategories()->firstOrFail();
    $event->update(['title' => '=Formula-like name']);
    $base = "/workspaces/$org/reports";
    $this->withoutVite()->actingAs($student)->getJson($base)->assertForbidden();
    $raw = $this->postJson("/api/ticket-categories/{$category->id}/purchase", ['quantity' => 1], ['Idempotency-Key' => 'reports-first-sale'])->assertCreated()->json();
    $payment = DB::table('payment_intents')->where('order_id', $raw['id'])->first();
    $otherEvent = DB::table('events')->insertGetId([
        'organization_id' => $other, 'title' => 'Other tenant event', 'slug' => 'other-report-event',
        'starts_at' => now(), 'ends_at' => now()->addDay(),
    ]);
    $otherOrder = DB::table('orders')->insertGetId([
        'organization_id' => $other, 'event_id' => $otherEvent, 'status' => 'paid',
        'public_id' => 'other-test-order', 'total_minor' => 80000000, 'created_at' => now(),
    ]);
    DB::table('payment_intents')->insert([
        'order_id' => $otherOrder, 'organization_id' => $other, 'idempotency_key' => 'other-tenant-report-test', 'provider' => 'sandbox',
        'status' => 'confirmed', 'amount_minor' => 80000000, 'fee_minor' => 0, 'currency' => 'TZS', 'created_at' => now(),
    ]);
    DB::table('memberships')->insert(['organization_id' => $other, 'user_id' => $finance->id, 'status' => 'active']);
    PilotRoles::grant($other, $finance->id, 'finance');
    $this->actingAs($organizer)->get("$base?from=2026-12-15&to=2026-12-15")
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Reports')->has('events.data', 1)->where('metrics', null));
    $this->actingAs($finance)->get("$base?from=2026-12-16&to=2026-12-16")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('metrics.Ticket payments', 0)->has('events.data', 0));
    $this->get("$base?from=2026-12-15&to=2026-12-15")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('metrics.Ticket payments', (int) $payment->amount_minor));
    $csv = $this->get("$base?from=2026-12-15&to=2026-12-15&format=csv")->assertOk()->assertDownload('unipass-report-2026-12-15-2026-12-15.csv')->streamedContent();
    expect($csv)->toContain("'=Formula-like name")->not->toContain($student->email);
    $export = "$base?from=2026-12-15&to=2026-12-15";
    $this->actingAs($student)->get("$export&format=pdf")->assertForbidden();
    $this->get("$export&format=xlsx")->assertForbidden();
    $this->actingAs($finance)->get("/wallet/payments/$payment->id/receipt")->assertNotFound();
    $receipt = $this->actingAs($student)->get("/wallet/payments/$payment->id/receipt")
        ->assertOk()->assertDownload("unipass-sandbox-receipt-$payment->id.pdf");
    expect($receipt->getContent())->toStartWith('%PDF-');
    $pdf = $this->actingAs($finance)->get("$export&format=pdf")->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')->assertDownload('unipass-report-2026-12-15-2026-12-15.pdf');
    expect($pdf->getContent())->toStartWith('%PDF-')->toContain('%%EOF');
    foreach ([[$finance, true], [$organizer, false]] as [$who, $canViewFinance]) {
        $file = tempnam(sys_get_temp_dir(), 'unipass-xlsx');
        try {
            $xlsx = $this->actingAs($who)->get("$export&format=xlsx")->assertOk()
                ->assertDownload('unipass-report-2026-12-15-2026-12-15.xlsx')->streamedContent();
            file_put_contents($file, $xlsx);
            $book = IOFactory::createReader('Xlsx')->load($file);
            $sheet = $book->getActiveSheet();
            $range = $sheet->toArray();
            $row = count($range);
            expect($sheet->getCell("A$row")->getValue())->toBe('=Formula-like name')
                ->and($sheet->getCell("A$row")->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($sheet->getCell("B$row")->getValue())->toBe(1);
            expect(collect($range)->contains(fn ($r) => $r[0] === 'Ticket payments'))->toBe($canViewFinance);
            if ($canViewFinance) {
                expect($sheet->getCell('B4')->getValue())->toBe((int) $payment->amount_minor)
                    ->and($sheet->getCell('B4')->getDataType())->toBe(DataType::TYPE_NUMERIC);
            }
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }
    $this->getJson("$export&format=html")->assertUnprocessable();
    $this->getJson("$base?from=2026-12-16&to=2026-12-15")->assertUnprocessable();
});

it('uses an allowlisted language for report validation and export labels without changing access', function () {
    config(['unipass.demo_seed' => true, 'unipass.payment_mode' => 'sandbox']);
    $this->seed(DatabaseSeeder::class);
    $org = Organization::where('slug', 'coict')->firstOrFail();
    $finance = User::where('email', 'finance@unipass.test')->firstOrFail();
    $student = User::where('email', 'demo@unipass.test')->firstOrFail();
    $base = "/workspaces/$org->id/reports";
    $localized = $this->withCredentials()->withUnencryptedCookie('unipass_language', 'sw');
    $localized->actingAs($student)->getJson("$base?format=csv")->assertForbidden();
    $localized->actingAs($finance)->getJson("$base?from=invalid")->assertUnprocessable()
        ->assertJsonPath('errors.from.0', 'Andika tarehe ya kuanzia kwa muundo wa Y-m-d.');
    $localized->getJson("$base?from=2026-12-16&to=2026-12-15")->assertUnprocessable()
        ->assertJsonPath('errors.to.0', 'Panga tarehe kwa mpangilio, zisitofautiane kwa zaidi ya siku 366, na ziwe kabla ya mwaka 2038.');
    $csv = $localized->get("$base?format=csv")->assertOk()->streamedContent();
    expect($csv)->toContain('Kuanzia (EAT)', 'Majaribio pekee', 'Malipo ya tiketi')->not->toContain('Ticket payments');
    $this->withUnencryptedCookie('unipass_language', 'en-US')->getJson("$base?from=invalid")->assertUnprocessable()
        ->assertJsonPath('errors.from.0', 'The from field must match the format Y-m-d.');
});

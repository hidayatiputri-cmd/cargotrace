<?php

namespace Tests\Feature;

use App\Exceptions\InvalidStatusTransitionException;
use App\Models\Carrier;
use App\Models\Location;
use App\Models\Shipment;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ShipmentService;
use App\Services\TrackingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ShipmentLifecycleAndTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $operator;
    protected User $customer1;
    protected User $customer2;
    protected Carrier $carrier;
    protected Location $origin;
    protected Location $destination;
    protected ShipmentService $shipmentService;
    protected TrackingService $trackingService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shipmentService = app(ShipmentService::class);
        $this->trackingService = app(TrackingService::class);

        $this->admin = User::create([
            'name' => 'Admin Controller',
            'email' => 'admin@ct.test',
            'password' => bcrypt('password'),
            'role' => User::ROLE_ADMIN,
        ]);

        $this->operator = User::create([
            'name' => 'Logistics Operator',
            'email' => 'operator@ct.test',
            'password' => bcrypt('password'),
            'role' => User::ROLE_OPERATOR,
        ]);

        $this->customer1 = User::create([
            'name' => 'PT Consignee Satu',
            'email' => 'c1@ct.test',
            'password' => bcrypt('password'),
            'role' => User::ROLE_CUSTOMER,
        ]);

        $this->customer2 = User::create([
            'name' => 'PT Consignee Dua',
            'email' => 'c2@ct.test',
            'password' => bcrypt('password'),
            'role' => User::ROLE_CUSTOMER,
        ]);

        $this->carrier = Carrier::create([
            'name' => 'Maersk Line',
            'code' => 'MAEU',
            'status' => 'active',
        ]);

        $this->origin = Location::create([
            'name' => 'Port of Singapore',
            'code' => 'SGSIN',
            'city' => 'Singapore',
            'country' => 'Singapore',
            'latitude' => 1.290270,
            'longitude' => 103.851959,
        ]);

        $this->destination = Location::create([
            'name' => 'Port of Rotterdam',
            'code' => 'NLRTM',
            'city' => 'Rotterdam',
            'country' => 'Netherlands',
            'latitude' => 51.924420,
            'longitude' => 4.477733,
        ]);
    }

    public function test_valid_sequential_lifecycle_progression(): void
    {
        // 1. Initial creation: CREATED
        $shipment = $this->shipmentService->createShipment([
            'shipment_number' => 'CT-LIFECYCLE-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Medical Sensors',
            'weight' => 500,
            'volume' => 5,
            'expected_departure' => Carbon::now()->subDays(4),
            'expected_arrival' => Carbon::now()->addDays(5),
            'initial_event_time' => Carbon::now()->subDays(4),
            'current_status' => 'created',
            'items' => [
                ['item_name' => 'Biosensor Chips', 'quantity' => 100, 'weight' => 500, 'description' => 'Cold-chain'],
            ],
        ], $this->operator);

        $this->assertEquals('created', $shipment->current_status);

        // 2. CREATED -> BOOKED
        $ev1 = $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'booked',
            'event_type' => 'booking_confirmed',
            'event_time' => Carbon::now()->subDays(2),
            'description' => 'Booking confirmed with Maersk Line.',
        ], $this->operator);

        $this->assertEquals('booked', $shipment->fresh()->current_status);

        // 3. BOOKED -> PICKED_UP
        $ev2 = $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'picked_up',
            'event_type' => 'carrier_pickup',
            'event_time' => Carbon::now()->subDays(1),
            'location_id' => $this->origin->id,
            'description' => 'Consignment picked up at origin logistics facility.',
        ], $this->operator);

        $this->assertEquals('picked_up', $shipment->fresh()->current_status);

        // 4. PICKED_UP -> IN_TRANSIT
        $ev3 = $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'in_transit',
            'event_type' => 'departure',
            'event_time' => Carbon::now()->subHours(10),
            'latitude' => 2.50,
            'longitude' => 102.10,
            'description' => 'Vessel unmoored and navigating Malacca Strait.',
        ], $this->operator);

        $this->assertEquals('in_transit', $shipment->fresh()->current_status);

        // 5. IN_TRANSIT -> DELIVERED (Terminal)
        $ev4 = $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'delivered',
            'event_type' => 'delivery_completed',
            'event_time' => Carbon::now()->subHours(1),
            'location_id' => $this->destination->id,
            'description' => 'Cargo received and signed by consignee at Rotterdam Maasvlakte.',
        ], $this->operator);

        $this->assertEquals('delivered', $shipment->fresh()->current_status);

        // Verify that 5 distinct historical tracking events exist (append-only)
        $this->assertEquals(5, $shipment->trackingEvents()->count());
    }

    public function test_invalid_lifecycle_transition_is_rejected(): void
    {
        $shipment = $this->shipmentService->createShipment([
            'shipment_number' => 'CT-INVALID-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Hardware',
            'weight' => 200,
            'volume' => 2,
            'expected_departure' => now(),
            'expected_arrival' => now()->addDays(5),
            'current_status' => 'created',
        ], $this->operator);

        // Direct jump from CREATED -> IN_TRANSIT is prohibited
        $this->expectException(ValidationException::class);

        $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'in_transit',
            'description' => 'Attempting illegal transition to in_transit directly from created.',
        ], $this->operator);
    }

    public function test_delivered_terminal_status_cannot_be_reverted_without_special_procedure(): void
    {
        $shipment = Shipment::create([
            'shipment_number' => 'CT-DELIVERED-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Robotics',
            'weight' => 1000,
            'volume' => 10,
            'expected_departure' => now()->subDays(5),
            'expected_arrival' => now()->subDay(),
            'current_status' => 'delivered',
        ]);

        // Attempting to revert from DELIVERED back to IN_TRANSIT without procedure must fail
        $this->expectException(ValidationException::class);

        $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'in_transit',
            'description' => 'Trying to reopen delivered shipment.',
        ], $this->operator);
    }

    public function test_administrator_can_revert_delivered_status_with_special_procedure(): void
    {
        $shipment = Shipment::create([
            'shipment_number' => 'CT-REVERSAL-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Robotics',
            'weight' => 1000,
            'volume' => 10,
            'expected_departure' => now()->subDays(5),
            'expected_arrival' => now()->subDay(),
            'current_status' => 'delivered',
        ]);

        // Special administrative reversal procedure
        $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'in_transit',
            'description' => 'Delivery disputed by customer, cargo returned to transit custody.',
            'allow_terminal_reversal' => true,
            'reversal_reason' => 'Administrative correction: Consignee warehouse was closed, cargo remaining on feeder vessel.',
        ], $this->admin);

        $this->assertEquals('in_transit', $shipment->fresh()->current_status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'terminal_status_reversal',
            'entity_id' => $shipment->id,
        ]);
    }

    public function test_historical_tracking_events_order_validation(): void
    {
        $shipment = Shipment::create([
            'shipment_number' => 'CT-TIME-ORDER-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Textiles',
            'weight' => 300,
            'volume' => 3,
            'expected_departure' => now()->subDays(2),
            'expected_arrival' => now()->addDays(3),
            'current_status' => 'in_transit',
        ]);

        // First event at 12:00
        $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'in_transit',
            'event_type' => 'checkpoint',
            'event_time' => Carbon::now()->subHours(5),
            'description' => 'Passed checkpoint Alpha.',
        ], $this->operator);

        // Attempt to insert event with earlier timestamp (10:00) -> must fail
        $this->expectException(ValidationException::class);

        $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'in_transit',
            'event_type' => 'checkpoint',
            'event_time' => Carbon::now()->subHours(8), // Earlier than subHours(5)
            'description' => 'Attempting back-dated out-of-order event.',
        ], $this->operator);
    }

    public function test_current_location_from_latest_valid_event(): void
    {
        $shipment = Shipment::create([
            'shipment_number' => 'CT-LOCATION-TEST-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Electronics',
            'weight' => 600,
            'volume' => 4,
            'expected_departure' => now()->subDays(2),
            'expected_arrival' => now()->addDays(5),
            'current_status' => 'in_transit',
        ]);

        // Event with coordinates
        $this->trackingService->addTrackingEvent($shipment, [
            'status' => 'in_transit',
            'event_type' => 'telemetry_ping',
            'event_time' => Carbon::now()->subHours(2),
            'latitude' => 5.923000,
            'longitude' => 80.512000,
            'description' => 'Transiting Indian Ocean corridor.',
        ], $this->operator);

        $currentDesc = $shipment->fresh()->current_location_description;
        $this->assertStringContainsString('5.9230', $currentDesc);
        $this->assertStringContainsString('80.5120', $currentDesc);
    }

    public function test_distinguishing_normal_and_exception_events(): void
    {
        $normalEvent = new TrackingEvent([
            'status' => 'in_transit',
            'event_type' => 'checkpoint',
        ]);
        $this->assertFalse($normalEvent->isExceptionEvent());

        $weatherEvent = new TrackingEvent([
            'status' => 'delayed',
            'event_type' => 'weather_alert',
        ]);
        $this->assertTrue($weatherEvent->isExceptionEvent());

        $customsEvent = new TrackingEvent([
            'status' => 'customs_hold',
            'event_type' => 'customs_hold',
        ]);
        $this->assertTrue($customsEvent->isExceptionEvent());
    }

    public function test_customer_isolation_and_operator_permissions_via_web(): void
    {
        $shipment1 = Shipment::create([
            'shipment_number' => 'CT-ISO-CUST1',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Solar Panels',
            'weight' => 1500,
            'volume' => 12,
            'expected_departure' => now(),
            'expected_arrival' => now()->addDays(6),
            'current_status' => 'in_transit',
        ]);

        $shipment2 = Shipment::create([
            'shipment_number' => 'CT-ISO-CUST2',
            'customer_id' => $this->customer2->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Turbines',
            'weight' => 3000,
            'volume' => 20,
            'expected_departure' => now(),
            'expected_arrival' => now()->addDays(8),
            'current_status' => 'in_transit',
        ]);

        // Customer 1 viewing own shipment: 200 OK
        $response = $this->actingAs($this->customer1)->get(route('shipments.show', $shipment1));
        $response->assertStatus(200);

        // Customer 1 accessing Customer 2's shipment: 403 Forbidden
        $response = $this->actingAs($this->customer1)->get(route('shipments.show', $shipment2));
        $response->assertStatus(403);

        // Customer 1 attempting to add tracking event: 403 Forbidden
        $response = $this->actingAs($this->customer1)->post(route('tracking-events.store', $shipment1), [
            'status' => 'delivered',
            'event_type' => 'delivery_completed',
            'event_time' => now()->format('Y-m-d H:i'),
            'description' => 'Unauthorized customer attempt.',
        ]);
        $response->assertStatus(403);

        // Operator adding tracking event: 302 Redirect (Success)
        $response = $this->actingAs($this->operator)->post(route('tracking-events.store', $shipment1), [
            'status' => 'delivered',
            'event_type' => 'delivery_completed',
            'event_time' => now()->format('Y-m-d H:i'),
            'description' => 'Authorized operator delivery sign-off.',
        ]);
        $response->assertRedirect(route('shipments.show', $shipment1));
        $this->assertEquals('delivered', $shipment1->fresh()->current_status);
    }

    public function test_edit_page_has_no_nested_forms_and_renders_all_required_fields(): void
    {
        $shipment = $this->shipmentService->createShipment([
            'shipment_number' => 'CT-EDIT-HTML-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Electronics',
            'weight' => 450,
            'volume' => 12.5,
            'expected_departure' => now(),
            'expected_arrival' => now()->addDays(5),
        ], $this->admin);

        $response = $this->actingAs($this->admin)->get(route('shipments.edit', $shipment));
        $response->assertStatus(200);
        $response->assertSee('name="volume"', false);
        $response->assertSee('<option value="created" selected>', false);
        $response->assertSee('<option value="picked_up"', false);

        $html = $response->getContent();
        $updateAction = route('shipments.update', $shipment);
        $destroyAction = route('shipments.destroy', $shipment);

        // Extract the update form block and ensure there is no nested <form> or DELETE method inside it
        $updatePos = strpos($html, "<form action=\"{$updateAction}\"");
        $this->assertNotFalse($updatePos);
        $updateClosePos = strpos($html, '</form>', $updatePos);
        $this->assertNotFalse($updateClosePos);

        $updateFormInner = substr($html, $updatePos + 5, $updateClosePos - ($updatePos + 5));
        $this->assertStringNotContainsString('<form', $updateFormInner);
        $this->assertStringNotContainsString('id="delete-shipment-form"', $updateFormInner);
        $this->assertStringNotContainsString('name="_method" value="DELETE"', $updateFormInner);
        $this->assertStringContainsString('name="_method" value="PUT"', $updateFormInner);
        $this->assertStringContainsString("id=\"delete-shipment-form\" action=\"{$destroyAction}\"", $html);
    }

    public function test_web_update_rejects_invalid_status_transition_without_deleting_shipment(): void
    {
        $shipment = $this->shipmentService->createShipment([
            'shipment_number' => 'CT-WEB-INVALID-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Semiconductors',
            'weight' => 500,
            'volume' => 8,
            'expected_departure' => now(),
            'expected_arrival' => now()->addDays(5),
        ], $this->admin);

        $payload = [
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Semiconductors',
            'weight' => 500,
            'volume' => 8,
            'expected_departure' => now()->format('Y-m-d\TH:i'),
            'expected_arrival' => now()->addDays(5)->format('Y-m-d\TH:i'),
            'current_status' => 'in_transit', // Illegal jump from CREATED -> IN_TRANSIT
        ];

        // Admin attempting invalid jump CREATED -> IN_TRANSIT must fail validation and NOT delete
        $adminResponse = $this->actingAs($this->admin)
            ->from(route('shipments.edit', $shipment))
            ->put(route('shipments.update', $shipment), $payload);

        $adminResponse->assertRedirect(route('shipments.edit', $shipment));
        $adminResponse->assertSessionHasErrors('status');

        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id,
            'shipment_number' => 'CT-WEB-INVALID-01',
            'current_status' => 'created',
        ]);

        // Operator attempting invalid jump CREATED -> DELIVERED must fail validation and NOT delete
        $payload['current_status'] = 'delivered';
        $opResponse = $this->actingAs($this->operator)
            ->from(route('shipments.edit', $shipment))
            ->put(route('shipments.update', $shipment), $payload);

        $opResponse->assertRedirect(route('shipments.edit', $shipment));
        $opResponse->assertSessionHasErrors('status');

        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id,
            'current_status' => 'created',
        ]);
    }

    public function test_web_update_accepts_valid_sequential_transitions_and_preserves_timeline(): void
    {
        // Creation via web defaults/enforces CREATED
        $createResponse = $this->actingAs($this->operator)->post(route('shipments.store'), [
            'shipment_number' => 'CT-WEB-SEQ-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Optical Lenses',
            'weight' => 300,
            'volume' => 4,
            'expected_departure' => now()->format('Y-m-d\TH:i'),
            'expected_arrival' => now()->addDays(6)->format('Y-m-d\TH:i'),
        ]);

        $shipment = Shipment::where('shipment_number', 'CT-WEB-SEQ-01')->firstOrFail();
        $createResponse->assertRedirect(route('shipments.show', $shipment));
        $this->assertEquals('created', $shipment->current_status);

        // Creating with non-CREATED status is rejected
        $badCreate = $this->actingAs($this->operator)->post(route('shipments.store'), [
            'shipment_number' => 'CT-WEB-BAD-CREATE',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Optical Lenses',
            'weight' => 300,
            'volume' => 4,
            'expected_departure' => now()->format('Y-m-d\TH:i'),
            'expected_arrival' => now()->addDays(6)->format('Y-m-d\TH:i'),
            'current_status' => 'in_transit',
        ]);
        $badCreate->assertSessionHasErrors('current_status');
        $this->assertDatabaseMissing('shipments', ['shipment_number' => 'CT-WEB-BAD-CREATE']);

        // Sequential updates via Web PUT /shipments/{id}
        foreach (['booked', 'picked_up', 'in_transit', 'delivered'] as $nextStatus) {
            $resp = $this->actingAs($this->admin)->put(route('shipments.update', $shipment), [
                'customer_id' => $this->customer1->id,
                'carrier_id' => $this->carrier->id,
                'origin_location_id' => $this->origin->id,
                'destination_location_id' => $this->destination->id,
                'cargo_type' => 'Optical Lenses',
                'weight' => 300,
                'volume' => 4,
                'expected_departure' => $shipment->expected_departure->format('Y-m-d\TH:i'),
                'expected_arrival' => $shipment->expected_arrival->format('Y-m-d\TH:i'),
                'current_status' => $nextStatus,
            ]);

            $resp->assertRedirect(route('shipments.show', $shipment));
            $this->assertEquals($nextStatus, $shipment->fresh()->current_status);
        }

        // All 5 lifecycle events preserved append-only (created + 4 transitions)
        $this->assertEquals(5, $shipment->trackingEvents()->count());
    }

    public function test_api_update_rejects_invalid_status_transition_with_422_and_preserves_shipment(): void
    {
        $shipment = $this->shipmentService->createShipment([
            'shipment_number' => 'CT-API-INV-01',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Industrial Sensors',
            'weight' => 250,
            'volume' => 3,
            'expected_departure' => now(),
            'expected_arrival' => now()->addDays(4),
        ], $this->operator);

        $token = $this->admin->createToken('test-admin')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/shipments/{$shipment->id}", [
                'current_status' => 'in_transit',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id,
            'current_status' => 'created',
        ]);
    }

    public function test_tracking_number_views_are_unlinked_and_copy_protected(): void
    {
        $shipment = $this->shipmentService->createShipment([
            'shipment_number' => 'CT-PROTECT-99',
            'customer_id' => $this->customer1->id,
            'carrier_id' => $this->carrier->id,
            'origin_location_id' => $this->origin->id,
            'destination_location_id' => $this->destination->id,
            'cargo_type' => 'Optical Gear',
            'weight' => 400,
            'volume' => 5,
            'expected_departure' => now(),
            'expected_arrival' => now()->addDays(4),
        ], $this->operator);

        $pages = [
            $this->actingAs($this->customer1)->get(route('dashboard')),
            $this->actingAs($this->customer1)->get(route('shipments.index')),
            $this->actingAs($this->customer1)->get(route('shipments.show', $shipment)),
            $this->actingAs($this->operator)->get(route('shipments.edit', $shipment)),
            $this->actingAs($this->customer1)->get(route('notifications.index')),
        ];

        foreach ($pages as $response) {
            $response->assertStatus(200);
            $html = $response->getContent();

            $this->assertStringContainsString('CT-PROTECT-99', $html);
            $this->assertStringContainsString('data-protected-tracking-number="true"', $html);
            $this->assertStringContainsString('user-select: none; -webkit-user-select: none; -moz-user-select: none; -ms-user-select: none;', $html);
            $this->assertStringContainsString('oncopy="return false;"', $html);
            $this->assertStringContainsString('oncut="return false;"', $html);
            $this->assertStringContainsString('onpaste="return false;"', $html);
            $this->assertStringContainsString('oncontextmenu="return false;"', $html);
            $this->assertStringContainsString('ondragstart="return false;"', $html);
            $this->assertStringContainsString("['copy', 'cut', 'paste']", $html);
            $this->assertMatchesRegularExpression('/<span\b[^>]*data-protected-tracking-number="true"[^>]*>#?CT-PROTECT-99<\/span>/i', $html);

            // Ensure tracking number is never wrapped directly in an <a> tag
            $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*>[^<]*#?CT-PROTECT-99[^<]*<\/a>/i', $html);
        }
    }
}

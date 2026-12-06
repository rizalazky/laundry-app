<?php

namespace Tests\\Feature;

use App\\Actions\\PaymentGateways\\ClaimOrderGatewayWebhookEvent;
use App\\Models\\OrderGatewayWebhookEvent;
use App\\Models\\Tenant;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class OrderGatewayWebhookEventClaimTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_recently_claimed_event_cannot_be_processed_twice(): void
    {
        $event = $this->makeEvent([
            'status' => 'processing',
            'processing_started_at' => now(),
        ]);

        $result = app(ClaimOrderGatewayWebhookEvent::class)->handle($event);

        $this->assertSame('already_processing', $result);
        $this->assertSame(0, $event->fresh()->processing_attempts);
    }

    public function test_a_stale_processing_claim_can_be_recovered(): void
    {
        $event = $this->makeEvent([
            'status' => 'processing',
            'processing_attempts' => 1,
            'processing_started_at' => now()->subMinutes(6),
        ]);

        $result = app(ClaimOrderGatewayWebhookEvent::class)->handle($event);

        $this->assertSame('process', $result);
        $this->assertSame('processing', $event->fresh()->status);
        $this->assertSame(2, $event->fresh()->processing_attempts);
        $this->assertNotNull($event->fresh()->processing_started_at);
    }

    public function test_processed_and_ignored_events_are_terminal(): void
    {
        foreach (['processed', 'ignored'] as $status) {
            $event = $this->makeEvent([
                'status' => $status,
                'processing_attempts' => 1,
            ]);

            $result = app(ClaimOrderGatewayWebhookEvent::class)->handle($event);

            $this->assertSame('already_processed', $result);
            $this->assertSame(1, $event->fresh()->processing_attempts);
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function makeEvent(array $attributes = []): OrderGatewayWebhookEvent
    {
        $tenant = Tenant::factory()->create();

        return OrderGatewayWebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'midtrans',
            'provider_event_id' => hash('sha256', uniqid('', true)),
            'provider_reference' => 'LND-'.$tenant->id.'-TEST',
            'event_type' => 'settlement',
            'payload' => ['order_id' => 'LND-'.$tenant->id.'-TEST'],
            'status' => 'received',
            ...$attributes,
        ]);
    }
}

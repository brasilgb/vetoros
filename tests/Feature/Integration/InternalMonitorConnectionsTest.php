<?php

namespace Tests\Feature\Integration;

use App\Models\App\WhatsappConnection;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InternalMonitorConnectionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dedicated_token_pagination_and_operational_fields(): void
    {
        config(['services.monitor.token' => 'monitor-test-token']);
        $first = Tenant::factory()->create(['name' => 'Oficina A']);
        $second = Tenant::factory()->create(['name' => 'Oficina B']);
        WhatsappConnection::withoutGlobalScopes()->create([
            'tenant_id' => $first->id, 'session_name' => 'private-waha-session',
            'phone_number' => '5551999999999', 'status' => WhatsappConnection::STATUS_CONNECTED,
            'last_synced_at' => now(),
        ]);

        $this->getJson('/api/internal/v1/monitor/connections')->assertUnauthorized();
        $this->withToken('wrong')->getJson('/api/internal/v1/monitor/connections')->assertUnauthorized();

        $this->withToken('monitor-test-token')->getJson('/api/internal/v1/monitor/connections?per_page=1&page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.tenant_id', (string) $first->id)
            ->assertJsonPath('data.0.active_connections', 1)
            ->assertJsonPath('data.0.blocked_attempts', 0)
            ->assertDontSee('private-waha-session')->assertDontSee('5551999999999');

        $this->withToken('monitor-test-token')->getJson('/api/internal/v1/monitor/connections?per_page=1&page=2')
            ->assertOk()->assertJsonPath('data.0.tenant_id', (string) $second->id)
            ->assertJsonPath('data.0.active_connections', 0);
    }
}

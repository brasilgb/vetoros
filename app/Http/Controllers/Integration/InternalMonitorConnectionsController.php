<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Models\App\WhatsappConnection;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InternalMonitorConnectionsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $expected = (string) config('services.monitor.token');
        $given = (string) $request->bearerToken();
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $parameters = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'since' => ['sometimes', 'date'],
        ]);
        $since = isset($parameters['since']) ? Carbon::parse($parameters['since'])->utc() : now()->subDay()->utc();
        $tenants = Tenant::query()->orderBy('id')->paginate($parameters['per_page'] ?? 50);
        $connections = WhatsappConnection::withoutGlobalScopes()->whereIn('tenant_id', $tenants->getCollection()->pluck('id'))->get()->keyBy('tenant_id');

        return response()->json([
            'data' => $tenants->getCollection()->map(function (Tenant $tenant) use ($connections): array {
                $connection = $connections->get($tenant->id);
                $active = $connection?->status === WhatsappConnection::STATUS_CONNECTED ? 1 : 0;
                $lastUpdated = $connection?->last_synced_at ?? $connection?->updated_at ?? $tenant->updated_at;

                return [
                    'product' => 'vetoros',
                    'tenant_id' => (string) $tenant->id,
                    'display_name' => $tenant->name,
                    'active_connections' => $active,
                    'connection_limit' => 1,
                    'status' => $connection !== null && ($connection->last_synced_at === null || $connection->last_synced_at->lt(now()->subMinutes(5))) ? 'stale' : ($active === 1 ? 'limit' : 'normal'),
                    'blocked_attempts' => 0,
                    'last_blocked_at' => null,
                    'last_updated_at' => $lastUpdated->copy()->utc()->toIso8601String(),
                ];
            })->values(),
            'window' => ['since' => $since->toIso8601String(), 'until' => now()->utc()->toIso8601String()],
            'meta' => ['current_page' => $tenants->currentPage(), 'last_page' => $tenants->lastPage(), 'total' => $tenants->total()],
        ]);
    }
}

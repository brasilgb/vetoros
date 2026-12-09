<?php

namespace App\Http\Controllers\App;

use App\Events\OrderLifecycleCreated;
use App\Events\OrderLifecycleStatusChanged;
use App\Events\OrderPaymentRegistered;
use App\Events\OrderPaymentRemoved;
use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Http\Requests\OrderRequest;
use App\Models\App\Customer;
use App\Models\App\CustomerEquipment;
use App\Models\App\Equipment;
use App\Models\App\FiscalDocument;
use App\Models\App\Order;
use App\Models\App\OrderLog;
use App\Models\App\OrderMessage;
use App\Models\App\OrderPayment;
use App\Models\App\Other;
use App\Models\App\Part;
use App\Models\App\Schedule;
use App\Models\App\WhatsappMessage;
use App\Models\User;
use App\Services\FinancialReceivableService;
use App\Services\FiscalDocumentService;
use App\Services\OperationalAuditService;
use App\Services\OrderBudgetService;
use App\Services\OrderCommunicationContextService;
use App\Services\OrderDeadlineService;
use App\Services\OrderItemSyncService;
use App\Services\OrderMessageService;
use App\Services\OrderNotificationService;
use App\Services\OrderPartsService;
use App\Services\OrderPaymentService;
use App\Services\OrderStatusService;
use App\Services\OrderTechnicianAssignmentService;
use App\Services\OrderTotalsService;
use App\Services\OrderWhatsappBudgetDetails;
use App\Services\TechnicianCommissionService;
use App\Services\WhatsAppService;
use App\Support\Ean13;
use App\Support\OrderActor;
use App\Support\OrderNumberSearch;
use App\Support\OrderSignature;
use App\Support\OrderStatus;
use App\Support\Pagination;
use App\Support\TenantRule;
use App\Support\TenantSequence;
use App\Support\WhatsAppPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class OrderController extends Controller
{
    private const CONTEXT_OPTIONS_LIMIT = 50;

    private const SEARCH_MODE_NUMBER = 'number';

    private const SEARCH_MODE_GENERAL = 'general';

    public function __construct(
        private readonly OperationalAuditService $operationalAuditService,
        private readonly OrderPaymentService $orderPaymentService,
        private readonly OrderStatusService $orderStatusService,
        private readonly OrderTechnicianAssignmentService $orderTechnicianAssignmentService,
        private readonly FinancialReceivableService $financialReceivableService,
        private readonly TechnicianCommissionService $technicianCommissionService,
        private readonly OrderItemSyncService $orderItemSyncService,
        private readonly OrderPartsService $orderPartsService,
        private readonly OrderTotalsService $orderTotalsService,
        private readonly OrderDeadlineService $orderDeadlineService,
        private readonly OrderMessageService $orderMessageService,
        private readonly OrderBudgetService $orderBudgetService,
        private readonly OrderWhatsappBudgetDetails $orderWhatsappBudgetDetails,
        private readonly FiscalDocumentService $fiscalDocumentService,
        private readonly OrderNotificationService $orderNotificationService,
        private readonly WhatsAppService $whatsAppService,
        private readonly OrderCommunicationContextService $orderCommunicationContextService,
    ) {}

    private function shouldSendCustomerMailer(Order $order, ?string $customerEmail): bool
    {
        $email = trim((string) ($customerEmail ?? ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return $this->orderNotificationService->canSendToCustomer($order, $customerEmail);
    }

    private function financeEnabled(): bool
    {
        if (! $this->currentUser()?->hasPermission('finance')) {
            return false;
        }

        return Other::financeEnabled($this->currentUser()?->tenant_id);
    }

    private function canConfirmMobilePayment(): bool
    {
        $user = $this->currentUser();

        return $user && ($user->isRoot() || $user->isAdministrator() || $user->isOperator());
    }

    private function appendPaymentReminderAvailability(Order $order): Order
    {
        $order->setAttribute(
            'can_send_payment_reminder',
            $this->shouldSendCustomerMailer($order, $order->customer?->email)
        );
        $order->setAttribute(
            'can_send_budget_follow_up',
            (int) $order->service_status === OrderStatus::BUDGET_GENERATED
                && $this->shouldSendCustomerMailer($order, $order->customer?->email)
        );

        return $order;
    }

    private function latestCommunicationLog(Order $order): ?OrderLog
    {
        if ($order->relationLoaded('logs')) {
            return $order->logs
                ->whereIn('action', ['payment_reminder_sent', 'budget_follow_up_sent'])
                ->sortByDesc('created_at')
                ->first();
        }

        return $order->logs()
            ->whereIn('action', ['payment_reminder_sent', 'budget_follow_up_sent'])
            ->latest('created_at')
            ->first();
    }

    private function appendLastCommunication(Order $order): Order
    {
        $log = $this->latestCommunicationLog($order);

        if (! $log) {
            $order->setAttribute('last_communication', null);

            return $order;
        }

        $data = is_array($log->data) ? $log->data : [];

        $order->setAttribute('last_communication', [
            'action' => $log->action,
            'trigger' => $data['trigger'] ?? null,
            'channel' => $data['channel'] ?? null,
            'recipient' => $data['recipient'] ?? null,
            'is_overdue' => (bool) ($data['is_overdue'] ?? false),
            'created_at' => $log->created_at?->toIso8601String(),
        ]);

        return $order;
    }

    private function communicationThresholdDays(): int
    {
        return $this->orderCommunicationContextService->communicationThresholdDays($this->currentUser()?->tenant_id);
    }

    private function customerFeedbackRequestThreshold(): Carbon
    {
        return $this->orderCommunicationContextService->customerFeedbackRequestThreshold($this->currentUser()?->tenant_id);
    }

    private function customerFeedbackExpirationThreshold(): Carbon
    {
        return $this->orderCommunicationContextService->customerFeedbackExpirationThreshold($this->currentUser()?->tenant_id);
    }

    private function isBudgetFollowUpOrder(Order $order): bool
    {
        return $this->orderCommunicationContextService->isBudgetFollowUp($order, $this->currentUser()?->tenant_id);
    }

    private function isPendingPaymentOrder(Order $order, ?array $paymentSummary = null): bool
    {
        $paymentSummary ??= $this->buildPaymentSummary($order);
        $remaining = (float) ($paymentSummary['remaining'] ?? 0);
        $tenantId = $order->tenant_id ? (int) $order->tenant_id : $this->currentUser()?->tenant_id;

        return $this->orderCommunicationContextService->isPendingPayment($order, $tenantId, $remaining);
    }

    private function communicationDaysPending(Order $order): int
    {
        return $this->orderCommunicationContextService->communicationDaysPending($order);
    }

    private function appendCommunicationFlags(Order $order, ?array $whatsappBudget = null): Order
    {
        $paymentSummary = $this->buildPaymentSummary($order);

        $order->setAttribute('communication_days_pending', $this->communicationDaysPending($order));
        $order->setAttribute('budget_follow_up', $this->isBudgetFollowUpOrder($order));
        $order->setAttribute('pending_payment_follow_up', $this->isPendingPaymentOrder($order, $paymentSummary));
        $order->setAttribute('whatsapp_values', $this->whatsappFinancialValues($order));
        $order->setAttribute('whatsapp_budget', $whatsappBudget);

        return $this->appendLastCommunication($order);
    }

    /**
     * Valores para os templates de WhatsApp ({{ valor_orçamento }} e {{ valor_serviço }}).
     * Usa só os totais já persistidos: service_cost é o total oficial da OS e a parcela de
     * serviços sai de OrderTotalsService::servicesShare (desconto e acréscimo rateados como
     * no restante do sistema). Null quando o valor não foi definido, para que o template
     * não saia com R$ 0,00 por engano.
     *
     * @return array{services: float|null, total: float|null}
     */
    private function whatsappFinancialValues(Order $order): array
    {
        if ($order->service_cost === null) {
            return ['services' => null, 'total' => null];
        }

        $services = $order->service_value === null ? null : OrderTotalsService::servicesShare(
            (float) $order->service_value,
            round((float) ($order->parts_value ?? 0), 2),
            round((float) ($order->discount_amount ?? 0), 2),
            round((float) ($order->surcharge_amount ?? 0), 2),
        )['services_net'];

        return ['services' => $services, 'total' => $order->total()];
    }

    private function currentUser(): ?User
    {
        $user = Auth::user() ?? Auth::guard('sanctum')->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Trocar o cliente ou o equipamento da OS é operação do cadastro de clientes: exige a
     * permissão "customers". Quem só tem "orders" (ex.: técnico) atualiza a própria OS, mas
     * mantém cliente e equipamento. Compara o que seria gravado com o que já está gravado.
     */
    private function authorizeCustomerAndEquipmentChange(array $data, Order $order): void
    {
        $user = $this->currentUser();
        if (! $user || $user->isRoot() || $user->hasPermission('customers')) {
            return;
        }

        $isEquipmentOrder = ($data['order_type'] ?? Order::TYPE_EQUIPMENT) === Order::TYPE_EQUIPMENT;
        $id = static fn ($value): ?int => $value === null || $value === '' ? null : (int) $value;

        $changed = $id($data['customer_id'] ?? null) !== $id($order->customer_id)
            || $id($isEquipmentOrder ? ($data['customer_equipment_id'] ?? null) : null) !== $id($order->customer_equipment_id)
            || $id($isEquipmentOrder ? ($data['equipment_id'] ?? null) : null) !== $id($order->equipment_id);

        abort_if($changed, 403, 'Alterar cliente ou equipamento da OS exige permissão de clientes.');
    }

    private function normalizeMoneyValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        if (is_numeric($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        $raw = trim((string) $value);

        // Suporta "1.234,56" e "1234.56"
        $normalized = str_contains($raw, ',')
            ? str_replace(',', '.', str_replace('.', '', $raw))
            : str_replace(',', '', $raw);

        return number_format((float) $normalized, 2, '.', '');
    }

    private function normalizeMoneyFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $this->normalizeMoneyValue($value);
    }

    private function roundMoney(float $value): float
    {
        return round($value, 2);
    }

    private function normalizeDeliveryDateForStatus(array $data): array
    {
        $status = (int) ($data['service_status'] ?? 0);

        if ($status !== OrderStatus::DELIVERED) {
            $data['delivery_date'] = null;

            return $data;
        }

        if (empty($data['delivery_date'])) {
            $data['delivery_date'] = now()->toDateTimeString();
        }

        return $data;
    }

    private function warrantySourceQuery(int $customerId, int $equipmentId, ?int $customerEquipmentId, ?int $preserveSourceOrderId = null)
    {
        $query = Order::query()
            ->where('customer_id', $customerId)
            ->where('equipment_id', $equipmentId);

        $query->where(function ($query) use ($customerEquipmentId, $preserveSourceOrderId) {
            if ($preserveSourceOrderId) {
                // Um retorno já gravado não perde o vínculo histórico apenas porque a garantia
                // venceu ou porque um aparelho legado passou a ser ambíguo depois.
                $query->whereKey($preserveSourceOrderId)->orWhere(function ($query) use ($customerEquipmentId) {
                    $this->applyWarrantyEquipmentCompatibility($query, $customerEquipmentId);
                });
            } else {
                $this->applyWarrantyEquipmentCompatibility($query, $customerEquipmentId);
            }
        });

        return $query;
    }

    private function applyWarrantyEquipmentCompatibility($query, ?int $customerEquipmentId): void
    {
        if ($customerEquipmentId) {
            // A OS nova aponta para um aparelho cadastrado: esta é a identidade canônica.
            // `equipment_id` é só o tipo, então uma OS legada (sem customer_equipment_id) só é
            // aceita quando o modelo gravado nela identifica este aparelho e nenhum outro
            // aparelho do mesmo cliente e tipo. Ao escolher um aparelho, o formulário grava em
            // orders.model a "marca modelo" dele; é essa a evidência usada aqui. Sem modelo, ou
            // com dois aparelhos que casam com o mesmo texto, não há como comprovar o vínculo.
            $label = static fn (string $alias) => "LOWER(TRIM(CONCAT_WS(' ', NULLIF(TRIM({$alias}.brand), ''), NULLIF(TRIM({$alias}.model), ''))))";
            $matches = static fn (string $alias) => "(LOWER(TRIM(orders.model)) = {$label($alias)} OR LOWER(TRIM(orders.model)) = LOWER(TRIM({$alias}.model)))";

            $query->where('customer_equipment_id', $customerEquipmentId)
                ->orWhere(function ($legacyQuery) use ($customerEquipmentId, $matches) {
                    $legacyQuery->whereNull('customer_equipment_id')
                        ->whereRaw("TRIM(COALESCE(orders.model, '')) <> ''")
                        ->whereRaw(
                            'EXISTS (SELECT 1 FROM customer_equipments ce WHERE ce.id = ? AND ce.tenant_id = orders.tenant_id AND ce.customer_id = orders.customer_id AND ce.equipment_id = orders.equipment_id AND '.$matches('ce').')',
                            [$customerEquipmentId],
                        )
                        ->whereRaw(
                            'NOT EXISTS (SELECT 1 FROM customer_equipments other_ce WHERE other_ce.id <> ? AND other_ce.tenant_id = orders.tenant_id AND other_ce.customer_id = orders.customer_id AND other_ce.equipment_id = orders.equipment_id AND '.$matches('other_ce').')',
                            [$customerEquipmentId],
                        );
                });
        } else {
            // Sem vínculo no formulário, não se pode inferir qual aparelho físico foi atendido.
            $query->whereNull('customer_equipment_id');
        }
    }

    private function assertCustomerEquipmentMatches(array $data): void
    {
        if (! filled($data['customer_equipment_id'] ?? null)) {
            return;
        }

        $matches = CustomerEquipment::query()
            ->whereKey((int) $data['customer_equipment_id'])
            ->where('customer_id', (int) ($data['customer_id'] ?? 0))
            ->where('equipment_id', (int) ($data['equipment_id'] ?? 0))
            ->exists();

        if (! $matches) {
            throw ValidationException::withMessages([
                'customer_equipment_id' => 'O equipamento selecionado não pertence a este cliente ou tipo de equipamento.',
            ]);
        }
    }

    private function warrantySourceOrder(array $data, ?Order $currentOrder = null): ?Order
    {
        if (! filter_var($data['is_warranty_return'] ?? false, FILTER_VALIDATE_BOOL)) {
            return null;
        }

        $query = $this->warrantySourceQuery(
            (int) ($data['customer_id'] ?? 0),
            (int) ($data['equipment_id'] ?? 0),
            filled($data['customer_equipment_id'] ?? null) ? (int) $data['customer_equipment_id'] : null,
            $currentOrder?->warranty_source_order_id,
        )
            ->whereKey($data['warranty_source_order_id'] ?? 0)
            ->whereNotNull('delivery_date')
            ->whereNotNull('warranty_expires_at')
            ->where(function ($query) use ($currentOrder) {
                $query->where('warranty_expires_at', '>=', now())
                    ->when(
                        $currentOrder?->warranty_source_order_id,
                        fn ($query, $sourceId) => $query->orWhere($query->getModel()->getQualifiedKeyName(), $sourceId)
                    );
            });

        if ($currentOrder) {
            $query->whereKeyNot($currentOrder->id);
        }

        $sourceOrder = $query->first();

        if (! $sourceOrder) {
            throw ValidationException::withMessages([
                'warranty_source_order_id' => 'Selecione uma OS de origem válida, entregue para o mesmo cliente e equipamento, com garantia ativa.',
            ]);
        }

        return $sourceOrder;
    }

    /**
     * OS de origem possíveis para retorno em garantia. Antes ia para o formulário a lista de
     * todas as OS do tenant com garantia ativa (cresce com o histórico); agora é sempre
     * filtrada pelo cliente e equipamento escolhidos e limitada.
     */
    private function warrantySourceOptions(int $customerId, int $equipmentId, ?int $customerEquipmentId, ?int $currentSourceOrderId = null, ?int $excludeOrderId = null, ?int $orderNumber = null)
    {
        // Sem scopeOrdersQuery, como antes: a validação (warrantySourceOrder) aceita qualquer OS
        // do tenant, inclusive atendida por outro técnico.
        return $this->warrantySourceQuery($customerId, $equipmentId, $customerEquipmentId, $currentSourceOrderId)
            ->whereNotNull('delivery_date')
            ->whereNotNull('warranty_expires_at')
            ->where(function ($query) use ($currentSourceOrderId) {
                $query->where('warranty_expires_at', '>=', now())
                    ->when(
                        $currentSourceOrderId,
                        fn ($query) => $query->orWhere($query->getModel()->getQualifiedKeyName(), $currentSourceOrderId)
                    );
            })
            ->when($excludeOrderId, fn ($query) => $query->whereKeyNot($excludeOrderId))
            // A busca pelo número consulta todas as candidatas elegíveis, não só as primeiras
            // CONTEXT_OPTIONS_LIMIT da lista inicial.
            ->when($orderNumber !== null, fn ($query) => $query->where('order_number', $orderNumber))
            ->orderByDesc('delivery_date')
            ->limit(self::CONTEXT_OPTIONS_LIMIT)
            ->get(['id', 'order_number', 'customer_id', 'equipment_id', 'model', 'delivery_date', 'warranty_expires_at']);
    }

    /** OS em andamento do mesmo cliente/equipamento, para o aviso de possível duplicidade. */
    private function activeOrderOptions(int $customerId, ?int $equipmentId)
    {
        return $this->scopeOrdersQuery(Order::query())
            ->where('customer_id', $customerId)
            ->when($equipmentId, fn ($query) => $query->where('equipment_id', $equipmentId), fn ($query) => $query->whereNull('equipment_id'))
            ->whereNotIn('service_status', [OrderStatus::CANCELLED, OrderStatus::SERVICE_NOT_EXECUTED, OrderStatus::DELIVERED])
            ->latest('updated_at')
            ->limit(self::CONTEXT_OPTIONS_LIMIT)
            ->get(['id', 'order_number', 'customer_id', 'equipment_id', 'model', 'service_status', 'updated_at']);
    }

    /**
     * Dados de apoio do formulário da OS, carregados sob demanda quando o cliente e o
     * equipamento são escolhidos: OS de origem para garantia e OS em andamento (duplicidade).
     * O isolamento por tenant vem do escopo global de Order; técnicos sem "ver todas" só
     * enxergam as próprias OS (scopeOrdersQuery), como na listagem.
     */
    public function contextOptions(Request $request)
    {
        $this->authorize('viewAny', Order::class);

        $validated = $request->validate([
            'customer_id' => ['required', 'integer', TenantRule::exists('customers')],
            'equipment_id' => ['nullable', 'integer'],
            'customer_equipment_id' => ['nullable', 'integer', TenantRule::exists('customer_equipments')],
            'exclude_order_id' => ['nullable', 'integer'],
            'current_source_order_id' => ['nullable', 'integer'],
            'warranty_search' => ['nullable', 'string', 'max:40'],
        ]);

        $customerId = (int) $validated['customer_id'];
        $equipmentId = isset($validated['equipment_id']) ? (int) $validated['equipment_id'] : null;
        $customerEquipmentId = isset($validated['customer_equipment_id']) ? (int) $validated['customer_equipment_id'] : null;
        $excludeOrderId = isset($validated['exclude_order_id']) ? (int) $validated['exclude_order_id'] : null;
        $currentSourceOrderId = isset($validated['current_source_order_id']) ? (int) $validated['current_source_order_id'] : null;

        if ($currentSourceOrderId && (! $excludeOrderId || ! Order::query()
            ->whereKey($excludeOrderId)
            ->where('warranty_source_order_id', $currentSourceOrderId)
            ->exists())) {
            $currentSourceOrderId = null;
        }

        if ($customerEquipmentId) {
            $customerEquipment = CustomerEquipment::query()
                ->whereKey($customerEquipmentId)
                ->where('customer_id', $customerId)
                ->when($equipmentId, fn ($query) => $query->where('equipment_id', $equipmentId))
                ->first();

            if (! $customerEquipment) {
                throw ValidationException::withMessages([
                    'customer_equipment_id' => 'O equipamento selecionado não pertence a este cliente ou tipo de equipamento.',
                ]);
            }
        }

        $warrantySearch = trim((string) ($validated['warranty_search'] ?? ''));
        $warrantyOrderNumber = $warrantySearch !== '' ? OrderNumberSearch::normalize($warrantySearch) : null;
        $canListWarrantySources = $equipmentId && $customerEquipmentId && ($warrantySearch === '' || $warrantyOrderNumber !== null);

        $warrantySourceOrders = $canListWarrantySources
            ? $this->warrantySourceOptions(
                $customerId,
                $equipmentId,
                $customerEquipmentId,
                $currentSourceOrderId,
                $excludeOrderId,
                $warrantyOrderNumber,
            )
            : collect();

        return response()->json([
            'warrantySourceOrders' => $warrantySourceOrders,
            'warrantySourceLookup' => $warrantySearch !== ''
                ? $this->warrantySourceLookup($warrantyOrderNumber, $customerId, $equipmentId, $customerEquipmentId, $excludeOrderId, $warrantySourceOrders->isNotEmpty())
                : null,
            'activeOrders' => $this->activeOrderOptions($customerId, $equipmentId),
        ]);
    }

    /**
     * Explica por que a OS buscada pelo número não aparece como origem da garantia. Só
     * descreve OS do próprio cliente (no tenant atual); qualquer outra é "não encontrada".
     */
    private function warrantySourceLookup(?int $orderNumber, int $customerId, ?int $equipmentId, ?int $customerEquipmentId, ?int $excludeOrderId, bool $found): array
    {
        if ($orderNumber === null) {
            return ['status' => 'invalid', 'order_number' => null];
        }

        if ($found) {
            return ['status' => 'eligible', 'order_number' => $orderNumber];
        }

        $order = Order::query()
            ->where('customer_id', $customerId)
            ->where('order_number', $orderNumber)
            ->first(['id', 'order_number', 'equipment_id', 'customer_equipment_id', 'delivery_date', 'warranty_days', 'warranty_expires_at']);

        $result = fn (string $status, array $extra = []) => ['status' => $status, 'order_number' => $orderNumber] + $extra;

        if (! $order) {
            return $result('not_found');
        }

        if ($excludeOrderId && $order->id === $excludeOrderId) {
            return $result('same_order');
        }

        if (! $order->delivery_date) {
            return $result('not_delivered');
        }

        if (! $order->warranty_expires_at) {
            return $result('no_warranty');
        }

        if ($order->warranty_expires_at->isPast()) {
            return $result('expired', ['warranty_expires_at' => $order->warranty_expires_at->toIso8601String()]);
        }

        if (! $equipmentId || ! $customerEquipmentId) {
            return $result('select_equipment');
        }

        return $result($order->customer_equipment_id === null ? 'legacy_unproven' : 'other_equipment');
    }

    private function logOrderAction(Order $order, string $action, array $data = []): void
    {
        OrderLog::create([
            'order_id' => $order->id,
            'user_id' => $this->currentUser()?->id,
            'action' => $action,
            'data' => $data === [] ? null : $data,
            'created_at' => now(),
        ]);
    }

    private function logOperationalAudit(string $action, Order $order, array $data = []): void
    {
        $this->operationalAuditService->record($action, 'order', $order, $this->currentUser()?->id, $data);
    }

    /**
     * Quantidades finais de peças de estoque enviadas pelo formulário; null quando o
     * formulário não enviou a lista (peças não mudam).
     *
     * @return array<int, int>|null
     */
    private function requestedPartQuantities(array $data): ?array
    {
        if (! isset($data['allparts']) || ! is_array($data['allparts'])) {
            return null;
        }

        $quantities = [];
        foreach ($data['allparts'] as $part) {
            $quantities[(int) $part['part_id']] = (int) $part['quantity'];
        }

        return $quantities;
    }

    /**
     * Valor de peças avulsas (não estocadas). Clientes antigos que não enviam
     * manual_parts_value: sem peças de estoque, o "Valor das peças" digitado é exatamente
     * esse valor (comportamento anterior); com peças de estoque, mantém o valor já gravado.
     *
     * @param  array<int, int>|null  $nextParts
     */
    private function resolveManualPartsValue(Request $request, array $data, Order $order, ?array $nextParts): string
    {
        if ($request->has('manual_parts_value')) {
            return $this->normalizeMoneyValue($data['manual_parts_value']);
        }

        $hasStockParts = $nextParts !== null
            ? array_filter($nextParts, fn (int $quantity): bool => $quantity > 0) !== []
            : $order->orderParts()->exists();

        return $hasStockParts
            ? (string) ($order->manual_parts_value ?? '0.00')
            : $this->normalizeMoneyValue($data['parts_value'] ?? 0);
    }

    private function buildPaymentSummary(Order $order): array
    {
        $partsValue = $this->roundMoney((float) ($order->parts_value ?? 0));
        $serviceValue = $this->roundMoney((float) ($order->service_value ?? 0));
        $totalOrder = $this->roundMoney((float) ($order->service_cost ?? 0));
        // Na listagem o total pago vem agregado no SQL (withSum); nas demais telas, da relação.
        // withSum devolve null quando não há pagamento: a presença da coluna é o que importa.
        $totalPaid = $this->roundMoney((float) (! $order->relationLoaded('orderPayments') && array_key_exists('total_paid', $order->getAttributes())
            ? ($order->getAttributes()['total_paid'] ?? 0)
            : $order->orderPayments->sum('amount')));
        $remaining = $this->roundMoney(max(0, $totalOrder - $totalPaid));

        return [
            'parts_value' => $partsValue,
            'service_value' => $serviceValue,
            'total_order' => $totalOrder,
            'total_paid' => $totalPaid,
            'remaining' => $remaining,
        ];
    }

    private function scopeOrdersQuery($query)
    {
        $user = $this->currentUser();

        if ($user?->isTechnician() && ! $user->canViewAllOrders()) {
            $query->where(function ($q) use ($user) {
                $q->whereNull('user_id')
                    ->orWhere('user_id', $user->id);
            });
        }

        return $query;
    }

    // Display and linting order for id
    public function allOrder()
    {
        $this->authorize('viewAny', Order::class);

        $dashData = [
            'numorder' => $this->scopeOrdersQuery(Order::query())->count(),
            'numabertas' => $this->scopeOrdersQuery(Order::where('service_status', OrderStatus::OPEN))->count(),
            'numgerados' => $this->scopeOrdersQuery(Order::where('service_status', OrderStatus::BUDGET_GENERATED))->count(),
            'numaprovados' => $this->scopeOrdersQuery(Order::where('service_status', OrderStatus::BUDGET_APPROVED))->count(),
            'numconcluidosca' => $this->scopeOrdersQuery(Order::where('service_status', OrderStatus::CUSTOMER_NOTIFIED))->count(),
            'numconcluidoscn' => $this->scopeOrdersQuery(Order::whereIn('service_status', [
                OrderStatus::SERVICE_COMPLETED,
            ]))->count(),
        ];

        return [
            'success' => true,
            'result' => $dashData,
        ];
    }

    // Display and linting order for id
    public function getOrder($order)
    {
        $this->authorize('viewAny', Order::class);

        $query = $this->scopeOrdersQuery(Order::where('order_number', $order))->with('customer')->with('equipment')->get();

        return [
            'success' => true,
            'result' => $this->withSignatureStatus($query),
        ];
    }

    // Display and listing customers for id order
    public function getOrderCli($customer)
    {
        $this->authorize('viewAny', Order::class);

        $query = $this->scopeOrdersQuery(Order::where('customer_id', $customer))->with('customer')->with('equipment')->get();

        return [
            'success' => true,
            'result' => $this->withSignatureStatus($query),
        ];
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private function withSignatureStatus($orders)
    {
        return $orders->map(function (Order $order) {
            $order->setAttribute('has_customer_signature', OrderSignature::exists($order));
            $order->setAttribute('customer_signature_url', OrderSignature::url($order));

            return $order;
        });
    }

    /**
     * Recebe a assinatura digital do cliente (PNG em base64) e vincula a uma OS já existente.
     * Usada pelo app vetor-atendimento: o técnico seleciona o cliente e a ordem, e o cliente
     * assina na tela do tablet/celular.
     */
    public function storeSignature(Request $request, $order): array
    {
        $order = $this->scopeOrdersQuery(Order::where('order_number', $order))->firstOrFail();
        $this->authorize('update', $order);

        $validated = $request->validate([
            'customer_signature' => ['required', 'string'],
        ]);

        if (! OrderSignature::store($order, $validated['customer_signature'])) {
            throw ValidationException::withMessages([
                'customer_signature' => 'Assinatura inválida.',
            ]);
        }

        return [
            'success' => true,
            'message' => 'Assinatura registrada com sucesso.',
            'result' => [
                'order_number' => $order->order_number,
                'customer_signature_url' => OrderSignature::url($order),
            ],
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Order::class);

        $feedbackThreshold = $this->customerFeedbackRequestThreshold();
        $feedbackExpirationThreshold = $this->customerFeedbackExpirationThreshold();

        $status = $request->status;
        $search = is_string($request->search) ? trim($request->search) : null;
        $searchMode = $request->input('search_mode') === self::SEARCH_MODE_NUMBER ? self::SEARCH_MODE_NUMBER : self::SEARCH_MODE_GENERAL;
        $filter = $request->filter;
        $applySearch = $search !== null && $search !== ''
            ? $this->orderSearchConstraint($search, $searchMode)
            : null;

        $query = $this->scopeOrdersQuery(Order::query())->orderBy('id', 'DESC');

        if ($status) {
            $query->where('service_status', $status);
        }

        if ($filter === 'due_48h') {
            $today = Carbon::today();
            $tomorrow = Carbon::tomorrow();

            $query->whereNotNull('delivery_forecast')
                ->whereNotIn('service_status', [OrderStatus::CANCELLED, OrderStatus::SERVICE_NOT_EXECUTED, OrderStatus::DELIVERED])
                ->whereBetween('delivery_forecast', [$today->toDateString(), $tomorrow->toDateString()]);
        } elseif ($filter === 'overdue') {
            $query->whereNotNull('delivery_forecast')
                ->whereDate('delivery_forecast', '<', Carbon::today())
                ->whereNotIn('service_status', [OrderStatus::CANCELLED, OrderStatus::SERVICE_NOT_EXECUTED, OrderStatus::DELIVERED]);
        } elseif ($filter === 'unassigned') {
            $query->whereNull('user_id')
                ->whereNotIn('service_status', [OrderStatus::CANCELLED, OrderStatus::SERVICE_NOT_EXECUTED, OrderStatus::DELIVERED]);
        } elseif ($filter === 'awaiting_pickup') {
            $query->where('service_status', OrderStatus::CUSTOMER_NOTIFIED);
        } elseif ($filter === 'feedback') {
            $query->where('service_status', OrderStatus::DELIVERED)
                ->whereNotNull('delivery_date')
                ->where('delivery_date', '<=', $feedbackThreshold)
                ->where('delivery_date', '>', $feedbackExpirationThreshold)
                ->whereNull('customer_feedback_submitted_at')
                ->whereNull('customer_feedback_request_expired_at');
        } elseif ($filter === 'financial_open') {
            $query
                ->where('service_status', OrderStatus::DELIVERED)
                ->whereRaw(
                    'EXISTS (SELECT 1 FROM others WHERE others.tenant_id = orders.tenant_id AND others.enable_finance = 1)'
                )
                ->whereRaw(
                    '(COALESCE(orders.service_cost, 0) - COALESCE((SELECT SUM(op.amount) FROM order_payments op WHERE op.order_id = orders.id), 0)) > 0.009'
                );
        } elseif ($filter === 'budget_follow_up') {
            $query->where('service_status', OrderStatus::BUDGET_GENERATED)
                ->whereBudgetPendingBefore(now()->subDays($this->communicationThresholdDays()));
        } elseif ($filter === 'pending_payment_follow_up') {
            $query
                ->where('service_status', OrderStatus::DELIVERED)
                ->whereNotNull('delivery_date')
                ->where('delivery_date', '<=', now()->subDays($this->communicationThresholdDays()))
                ->whereRaw(
                    'EXISTS (SELECT 1 FROM others WHERE others.tenant_id = orders.tenant_id AND others.enable_finance = 1)'
                )
                ->whereRaw(
                    '(COALESCE(orders.service_cost, 0) - COALESCE((SELECT SUM(op.amount) FROM order_payments op WHERE op.order_id = orders.id), 0)) > 0.009'
                );
        } elseif ($filter === 'warranty_return') {
            $query->where('is_warranty_return', true);
        } elseif ($filter === 'active_warranty') {
            $query->whereNotNull('delivery_date')
                ->whereNotNull('warranty_expires_at')
                ->where('warranty_expires_at', '>=', now());
        }

        if ($applySearch) {
            $query->where($applySearch);
        }

        // Total pago agregado no SQL (withSum) em vez de carregar todos os pagamentos; a data
        // de pendência do orçamento vem na mesma consulta (antes era 1–2 consultas por linha).
        $orders = $query
            ->withBudgetPendingSince()
            ->with([
                'equipment',
                'customer',
                'logs' => fn ($logsQuery) => $logsQuery->whereIn('action', ['payment_reminder_sent', 'budget_follow_up_sent']),
            ])
            ->withMax('statusHistory as status_changed_at', 'created_at')
            ->withCount('images')
            ->withSum('orderPayments as total_paid', 'amount')
            ->paginate(Pagination::perPage())
            ->withQueryString();
        $whatsappBudgets = $this->orderWhatsappBudgetDetails->forOrders($orders->getCollection());
        $orders->setCollection(
            $orders->getCollection()->map(function (Order $order) use ($whatsappBudgets) {
                $order = $this->appendPaymentReminderAvailability($order);

                return $this->appendCommunicationFlags($order, $whatsappBudgets[$order->id] ?? null);
            })
        );
        $whats = WhatsappMessage::first();

        // Busca sem resultado com status/filtro ativo: informa se a OS existe fora do filtro,
        // para o usuário não concluir que a OS (ex.: já entregue) não existe.
        $searchHiddenByFilters = $applySearch
            && $orders->total() === 0
            && ($status || $filter)
            ? $this->scopeOrdersQuery(Order::query())->where($applySearch)->count()
            : 0;

        $feedbackOrders = $this->scopeOrdersQuery(Order::query())
            ->where('service_status', OrderStatus::DELIVERED)
            ->whereNotNull('delivery_date')
            ->where('delivery_date', '<=', $feedbackThreshold)
            ->where('delivery_date', '>', $feedbackExpirationThreshold)
            ->whereNull('customer_feedback_submitted_at')
            ->whereNull('customer_feedback_request_expired_at')
            ->get(['id', 'order_number']);

        return Inertia::render('app/orders/index', [
            'orders' => $orders,
            'whats' => $whats,
            'feedback' => $feedbackOrders,
            'search' => $request->search,
            'searchMode' => $searchMode,
            'searchHiddenByFilters' => $searchHiddenByFilters,
            'status' => $status,
            'filter' => $filter,
        ]);
    }

    /**
     * Restrição da busca da listagem. No modo "Nº da OS" a consulta é só por igualdade em
     * order_number (o número exibido na tabela), para que dígitos presentes em CPF/CNPJ ou
     * telefone não tragam outras OS. A busca geral mantém o comportamento anterior.
     */
    private function orderSearchConstraint(string $search, string $mode): \Closure
    {
        $orderNumber = OrderNumberSearch::normalize($search);

        if ($mode === self::SEARCH_MODE_NUMBER) {
            return fn ($query) => $orderNumber !== null
                ? $query->where('order_number', $orderNumber)
                : $query->whereRaw('1 = 0');
        }

        $barcode = OrderNumberSearch::barcode($search);

        return function ($q) use ($search, $orderNumber, $barcode) {
            $q->when($orderNumber !== null, fn ($numberQuery) => $numberQuery->orWhere('order_number', $orderNumber))
                ->when($barcode !== null, fn ($barcodeQuery) => $barcodeQuery->orWhere('barcode', $barcode))
                ->orWhere('model', 'like', "%$search%")
                ->orWhereHas('customer', function ($subQuery) use ($search) {
                    $subQuery->where('name', 'like', "%$search%")
                        ->orWhere('cpfcnpj', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%')
                        ->orWhere('whatsapp', 'like', '%'.$search.'%');
                })
                ->orWhereHas('equipment', function ($subQuery) use ($search) {
                    $subQuery->where('equipment', 'like', "%$search%");
                });
        };
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $this->authorize('create', Order::class);

        // Só tipos de equipamento (cadastro pequeno). Clientes e equipamentos do cliente são
        // pesquisados sob demanda; OS de garantia/duplicidade vêm de contextOptions().
        $equipments = Equipment::query()->get(['id', 'equipment']);
        $sourceSchedule = null;

        if ($request->filled('schedule_id')) {
            $sourceSchedule = Schedule::query()
                ->with(['customer:id,name', 'user:id,name'])
                ->findOrFail($request->integer('schedule_id'));
            $this->authorize('view', $sourceSchedule);
        }

        $technicals = User::whereIn('roles', [User::ROLE_TECHNICIAN, User::ROLE_ADMIN])
            ->where('status', 1)
            ->get(['id', 'name']);

        return Inertia::render('app/orders/create-order', [
            'equipments' => $equipments,
            'technicals' => $technicals,
            'sourceSchedule' => $sourceSchedule,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(OrderRequest $request): RedirectResponse
    {
        $this->authorize('create', Order::class);

        $data = $request->validated();
        $sourceScheduleId = $data['schedule_id'] ?? null;
        unset($data['schedule_id']);

        Customer::query()->whereKey($data['customer_id'])->firstOrFail();
        $sourceSchedule = null;
        if ($sourceScheduleId) {
            $sourceSchedule = Schedule::query()
                ->whereKey($sourceScheduleId)
                ->where('customer_id', $data['customer_id'])
                ->first();
            abort_unless($sourceSchedule, 404);
            $this->authorize('update', $sourceSchedule);
        }

        if (($data['order_type'] ?? Order::TYPE_EQUIPMENT) === Order::TYPE_EQUIPMENT) {
            Equipment::query()->whereKey($data['equipment_id'])->firstOrFail();
            $this->assertCustomerEquipmentMatches($data);
        }
        $tenantId = (int) ($this->currentUser()?->tenant_id ?? 0);
        // tracking_token segue obrigatório (NOT NULL/único) até a migration de remoção; não dá mais acesso a nada.
        $data['tracking_token'] = Str::uuid();
        $data['warranty_days'] = isset($data['warranty_days']) && $data['warranty_days'] !== '' ? max(0, (int) $data['warranty_days']) : null;
        $data['budget_value'] = $this->normalizeMoneyValue($data['budget_value'] ?? 0);
        $data = $this->normalizeDeliveryDateForStatus($data);
        $isEquipmentOrder = ($data['order_type'] ?? Order::TYPE_EQUIPMENT) === Order::TYPE_EQUIPMENT;
        $warrantySourceOrder = $isEquipmentOrder ? $this->warrantySourceOrder($data) : null;
        $data['equipment_id'] = $isEquipmentOrder ? ($data['equipment_id'] ?? null) : null;
        $data['customer_equipment_id'] = $isEquipmentOrder ? ($data['customer_equipment_id'] ?? null) : null;
        $data['model'] = $isEquipmentOrder ? ($data['model'] ?? null) : null;
        $data['password'] = $isEquipmentOrder ? ($data['password'] ?? null) : null;
        $data['state_conservation'] = $isEquipmentOrder ? ($data['state_conservation'] ?? null) : null;
        $data['accessories'] = $isEquipmentOrder ? ($data['accessories'] ?? null) : null;
        $data['warranty_days'] = $isEquipmentOrder ? $data['warranty_days'] : null;
        $data['service_type'] = $isEquipmentOrder ? null : ($data['service_type'] ?? null);
        $data['service_details'] = $isEquipmentOrder ? null : ($data['service_details'] ?? null);
        $data['materials_used'] = $isEquipmentOrder ? null : ($data['materials_used'] ?? null);
        $data['defect'] = $isEquipmentOrder
            ? $data['defect']
            : ($data['service_type'] ?: ($data['service_details'] ?: 'Serviço externo'));
        $data['is_warranty_return'] = (bool) $warrantySourceOrder;
        $data['warranty_source_order_id'] = $warrantySourceOrder?->id;
        $budgetValidUntil = $data['budget_valid_until'] ?? null;
        unset($data['status_reason'], $data['status_change_kind'], $data['budget_valid_until'], $data['delivery_forecast_reason']);

        // O número é reservado dentro da transação: o SELECT MAX ... FOR UPDATE segura a ponta do
        // índice (tenant_id, order_number) até o commit, e uma criação simultânea no mesmo tenant
        // espera e recebe o número seguinte. Antes, calculado fora da transação, duas criações
        // simultâneas podiam obter o mesmo número e uma falhava na chave única
        // (VETOROS-PERFORMANCE-OS-03). O bcrypt da chave pública fica fora, para não alongar a trava.
        $order = DB::transaction(function () use ($data, $tenantId, $sourceSchedule, $warrantySourceOrder, $budgetValidUntil): Order {
            $data['order_number'] = TenantSequence::next(Order::class, 'order_number', $tenantId);
            $data['barcode'] = Ean13::fromNumber($data['order_number']);
            $order = Order::create($data);
            if ($sourceSchedule) {
                $sourceSchedule->update(['order_id' => $order->id]);
            }

            $this->orderTotalsService->recalculate($order);

            $this->orderStatusService->recordCreation(
                $order,
                OrderActor::userOrSystem($this->currentUser()),
                array_filter([
                    'source' => $sourceSchedule ? 'schedule' : 'manual',
                    'schedule_id' => $sourceSchedule?->id,
                    'warranty_source_order_id' => $warrantySourceOrder?->id,
                ], fn ($value) => $value !== null),
            );

            $this->orderBudgetService->syncFromOrder(
                $order,
                null,
                (int) $order->service_status,
                OrderActor::userOrSystem($this->currentUser()),
                $budgetValidUntil,
            );

            return $order;
        }, 3);
        event(new OrderLifecycleCreated($order->id, $this->currentUser()?->id, [
            'status' => (int) $order->service_status,
            'status_label' => OrderStatus::label($order->service_status),
            'customer_id' => $order->customer_id,
            'equipment_id' => $order->equipment_id,
            'is_warranty_return' => (bool) $order->is_warranty_return,
            'warranty_source_order_number' => $warrantySourceOrder?->order_number,
        ]));

        // Sem e-mail automático ao cliente (VETOROS-PERFORMANCE-OS-03): a empresa comunica pelo
        // WhatsApp, com os envios manuais da tela da OS.
        $successMessage = 'Ordem cadastrada com sucesso';

        $shouldShowLabelButton = $tenantId > 0
            ? (bool) Other::query()
                ->where('tenant_id', $tenantId)
                ->value('print_label_button_after_order_create')
            : false;

        if ($shouldShowLabelButton && ! $sourceSchedule) {
            return redirect()
                ->route('app.orders.create')
                ->with('success', $successMessage)
                ->with('label_print', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'print_url' => route('app.label-printing.print', [
                        'initialorder' => $order->order_number,
                        'quantity' => 1,
                        'format' => 'thermal',
                    ]),
                ]);
        }

        if ($sourceSchedule) {
            return redirect()
                ->route('app.schedules.show', ['schedule' => $sourceSchedule->id])
                ->with('success', $successMessage.' e vinculada ao agendamento.');
        }

        return redirect()->route('app.orders.index')->with('success', $successMessage);
    }

    /**
     * Display the specified resource.
     */
    public function show(Order $order, Request $request)
    {
        $this->authorize('view', $order);

        $order->load([
            'customer',
            'customerEquipment',
            'orderParts',
            'orderItems',
            'orderPayments',
        ]);

        // Somente as colunas que a tela usa. `models` (DISTINCT sobre todas as OS do tenant)
        // não era lido pelo frontend e foi removido.
        $equipments = Equipment::query()->get(['id', 'equipment']);
        $parts = Part::where('type', 'part')->get(['id', 'name', 'sale_price', 'quantity']);

        $technicals = User::whereIn('roles', [User::ROLE_TECHNICIAN, User::ROLE_ADMIN])
            ->where('status', 1)
            ->get(['id', 'name']);
        $paymentSummary = $this->buildPaymentSummary($order);
        $order = $this->appendPaymentReminderAvailability($order);
        $warrantySourceOrder = $order->warrantySourceOrder()->first(['id', 'order_number', 'warranty_expires_at']);

        if ($order->customer_equipment_id) {
            // Equipamento cadastrado: identidade real do aparelho, sem depender de heurística por texto.
            $historyQuery = Order::query()
                ->where('customer_equipment_id', $order->customer_equipment_id)
                ->whereKeyNot($order->id)
                ->whereNotNull('delivery_date');
        } else {
            // Fallback para OS antigas/avulsas sem equipamento cadastrado: casamento por cliente+tipo+modelo.
            $historyQuery = Order::query()
                ->where('customer_id', $order->customer_id)
                ->where('equipment_id', $order->equipment_id)
                ->whereKeyNot($order->id)
                ->whereNotNull('delivery_date');

            if (! empty($order->model)) {
                $historyQuery->where('model', $order->model);
            }
        }

        $equipmentHistory = $historyQuery
            ->orderByDesc('delivery_date')
            ->limit(5)
            ->get([
                'id',
                'order_number',
                'defect',
                'service_status',
                'delivery_date',
                'warranty_days',
                'warranty_expires_at',
                'service_cost',
            ]);

        $activeWarrantyOrder = $equipmentHistory
            ->first(fn (Order $historyOrder) => $historyOrder->warranty_expires_at && $historyOrder->warranty_expires_at->isFuture());

        return Inertia::render('app/orders/edit-order', [
            'order' => $order,
            'orderparts' => $order->orderParts,
            'orderPayments' => $order->orderPayments,
            'paymentSummary' => $paymentSummary,
            'technicals' => $technicals,
            'equipments' => $equipments,
            'parts' => $parts,
            'equipmentHistory' => [
                'total_previous_orders' => $equipmentHistory->count(),
                'has_recurrence' => $equipmentHistory->isNotEmpty(),
                'same_defect_count' => $equipmentHistory->filter(function (Order $historyOrder) use ($order) {
                    return strcasecmp(trim((string) $historyOrder->defect), trim((string) $order->defect)) === 0;
                })->count(),
                'active_warranty' => $activeWarrantyOrder ? [
                    'order_number' => $activeWarrantyOrder->order_number,
                    'warranty_expires_at' => $activeWarrantyOrder->warranty_expires_at?->toIso8601String(),
                ] : null,
                'is_warranty_return' => (bool) $order->is_warranty_return,
                'warranty_source_order' => $warrantySourceOrder ? [
                    'order_number' => $warrantySourceOrder->order_number,
                    'warranty_expires_at' => $warrantySourceOrder->warranty_expires_at?->toIso8601String(),
                ] : null,
                'history' => $equipmentHistory,
            ],
            'budgets' => $order->budgets()->with('items')->get()->reverse()->values(),
            'messages' => $order->messages()->limit(50)->get([
                'id', 'order_budget_id', 'channel', 'recipient', 'template', 'status',
                'sent_at', 'delivered_at', 'read_at', 'failed_at', 'error_message', 'created_at',
            ]),
            'page' => $request->page,
            'search' => $request->search,
            'status' => $request->status,
            'filter' => $request->filter,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Order $order, Request $request)
    {
        $this->authorize('view', $order);

        return redirect()->route('app.orders.show', [
            'order' => $order->id,
            'page' => $request->page,
            'search' => $request->search,
            'status' => $request->status,
            'filter' => $request->filter,
            'open_payments' => $request->get('open_payments'),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(OrderRequest $request, Order $order): RedirectResponse
    {
        $this->authorize('update', $order);

        $data = $request->all();
        $request->validated();
        $this->authorizeCustomerAndEquipmentChange($data, $order);
        if ($order->is_warranty_return) {
            $data['is_warranty_return'] = true;
            $data['warranty_source_order_id'] = $order->warranty_source_order_id;
        }
        Customer::query()->whereKey($data['customer_id'])->firstOrFail();
        $isEquipmentOrder = ($data['order_type'] ?? Order::TYPE_EQUIPMENT) === Order::TYPE_EQUIPMENT;
        if ($isEquipmentOrder) {
            Equipment::query()->whereKey($data['equipment_id'])->firstOrFail();
            $this->assertCustomerEquipmentMatches($data);
        }
        if (! empty($data['user_id'])) {
            User::query()
                ->whereKey($data['user_id'])
                ->whereIn('roles', [User::ROLE_TECHNICIAN, User::ROLE_ADMIN])
                ->where('status', 1)
                ->firstOrFail();
        }
        $data['budget_value'] = $this->normalizeMoneyValue($data['budget_value'] ?? 0);
        $data['service_value'] = $this->normalizeMoneyValue($data['service_value'] ?? 0);
        // parts_value e service_cost enviados pelo navegador são ignorados: o servidor recalcula
        // (OrderTotalsService). Desconto/acréscimo ausentes mantêm o valor já gravado.
        $data['discount_amount'] = $request->has('discount_amount')
            ? $this->normalizeMoneyValue($data['discount_amount'])
            : (string) ($order->discount_amount ?? '0.00');
        $data['surcharge_amount'] = $request->has('surcharge_amount')
            ? $this->normalizeMoneyValue($data['surcharge_amount'])
            : (string) ($order->surcharge_amount ?? '0.00');
        $nextParts = $this->requestedPartQuantities($data);
        $data['manual_parts_value'] = $this->resolveManualPartsValue($request, $data, $order, $nextParts);
        // Custo avulso: vazio = desconhecido (null), 0 = custo zero; ausente na requisição mantém o gravado.
        $data['manual_parts_cost'] = $request->has('manual_parts_cost')
            ? ($data['manual_parts_cost'] === null || $data['manual_parts_cost'] === '' ? null : $this->normalizeMoneyValue($data['manual_parts_cost']))
            : $order->manual_parts_cost;
        $warrantyDays = isset($data['warranty_days']) && $data['warranty_days'] !== '' ? max(0, (int) $data['warranty_days']) : null;
        $submittedDeliveryDate = ! empty($data['delivery_date']) ? Carbon::parse($data['delivery_date']) : null;
        $warrantySourceOrder = $isEquipmentOrder ? $this->warrantySourceOrder($data, $order) : null;
        $oldStatus = (int) $order->service_status;
        $newStatus = (int) $data['service_status'];
        $statusReason = trim((string) ($data['status_reason'] ?? '')) ?: null;
        $statusChangeKind = $data['status_change_kind'] ?? null;
        // Valida a transição antes de gravar qualquer campo, para não salvar a OS pela metade.
        $this->orderStatusService->assertTransition($oldStatus, $newStatus, $statusReason, $statusChangeKind);
        $actor = OrderActor::userOrSystem($this->currentUser());
        $previousTechnicianId = $order->user_id ? (int) $order->user_id : null;
        $newTechnicianId = ! empty($data['user_id']) ? (int) $data['user_id'] : null;
        $forecastReason = trim((string) ($data['delivery_forecast_reason'] ?? '')) ?: null;
        $budgetValidUntil = $request->has('budget_valid_until') ? ($data['budget_valid_until'] ?: null) : false;
        $successMessage = 'Ordem atualizada com sucesso';

        $changes = [];

        // OS, técnico, prazo, status, peças/estoque/movimentos, itens, totais, recebível e
        // comissão em uma única transação: qualquer falha desfaz tudo.
        DB::transaction(function () use ($order, $data, $isEquipmentOrder, $warrantyDays, $warrantySourceOrder, $oldStatus, $newStatus, $statusReason, $statusChangeKind, $actor, $previousTechnicianId, $newTechnicianId, $nextParts, $submittedDeliveryDate, $forecastReason, $budgetValidUntil, &$changes): void {
            Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $order->update([
                'order_type' => $data['order_type'] ?? Order::TYPE_EQUIPMENT,
                'customer_id' => $data['customer_id'],
                'equipment_id' => $isEquipmentOrder ? $data['equipment_id'] : null, // equipamento
                'customer_equipment_id' => $isEquipmentOrder ? ($data['customer_equipment_id'] ?? null) : null,
                'model' => $isEquipmentOrder ? $data['model'] : null,
                'password' => $isEquipmentOrder ? $data['password'] : null,
                'defect' => $isEquipmentOrder ? $data['defect'] : ($data['service_type'] ?: ($data['service_details'] ?: 'Serviço externo')),
                'service_type' => $isEquipmentOrder ? null : ($data['service_type'] ?? null),
                'service_details' => $isEquipmentOrder ? null : ($data['service_details'] ?? null),
                'materials_used' => $isEquipmentOrder ? null : ($data['materials_used'] ?? null),
                'state_conservation' => $isEquipmentOrder ? $data['state_conservation'] : null, // estado de conservação
                'accessories' => $isEquipmentOrder ? $data['accessories'] : null,
                'budget_description' => $data['budget_description'] ?? null,
                'budget_value' => $data['budget_value'] ?? 0,
                'budget_link' => $data['budget_link'] ?? null,
                'services_performed' => $data['services_performed'], // servicos executados
                'service_value' => $data['service_value'] ?? 0,
                'manual_parts_value' => $data['manual_parts_value'],
                'manual_parts_cost' => $data['manual_parts_cost'],
                'discount_amount' => $data['discount_amount'],
                'surcharge_amount' => $data['surcharge_amount'],
                'warranty_days' => $isEquipmentOrder ? $warrantyDays : null,
                'is_warranty_return' => (bool) $warrantySourceOrder,
                'warranty_source_order_id' => $warrantySourceOrder?->id,
                'service_status' => $oldStatus,
                'observations' => $data['observations'],
            ]);
            $changes = collect($order->getChanges())
                ->except(['updated_at'])
                ->toArray();

            // Técnico responsável: só pelo serviço de atribuição, que mantém o histórico temporal.
            $this->orderTechnicianAssignmentService->assign($order, $newTechnicianId, $actor);
            if ($previousTechnicianId !== $newTechnicianId) {
                $changes['user_id'] = $newTechnicianId;
            }

            // Prazo: renegociação vira evento; o prazo original nunca é sobrescrito.
            $this->orderDeadlineService->changeForecast($order, $data['delivery_forecast'] ?? null, $actor, $forecastReason);

            if ($newStatus !== $oldStatus) {
                // Entrar em "Entregue" grava a data da entrega; sair preserva a entrega anterior.
                $this->orderStatusService->transition($order, $newStatus, $actor, $statusReason, $statusChangeKind, [], $submittedDeliveryDate);
            } elseif ($newStatus === OrderStatus::DELIVERED && $submittedDeliveryDate) {
                $this->orderDeadlineService->correctDeliveryDate($order, $submittedDeliveryDate, $actor);
            }

            $addedPartIds = [];
            if ($nextParts !== null) {
                $addedPartIds = $this->orderPartsService->sync($order, $nextParts, $this->currentUser()?->id)['added'];
            }

            $this->orderItemSyncService->sync($order, $addedPartIds);
            $this->orderTotalsService->recalculate($order);

            // Orçamento versionado: rascunho, envio (status 3), aprovação/recusa (4/5) e novas versões.
            $this->orderBudgetService->syncFromOrder(
                $order,
                $oldStatus,
                $newStatus,
                $actor,
                $budgetValidUntil,
                $statusReason,
            );

            // Garantia conta da data real da entrega (preservada mesmo após reabertura).
            $order->forceFill([
                'warranty_expires_at' => $isEquipmentOrder && $order->delivery_date && $warrantyDays
                    ? Carbon::parse($order->delivery_date)->addDays($warrantyDays)
                    : null,
            ])->save();

            $fresh = $order->fresh(['orderPayments']);
            $this->financialReceivableService->syncOrder($fresh);
            $this->technicianCommissionService->syncOrder($fresh);
        });

        if ($newStatus !== $oldStatus) {
            $currentStatus = $newStatus;
            $statusLabel = OrderStatus::label($currentStatus);
            $statusChangeData = [
                'from' => (int) $oldStatus,
                'from_label' => OrderStatus::label($oldStatus),
                'to' => $currentStatus,
                'to_label' => $statusLabel,
                'changes' => $changes,
            ];
            event(new OrderLifecycleStatusChanged(
                $order->id,
                $this->currentUser()?->id,
                $statusChangeData,
                $statusChangeData,
            ));
            // Sem e-mail automático de status (VETOROS-PERFORMANCE-OS-03): histórico e auditoria
            // ficam acima; a comunicação com o cliente é feita pelo WhatsApp, manualmente.
        }

        $order = $order->fresh(['orderPayments']);

        $currentUser = $this->currentUser();
        if (
            $currentUser?->isTechnician()
            && ! is_null($order->user_id)
            && (int) $order->user_id !== (int) $currentUser->id
        ) {
            return redirect()
                ->route('app.orders.index')
                ->with('success', 'Ordem transferida e atualizada com sucesso');
        }

        return redirect()->route('app.orders.show', [
            'order' => $order->id,
            'page' => $request->page,
            'search' => $request->search,
            'status' => $request->status,
            'filter' => $request->filter,
        ])->with('success', $successMessage);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Order $order)
    {
        $this->authorize('delete', $order);

        $hasPayments = $order->orderPayments()->exists();
        $isSafeStatus = in_array((int) $order->service_status, [OrderStatus::OPEN, OrderStatus::CANCELLED], true);

        if (FiscalDocument::hasNativeHistoryFor($order)) {
            return back()->with('error', 'Ordens com nota fiscal emitida pelo sistema não podem ser excluídas, para preservar o histórico fiscal.');
        }

        if ($hasPayments || ! $isSafeStatus) {
            return back()->with(
                'error',
                'Não é possível excluir uma ordem que já teve orçamento gerado, pagamento registrado ou andamento no atendimento. Cancele a ordem em vez de excluí-la.'
            );
        }

        // Estoque devolvido pela camada central (movimento + custo), recebível, comissão e
        // a própria OS na mesma transação: qualquer falha desfaz tudo.
        DB::transaction(function () use ($order): void {
            $this->orderPartsService->returnAll($order, $this->currentUser()?->id);
            $this->financialReceivableService->deleteSource('order', (int) $order->id, (int) $order->tenant_id);
            $this->technicianCommissionService->deleteForOrder($order);
            $order->delete();
        });

        return redirect()->route('app.orders.index')->with('success', 'Ordem excluída com sucesso');
    }

    public function removePart(Request $request)
    {
        $this->authorize('create', Order::class);

        $validatedData = $request->validate([
            'order_id' => ['required', 'integer', TenantRule::exists('orders')],
            'part_id' => ['required', 'integer', TenantRule::exists('parts')],
        ]);

        $order = Order::find($validatedData['order_id']);
        abort_unless($order, 404);
        $this->authorize('update', $order);

        // Devolve ao estoque, remove só o item dessa peça e recalcula os totais no servidor,
        // tudo na mesma transação (sem usar o preço atual do cadastro).
        $removed = DB::transaction(function () use ($order, $validatedData): bool {
            if (! $this->orderPartsService->remove($order, (int) $validatedData['part_id'], $this->currentUser()?->id)) {
                return false;
            }

            $this->orderItemSyncService->sync($order);
            $this->orderTotalsService->recalculate($order);
            $this->financialReceivableService->syncOrder($order->fresh(['orderPayments']));

            return true;
        });

        if (! $removed) {
            return back()->with('error', 'A peça informada não está vinculada a esta ordem.');
        }

        return redirect()->route('app.orders.show', $order)->with('success', 'Peça removida e estoque devolvido com sucesso.');
    }

    public function storePayment(Request $request, Order $order): RedirectResponse
    {
        $this->authorize('update', $order);
        abort_unless($this->financeEnabled(), 403);

        $request->merge([
            'amount' => $this->normalizeMoneyFloat($request->input('amount')),
            'fee_amount' => $this->normalizeMoneyFloat($request->input('fee_amount')),
        ]);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'fee_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'required|in:pix,cartao,dinheiro,transferencia,boleto',
            'paid_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        $payment = $this->orderPaymentService->register($order, [
            ...$validated,
            'amount' => $this->roundMoney((float) $validated['amount']),
        ]);
        $paymentEventData = [
            'payment_id' => $payment->id,
            'cash_session_id' => $payment->cash_session_id,
            'amount' => (float) $payment->amount,
            'fee_amount' => (float) $payment->fee_amount,
            'net_amount' => (float) $payment->net_amount,
            'payment_method' => $validated['payment_method'],
            'paid_at' => $payment->paid_at?->toDateTimeString(),
        ];
        event(new OrderPaymentRegistered($order->id, $this->currentUser()?->id, $paymentEventData));

        return back()->with('success', 'Pagamento registrado com sucesso.');
    }

    public function destroyPayment(Order $order, OrderPayment $payment): RedirectResponse
    {
        $this->authorize('update', $order);
        abort_unless($this->financeEnabled(), 403);
        abort_unless((int) $payment->order_id === (int) $order->id, 404);

        try {
            $paymentData = $this->orderPaymentService->remove($payment);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        event(new OrderPaymentRemoved($order->id, $this->currentUser()?->id, $paymentData));

        return back()->with('success', 'Pagamento removido com sucesso.');
    }

    public function confirmMobilePayment(Order $order): RedirectResponse
    {
        $this->authorize('update', $order);
        abort_unless($this->financeEnabled() && $this->canConfirmMobilePayment(), 403);

        $payment = $this->orderPaymentService->confirmMobilePayment($order);

        $paymentEventData = [
            'payment_id' => $payment->id,
            'cash_session_id' => $payment->cash_session_id,
            'amount' => (float) $payment->amount,
            'payment_method' => $payment->payment_method,
            'paid_at' => $payment->paid_at?->toDateTimeString(),
            'source' => 'mobile_app_confirmation',
        ];
        event(new OrderPaymentRegistered($order->id, $this->currentUser()?->id, $paymentEventData));

        return back()->with('success', 'Pagamento conferido e inserido no caixa.');
    }

    public function paymentsData(Order $order)
    {
        $this->authorize('view', $order);
        abort_unless($this->financeEnabled(), 403);

        $order->load('customer');
        $orderPayments = $order->orderPayments()->latest('paid_at')->get();
        $order->setRelation('orderPayments', $orderPayments);
        $paymentSummary = $this->buildPaymentSummary($order);

        return response()->json([
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'can_send_payment_reminder' => $this->shouldSendCustomerMailer($order, $order->customer?->email),
            ],
            'orderPayments' => $orderPayments,
            'paymentSummary' => $paymentSummary,
            'pendingMobilePayment' => $order->technician_local_payment_received
                && $order->technician_local_payment_status === OrderPaymentService::MOBILE_PAYMENT_PENDING
                ? [
                    'amount' => $order->technician_local_payment_amount,
                    'payment_method' => $order->technician_local_payment_method,
                    'notes' => $order->technician_local_payment_notes,
                    'received_at' => $order->technician_local_payment_received_at,
                    'user_id' => $order->technician_local_payment_user_id,
                ]
                : null,
        ]);
    }

    public function registerFiscal(Request $request, Order $order): RedirectResponse
    {
        $this->authorize('update', $order);

        $validated = $request->validate([
            'fiscal_document_number' => 'required|string|max:120',
            'fiscal_document_url' => 'nullable|url|max:500',
            'fiscal_issued_at' => 'nullable|date',
            'fiscal_notes' => 'nullable|string|max:500',
        ]);

        try {
            $document = $this->fiscalDocumentService->registerManualOrder($order, $validated, (int) Auth::id());
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Comprovante fiscal da ordem registrado com sucesso.');
    }

    public function sendPaymentReminder(Order $order): RedirectResponse
    {
        $this->authorize('update', $order);
        abort_unless($this->financeEnabled(), 403);

        $order->load('customer', 'orderPayments');
        $paymentSummary = $this->buildPaymentSummary($order);

        if ((float) ($paymentSummary['total_order'] ?? 0) <= 0) {
            return back()->with('error', 'Defina os valores financeiros da ordem antes de enviar lembrete.');
        }

        if ((float) ($paymentSummary['remaining'] ?? 0) <= 0) {
            return back()->with('success', 'Esta ordem já está quitada, nenhum lembrete foi enviado.');
        }

        if (empty($order->delivery_date)) {
            return back()->with('error', 'O lembrete só pode ser enviado após a entrega do equipamento.');
        }

        $customerEmail = trim((string) ($order->customer?->email ?? ''));

        if (! $this->shouldSendCustomerMailer($order, $customerEmail)) {
            return back()->with('error', 'Envio indisponível: cliente sem e-mail válido ou SMTP do cliente não configurado.');
        }

        $isOverdue = false;
        if (! empty($order->delivery_date)) {
            $isOverdue = Carbon::parse($order->delivery_date)->lt(now()->subDays(7));
        }

        try {
            $this->orderNotificationService->sendPaymentReminder($order, $paymentSummary, $isOverdue);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Falha ao enviar o e-mail de cobrança. Verifique a configuração SMTP e tente novamente.');
        }

        $this->logOrderAction($order, 'payment_reminder_sent', [
            'channel' => 'email',
            'recipient' => $customerEmail,
            'remaining' => (float) ($paymentSummary['remaining'] ?? 0),
            'is_overdue' => $isOverdue,
            'trigger' => 'manual',
        ]);

        return back()->with('success', 'E-mail de cobrança/lembrete enviado com sucesso.');
    }

    public function sendBudgetFollowUp(Order $order): RedirectResponse
    {
        $this->authorize('update', $order);

        $order->load('customer', 'tenant');

        if ((int) $order->service_status !== OrderStatus::BUDGET_GENERATED) {
            return back()->with('error', 'O acompanhamento de orçamento só pode ser enviado quando a ordem estiver com orçamento gerado.');
        }

        $customerEmail = trim((string) ($order->customer?->email ?? ''));

        if (! $this->shouldSendCustomerMailer($order, $customerEmail)) {
            return back()->with('error', 'Envio indisponível: cliente sem e-mail válido ou SMTP do cliente não configurado.');
        }

        $daysPending = $this->communicationDaysPending($order);

        try {
            $this->orderNotificationService->sendBudgetFollowUp($order, $daysPending);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Falha ao enviar o acompanhamento do orçamento. Verifique a configuração SMTP e tente novamente.');
        }

        $this->logOrderAction($order, 'budget_follow_up_sent', [
            'channel' => 'email',
            'recipient' => $customerEmail,
            'days_pending' => $daysPending,
            'trigger' => 'manual',
        ]);

        return back()->with('success', 'Acompanhamento de orçamento enviado com sucesso.');
    }

    public function sendCustomerUpdate(Request $request, Order $order): RedirectResponse
    {
        $this->authorize('update', $order);

        if ((int) $order->service_status === OrderStatus::DELIVERED) {
            return back()->with('error', 'Esta ordem já foi entregue, não é possível enviar uma atualização de andamento.');
        }

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:500'],
        ]);

        $order->load('customer', 'tenant');
        $customerEmail = trim((string) ($order->customer?->email ?? ''));
        $note = trim($validated['note']);

        $order->update([
            'customer_update_note' => $note,
            'customer_update_note_at' => now(),
        ]);

        if (! $this->shouldSendCustomerMailer($order, $customerEmail)) {
            return back()->with('success', 'Atualização salva na ordem. E-mail não enviado: cliente sem e-mail válido ou SMTP não configurado.');
        }

        try {
            // Envio manual, pedido pelo usuário nesta ação; não há mais envio automático de status.
            $this->orderNotificationService->sendStatusUpdated($order->fresh(['customer', 'tenant']), OrderStatus::label((int) $order->service_status), $note);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('success', 'Atualização salva na ordem, mas houve falha ao enviar o e-mail.');
        }

        return back()->with('success', 'Atualização enviada ao cliente por e-mail e salva na ordem.');
    }

    /**
     * Envia, via WAHA, uma mensagem de WhatsApp já composta pelo frontend (a partir dos
     * templates configurados pelo tenant) para o telefone cadastrado do cliente da OS.
     */
    public function sendWhatsapp(Request $request, Order $order): RedirectResponse
    {
        $this->authorize('update', $order);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'template' => ['nullable', 'string', Rule::in(OrderMessageService::WHATSAPP_TEMPLATES)],
        ]);

        $order->loadMissing('customer');
        $phone = $order->customer?->whatsapp;
        $template = $validated['template'] ?? null;
        $recipient = WhatsAppPhone::isValid($phone) ? WhatsAppPhone::normalize($phone) : null;

        try {
            $sent = $this->whatsAppService->sendText((int) $order->tenant_id, $phone, $validated['message']);
        } catch (WhatsAppException $exception) {
            // A mensagem da exceção já é segura para o usuário (sem credenciais do WAHA).
            $this->orderMessageService->recordFailed($order, OrderMessage::CHANNEL_WHATSAPP, $recipient, $template, 'waha', class_basename($exception), $exception->getMessage(), $this->currentUser()?->id);

            return back()->with('error', $exception->getMessage());
        }

        $this->orderMessageService->recordSent($order, OrderMessage::CHANNEL_WHATSAPP, $sent['chat_id'], $template, 'waha', $sent['response'], $this->currentUser()?->id);

        return back()->with('success', 'Mensagem encaminhada ao WhatsApp. Acompanhe o status de entrega.');
    }

    public function markFeedback(Order $order)
    {
        $this->authorize('update', $order);

        $feedbackThreshold = $this->customerFeedbackRequestThreshold();
        $feedbackExpirationThreshold = $this->customerFeedbackExpirationThreshold();

        if ((int) $order->service_status !== OrderStatus::DELIVERED || ! $order->delivery_date) {
            return back()->with('error', 'Esta ordem não está elegível para feedback.');
        }

        $deliveryDate = Carbon::parse($order->delivery_date);
        $isInWindow = $deliveryDate->lte($feedbackThreshold) && $deliveryDate->gt($feedbackExpirationThreshold);

        if (! $isInWindow) {
            return back()->with('error', 'Esta ordem ainda não está elegível para feedback.');
        }

        if ((bool) $order->feedback) {
            return back()->with('success', 'Feedback já foi marcado como realizado.');
        }

        $order->update(['feedback' => 1]);

        return back()->with('success', 'Feedback marcado como realizado.');
    }
}

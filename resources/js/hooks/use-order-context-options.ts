import { useEffect, useRef, useState } from 'react';

export type WarrantySourceOrderOption = {
    id: number;
    order_number: number;
    customer_id: number;
    equipment_id: number;
    model?: string | null;
    delivery_date?: string | null;
    warranty_expires_at: string | null;
};

export type WarrantySourceLookup = {
    status:
        | 'eligible'
        | 'invalid'
        | 'not_found'
        | 'same_order'
        | 'not_delivered'
        | 'no_warranty'
        | 'expired'
        | 'select_equipment'
        | 'legacy_unproven'
        | 'other_equipment';
    order_number: number | null;
    warranty_expires_at?: string;
};

export type ActiveOrderOption = {
    id: number;
    order_number: number;
    customer_id: number;
    equipment_id: number | null;
    model?: string | null;
    service_status: number;
    updated_at: string;
};

type Options = {
    excludeOrderId?: number | null;
    currentSourceOrderId?: number | null;
    /** Número da OS de origem digitado: o servidor procura entre todas as candidatas elegíveis. */
    warrantySearch?: string;
    debounceMs?: number;
};

/**
 * OS de origem para garantia e OS em andamento do cliente/equipamento escolhidos, buscadas no
 * servidor só quando o cliente muda (com debounce e cancelamento da requisição anterior).
 * Substitui as listas de todas as OS do tenant que iam no carregamento do formulário.
 */
export function useOrderContextOptions(
    customerId: string | number | null | undefined,
    equipmentId: string | number | null | undefined,
    customerEquipmentId: string | number | null | undefined,
    options: Options = {},
) {
    const { excludeOrderId, currentSourceOrderId, warrantySearch = '', debounceMs = 250 } = options;
    const [warrantySourceOrders, setWarrantySourceOrders] = useState<WarrantySourceOrderOption[]>([]);
    const [warrantySourceLookup, setWarrantySourceLookup] = useState<WarrantySourceLookup | null>(null);
    const [activeOrders, setActiveOrders] = useState<ActiveOrderOption[]>([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(false);
    const requestVersion = useRef(0);

    useEffect(() => {
        const customer = String(customerId ?? '').trim();
        const equipment = String(equipmentId ?? '').trim();
        const customerEquipment = String(customerEquipmentId ?? '').trim();
        const search = warrantySearch.trim();
        const version = ++requestVersion.current;

        // Descarta de imediato o resultado do cliente/aparelho anterior.
        setWarrantySourceOrders([]);
        setWarrantySourceLookup(null);

        if (!customer) {
            setActiveOrders([]);
            setLoading(false);
            setError(false);
            return;
        }

        // Carregando desde já (inclusive durante o debounce), para não exibir "sem garantia"
        // enquanto a consulta do novo cliente/aparelho/número ainda nem saiu.
        setLoading(true);
        setError(false);

        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const params: Record<string, string> = { customer_id: customer };
                if (equipment) params.equipment_id = equipment;
                if (customerEquipment) params.customer_equipment_id = customerEquipment;
                if (excludeOrderId) params.exclude_order_id = String(excludeOrderId);
                if (currentSourceOrderId) params.current_source_order_id = String(currentSourceOrderId);
                if (search) params.warranty_search = search;

                const response = await fetch(route('app.orders.context-options', params), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error(`HTTP ${response.status}`);

                const payload = (await response.json()) as {
                    warrantySourceOrders?: WarrantySourceOrderOption[];
                    warrantySourceLookup?: WarrantySourceLookup | null;
                    activeOrders?: ActiveOrderOption[];
                };
                if (version !== requestVersion.current) return;
                setWarrantySourceOrders(payload.warrantySourceOrders ?? []);
                setWarrantySourceLookup(payload.warrantySourceLookup ?? null);
                setActiveOrders(payload.activeOrders ?? []);
            } catch (error) {
                if ((error as Error).name === 'AbortError') return;
                if (version !== requestVersion.current) return;
                setWarrantySourceOrders([]);
                setActiveOrders([]);
                setError(true);
            } finally {
                if (!controller.signal.aborted && version === requestVersion.current) setLoading(false);
            }
        }, debounceMs);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [customerId, equipmentId, customerEquipmentId, excludeOrderId, currentSourceOrderId, warrantySearch, debounceMs]);

    return { warrantySourceOrders, warrantySourceLookup, activeOrders, loading, error };
}

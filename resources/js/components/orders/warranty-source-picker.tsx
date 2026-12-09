import { Input } from '@/components/ui/input';
import type { WarrantySourceLookup, WarrantySourceOrderOption } from '@/hooks/use-order-context-options';
import { useEffect, useState } from 'react';

type Props = {
    value: string;
    onChange: (value: string) => void;
    search: string;
    onSearchChange: (value: string) => void;
    orders: WarrantySourceOrderOption[];
    lookup: WarrantySourceLookup | null;
    loading: boolean;
    error: boolean;
    hasEquipment: boolean;
    emptyMessage: string;
};

const formatDate = (value?: string | null) => (value ? new Date(value).toLocaleDateString('pt-BR') : '-');

const optionLabel = (item: WarrantySourceOrderOption) =>
    `OS #${item.order_number}${item.model ? ` • ${item.model}` : ''} • garantia até ${formatDate(item.warranty_expires_at)}`;

function lookupMessage(lookup: WarrantySourceLookup): string | null {
    const number = lookup.order_number ? `A OS #${lookup.order_number}` : 'A OS informada';

    switch (lookup.status) {
        case 'eligible':
            return null;
        case 'invalid':
            return 'Informe só o número da OS, por exemplo 404, #404 ou OS #404.';
        case 'not_found':
            return `${number} não foi encontrada para este cliente.`;
        case 'same_order':
            return `${number} é a própria OS em edição.`;
        case 'not_delivered':
            return `${number} ainda não foi entregue, por isso não tem garantia em vigor.`;
        case 'no_warranty':
            return `${number} foi entregue sem prazo de garantia (campo “Garantia em dias” vazio). Informe o prazo nela para poder vinculá-la.`;
        case 'expired':
            return `${number} teve a garantia encerrada em ${formatDate(lookup.warranty_expires_at)}.`;
        case 'select_equipment':
            return 'Selecione o equipamento do cliente para conferir a garantia.';
        case 'legacy_unproven':
            return `${number} é anterior ao cadastro de aparelhos e o modelo gravado nela não identifica este aparelho com segurança.`;
        case 'other_equipment':
            return `${number} pertence a outro aparelho deste cliente.`;
    }
}

/**
 * Seletor da OS de origem de um retorno em garantia. A busca pelo número vai ao servidor, que
 * procura entre todas as candidatas elegíveis (a lista inicial é limitada).
 */
export default function WarrantySourcePicker({
    value,
    onChange,
    search,
    onSearchChange,
    orders,
    lookup,
    loading,
    error,
    hasEquipment,
    emptyMessage,
}: Props) {
    // Mantém a opção escolhida visível quando uma nova busca não a inclui.
    const [selected, setSelected] = useState<WarrantySourceOrderOption | null>(null);

    useEffect(() => {
        if (!value) {
            setSelected(null);
            return;
        }
        const match = orders.find((item) => String(item.id) === value);
        if (match) setSelected(match);
    }, [orders, value]);

    const options = selected && String(selected.id) === value && !orders.some((item) => item.id === selected.id) ? [selected, ...orders] : orders;
    const message = lookup ? lookupMessage(lookup) : null;
    const searching = search.trim() !== '';

    return (
        <div className="grid gap-2">
            <Input
                type="search"
                inputMode="numeric"
                value={search}
                onChange={(event) => onSearchChange(event.target.value)}
                placeholder="Buscar OS de origem pelo número (ex.: 404)"
                aria-label="Buscar OS de origem pelo número"
                autoComplete="off"
                disabled={!hasEquipment}
            />
            <select
                value={value}
                onChange={(event) => onChange(event.target.value)}
                className="border-input bg-background h-10 rounded-md border px-3 text-sm"
                aria-label="OS de origem"
                disabled={!hasEquipment}
            >
                <option value="">{hasEquipment ? 'Selecione a OS de origem' : 'Selecione primeiro o equipamento do cliente'}</option>
                {options.map((item) => (
                    <option key={item.id} value={item.id}>
                        {optionLabel(item)}
                    </option>
                ))}
            </select>
            {hasEquipment && loading && <p className="text-muted-foreground text-sm">Consultando garantias disponíveis…</p>}
            {hasEquipment && !loading && error && (
                <p className="text-sm text-red-600 dark:text-red-400">
                    Não foi possível consultar as garantias. Tente selecionar o aparelho novamente.
                </p>
            )}
            {hasEquipment && !loading && !error && message && <p className="text-sm text-amber-700 dark:text-amber-300">{message}</p>}
            {hasEquipment && !loading && !error && !searching && orders.length === 0 && (
                <p className="text-sm text-amber-700 dark:text-amber-300">{emptyMessage}</p>
            )}
        </div>
    );
}

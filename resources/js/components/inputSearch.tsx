import { cn } from '@/lib/utils';
import { router, useForm, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from './ui/button';
import { Input } from './ui/input';

interface SearchMode {
    value: string;
    label: string;
    placeholder?: string;
}

interface SearchProps {
    placeholder: string;
    url: string;
    date?: boolean;
    className?: string;
    /** Modos opcionais de busca, enviados no parâmetro search_mode (o primeiro é o padrão). */
    modes?: SearchMode[];
    /** Modo que o servidor aplica quando a URL traz search sem search_mode (ex.: links antigos). */
    implicitMode?: string;
}

const SEARCH_DEBOUNCE_MS = 400;

export default function InputSearch({ placeholder, url, date, className, modes, implicitMode }: SearchProps) {
    const { ziggy } = usePage<{ ziggy?: { query?: Record<string, string> } }>().props;
    const currentQuery = ziggy?.query ?? {};

    const { data, setData, processing } = useForm({
        search: currentQuery.search ?? '',
    });

    const [mode, setMode] = useState<string | undefined>(() => {
        if (modes?.some((item) => item.value === currentQuery.search_mode)) return currentQuery.search_mode;
        return currentQuery.search && implicitMode ? implicitMode : modes?.[0]?.value;
    });
    const activeMode = modes?.find((item) => item.value === mode);

    const debounceRef = useRef<ReturnType<typeof setTimeout> | null>(null);

    // Evita disparar uma busca pendente depois que a tela já foi trocada.
    useEffect(() => {
        return () => {
            if (debounceRef.current) clearTimeout(debounceRef.current);
        };
    }, []);

    function performSearch(value: string, searchMode = mode) {
        const search = value.trim();

        router.get(
            route(url),
            {
                ...currentQuery,
                page: undefined,
                search: search || undefined,
                search_mode: modes && search ? searchMode : undefined,
            },
            {
                preserveState: true,
                replace: true,
            },
        );
    }

    function handleChange(e: React.ChangeEvent<HTMLInputElement>) {
        const value = e.target.value;
        setData('search', value);

        if (debounceRef.current) clearTimeout(debounceRef.current);
        debounceRef.current = setTimeout(() => performSearch(value), SEARCH_DEBOUNCE_MS);
    }

    function handleSubmit(e: React.FormEvent<HTMLFormElement>) {
        e.preventDefault();
        if (debounceRef.current) clearTimeout(debounceRef.current);
        performSearch(data.search ?? '');
    }

    function handleModeChange(e: React.ChangeEvent<HTMLSelectElement>) {
        const nextMode = e.target.value;
        setMode(nextMode);
        if (debounceRef.current) clearTimeout(debounceRef.current);
        if (String(data.search ?? '').trim()) performSearch(data.search ?? '', nextMode);
    }

    function handleClearSearch() {
        if (debounceRef.current) clearTimeout(debounceRef.current);
        setData('search', '');
        performSearch('');
    }

    return (
        <form onSubmit={handleSubmit} className={cn('w-full min-w-0', className)}>
            <div className="flex w-full">
                {modes && modes.length > 1 && (
                    <select
                        value={mode}
                        onChange={handleModeChange}
                        className="border-input bg-background h-9 shrink-0 rounded-l-md rounded-r-none border border-r-0 px-2 text-sm"
                        aria-label="Tipo de busca"
                        title="Tipo de busca"
                    >
                        {modes.map((item) => (
                            <option key={item.value} value={item.value}>
                                {item.label}
                            </option>
                        ))}
                    </select>
                )}
                <div className="relative w-full min-w-0">
                    <Input
                        className={cn('pr-16', modes && modes.length > 1 && 'rounded-l-none')}
                        name="search"
                        value={data.search}
                        onChange={handleChange}
                        type={date ? 'date' : 'search'}
                        placeholder={activeMode?.placeholder ?? placeholder}
                        autoComplete="off"
                    />
                    <div className="absolute top-0 right-0 flex h-full items-center">
                        {String(data.search ?? '').length > 0 && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="h-full rounded-none border-l"
                                onClick={handleClearSearch}
                                title="Limpar busca"
                                aria-label="Limpar busca"
                            >
                                <X className="h-4 w-4" />
                            </Button>
                        )}
                        <Button
                            type="submit"
                            variant="default"
                            size="icon"
                            disabled={processing}
                            className="h-full rounded-l-none"
                            aria-label="Buscar"
                            title="Buscar agora"
                        >
                            <Search className="h-4 w-4" />
                        </Button>
                    </div>
                </div>
            </div>
        </form>
    );
}

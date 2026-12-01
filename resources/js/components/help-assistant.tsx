import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import axios from 'axios';
import { BookOpenText, Sparkles, ThumbsDown, ThumbsUp } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

/**
 * Assistente do manual (VETORML-13). Mesmo contrato do VetorLeads: resposta extraída do tópico local, sem IA
 * generativa. Este arquivo é igual no VetorOS e no VetorSales; cada busca de ajuda decide onde exibi-lo.
 */
export type AssistantTopic = { slug: string; title: string };
export type AssistantAnswer = {
    id: string;
    outcome: 'answered' | 'no_evidence' | 'unavailable';
    topic?: AssistantTopic & { category?: string | null };
    summary?: string | null;
    section?: string | null;
    details?: string[];
    steps?: string[];
    evidence?: { section: string | null; excerpt: string };
    related?: AssistantTopic[];
    suggestions?: AssistantTopic[];
};
export type AssistantState =
    | { kind: 'idle' }
    | { kind: 'loading'; question: string }
    | { kind: 'answer'; question: string; answer: AssistantAnswer }
    | { kind: 'error'; question: string; message: string };

/** Frase com cara de pergunta vai ao assistente; termos curtos continuam filtrando os tópicos. */
export function isQuestion(text: string): boolean {
    const value = text.trim();
    return value.length >= 8 && (value.endsWith('?') || value.split(/\s+/).length >= 3);
}

export function useHelpAssistant(enabled: boolean) {
    const [available, setAvailable] = useState(false);
    const [state, setState] = useState<AssistantState>({ kind: 'idle' });

    useEffect(() => {
        if (!enabled) return;
        axios
            .get<{ available: boolean }>(route('app.help-assistant.status'))
            .then(({ data }) => setAvailable(Boolean(data.available)))
            .catch(() => setAvailable(false)); // a ajuda comum continua funcionando
    }, [enabled]);

    const ask = useCallback(async (question: string) => {
        setState({ kind: 'loading', question });
        try {
            const { data } = await axios.post<AssistantAnswer>(route('app.help-assistant.ask'), {
                question,
                page: window.location.pathname,
            });
            setState({ kind: 'answer', question, answer: data });
        } catch (error) {
            const status = axios.isAxiosError(error) ? error.response?.status : undefined;
            const message =
                status === 429
                    ? 'Muitas perguntas seguidas. Aguarde um minuto e tente de novo.'
                    : status === 422
                      ? 'Escreva a pergunta com pelo menos 3 letras e até 300 caracteres.'
                      : 'O assistente não respondeu agora. Use a busca do manual.';
            setState({ kind: 'error', question, message });
        }
    }, []);

    const reset = useCallback(() => setState({ kind: 'idle' }), []);

    return { available, state, ask, reset };
}

type ViewProps = {
    state: AssistantState;
    onOpenTopic: (slug: string) => void;
    onSearchManual: () => void;
};

export function HelpAssistantView({ state, onOpenTopic, onSearchManual }: ViewProps) {
    const [rated, setRated] = useState<boolean | null>(null);
    useEffect(() => setRated(null), [state]);

    if (state.kind === 'idle') return null;

    if (state.kind === 'loading') {
        return (
            <div className="space-y-3" aria-busy="true" aria-label="Buscando a resposta no manual">
                <Skeleton className="h-5 w-2/3" />
                <Skeleton className="h-4 w-full" />
                <Skeleton className="h-4 w-5/6" />
                <Skeleton className="h-4 w-4/6" />
            </div>
        );
    }

    if (state.kind === 'error') {
        return (
            <div className="space-y-3 text-sm">
                <p role="alert" className="text-destructive">
                    {state.message}
                </p>
                <Button variant="outline" className="min-h-10" onClick={onSearchManual}>
                    Buscar no manual
                </Button>
            </div>
        );
    }

    const { answer } = state;

    const rate = (helpful: boolean) => {
        setRated(helpful); // otimista: a avaliação é auxiliar
        axios.post(route('app.help-assistant.feedback'), { id: answer.id, helpful }).catch(() => setRated(null));
    };

    if (answer.outcome !== 'answered' || !answer.topic) {
        return (
            <div className="space-y-3 text-sm">
                <p className="text-muted-foreground">
                    {answer.outcome === 'unavailable'
                        ? 'O assistente está indisponível agora. A busca do manual continua funcionando.'
                        : 'Não encontrei no manual uma resposta segura para esta pergunta. Tente outras palavras ou veja os tópicos abaixo.'}
                </p>
                {(answer.suggestions ?? []).length > 0 && (
                    <div className="flex flex-col gap-1">
                        {answer.suggestions!.map((topic) => (
                            <Button key={topic.slug} variant="ghost" className="min-h-10 justify-start gap-2" onClick={() => onOpenTopic(topic.slug)}>
                                <BookOpenText className="size-4 shrink-0" />
                                {topic.title}
                            </Button>
                        ))}
                    </div>
                )}
                <Button variant="outline" className="min-h-10" onClick={onSearchManual}>
                    Buscar no manual
                </Button>
            </div>
        );
    }

    return (
        <div className="space-y-4 text-sm leading-relaxed">
            <div className="flex items-start gap-2">
                <Sparkles className="text-primary mt-0.5 size-4 shrink-0" aria-hidden />
                <div>
                    <p className="font-semibold">{answer.topic.title}</p>
                    {answer.section && <p className="text-muted-foreground text-xs">{answer.section}</p>}
                </div>
            </div>
            {answer.summary && <p>{answer.summary}</p>}
            {(answer.details ?? []).map((text, index) => (
                <p key={index}>{text}</p>
            ))}
            {(answer.steps ?? []).length > 0 && (
                <ol className="list-decimal space-y-1 pl-5">
                    {answer.steps!.map((step, index) => (
                        <li key={index}>{step}</li>
                    ))}
                </ol>
            )}
            {answer.evidence?.excerpt && (
                <blockquote className="text-muted-foreground border-l-2 pl-3 text-xs">
                    {answer.evidence.section && <span className="font-medium">{answer.evidence.section}: </span>}
                    {answer.evidence.excerpt}
                </blockquote>
            )}
            <div className="flex flex-wrap gap-2">
                <Button variant="outline" className="min-h-10 gap-2" onClick={() => onOpenTopic(answer.topic!.slug)}>
                    <BookOpenText className="size-4" />
                    Ver tópico completo
                </Button>
                {(answer.related ?? []).map((topic) => (
                    <Button key={topic.slug} variant="ghost" className="min-h-10" onClick={() => onOpenTopic(topic.slug)}>
                        {topic.title}
                    </Button>
                ))}
            </div>
            <div className="text-muted-foreground flex items-center gap-2 border-t pt-3 text-xs">
                {rated === null ? (
                    <>
                        <span>Esta resposta ajudou?</span>
                        <Button variant="ghost" size="icon" className="size-10" aria-label="Ajudou" onClick={() => rate(true)}>
                            <ThumbsUp className="size-4" />
                        </Button>
                        <Button variant="ghost" size="icon" className="size-10" aria-label="Não ajudou" onClick={() => rate(false)}>
                            <ThumbsDown className="size-4" />
                        </Button>
                    </>
                ) : (
                    <span>Obrigado pela avaliação.</span>
                )}
            </div>
        </div>
    );
}

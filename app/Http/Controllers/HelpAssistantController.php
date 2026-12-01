<?php

namespace App\Http\Controllers;

use App\Http\Requests\HelpAssistant\AskRequest;
use App\Http\Requests\HelpAssistant\FeedbackRequest;
use App\Models\HelpAssistantAnswer;
use App\Services\HelpAssistant\KnowledgeAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Assistente de conhecimento do manual (VETORML-13). Só leitura; desligado por padrão. */
class HelpAssistantController extends Controller
{
    public function __construct(private KnowledgeAssistant $assistant) {}

    public function status(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        return response()->json(['available' => $this->assistant->availableFor($tenantId !== null ? (int) $tenantId : null)]);
    }

    public function ask(AskRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json($this->assistant->ask($request->user(), $data['question'], $data['page'] ?? null));
    }

    public function feedback(FeedbackRequest $request): JsonResponse
    {
        $data = $request->validated();
        $updated = HelpAssistantAnswer::query()
            ->where('uuid', $data['id'])
            ->where('user_id', $request->user()->id)
            ->update(['helpful' => (bool) $data['helpful'], 'rated_at' => now()]);
        abort_if($updated === 0, 404);

        return response()->json(['ok' => true]);
    }
}

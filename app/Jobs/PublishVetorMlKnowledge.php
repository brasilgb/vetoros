<?php

namespace App\Jobs;

use App\Services\VetorMl\KnowledgeSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envia ao VetorML os eventos pendentes da outbox do manual (VETORML-13). Falhas ficam no próprio evento,
 * com nova tentativa agendada; o agendador (vetorml:knowledge-sync --publish) retoma o que estiver vencido.
 * Nunca afeta a importação do manual.
 */
class PublishVetorMlKnowledge implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(KnowledgeSync $sync): void
    {
        $sync->publishDue();
    }
}

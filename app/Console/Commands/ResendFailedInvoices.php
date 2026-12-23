<?php

namespace App\Console\Commands;

use App\Models\Admin\TenantSubscriptionCharge;
use App\Models\Admin\TenantSubscriptionChargeDelivery;
use App\Models\App\Payment;
use App\Services\Commercial\SaasContractService;
use App\Services\SubscriptionInvoiceService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Recuperação depois de uma queda do SMTP institucional: faturas pagas cujo e-mail falhou. O agendador
 * desiste da fatura de contrato na 3ª falha, e a do plano só é tentada na confirmação do pagamento.
 * Sem --send apenas lista; nunca altera cobrança, pagamento ou nota.
 */
class ResendFailedInvoices extends Command
{
    protected $signature = 'vetoros:resend-failed-invoices {--since= : Só pagamentos a partir desta data (AAAA-MM-DD)} {--send : Envia de fato; sem ela, só lista}';

    protected $description = 'Lista e, com --send, reenvia as faturas pagas de assinatura cujo e-mail falhou';

    public function handle(SaasContractService $contracts, SubscriptionInvoiceService $invoices): int
    {
        $since = $this->option('since') ? Carbon::parse((string) $this->option('since'))->startOfDay() : null;
        $rows = [];
        $failed = 0;

        $charges = TenantSubscriptionCharge::query()
            ->where('status', TenantSubscriptionCharge::STATUS_PAID)
            ->whereNull('invoice_sent_at')
            ->whereHas('deliveries', fn ($query) => $query
                ->where('kind', TenantSubscriptionChargeDelivery::KIND_INVOICE)
                ->where('status', TenantSubscriptionChargeDelivery::STATUS_FAILED))
            ->when($since, fn ($query) => $query->where('paid_at', '>=', $since))
            ->with('tenant')
            ->orderBy('id')
            ->get();

        foreach ($charges as $charge) {
            $result = 'pendente';
            if ($this->option('send')) {
                $delivery = $contracts->sendInvoice($charge);
                $sent = $delivery->status === TenantSubscriptionChargeDelivery::STATUS_SENT;
                $result = $sent ? 'enviada' : 'falhou: '.$delivery->error;
                $failed += $sent ? 0 : 1;
            }
            $rows[] = ['contrato', $charge->id, $charge->tenant?->company, $charge->tenant?->email, $charge->paid_at?->format('d/m/Y'), $result];
        }

        $payments = Payment::query()
            ->where('status', Payment::STATUS_PAID)
            ->whereNotNull('plan_id')
            ->whereNull('tenant_subscription_charge_id')
            ->whereNull('invoice_email_sent_at')
            ->whereNotNull('invoice_email_error')
            ->when($since, fn ($query) => $query->where('paid_at', '>=', $since))
            ->with(['tenant', 'plan'])
            ->orderBy('id')
            ->get()
            ->filter(fn (Payment $payment) => $payment->tenant && $payment->plan);

        foreach ($payments as $payment) {
            $result = 'pendente';
            if ($this->option('send')) {
                $invoices->sendPaidInvoice($payment, $payment->tenant, $payment->plan);
                $payment->refresh();
                $sent = $payment->invoice_email_sent_at !== null;
                $result = $sent ? 'enviada' : 'falhou: '.$payment->invoice_email_error;
                $failed += $sent ? 0 : 1;
            }
            $rows[] = ['plano', $payment->id, $payment->tenant->company, $payment->tenant->email, $payment->paid_at?->format('d/m/Y'), $result];
        }

        if ($rows === []) {
            $this->info('Nenhuma fatura com falha de envio.');

            return self::SUCCESS;
        }

        $this->table(['Tipo', 'ID', 'Empresa', 'E-mail', 'Pago em', 'Resultado'], $rows);
        if (! $this->option('send')) {
            $this->info('Nada foi enviado. Rode de novo com --send para reenviar.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

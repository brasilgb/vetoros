<?php

namespace Tests\Feature\Admin;

use App\Mail\SaasChargeInvoiceMail;
use App\Mail\SubscriptionInvoicePaidMail;
use App\Mail\SubscriptionStatusMail;
use App\Models\Admin\Period;
use App\Models\Admin\Plan;
use App\Models\Admin\TenantSubscriptionCharge;
use App\Models\App\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commercial\SaasContractService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesEfi;
use Tests\TestCase;

/** Boleto do plano, troca de Pix por boleto e recuperação dos e-mails após queda do SMTP institucional. */
class SaasBilletAndMailRecoveryTest extends TestCase
{
    use FakesEfi, RefreshDatabase;

    private Plan $plan;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->withoutVite();
        Carbon::setTestNow('2026-10-15 10:00:00');

        $this->plan = Plan::factory()->create(['name' => 'Mensal', 'slug' => 'mensal', 'value' => 1200, 'billing_months' => 1]);
        Period::factory()->create(['plan_id' => $this->plan->id, 'interval' => 'month', 'interval_count' => 1, 'price' => 1200]);
        $this->tenant = $this->makeTenant('cliente@example.test');
        $this->user = User::factory()->forTenant($this->tenant->id)->create();
        $this->configureEfi();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function makeTenant(string $email): Tenant
    {
        return Tenant::factory()->create([
            'plan_id' => $this->plan->id, 'cnpj' => '11.444.777/0001-61', 'email' => $email, 'phone' => '51999998888', 'expires_at' => '2026-10-16',
        ]);
    }

    private function checkout(string $method)
    {
        return $this->actingAs($this->user)->postJson(route('subscription.efi.'.$method), ['plan_id' => $this->plan->id]);
    }

    public function test_plan_billet_gives_time_to_pay(): void
    {
        $this->assertSame('2026-10-17', $this->checkout('billet')->assertOk()->json('due_date'));
    }

    public function test_switching_from_pix_to_billet_removes_the_pix_first(): void
    {
        $pix = Payment::query()->findOrFail($this->checkout('pix')->assertOk()->json('id'));

        $this->checkout('billet')->assertOk()->assertJsonPath('method', 'billet');

        $this->assertSame('cancelled', $pix->refresh()->status);
        $this->assertSame('REMOVIDA_PELO_USUARIO_RECEBEDOR', $this->cobs[$pix->payment_id]['status']);
        $this->assertSame(1, Payment::query()->where('status', 'pending')->count());
    }

    public function test_paid_pix_is_settled_instead_of_creating_a_billet(): void
    {
        $pix = Payment::query()->findOrFail($this->checkout('pix')->assertOk()->json('id'));
        $this->payCob($pix->payment_id);

        $this->checkout('billet')->assertStatus(422)->assertJsonValidationErrors('payment');

        $this->assertSame('paid', $pix->refresh()->status);
        $this->assertSame(0, Payment::query()->where('method', 'billet')->count());
    }

    public function test_efi_failure_keeps_the_pix_and_creates_no_billet(): void
    {
        $pix = Payment::query()->findOrFail($this->checkout('pix')->assertOk()->json('id'));
        $this->pixDown = true;

        $this->checkout('billet')->assertStatus(502);

        $this->assertSame('pending', $pix->refresh()->status);
        $this->assertSame(0, Payment::query()->where('method', 'billet')->count());
    }

    public function test_status_notice_failure_does_not_stop_the_other_tenants(): void
    {
        $other = $this->makeTenant('outro@example.test');
        $pending = \Mockery::mock();
        $pending->shouldReceive('send')->once()->with(\Mockery::type(SubscriptionStatusMail::class));
        Mail::shouldReceive('to')->with('cliente@example.test')->andThrow(new \RuntimeException('535 authentication failed'));
        Mail::shouldReceive('to')->with('outro@example.test')->andReturn($pending);

        $this->artisan('vetoros:send-subscription-status-notifications')->assertFailed();

        $this->assertNull($this->tenant->refresh()->last_subscription_notice_key);
        $this->assertNotNull($other->refresh()->last_subscription_notice_key);
    }

    public function test_failed_invoices_are_listed_and_resent_only_with_send(): void
    {
        $payment = Payment::query()->create([
            'tenant_id' => $this->tenant->id, 'plan_id' => $this->plan->id, 'gateway' => 'efi', 'method' => 'billet', 'payment_id' => '900',
            'reference' => 'VOSB900', 'amount' => '1200.00', 'status' => 'paid', 'paid_at' => now(), 'idempotency_key' => 'efi-900',
            'invoice_email_error' => '535 authentication failed',
        ]);
        $charge = $this->paidContractChargeWithExhaustedRetries();

        $this->artisan('vetoros:resend-failed-invoices')->assertSuccessful();
        Mail::assertNothingSent();

        $this->artisan('vetoros:resend-failed-invoices', ['--send' => true])->assertSuccessful();
        Mail::assertSent(SubscriptionInvoicePaidMail::class, 1);
        Mail::assertSent(SaasChargeInvoiceMail::class, 1);
        $this->assertNotNull($payment->refresh()->invoice_email_sent_at);
        $this->assertNotNull($charge->refresh()->invoice_sent_at);

        // Reexecutar não duplica.
        $this->artisan('vetoros:resend-failed-invoices', ['--send' => true])->assertSuccessful();
        Mail::assertSentCount(2);
    }

    private function paidContractChargeWithExhaustedRetries(): TenantSubscriptionCharge
    {
        $tenant = $this->makeTenant('contrato@example.test');
        $contract = app(SaasContractService::class)->saveContract($tenant, [
            'amount' => '1200.00', 'billing_months' => 1, 'start_date' => '2026-10-01', 'next_due_date' => '2026-10-20',
        ]);
        $charge = app(SaasContractService::class)->generateCharge($contract);
        $charge->forceFill(['status' => 'paid', 'paid_at' => now(), 'paid_amount' => '1200.00'])->save();
        foreach (range(1, 3) as $attempt) {
            $charge->deliveries()->create(['kind' => 'invoice', 'email' => $tenant->email, 'status' => 'failed', 'error' => '535', 'created_at' => now()->subDays($attempt)]);
        }

        return $charge;
    }
}

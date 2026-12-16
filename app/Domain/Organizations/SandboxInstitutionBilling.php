<?php

namespace App\Domain\Organizations;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Payments\PaymentGateway;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SandboxInstitutionBilling
{
    public const SAMPLE_PRICES = ['campus' => 25000, 'institution' => 75000];

    public const CLEARING = 'SANDBOX_INVOICE_CLEARING';

    public function __construct(
        private OrganizationAuthorization $authorization,
        private ManageInstitutions $institutions,
        private PaymentGateway $gateway,
        private AuditRecorder $audit,
        private PostLedgerTransaction $ledger,
    ) {}

    public function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox';
    }

    public function stage(Organization $organization, User $user, string $plan): int
    {
        abort_unless($this->enabled(), 503, __('billing.disabled'));
        $this->authorize($organization, $user);
        abort_unless(isset(self::SAMPLE_PRICES[$plan]), 422, __('billing.invalid_plan'));

        return DB::transaction(function () use ($organization, $user, $plan) {
            $organization = Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $this->authorize($organization, $user);
            $existing = DB::table('institution_plan_invoices')->where(['organization_id' => $organization->id, 'status' => 'pending'])->first();
            if ($existing) {
                abort_unless($existing->plan_code === $plan, 409, __('billing.pending_conflict'));

                return (int) $existing->id;
            }
            $id = DB::table('institution_plan_invoices')->insertGetId([
                'organization_id' => $organization->id, 'requested_by' => $user->id, 'plan_code' => $plan,
                'status' => 'pending', 'amount_minor' => self::SAMPLE_PRICES[$plan], 'currency' => 'TZS', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('institution.invoice.staged', 'institution_invoice', $id, null, ['plan' => $plan], (int) $organization->id);

            return $id;
        }, 3);
    }

    private function authorize(Organization $org, User $user): void
    {
        abort_unless($user->hasVerifiedEmail() && in_array($org->type, ['university', 'college'], true)
            && $this->authorization->forOrganization((int) $org->id, (int) $user->id, 'staff.manage'), 403);
    }

    /** Operator-only; prices are synthetic and no external collection takes place. */
    public function decide(Organization $organization, int $id, bool $settle, string $operator): void
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages(['billing' => __('Sandbox billing is disabled.')]);
        }
        DB::transaction(function () use ($organization, $id, $settle, $operator) {
            $org = Organization::query()->whereKey($organization->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $invoice = DB::table('institution_plan_invoices')->where(['organization_id' => $org->id, 'id' => $id])->lockForUpdate()->first();
            $status = $settle ? 'sandbox_settled' : 'void';
            if ($invoice?->status === $status) {
                return;
            }
            if (! $invoice || $invoice->status !== 'pending') {
                throw ValidationException::withMessages(['invoice' => __('No pending invoice for this institution.')]);
            }
            $reference = null;
            $transaction = null;
            if ($settle) {
                $key = 'institution-invoice:'.$org->id.':'.$id;
                $amount = (int) $invoice->amount_minor;
                $result = $this->gateway->initiate($amount, $invoice->currency, $key);
                if (! $this->gateway->confirmed($result['reference'], $amount, $invoice->currency, $key)) {
                    throw ValidationException::withMessages(['invoice' => __('Sandbox confirmation was not verified.')]);
                }
                $reference = $result['reference'];
                $clearing = $this->account((int) $org->id, $invoice->currency, self::CLEARING, 'Sandbox plan invoice clearing', 'asset');
                $revenue = $this->account((int) $org->id, $invoice->currency, 'SANDBOX_INVOICE_REVENUE', 'Sandbox plan invoice revenue', 'revenue');
                $transaction = $this->ledger->execute((int) $org->id, 'Sandbox institution invoice '.$id, $clearing, $revenue, $amount, $invoice->currency);
                $this->institutions->setPlan($org, $invoice->plan_code, CarbonImmutable::today('Africa/Dar_es_Salaam')->addMonthNoOverflow()->toDateString());
            }
            DB::table('institution_plan_invoices')->where(['organization_id' => $org->id, 'id' => $id])->update([
                'status' => $status, 'sandbox_reference' => $reference, 'ledger_transaction_id' => $transaction, 'settled_at' => $settle ? now() : null, 'updated_at' => now(),
            ]);
            $this->audit->record('institution.invoice.'.$status, 'institution_invoice', $id, ['status' => 'pending'],
                ['status' => $status, 'operator_label' => $operator], (int) $org->id);
        }, 3);
    }

    private function account(int $organization, string $currency, string $code, string $name, string $type): int
    {
        DB::table('ledger_accounts')->insertOrIgnore([
            'organization_id' => $organization, 'code' => $code, 'currency' => $currency, 'name' => $name, 'type' => $type,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('ledger_accounts')->where([
            'organization_id' => $organization, 'currency' => $currency, 'code' => $code, 'type' => $type,
        ])->firstOrFail(['id'])->id;
    }
}

<?php

namespace App\Domain\Expenses;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Expense;
use App\Models\ExpenseApproval;
use Illuminate\Support\Facades\DB;

final class ApproveExpense
{
    public function __construct(private AuditRecorder $audit) {}

    public function execute(int $expenseId, int $approverId, string $decision, ?string $note = null): ExpenseApproval
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            abort(422, __('Invalid approval decision.'));
        }

        return DB::transaction(function () use ($expenseId, $approverId, $decision, $note) {
            $expense = Expense::query()->whereKey($expenseId)->lockForUpdate()->firstOrFail();
            abort_unless(app(OrganizationAuthorization::class)->forOrganization((int) $expense->organization_id, $approverId, 'expenses.decide'), 403);
            abort_if((int) $expense->created_by === $approverId, 409, __('The expense creator cannot approve or reject the same expense.'));
            abort_unless(in_array($expense->status, ['submitted', 'pending_final_approval'], true), 409, __('This expense is no longer awaiting approval.'));
            abort_if($expense->approvals()->where('approver_id', $approverId)->exists(), 409, __('A different reviewer must make the final decision.'));
            $before = $expense->status;
            $stage = $before === 'submitted' ? 1 : 2;
            $next = $decision === 'approved' && $stage < $expense->required_approvals ? 'pending_final_approval' : $decision;
            $approval = $expense->approvals()->create([
                'approver_id' => $approverId, 'decision' => $decision, 'stage' => $stage, 'note' => $note, 'decided_at' => now(),
            ]);
            $expense->update(['status' => $next]);
            $this->audit->record('expense.'.$next, Expense::class, $expense->id, ['status' => $before], [
                'status' => $next, 'approval_id' => $approval->id, 'stage' => $stage,
            ], (int) $expense->organization_id);

            return $approval;
        }, 3);
    }
}

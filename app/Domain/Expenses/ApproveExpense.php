<?php
namespace App\Domain\Expenses;

use App\Domain\Audit\AuditRecorder;
use App\Models\Expense;
use App\Models\ExpenseApproval;
use Illuminate\Support\Facades\DB;

final class ApproveExpense
{
    public function __construct(private AuditRecorder $audit) {}

    public function execute(int $expenseId, int $approverId, string $decision, ?string $note = null): ExpenseApproval
    {
        if (!in_array($decision, ['approved','rejected'], true)) throw new \InvalidArgumentException('Invalid approval decision.');
        return DB::transaction(function () use ($expenseId,$approverId,$decision,$note) {
            $expense = Expense::query()->whereKey($expenseId)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('memberships')->where('organization_id',$expense->organization_id)->where('user_id',$approverId)->where('status','active')->exists(), 403);
            if ($expense->created_by === $approverId) throw new \RuntimeException('The expense creator cannot approve or reject the same expense.');
            if ($expense->status !== 'submitted') throw new \RuntimeException('This expense is no longer awaiting approval.');
            $approval = ExpenseApproval::create(['expense_id'=>$expense->id,'approver_id'=>$approverId,'decision'=>$decision,'note'=>$note,'decided_at'=>now()]);
            $expense->update(['status'=>$decision]);
            $this->audit->record('expense.'.$decision, Expense::class, $expense->id, ['status'=>'submitted'], ['status'=>$decision,'approval_id'=>$approval->id]);
            return $approval;
        });
    }
}

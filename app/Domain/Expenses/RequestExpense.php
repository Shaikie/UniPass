<?php
namespace App\Domain\Expenses;

use App\Domain\Audit\AuditRecorder;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;

final class RequestExpense
{
    public function __construct(private AuditRecorder $audit) {}

    public function execute(int $organizationId, int $creatorId, string $description, int $amountMinor, string $currency = 'TZS'): Expense
    {
        if ($amountMinor < 1) throw new \InvalidArgumentException('Expense must be positive.');
        abort_unless(DB::table('memberships')->where('organization_id',$organizationId)->where('user_id',$creatorId)->where('status','active')->exists(), 403);
        $expense = Expense::create(['organization_id'=>$organizationId,'created_by'=>$creatorId,'description'=>$description,'amount_minor'=>$amountMinor,'currency'=>$currency,'status'=>'submitted']);
        $this->audit->record('expense.created', Expense::class, $expense->id, null, $expense->toArray());
        return $expense;
    }
}

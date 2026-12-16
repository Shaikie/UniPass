<?php

namespace App\Domain\Expenses;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Expense;

final class RequestExpense
{
    public function __construct(private AuditRecorder $audit) {}

    public function execute(int $organizationId, int $creatorId, string $description, int $amountMinor, string $currency = 'TZS'): Expense
    {
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('Expense must be positive.');
        }
        abort_unless(app(OrganizationAuthorization::class)->forOrganization($organizationId, $creatorId, 'expenses.request'), 403);
        $expense = Expense::create(['organization_id' => $organizationId, 'created_by' => $creatorId, 'description' => $description, 'amount_minor' => $amountMinor, 'currency' => $currency, 'status' => 'submitted', 'required_approvals' => 2]);
        $this->audit->record('expense.created', Expense::class, $expense->id, null, $expense->toArray(), (int) $expense->organization_id);

        return $expense;
    }
}

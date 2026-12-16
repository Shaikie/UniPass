<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        foreach (['ledger_entries', 'ledger_transactions'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $event) {
                $trigger = $table.'_no_'.strtolower($event);
                $reject = $sqlite
                    ? "BEGIN SELECT RAISE(ABORT, 'Ledger records are append-only'); END"
                    : "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger records are append-only'";
                DB::unprepared("CREATE TRIGGER $trigger BEFORE $event ON $table $reject");
            }
        }
    }

    public function down(): void
    {
        foreach (['ledger_entries', 'ledger_transactions'] as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
        }
    }
};

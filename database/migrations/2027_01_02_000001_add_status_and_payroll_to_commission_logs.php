<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commission entries gain a lifecycle so a full refund can cancel unpaid
     * commission without deleting the audit trail (UAT-093). payroll_id
     * records which payroll already includes the entry: a draft payroll is
     * adjusted on cancellation, a paid payroll keeps the entry earned.
     */
    public function up(): void
    {
        Schema::table('commission_logs', function (Blueprint $table): void {
            $table->string('status', 20)->default('earned')->after('amount');
            $table->foreignId('payroll_id')->nullable()->after('status')
                ->constrained('payrolls')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('earned_at');
            $table->index(['tenant_id', 'status'], 'commission_tenant_status_idx');
        });

        // Backfill the payroll link for entries a payroll already covers, so
        // a later refund knows whether the money is draft or already paid.
        $payrolls = DB::table('payrolls')
            ->get(['id', 'tenant_id', 'user_id', 'period_month'])
            ->keyBy(fn ($payroll): string => $payroll->tenant_id.':'.$payroll->user_id.':'.$payroll->period_month);

        DB::table('commission_logs')->orderBy('id')->chunkById(500, function ($logs) use ($payrolls): void {
            foreach ($logs as $log) {
                $period = substr((string) $log->earned_at, 0, 7);
                $payroll = $payrolls->get($log->tenant_id.':'.$log->user_id.':'.$period);

                if ($payroll !== null) {
                    DB::table('commission_logs')->where('id', $log->id)
                        ->update(['payroll_id' => $payroll->id]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('commission_logs', function (Blueprint $table): void {
            $table->dropIndex('commission_tenant_status_idx');
            $table->dropConstrainedForeignId('payroll_id');
            $table->dropColumn(['status', 'cancelled_at']);
        });
    }
};

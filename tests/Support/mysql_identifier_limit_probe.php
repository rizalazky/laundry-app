<?php

use Illuminate\\Database\\QueryException;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use Illuminate\\Database\\Schema\\Blueprint;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

if (DB::connection()->getDriverName() !== 'mysql') {
    fwrite(STDERR, "This guardrail probe must run against MySQL.\n");
    exit(1);
}

$tableName = 'mysql_identifier_probe';
$longIndexName = $tableName.'_tenant_id_subscription_invoice_schedule_reference_id_index';
$shortIndexName = 'sub_inv_sched_probe_idx';

if (strlen($longIndexName) <= 64) {
    fwrite(STDERR, "Probe setup error: generated index name must exceed 64 characters.\n");
    exit(1);
}

Schema::dropIfExists($tableName);

try {
    Schema::create($tableName, function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('subscription_invoice_schedule_reference_id');
    });

    $rejectedLongName = false;

    try {
        Schema::table($tableName, function (Blueprint $table): void {
            $table->index(['tenant_id', 'subscription_invoice_schedule_reference_id']);
        });
    } catch (QueryException $exception) {
        $message = strtolower($exception->getMessage());
        $rejectedLongName = str_contains($message, 'too long')
            || str_contains($message, 'identifier name');
    }

    if (! $rejectedLongName) {
        throw new RuntimeException('MySQL did not reject the overlong generated index identifier.');
    }

    Schema::table($tableName, function (Blueprint $table) use ($shortIndexName): void {
        $table->index(['tenant_id', 'subscription_invoice_schedule_reference_id'], $shortIndexName);
    });

    $indexNames = array_column(Schema::getIndexes($tableName), 'name');

    if (! in_array($shortIndexName, $indexNames, true)) {
        throw new RuntimeException('The explicitly named short index was not created.');
    }

    fwrite(STDOUT, "MySQL identifier guardrail passed: overlong generated name rejected; explicit short name accepted.\n");
} finally {
    Schema::dropIfExists($tableName);
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;

class BranchUser extends Pivot
{
    protected $table = 'branch_user';

    public $incrementing = false;

    protected static function booted(): void
    {
        static::creating(function (self $pivot): void {
            if ($pivot->tenant_id === null) {
                $pivot->tenant_id = DB::table('branches')
                    ->where('id', $pivot->branch_id)
                    ->value('tenant_id');
            }
        });
    }
}

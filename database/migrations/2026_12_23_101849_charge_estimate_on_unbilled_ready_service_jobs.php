<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Jobs already marked ready with nothing on the bill are charged their estimated cost, as
     * finishing a job now does. Delivered jobs are settled and left as they are.
     */
    public function up(): void
    {
        DB::table('service_jobs')
            ->where('status', 'ready')
            ->where('estimated_cost', '>', 0)
            ->whereRaw('parts_total + service_charge <= 0')
            ->update([
                'service_charge' => DB::raw('estimated_cost'),
                'discount' => 0,
                'total' => DB::raw('estimated_cost'),
            ]);
    }

    public function down(): void
    {
        //
    }
};

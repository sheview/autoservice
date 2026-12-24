<?php

use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\OpenAi;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;

/**
 * The AI assistant is on for every company. New ones get it from config/modules.php; those that are
 * here have "off" stored since it was the default. Runs across every tenant on purpose.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('features')->where('name', Modules::feature(OpenAi::MODULE))
            ->update(['value' => json_encode(true), 'updated_at' => now()]);
        Feature::flushCache();
    }

    public function down(): void
    {
        // Which companies had it off is not known any more: switch it off per company instead.
    }
};

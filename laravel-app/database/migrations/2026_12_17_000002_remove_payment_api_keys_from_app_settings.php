<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')
                ->whereIn('key', [
                    'paystack_public_key',
                    'paystack_secret_key',
                    'moolre_public_key',
                    'moolre_secret_key',
                    'moolre_api_key',
                ])
                ->delete();
        }
    }

    public function down(): void
    {
        // Intentionally left empty — deleted API keys should not be restored to the database.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('diamond_packs', 'resellcodes_offer_id')) {
            return;
        }

        Schema::table('diamond_packs', function (Blueprint $table) {
            $table->string('resellcodes_offer_id', 100)->nullable()->after('vip_reseller_code');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('diamond_packs', 'resellcodes_offer_id')) {
            Schema::table('diamond_packs', function (Blueprint $table) {
                $table->dropColumn('resellcodes_offer_id');
            });
        }
    }
};

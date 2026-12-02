<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedInteger('max_member_units')->default(1);
            $table->unsignedInteger('max_companion_units')->default(1);
        });

        DB::table('events')->where('event_type', 'Venta')->update([
            'max_companion_units' => DB::raw('max_companions_per_member'),
        ]);

        Schema::table('registrations', function (Blueprint $table) {
            // Null identifies historical registrations, whose amounts must not be rewritten.
            $table->unsignedInteger('member_quantity')->nullable();
            $table->unsignedInteger('companion_quantity')->nullable();
            $table->unsignedInteger('non_member_quantity')->nullable();
            $table->decimal('unit_base_price', 10, 2)->nullable();
            $table->decimal('unit_companion_surcharge', 10, 2)->nullable();
            $table->decimal('unit_non_member_surcharge', 10, 2)->nullable();
            $table->index(['event_id', 'member_id', 'status'], 'registrations_sale_buyer_index');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropIndex('registrations_sale_buyer_index');
            $table->dropColumn(['member_quantity', 'companion_quantity', 'non_member_quantity', 'unit_base_price', 'unit_companion_surcharge', 'unit_non_member_surcharge']);
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['max_member_units', 'max_companion_units']);
        });
    }
};

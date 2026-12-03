<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->decimal('member_discount', 10, 2)->default(0);
            $table->decimal('companion_discount', 10, 2)->default(0);
        });
        Schema::table('registrations', function (Blueprint $table) {
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('unit_member_discount', 10, 2)->nullable();
            $table->decimal('unit_companion_discount', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn(['discount_amount', 'unit_member_discount', 'unit_companion_discount']);
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['member_discount', 'companion_discount']);
        });
    }
};

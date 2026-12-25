<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->boolean('is_invitation')->default(false);
            $table->string('invitation_reason', 500)->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('registrations')->where('is_invitation', true)->exists()) {
            throw new RuntimeException('No se puede revertir la migración mientras existan invitaciones registradas.');
        }

        Schema::table('registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invited_by');
            $table->dropColumn(['is_invitation', 'invitation_reason']);
        });
    }
};

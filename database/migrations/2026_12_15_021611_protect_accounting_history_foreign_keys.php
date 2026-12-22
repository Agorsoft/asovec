<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotas', function (Blueprint $table) {
            $table->dropForeign(['member_id']);

            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->restrictOnDelete();
        });

        Schema::table('registrations', function (Blueprint $table) {
            $table->dropForeign(['member_id']);
            $table->dropForeign(['event_id']);
            $table->dropForeign(['sponsor_member_id']);

            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->restrictOnDelete();

            $table->foreign('event_id')
                ->references('id')
                ->on('events')
                ->restrictOnDelete();

            $table->foreign('sponsor_member_id')
                ->references('id')
                ->on('members')
                ->restrictOnDelete();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['parent_transaction_id']);

            $table->foreign('parent_transaction_id')
                ->references('id')
                ->on('transactions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotas', function (Blueprint $table) {
            $table->dropForeign(['member_id']);

            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete();
        });

        Schema::table('registrations', function (Blueprint $table) {
            $table->dropForeign(['member_id']);
            $table->dropForeign(['event_id']);
            $table->dropForeign(['sponsor_member_id']);

            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete();

            $table->foreign('event_id')
                ->references('id')
                ->on('events')
                ->cascadeOnDelete();

            $table->foreign('sponsor_member_id')
                ->references('id')
                ->on('members')
                ->nullOnDelete();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['parent_transaction_id']);

            $table->foreign('parent_transaction_id')
                ->references('id')
                ->on('transactions')
                ->nullOnDelete();
        });
    }
};

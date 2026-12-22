<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true) && $connection->isMaria()) {
            $driver = 'mariadb';
        }

        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new \RuntimeException(
                'Motor de base de datos no compatible con esta migración.'
            );
        }

        Schema::table('registrations', function (Blueprint $table) {
            $table->unique(
                'registration_number',
                'registrations_registration_number_unique'
            );
        });

        Schema::table('quotas', function (Blueprint $table) {
            $table->unique(
                'receipt_number',
                'quotas_receipt_number_unique'
            );
        });

        if ($driver === 'mariadb') {
            DB::statement("
                ALTER TABLE transactions
                    ADD COLUMN `_uq_manual_receipt` VARCHAR(255)
                        CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
                        GENERATED ALWAYS AS (
                            CASE
                                WHEN parent_transaction_id IS NULL
                                    AND source_type = 'Manual'
                                    AND receipt_number IS NOT NULL
                                    AND receipt_number <> ''
                                THEN receipt_number
                                ELSE NULL
                            END
                        ) VIRTUAL INVISIBLE,
                    ADD UNIQUE INDEX transactions_manual_receipt_unique (`_uq_manual_receipt`),
                    ALGORITHM=COPY
            ");
        }

        if ($driver === 'mysql') {
            DB::statement("
                CREATE UNIQUE INDEX transactions_manual_receipt_unique
                ON transactions ((
                    CASE
                        WHEN parent_transaction_id IS NULL
                            AND source_type = 'Manual'
                            AND receipt_number IS NOT NULL
                            AND receipt_number <> ''
                        THEN receipt_number
                        ELSE NULL
                    END
                ))
            ");
        }

        if ($driver === 'sqlite') {
            DB::statement("
                CREATE UNIQUE INDEX transactions_manual_receipt_unique
                ON transactions (receipt_number)
                WHERE parent_transaction_id IS NULL
                    AND source_type = 'Manual'
                    AND receipt_number IS NOT NULL
                    AND receipt_number <> ''
            ");
        }
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            && DB::connection()->isMaria()) {
            DB::statement('ALTER TABLE transactions
                DROP INDEX transactions_manual_receipt_unique,
                DROP COLUMN `_uq_manual_receipt`, ALGORITHM=COPY');
        } else {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropUnique(
                    'transactions_manual_receipt_unique'
                );
            });
        }

        Schema::table('quotas', function (Blueprint $table) {
            $table->dropUnique(
                'quotas_receipt_number_unique'
            );
        });

        Schema::table('registrations', function (Blueprint $table) {
            $table->dropUnique(
                'registrations_registration_number_unique'
            );
        });
    }
};

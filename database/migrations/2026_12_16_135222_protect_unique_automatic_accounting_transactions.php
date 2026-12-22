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

        if ($driver === 'mariadb') {
            DB::statement("
                ALTER TABLE transactions
                    ADD COLUMN `_uq_automatic_root` TINYINT
                        GENERATED ALWAYS AS (
                            CASE WHEN parent_transaction_id IS NULL
                                AND source_type <> 'Manual' THEN 1 ELSE NULL END
                        ) VIRTUAL INVISIBLE,
                    ADD COLUMN `_uq_automatic_child` TINYINT
                        GENERATED ALWAYS AS (
                            CASE WHEN parent_transaction_id IS NOT NULL
                                AND source_type <> 'Manual' THEN 1 ELSE NULL END
                        ) VIRTUAL INVISIBLE,
                    ADD UNIQUE INDEX transactions_automatic_root_unique
                        (reference_type, reference_id, type, `_uq_automatic_root`),
                    ADD UNIQUE INDEX transactions_automatic_child_unique
                        (parent_transaction_id, source_type, type, `_uq_automatic_child`),
                    ALGORITHM=COPY
            ");

            return;
        }

        if ($driver === 'mysql') {
            DB::statement("
                CREATE UNIQUE INDEX transactions_automatic_root_unique
                ON transactions (
                    reference_type,
                    reference_id,
                    type,
                    ((
                        CASE
                            WHEN parent_transaction_id IS NULL
                                AND source_type <> 'Manual'
                            THEN 1
                            ELSE NULL
                        END
                    ))
                )
            ");

            DB::statement("
                CREATE UNIQUE INDEX transactions_automatic_child_unique
                ON transactions (
                    parent_transaction_id,
                    source_type,
                    type,
                    ((
                        CASE
                            WHEN parent_transaction_id IS NOT NULL
                                AND source_type <> 'Manual'
                            THEN 1
                            ELSE NULL
                        END
                    ))
                )
            ");

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement("
                CREATE UNIQUE INDEX transactions_automatic_root_unique
                ON transactions (
                    reference_type,
                    reference_id,
                    type
                )
                WHERE parent_transaction_id IS NULL
                    AND source_type <> 'Manual'
            ");

            DB::statement("
                CREATE UNIQUE INDEX transactions_automatic_child_unique
                ON transactions (
                    parent_transaction_id,
                    source_type,
                    type
                )
                WHERE parent_transaction_id IS NOT NULL
                    AND source_type <> 'Manual'
            ");

            return;
        }

        throw new \RuntimeException(
            'Motor de base de datos no compatible con esta migración.'
        );
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            && DB::connection()->isMaria()) {
            // InnoDB may have replaced the implicit foreign-key index with
            // the composite unique index created by up(). Preserve a separate
            // supporting index before removing that unique index.
            $support = DB::selectOne("SELECT COUNT(*) AS n
                FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'transactions'
                    AND COLUMN_NAME = 'parent_transaction_id'
                    AND SEQ_IN_INDEX = 1
                    AND SUB_PART IS NULL
                    AND INDEX_TYPE = 'BTREE'
                    AND IGNORED = 'NO'
                    AND INDEX_NAME NOT IN (
                        'transactions_automatic_child_unique',
                        'transactions_automatic_root_unique'
                    )");

            if ((int) $support->n === 0) {
                DB::statement('ALTER TABLE transactions
                    ADD INDEX transactions_parent_transaction_id_foreign
                        (parent_transaction_id), ALGORITHM=COPY');
            }

            DB::statement('ALTER TABLE transactions
                DROP INDEX transactions_automatic_child_unique,
                DROP INDEX transactions_automatic_root_unique,
                DROP COLUMN `_uq_automatic_child`,
                DROP COLUMN `_uq_automatic_root`, ALGORITHM=COPY');

            return;
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(
                'transactions_automatic_child_unique'
            );

            $table->dropUnique(
                'transactions_automatic_root_unique'
            );
        });
    }
};

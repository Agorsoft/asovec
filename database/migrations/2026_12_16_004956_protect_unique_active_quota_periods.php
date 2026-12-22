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
                ALTER TABLE quotas
                    ADD COLUMN `_uq_active_period` TINYINT
                        GENERATED ALWAYS AS (
                            CASE WHEN status <> 'Cancelada' THEN 1 ELSE NULL END
                        ) VIRTUAL INVISIBLE,
                    ADD UNIQUE INDEX quotas_active_member_period_unique
                        (member_id, period_start, period_end, `_uq_active_period`),
                    ALGORITHM=COPY
            ");

            return;
        }

        if ($driver === 'mysql') {
            DB::statement("
                CREATE UNIQUE INDEX quotas_active_member_period_unique
                ON quotas (
                    member_id,
                    period_start,
                    period_end,
                    ((
                        CASE
                            WHEN status <> 'Cancelada'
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
                CREATE UNIQUE INDEX quotas_active_member_period_unique
                ON quotas (
                    member_id,
                    period_start,
                    period_end
                )
                WHERE status <> 'Cancelada'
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
            DB::statement('ALTER TABLE quotas
                DROP INDEX quotas_active_member_period_unique,
                DROP COLUMN `_uq_active_period`, ALGORITHM=COPY');

            return;
        }

        Schema::table('quotas', function (Blueprint $table) {
            $table->dropUnique(
                'quotas_active_member_period_unique'
            );
        });
    }
};

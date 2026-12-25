<?php

declare(strict_types=1);

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\BackupSafetyException;
use App\Services\DatabaseNativeConnection;
use App\Services\ExternalSqlBackup;
use App\Services\PortableBackupSchema;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\CacheBasedMaintenanceMode;
use Illuminate\Support\Facades\DB;

function restoreCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function restoreSnapshot(): array
{
    $data = [];

    foreach (PortableBackupSchema::TABLES as $table) {
        $data[$table] = DB::table($table)
            ->orderBy('id')
            ->get()
            ->map(function ($record): array {
                $row = (array) $record;

                foreach ($row as &$value) {
                    if ($value !== null) {
                        $value = (string) $value;
                    }
                }

                unset($value);

                ksort($row, SORT_STRING);

                return $row;
            })
            ->all();
    }

    return $data;
}

function restoreApply(
    ExternalSqlBackup $service,
    array $schema,
    array $data
): void {
    $files = [];
    $counts = [];

    try {
        foreach (PortableBackupSchema::TABLES as $table) {
            $files[$table] = fopen('php://memory', 'w+b');

            restoreCheck(
                is_resource($files[$table]),
                'No se pudo preparar el fichero en memoria.'
            );

            $counts[$table] = count($data[$table]);

            foreach ($data[$table] as $row) {
                $line = json_encode(
                    $row,
                    JSON_THROW_ON_ERROR
                )."\n";

                restoreCheck(
                    fwrite($files[$table], $line)
                        === strlen($line),
                    'Error preparando los datos ficticios.'
                );
            }

            rewind($files[$table]);
        }

        $service->apply([
            'counts' => $counts,
            'sequences' => [],
        ], $files, $schema);

    } finally {
        foreach ($files as $file) {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }
}

function restoreExpectRejection(
    ExternalSqlBackup $service,
    array $schema,
    array $data,
    string $label,
    int|string $expectedError
): void {
    $before = restoreSnapshot();

    $locksBefore = DB::table('event_code_locks')
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $rejected = false;

    try {
        restoreApply($service, $schema, $data);

    } catch (QueryException $e) {
        $code = (int) ($e->errorInfo[1] ?? 0);

        if ($code !== $expectedError) {
            throw $e;
        }

        $rejected = true;

        echo "Rechazo SQL esperado: {$code}\n";

    } catch (BackupSafetyException $e) {
        if (
            ! is_string($expectedError)
            || ! str_contains(
                $e->getMessage(),
                $expectedError
            )
        ) {
            throw $e;
        }

        $rejected = true;

        echo 'Rechazo esperado: '.
            $e->getMessage().PHP_EOL;
    }

    restoreCheck(
        $rejected,
        'La importación inválida no fue rechazada.'
    );

    restoreCheck(
        DB::transactionLevel() === 0,
        'Ha quedado una transacción abierta.'
    );

    restoreCheck(
        restoreSnapshot() === $before,
        'La importación fallida ha alterado los datos.'
    );

    restoreCheck(
        DB::table('event_code_locks')
            ->orderBy('id')
            ->pluck('id')
            ->all() === $locksBefore,
        'No se ha revertido la tabla técnica.'
    );

    echo "PASS: {$label}; reversión verificada.\n";
}

function restoreCreateEvent(): Event
{
    return Event::factory()->create([
        'event_code' => null,
        'name' => 'AUDITORIA RESTAURACION',
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 5,
        'last_registration_sequence' => 0,
    ]);
}

function restoreAssertBreakdown(string $type): void
{
    $root = DB::table('transactions')
        ->where('type', $type)
        ->whereNull('parent_transaction_id')
        ->first();

    restoreCheck(
        $root !== null
            && (string) $root->amount === '30.00',
        'Importe principal incorrecto: '.$type
    );

    $children = DB::table('transactions')
        ->where('parent_transaction_id', $root->id)
        ->where('type', $type)
        ->orderBy('amount')
        ->pluck('amount')
        ->map(fn ($amount) => (string) $amount)
        ->all();

    restoreCheck(
        $children === ['5.00', '25.00'],
        'Desglose incorrecto: '.$type
    );
}

function restoreMain(): void
{
    $schema = PortableBackupSchema::inspect(
        new DatabaseNativeConnection
    );

    // No ejecutar sobre una base con datos de negocio.
    foreach (PortableBackupSchema::TABLES as $table) {
        restoreCheck(
            DB::table($table)->count() === 0,
            "La tabla {$table} no está vacía."
        );
    }

    foreach (PortableBackupSchema::RUNTIME as $table) {
        if ($table !== 'event_code_locks') {
            restoreCheck(
                DB::table($table)->count() === 0,
                "La tabla técnica {$table} no está vacía."
            );
        }
    }

    DB::statement("SET SESSION time_zone = '+00:00'");

    $service = app(ExternalSqlBackup::class);

    echo "RESTAURACION CONTABLE MYSQL\n";
    echo "===========================\n";

    Association::factory()->create([
        'name' => 'AUDITORIA RESTAURACION',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
        'use_email' => false,
        'mail_mailer' => null,
        'mail_host' => null,
        'mail_port' => null,
        'mail_encryption' => null,
        'mail_username' => null,
        'mail_password' => null,
        'mail_from_address' => null,
        'mail_from_name' => null,
    ]);

    User::factory()->create([
        'name' => 'Administrador de pruebas',
        'email' => 'auditoria@example.test',
        'is_admin' => true,
    ]);

    WhatsAppTemplate::query()->create([
        'name' => 'Aviso de prueba',
        'message' => "Hola {nombre}.\nInformación de {asociacion}.",
        'is_active' => true,
    ]);
    WhatsAppTemplate::query()->create([
        'name' => 'Aviso archivado',
        'message' => 'Hola {nombre_completo}.',
        'is_active' => false,
    ]);

    $member = Member::create([
        'first_name' => 'PERSONA',
        'last_name' => 'AUDITORIA',
        'member_type' => MemberType::NoSocio,
    ]);

    $event = restoreCreateEvent();

    $registration = Registration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Confirmada,
        'payment_method' => 'Transferencia',
    ]);

    $registration->refresh()->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    restoreCheck(
        DB::table('transactions')->count() === 6,
        'No se han generado los seis movimientos previstos.'
    );

    restoreAssertBreakdown('Ingreso');
    restoreAssertBreakdown('Gasto');

    $source = restoreSnapshot();

    // Simular un destino con datos anteriores distintos.
    DB::table('transactions')->update([
        'description' => 'MOVIMIENTO ANTERIOR',
    ]);

    DB::table('associations')->update([
        'name' => 'DESTINO ANTERIOR',
    ]);

    DB::table('whatsapp_templates')->update([
        'message' => 'TEXTO ANTERIOR',
        'is_active' => false,
    ]);

    restoreCheck(
        DB::table('event_code_locks')->count() === 1,
        'Falta el registro técnico inicial.'
    );

    // 1. Restaurar sobre datos existentes.
    // Invertir el orden de las transacciones en la entrada.
    $input = $source;

    $input['transactions'] = array_reverse(
        $input['transactions']
    );

    restoreApply($service, $schema, $input);

    restoreCheck(
        restoreSnapshot() === $source,
        'Los datos restaurados no coinciden con el origen.'
    );

    echo "PASS: restauración sobre datos existentes, incluidas las plantillas WhatsApp activas y archivadas.\n";

    // 2 y 3. Verificar los dos desgloses.
    restoreAssertBreakdown('Ingreso');
    echo "PASS: ingreso de 30,00; partidas 25,00 y 5,00.\n";

    restoreAssertBreakdown('Gasto');
    echo "PASS: devolución de 30,00; partidas 25,00 y 5,00.\n";

    // 4. Comprobar la limpieza de tablas técnicas.
    restoreCheck(
        DB::table('event_code_locks')->count() === 0,
        'El bloqueo técnico no ha sido eliminado.'
    );

    echo "PASS: tabla técnica vacía tras restaurar.\n";

    // Localizar un principal y una partida reales.
    $root = null;
    $child = null;

    foreach ($source['transactions'] as $row) {
        if ($row['parent_transaction_id'] === null) {
            $root ??= $row;
        } else {
            $child ??= $row;
        }
    }

    restoreCheck(
        $root !== null && $child !== null,
        'No se han localizado las filas de prueba.'
    );

    $newId = (string) (
        max(array_map(
            'intval',
            array_column($source['transactions'], 'id')
        )) + 100
    );

    // Recrear el bloqueo para comprobar también su
    // reversión en las importaciones rechazadas.
    DB::table('event_code_locks')->insert(['id' => 1]);

    // 5. Partida huérfana.
    $invalid = $source;
    $row = $child;
    $row['id'] = $newId;
    $row['parent_transaction_id'] = '999999999';

    $invalid['transactions'][] = $row;

    restoreExpectRejection(
        $service,
        $schema,
        $invalid,
        'partida huérfana',
        1452
    );

    // 6. Movimiento principal duplicado.
    $invalid = $source;
    $row = $root;
    $row['id'] = $newId;

    $invalid['transactions'][] = $row;

    restoreExpectRejection(
        $service,
        $schema,
        $invalid,
        'movimiento principal duplicado',
        1062
    );

    // 7. Desglose de varios niveles.
    $invalid = $source;
    $row = $child;
    $row['id'] = $newId;
    $row['parent_transaction_id'] = $child['id'];

    $invalid['transactions'][] = $row;

    restoreExpectRejection(
        $service,
        $schema,
        $invalid,
        'desglose de varios niveles',
        'desgloses de varios niveles'
    );

    // 8. Restaurar nuevamente y crear otro evento.
    restoreApply($service, $schema, $source);

    restoreCheck(
        DB::table('event_code_locks')->count() === 0,
        'El bloqueo técnico sigue presente.'
    );

    $newEvent = restoreCreateEvent();

    $expectedCode = sprintf(
        'EVT-%s-0002',
        $event->start_date->format('y')
    );

    restoreCheck(
        $newEvent->event_code === $expectedCode
            && DB::table('event_code_locks')->count() === 1,
        'No se ha reconstruido la numeración correctamente.'
    );

    echo 'PASS: bloqueo reconstruido; '.
        $newEvent->event_code.PHP_EOL;

    // Limpiar exclusivamente la base aislada que
    // comprobamos vacía al comenzar.
    DB::transaction(function (): void {
        foreach (
            array_reverse(PortableBackupSchema::TABLES) as $table
        ) {
            if ($table === 'transactions') {
                DB::table($table)
                    ->whereNotNull('parent_transaction_id')
                    ->delete();
            }

            DB::table($table)->delete();
        }
    });

    foreach (PortableBackupSchema::TABLES as $table) {
        restoreCheck(
            DB::table($table)->count() === 0,
            "Limpieza incorrecta de {$table}."
        );
    }

    echo "PASS: limpieza de datos ficticios.\n";
    echo PHP_EOL;
    echo "RESULTADO: 8/8 pruebas superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';

    // Mantenimiento local al proceso, sin archivos
    // compartidos con la aplicación habitual.
    restoreCheck(
        app('cache')->store('array')->getStore()
            instanceof ArrayStore,
        'La caché de mantenimiento no está aislada.'
    );

    $maintenance = new CacheBasedMaintenanceMode(
        app('cache'),
        'array',
        'asovec-concurrency-maintenance'
    );

    app()->instance(
        MaintenanceMode::class,
        $maintenance
    );

    restoreCheck(
        app()->maintenanceMode() === $maintenance,
        'No se ha aislado el mantenimiento.'
    );

    config([
        'cache.default' => 'database',
    ]);

    $maintenance->activate(['status' => 503]);

    try {
        restoreCheck(
            app()->isDownForMaintenance(),
            'No se ha activado el mantenimiento aislado.'
        );

        restoreMain();

    } finally {
        $maintenance->deactivate();
    }

    exit(0);

} catch (Throwable $e) {
    fwrite(
        STDERR,
        get_class($e).': '.$e->getMessage().PHP_EOL
    );

    exit(1);
}

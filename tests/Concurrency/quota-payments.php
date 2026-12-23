<?php

declare(strict_types=1);

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Models\Association;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

function connectionId(): int
{
    return (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
}

function assertFixture(): void
{
    check(Association::query()->count() === 1
        && Association::query()->where('name', 'AUDITORIA COBROS')->exists(),
        'Asociación de pruebas incorrecta.');
}

function newMember(string $label): Member
{
    return Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => $label,
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
        'joined_at' => null,
    ]);
}

function newQuota(Member $member, QuotaType $type, int $amount = 60, int $offset = 0): Quota
{
    return Quota::create([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth()->subDays($offset)->toDateString(),
        'period_end' => now()->endOfMonth()->toDateString(),
        'due_date' => now()->addMonth()->endOfMonth()->toDateString(),
        'amount' => $amount,
        'status' => QuotaStatus::Pendiente,
    ]);
}

function counters(int $members, int $receipts, int $movements): void
{
    $a = Association::query()->sole();
    check((int) $a->last_member_number === $members, 'Contador de socios incorrecto.');
    check((int) $a->last_receipt_number === $receipts, 'Contador de recibos incorrecto.');
    check(DB::table('transactions')->count() === $movements, 'Recuento de movimientos incorrecto.');
    echo "Contadores: socios={$members}; recibos={$receipts}; movimientos={$movements}\n";
}

function paid(Quota $quota, int $amount, int $sequence, string $notes): void
{
    $q = $quota->fresh();
    $receipt = sprintf('%s-%04d', now()->format('y'), $sequence);
    check($q->status === QuotaStatus::Pagada, 'Cuota no pagada.');
    check((string) $q->amount === sprintf('%.2f', $amount), 'Importe de cuota incorrecto.');
    check($q->receipt_number === $receipt, 'Recibo de cuota incorrecto.');
    check($q->paid_at !== null && $q->payment_method === 'Transferencia' && $q->notes === $notes,
        'Datos originales de pago incorrectos.');
    $rows = $q->transactions()->get();
    check($rows->count() === 1, 'El cobro no tiene exactamente un movimiento.');
    $row = $rows->first();
    check($row->getRawOriginal('type') === 'Ingreso'
        && $row->getRawOriginal('source_type') === 'Cuota'
        && $row->parent_transaction_id === null
        && (string) $row->amount === sprintf('%.2f', $amount)
        && $row->receipt_number === $receipt
        && $row->getRawOriginal('payment_method') === 'Transferencia',
        'Movimiento de cuota incorrecto.');
    echo "Cuota {$q->id}: {$receipt}; {$q->amount}; un ingreso.\n";
}

function active(Member $member, int $number): void
{
    $m = $member->fresh();
    check($m->status === MemberStatus::Activo
        && (string) $m->member_number === (string) $number
        && $m->joined_at !== null, 'Activación o número de socio incorrectos.');
}

function worker(int $id): void
{
    assertFixture();
    DB::beginTransaction();
    try {
        // Lectura ordinaria deliberada antes de que A confirme.
        $quota = Quota::findOrFail($id);
        $snapshot = [
            'status' => $quota->status->value,
            'amount' => (string) $quota->amount,
            'receipt' => $quota->receipt_number,
        ];
        $connection = connectionId();
        echo "READY {$connection}\n";
        fflush(STDOUT);
        $error = null;
        try {
            $quota->markAsPaid('Transferencia', 'COBRO B');
            DB::commit();
        } catch (ValidationException $e) {
            $error = $e->errors();
            DB::rollBack();
        }
        // Consultar fuera de la instantánea anterior.
        $current = Quota::findOrFail($id);
        echo 'RESULT '.json_encode([
            'connection' => connectionId(),
            'snapshot' => $snapshot,
            'status' => $current->status->value,
            'receipt' => $current->receipt_number,
            'error' => $error,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
        fflush(STDOUT);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}

function waitReady(Process $process): int
{
    $deadline = microtime(true) + 10;
    do {
        $process->checkTimeout();
        if (preg_match('/^READY ([0-9]+)$/m', $process->getOutput(), $matches)) {
            return (int) $matches[1];
        }
        check($process->isRunning(), 'Proceso B terminó: '.$process->getErrorOutput());
        usleep(20000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('No llegó READY.');
}

function waitLock(Process $process, int $workerId): void
{
    $deadline = microtime(true) + 5;
    $observations = 0;
    do {
        $process->checkTimeout();
        check($process->isRunning(), 'Proceso B terminó antes de confirmar A: '.$process->getErrorOutput());
        $found = false;
        foreach (DB::connection()->getPdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = array_change_key_case($row);
            $sql = (string) ($row['info'] ?? '');
            if ((int) $row['id'] === $workerId
                && preg_match('/\b(members|quotas|associations|transactions)\b/i', $sql)
                && preg_match('/\bfor\s+update\b/i', $sql)) {
                $found = true;
            }
        }
        $observations = $found ? $observations + 1 : 0;
        if ($observations >= 2) {
            echo "Proceso B: consulta FOR UPDATE observada.\n";

            return;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('No se pudo demostrar el solapamiento.');
}

function pair(string $label, Quota $target, callable $first, bool $reject = false): void
{
    echo PHP_EOL.$label.PHP_EOL;
    $initial = $target->fresh();
    check($initial->status === QuotaStatus::Pendiente, 'Cuota B no pendiente al comenzar.');
    $process = new Process([PHP_BINARY, __FILE__, 'worker', (string) $target->id]);
    $process->setTimeout(30);
    try {
        DB::beginTransaction();
        $first();
        echo 'Proceso A: conexión '.connectionId().'; operación sin confirmar.'.PHP_EOL;
        $process->start();
        $workerId = waitReady($process);
        check($workerId !== connectionId(), 'Conexión compartida.');
        echo "Proceso B: conexión {$workerId}\n";
        waitLock($process, $workerId);
        DB::commit();
        check($process->wait() === 0, 'Error proceso B: '.$process->getErrorOutput());
        check(preg_match('/^RESULT (.+)$/m', $process->getOutput(), $matches) === 1, 'Falta resultado B.');
        $r = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        check($r['connection'] === $workerId, 'Conexión de B modificada.');
        check($r['snapshot'] === [
            'status' => QuotaStatus::Pendiente->value,
            'amount' => (string) $initial->amount,
            'receipt' => null,
        ], 'Instantánea inicial de B incorrecta.');
        if ($reject) {
            $message = json_encode($r['error'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            check($r['error'] !== null && str_contains($message, 'datos económicos de la cuota han cambiado'),
                'No se recibió el rechazo económico esperado: '.$message);
            check($r['status'] === QuotaStatus::Pendiente->value && $r['receipt'] === null,
                'El cobro rechazado alteró el estado.');
            echo 'Rechazo esperado: '.$message.PHP_EOL;
        } else {
            check($r['error'] === null && $r['status'] === QuotaStatus::Pagada->value,
                'Cobro B fallido: '.json_encode($r, JSON_UNESCAPED_UNICODE));
            echo 'Recibo comunicado por B: '.$r['receipt'].PHP_EOL;
        }
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}

function runAudit(): void
{
    $tables = ['associations', 'members', 'quota_types', 'quotas', 'events', 'registrations', 'transactions'];
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "La tabla {$table} no está vacía.");
    }
    Association::factory()->create([
        'name' => 'AUDITORIA COBROS',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    $type = QuotaType::create([
        'name' => 'CUOTA AUDITORIA',
        'period_type' => PaymentPeriod::Mensual->value,
        'default_amount' => 60,
        'grace_days' => 0,
        'sort_order' => 1,
        'align_period_start' => false,
    ]);

    $m1 = newMember('UNO');
    $m2 = newMember('DOS');
    $m3 = newMember('TRES');
    $m4 = newMember('CUATRO');
    $m5 = newMember('CINCO');
    $q1 = newQuota($m1, $type);
    $q2 = newQuota($m2, $type);
    $q3 = newQuota($m2, $type, 75, 1);
    $q4 = newQuota($m3, $type);
    $q5 = newQuota($m4, $type, 75);
    $q6 = newQuota($m5, $type);
    counters(224, 64, 0);

    pair('1. Doble cobro de la misma cuota', $q1, function () use ($q1): void {
        $q1->fresh()->markAsPaid('Transferencia', 'COBRO A');
    });
    paid($q1, 60, 65, 'COBRO A');
    active($m1, 225);
    counters(225, 65, 1);
    echo "PASS: un único cobro y una única activación.\n";

    pair('2. Dos cuotas vigentes de un mismo socio', $q3, function () use ($q2): void {
        $q2->fresh()->markAsPaid('Transferencia', 'COBRO A');
    });
    paid($q2, 60, 66, 'COBRO A');
    paid($q3, 75, 67, 'COBRO B');
    active($m2, 226);
    counters(226, 67, 3);
    echo "PASS: dos recibos, un único número de socio.\n";

    pair('3. Cobro de cuotas de distintos socios', $q5, function () use ($q4): void {
        $q4->fresh()->markAsPaid('Transferencia', 'COBRO A');
    });
    paid($q4, 60, 68, 'COBRO A');
    paid($q5, 75, 69, 'COBRO B');
    active($m3, 227);
    active($m4, 228);
    counters(228, 69, 5);
    echo "PASS: dos cobros y dos activaciones independientes.\n";

    pair('4. Modificación de importe frente a cobro desactualizado', $q6, function () use ($q6): void {
        $q6->quotaType()->firstOrFail()->update([
            'default_amount' => 75,
        ]);
    }, reject: true);
    $q = $q6->fresh();
    check($q->status === QuotaStatus::Pendiente && (string) $q->amount === '75.00'
        && $q->receipt_number === null && $q->paid_at === null
        && $q->transactions()->count() === 0, 'Cuota modificada incorrectamente.');
    $m = $m5->fresh();
    check($m->status === MemberStatus::Pendiente && $m->member_number === null,
        'Activación indebida tras rechazo.');
    counters(228, 69, 5);
    echo "PASS: importe actualizado conservado, sin cobro ni numeración.\n";

    // Limpieza únicamente de los datos ficticios de esta ejecución.
    DB::transaction(function () use ($type, $m1, $m2, $m3, $m4, $m5, $q1, $q2, $q3, $q4, $q5, $q6): void {
        $quotaIds = [$q1->id, $q2->id, $q3->id, $q4->id, $q5->id, $q6->id];
        foreach ([$q1, $q2, $q3, $q4, $q5, $q6] as $quota) {
            $quota->transactions()->whereNotNull('parent_transaction_id')->delete();
            $quota->transactions()->delete();
        }
        DB::table('quotas')->whereIn('id', $quotaIds)->delete();
        DB::table('members')->whereIn('id', [$m1->id, $m2->id, $m3->id, $m4->id, $m5->id])->delete();
        DB::table('quota_types')->where('id', $type->id)->delete();
        DB::table('associations')->where('name', 'AUDITORIA COBROS')->delete();
    });
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "Limpieza incorrecta de {$table}.");
    }
    echo "PASS: limpieza de datos ficticios.\nRESULTADO: 4/4 pruebas de cobro superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';
    $mode = $argv[1] ?? 'run';
    if ($mode === 'worker') {
        $id = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
        check($id !== false && $id > 0, 'Identificador incorrecto.');
        worker($id);
    } elseif ($mode === 'run') {
        runAudit();
    } else {
        throw new RuntimeException('Modo no permitido.');
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}

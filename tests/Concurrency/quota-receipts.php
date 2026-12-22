<?php

declare(strict_types=1);

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Models\Association;
use App\Models\Transaction;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use Illuminate\Database\QueryException;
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
        && Association::query()->where('name', 'AUDITORIA CUOTAS Y RECIBOS')->exists(),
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

function manual(string $label): Transaction
{
    // Invocar el método de persistencia real de Filament, sin montar la UI.
    $method = new ReflectionMethod(CreateTransaction::class, 'handleRecordCreation');
    check($method->getDeclaringClass()->getName() === CreateTransaction::class,
        'No se encontró el método propio de creación de transacciones.');
    $page = new CreateTransaction();
    $record = $method->invoke($page, [
        'type' => 'Ingreso',
        'amount' => '20.00',
        'date' => now()->toDateString(),
        'description' => $label,
        'source_type' => 'Manual',
        'payment_method' => 'Transferencia',
    ]);
    check($record instanceof Transaction, 'El alta manual no devolvió una transacción.');
    return $record;
}

function operation(string $op, int $id, int $typeId): array
{
    if ($op === 'duplicate') {
        $q = Quota::create([
            'member_id' => $id,
            'quota_type_id' => $typeId,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'due_date' => now()->addMonth()->endOfMonth()->toDateString(),
            'amount' => 75,
            'status' => QuotaStatus::Pagada,
            'payment_method' => 'Transferencia',
        ]);
        return ['id' => $q->id, 'receipt' => $q->receipt_number];
    }
    if ($op === 'pay') {
        $q = Quota::findOrFail($id);
        $q->markAsPaid('Transferencia', 'COBRO B');
        return ['id' => $q->id, 'receipt' => $q->receipt_number];
    }
    if ($op === 'manual') {
        $t = manual('AUDITORIA MANUAL B');
        return ['id' => $t->id, 'receipt' => $t->receipt_number];
    }
    throw new RuntimeException('Operación no admitida.');
}

function snapshot(): array
{
    $a = Association::query()->sole();
    return [
        'members' => (int) $a->last_member_number,
        'receipts' => (int) $a->last_receipt_number,
        'quotas' => Quota::query()->count(),
        'transactions' => Transaction::query()->count(),
    ];
}

function worker(string $op, int $id, int $typeId): void
{
    assertFixture();
    DB::beginTransaction();
    try {
        $before = snapshot();
        echo 'READY '.connectionId().PHP_EOL;
        fflush(STDOUT);
        $result = null;
        $error = null;
        $message = null;
        try {
            $result = operation($op, $id, $typeId);
            DB::commit();
        } catch (QueryException $e) {
            $error = (int) ($e->errorInfo[1] ?? 0);
            $message = $e->getMessage();
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        echo 'RESULT '.json_encode([
            'connection' => connectionId(), 'snapshot' => $before,
            'result' => $result, 'error' => $error, 'message' => $message,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
        fflush(STDOUT);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}

function pair(string $label, callable $first, string $op, int $id = 0, int $typeId = 0): array
{
    echo PHP_EOL.$label.PHP_EOL;
    $before = snapshot();
    $process = new Process([PHP_BINARY, __FILE__, 'worker', $op, (string) $id, (string) $typeId]);
    $process->setTimeout(30);
    try {
        DB::beginTransaction();
        $firstResult = $first();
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
        check($r['connection'] === $workerId && $r['snapshot'] === $before,
            'Conexión o instantánea inicial incorrecta.');
        return [$firstResult, $r];
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}

function assertManual(int $id, int $sequence, string $label): void
{
    $t = Transaction::findOrFail($id);
    $receipt = sprintf('%s-%04d', now()->format('y'), $sequence);
    check($t->receipt_number === $receipt
        && $t->getRawOriginal('type') === 'Ingreso'
        && $t->getRawOriginal('source_type') === 'Manual'
        && (string) $t->amount === '20.00'
        && $t->parent_transaction_id === null
        && $t->reference_type === null && $t->reference_id === null
        && $t->description === $label, 'Movimiento manual incorrecto.');
    echo "Movimiento manual {$id}: {$receipt}; 20.00.\n";
}

function runAudit(): void
{
    $tables = ['associations', 'members', 'quota_types', 'quotas', 'events', 'registrations', 'transactions'];
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "La tabla {$table} no está vacía.");
    }
    $association = Association::factory()->create([
        'name' => 'AUDITORIA CUOTAS Y RECIBOS',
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
    counters(224, 64, 0);

    [$q1, $r] = pair('1. Alta pendiente frente a alta pagada del mismo periodo',
        fn () => newQuota($m1, $type), 'duplicate', $m1->id, $type->id);
    check($r['error'] === 1062 && str_contains((string) $r['message'], 'quotas_active_member_period_unique'),
        'No se recibió el rechazo de duplicidad esperado: '.json_encode($r, JSON_UNESCAPED_UNICODE));
    check(Quota::query()->count() === 1 && $q1->fresh()->status === QuotaStatus::Pendiente
        && $q1->fresh()->receipt_number === null && $q1->fresh()->paid_at === null
        && $m1->fresh()->status === MemberStatus::Pendiente && $m1->fresh()->member_number === null,
        'El alta duplicada alteró la cuota o el socio.');
    counters(224, 64, 0);
    echo "PASS: cuota duplicada rechazada; sin consumo de numeración.\n";

    [, $r] = pair('2. Cobro de cuota frente a movimiento manual', function () use ($q1): void {
        $q1->fresh()->markAsPaid('Transferencia', 'COBRO A');
    }, 'manual');
    check($r['error'] === null && is_array($r['result']), 'Alta manual fallida: '.json_encode($r));
    paid($q1, 60, 65, 'COBRO A');
    active($m1, 225);
    $manualB = (int) $r['result']['id'];
    assertManual($manualB, 66, 'AUDITORIA MANUAL B');
    counters(225, 66, 2);
    echo "PASS: cuota y movimiento manual con recibos distintos.\n";

    $q2 = newQuota($m2, $type, 75);
    [$manualA, $r] = pair('3. Movimiento manual frente a cobro de cuota',
        fn () => manual('AUDITORIA MANUAL A'), 'pay', $q2->id);
    check($r['error'] === null && is_array($r['result']), 'Cobro fallido: '.json_encode($r));
    assertManual((int) $manualA->id, 67, 'AUDITORIA MANUAL A');
    paid($q2, 75, 68, 'COBRO B');
    active($m2, 226);
    counters(226, 68, 4);
    $receipts = array_merge(Quota::query()->pluck('receipt_number')->all(),
        Transaction::query()->where('source_type', 'Manual')->pluck('receipt_number')->all());
    check(count($receipts) === 4 && count(array_unique($receipts)) === 4 && ! in_array(null, $receipts, true),
        'Colisión entre recibos de cuota y manuales.');
    check(Quota::query()->count() === 2, 'Recuento de cuotas incorrecto.');
    echo "PASS: recibos compartidos sin colisiones en ambos órdenes.\n";

    DB::transaction(function () use ($association, $type, $m1, $m2, $q1, $q2, $manualA, $manualB): void {
        $q1->transactions()->delete();
        $q2->transactions()->delete();
        DB::table('transactions')->whereIn('id', [$manualA->id, $manualB])->delete();
        DB::table('quotas')->whereIn('id', [$q1->id, $q2->id])->delete();
        DB::table('members')->whereIn('id', [$m1->id, $m2->id])->delete();
        DB::table('quota_types')->where('id', $type->id)->delete();
        DB::table('associations')->where('id', $association->id)->delete();
    });
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "Limpieza incorrecta de {$table}.");
    }
    echo "PASS: limpieza de datos ficticios.\nRESULTADO: 3/3 pruebas superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';
    $mode = $argv[1] ?? 'run';
    if ($mode === 'worker') {
        worker($argv[2] ?? '', (int) ($argv[3] ?? 0), (int) ($argv[4] ?? 0));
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

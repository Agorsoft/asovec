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
        && Association::query()->where('name', 'AUDITORIA CANCELACIONES')->exists(),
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

function snapshot(Quota $q): array
{
    $member = Member::findOrFail($q->member_id);

    return [
        'quota_status' => $q->status->value,
        'receipt' => $q->receipt_number,
        'member_status' => $member->status->value,
        'member_number' => $member->member_number,
    ];
}

function worker(int $id, string $operation): void
{
    assertFixture();
    DB::beginTransaction();
    try {
        $quota = Quota::findOrFail($id);
        $member = Member::findOrFail($quota->member_id);
        $before = snapshot($quota);
        echo 'READY '.connectionId().PHP_EOL;
        fflush(STDOUT);
        $error = null;
        try {
            match ($operation) {
                'cancel' => $quota->update(['status' => QuotaStatus::Cancelada]),
                'pay' => $quota->markAsPaid('Transferencia', 'COBRO B'),
                'baja' => $member->applyOverdueBaja(now()->toDateString()),
                default => throw new RuntimeException('Operación no permitida.'),
            };
            DB::commit();
        } catch (ValidationException $e) {
            $error = $e->errors();
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        echo 'RESULT '.json_encode([
            'connection' => connectionId(),
            'snapshot' => $before,
            'current' => snapshot(Quota::findOrFail($id)),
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

function pair(string $label, Quota $target, callable $first, string $operation, ?string $expectedError = null): void
{
    echo PHP_EOL.$label.PHP_EOL;
    $before = snapshot($target->fresh());
    $process = new Process([PHP_BINARY, __FILE__, 'worker', (string) $target->id, $operation]);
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
        check($r['connection'] === $workerId, 'Conexión B modificada.');
        check($r['snapshot'] === $before, 'Instantánea inicial de B incorrecta.');
        if ($expectedError !== null) {
            $message = json_encode($r['error'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            check($r['error'] !== null && str_contains($message, $expectedError), 'Rechazo inesperado: '.$message);
            echo 'Rechazo esperado: '.$message.PHP_EOL;
        } else {
            check($r['error'] === null, 'Operación B rechazada: '.json_encode($r, JSON_UNESCAPED_UNICODE));
        }
        check($r['current'] === snapshot($target->fresh()), 'Estado final comunicado por B incorrecto.');
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}

function assertMember(Member $member, MemberStatus $status, ?int $number): void
{
    $m = $member->fresh();
    check($m->status === $status, 'Estado de socio incorrecto: '.$m->status->value);
    check($number === null ? $m->member_number === null : (string) $m->member_number === (string) $number,
        'Número de socio incorrecto.');
    if ($number !== null) {
        check($m->joined_at !== null, 'Fecha de alta perdida.');
    }
}

function assertAccounting(Quota $quota, int $sequence, int $amount, bool $cancelled, array $original): void
{
    $q = $quota->fresh();
    $receipt = sprintf('%s-%04d', now()->format('y'), $sequence);
    check($q->status === ($cancelled ? QuotaStatus::Cancelada : QuotaStatus::Pagada), 'Estado de cuota incorrecto.');
    check($q->receipt_number === $receipt && (string) $q->amount === sprintf('%.2f', $amount), 'Datos económicos alterados.');
    foreach (['paid_at', 'receipt_number', 'payment_method', 'amount', 'member_id', 'period_start', 'period_end'] as $field) {
        check($q->getRawOriginal($field) === $original[$field], 'Dato histórico alterado: '.$field);
    }
    $rows = $q->transactions()->get();
    check($rows->count() === ($cancelled ? 2 : 1), 'Número de movimientos incorrecto.');
    $income = $rows->first(fn ($r) => $r->getRawOriginal('type') === 'Ingreso');
    check($income !== null && $income->getRawOriginal('source_type') === 'Cuota', 'Falta ingreso original.');
    check($income->parent_transaction_id === null && $income->receipt_number === $receipt
        && (string) $income->amount === sprintf('%.2f', $amount)
        && $income->getRawOriginal('payment_method') === 'Transferencia', 'Ingreso incorrecto.');
    if ($cancelled) {
        $refund = $rows->first(fn ($r) => $r->getRawOriginal('type') === 'Gasto');
        check($refund !== null && $refund->getRawOriginal('source_type') === 'Reembolso Cuota'
            && $refund->parent_transaction_id === null && $refund->receipt_number === $receipt
            && (string) $refund->amount === sprintf('%.2f', $amount)
            && $refund->getRawOriginal('payment_method') === 'Transferencia'
            && $refund->notes === "Reembolso de transacción #{$income->id}", 'Devolución incorrecta.');
    }
    echo "Cuota {$q->id}: {$receipt}; {$q->amount}; ".($cancelled ? 'un ingreso y una devolución' : 'un ingreso').".\n";
}

function runAudit(): void
{
    $tables = ['associations', 'members', 'quota_types', 'quotas', 'events', 'registrations', 'transactions'];
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "La tabla {$table} no está vacía.");
    }
    $association = Association::factory()->create([
        'name' => 'AUDITORIA CANCELACIONES',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    $type = QuotaType::create([
        'name' => 'CUOTA AUDITORIA',
        'period_type' => PaymentPeriod::Mensual->value,
        'default_amount' => 60,
        'grace_days' => 0,
        'refund_days' => 10,
        'sort_order' => 1,
        'align_period_start' => false,
    ]);
    $m1 = newMember('UNO');
    $m2 = newMember('DOS');
    $m3 = newMember('TRES');
    $m4 = newMember('CUATRO');
    $q1 = newQuota($m1, $type);
    $q2 = newQuota($m2, $type);
    $q3 = newQuota($m2, $type, 75, 1);
    $q4 = newQuota($m3, $type);
    $q5 = newQuota($m4, $type);
    foreach ([$q4, $q5] as $quota) {
        $quota->update(['due_date' => now()->subDay()->toDateString()]);
    }
    // Preparar tres cobros reales antes de iniciar las cancelaciones.
    foreach ([$q1, $q2, $q3] as $quota) {
        $quota->fresh()->markAsPaid('Transferencia', 'COBRO INICIAL');
    }
    $o1 = $q1->fresh()->getRawOriginal();
    $o2 = $q2->fresh()->getRawOriginal();
    $o3 = $q3->fresh()->getRawOriginal();
    counters(226, 67, 3);

    pair('1. Doble cancelación de la misma cuota', $q1, function () use ($q1): void {
        $q1->fresh()->update(['status' => QuotaStatus::Cancelada]);
    }, 'cancel', 'La cuota ha cambiado');
    assertAccounting($q1, 65, 60, true, $o1);
    assertMember($m1, MemberStatus::Pendiente, 225);
    counters(226, 67, 4);
    echo "PASS: una sola devolución y socio pendiente.\n";

    pair('2. Cancelación de dos cuotas vigentes del mismo socio', $q3, function () use ($q2, $m2): void {
        $q2->fresh()->update(['status' => QuotaStatus::Cancelada]);
        assertMember($m2, MemberStatus::Activo, 226);
        echo "Tras cancelar A: socio todavía activo.\n";
    }, 'cancel');
    assertAccounting($q2, 66, 60, true, $o2);
    assertAccounting($q3, 67, 75, true, $o3);
    assertMember($m2, MemberStatus::Pendiente, 226);
    counters(226, 67, 6);
    echo "PASS: dos devoluciones; socio pendiente solo al perder toda cobertura vigente.\n";

    $o4 = [];
    pair('3. Cobro antes de la baja automática', $q4, function () use ($q4, &$o4): void {
        $q4->fresh()->markAsPaid('Transferencia', 'COBRO A');
        $o4 = $q4->fresh()->getRawOriginal();
    }, 'baja');
    assertAccounting($q4, 68, 60, false, $o4);
    assertMember($m3, MemberStatus::Activo, 227);
    counters(227, 68, 7);
    echo "PASS: baja automática descartada tras el cobro.\n";

    pair('4. Baja automática antes del cobro', $q5, function () use ($m4): void {
        $m4->fresh()->applyOverdueBaja(now()->toDateString());
        assertMember($m4, MemberStatus::Baja, null);
    }, 'pay', 'No se puede cobrar una cuota cancelada');
    $q = $q5->fresh();
    check($q->status === QuotaStatus::Cancelada && $q->receipt_number === null
        && $q->paid_at === null && $q->transactions()->count() === 0, 'Cuota cancelada por baja incorrecta.');
    assertMember($m4, MemberStatus::Baja, null);
    counters(227, 68, 7);
    echo "PASS: cobro rechazado tras la baja; sin consumo de numeración.\n";

    DB::transaction(function () use ($association, $type, $m1, $m2, $m3, $m4, $q1, $q2, $q3, $q4, $q5): void {
        foreach ([$q1, $q2, $q3, $q4, $q5] as $quota) {
            $quota->transactions()->whereNotNull('parent_transaction_id')->delete();
            $quota->transactions()->delete();
        }
        DB::table('quotas')->whereIn('id', [$q1->id, $q2->id, $q3->id, $q4->id, $q5->id])->delete();
        DB::table('members')->whereIn('id', [$m1->id, $m2->id, $m3->id, $m4->id])->delete();
        DB::table('quota_types')->where('id', $type->id)->delete();
        DB::table('associations')->where('id', $association->id)->where('name', 'AUDITORIA CANCELACIONES')->delete();
    });
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "Limpieza incorrecta de {$table}.");
    }
    echo "PASS: limpieza de datos ficticios.\nRESULTADO: 4/4 pruebas superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';
    $mode = $argv[1] ?? 'run';
    if ($mode === 'worker') {
        $id = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
        check($id !== false && $id > 0, 'Identificador incorrecto.');
        worker($id, $argv[3] ?? '');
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

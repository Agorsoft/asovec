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
        && Association::query()->where('name', 'AUDITORIA TARIFAS')->exists(),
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

function newType(string $label, string $amount = '60.00'): QuotaType
{
    return QuotaType::create([
        'name' => 'AUDITORIA TARIFAS '.$label,
        'period_type' => PaymentPeriod::Mensual->value,
        'default_amount' => $amount,
        'grace_days' => 0,
        'refund_days' => 30,
        'sort_order' => 1,
        'align_period_start' => false,
    ]);
}

function quotaData(Member $member, QuotaType $type, string $amount): array
{
    return [
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth()->toDateString(),
        'period_end' => now()->endOfMonth()->toDateString(),
        'due_date' => now()->endOfMonth()->toDateString(),
        'amount' => $amount,
        'status' => QuotaStatus::Pendiente,
    ];
}

function newQuota(Member $member, QuotaType $type): Quota
{
    return Quota::createAtCurrentTariff(quotaData($member, $type, (string) $type->default_amount));
}

function snapshot(array $args): array
{
    $type = QuotaType::findOrFail($args['type']);
    $member = Member::findOrFail($args['member']);
    $quota = isset($args['quota']) ? Quota::findOrFail($args['quota']) : null;

    return [
        'type_amount' => (string) $type->default_amount,
        'member_status' => $member->status->value,
        'quota_count' => Quota::where('member_id', $member->id)->count(),
        'quota_amount' => $quota ? (string) $quota->amount : null,
        'quota_status' => $quota?->status->value,
        'quota_type' => $quota ? (int) $quota->quota_type_id : null,
    ];
}

function worker(array $args): void
{
    assertFixture();
    DB::beginTransaction();
    try {
        $before = snapshot($args);
        $type = QuotaType::findOrFail($args['type']);
        $member = Member::findOrFail($args['member']);
        $quota = isset($args['quota']) ? Quota::findOrFail($args['quota']) : null;
        echo 'READY '.connectionId().PHP_EOL;
        fflush(STDOUT);
        $error = null;
        try {
            switch ($args['op']) {
                case 'tariff':
                    $type->update(['default_amount' => '75.00']);
                    break;
                case 'pay':
                    check($quota !== null, 'Falta cuota de cobro.');
                    $quota->markAsPaid('Transferencia', 'COBRO B');
                    break;
                case 'create':
                    Quota::createAtCurrentTariff(quotaData($member, $type, (string) $type->default_amount));
                    break;
                case 'change':
                    check($quota !== null, 'Falta cuota de cambio.');
                    $quota->update(['quota_type_id' => $type->id, 'amount' => $type->default_amount]);
                    break;
                default:
                    throw new RuntimeException('Operación no permitida.');
            }
            DB::commit();
        } catch (ValidationException $e) {
            $error = $e->errors();
            DB::rollBack();
        }
        echo 'RESULT '.json_encode([
            'connection' => connectionId(),
            'snapshot' => $before,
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
                && preg_match('/\b(members|quotas|quota_types|associations|transactions)\b/i', $sql)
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

function pair(string $label, array $args, callable $first, ?string $reject = null): void
{
    echo PHP_EOL.$label.PHP_EOL;
    $before = snapshot($args);
    $process = new Process([PHP_BINARY, __FILE__, 'worker', json_encode($args, JSON_THROW_ON_ERROR)]);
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
        $message = json_encode($r['error'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($reject !== null) {
            check($r['error'] !== null && str_contains($message, $reject), 'Rechazo inesperado: '.$message);
            echo 'Rechazo esperado: '.$message.PHP_EOL;
        } else {
            check($r['error'] === null, 'Operación B rechazada: '.$message);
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

function args(string $op, QuotaType $type, Member $member, ?Quota $quota = null): array
{
    return ['op' => $op, 'type' => $type->id, 'member' => $member->id, 'quota' => $quota?->id];
}

function pending(Quota $quota, QuotaType $type, string $amount): void
{
    $q = $quota->fresh();
    check($q->status === QuotaStatus::Pendiente
        && (int) $q->quota_type_id === (int) $type->id
        && (string) $q->amount === $amount
        && $q->paid_at === null && $q->receipt_number === null
        && $q->transactions()->count() === 0, 'Cuota pendiente incorrecta.');
}

function tariff(QuotaType $type, string $amount): void
{
    check((string) $type->fresh()->default_amount === $amount, 'Tarifa incorrecta.');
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

function runAudit(): void
{
    $tables = ['associations', 'members', 'quota_types', 'quotas', 'events', 'registrations', 'transactions'];
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "La tabla {$table} no está vacía.");
    }
    $association = Association::factory()->create([
        'name' => 'AUDITORIA TARIFAS',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    $members = [];
    $types = [];
    for ($i = 1; $i <= 6; $i++) {
        $members[$i] = newMember('TARIFAS '.$i);
        $types[$i] = newType((string) $i);
    }
    $origin5 = newType('ORIGEN 5', '40.00');
    $origin6 = newType('ORIGEN 6', '40.00');
    $q1 = newQuota($members[1], $types[1]);
    $q2 = newQuota($members[2], $types[2]);
    $q5 = newQuota($members[5], $origin5);
    $q6 = newQuota($members[6], $origin6);
    counters(224, 64, 0);

    pair('1. Cobro antes de subir la tarifa', args('tariff', $types[1], $members[1], $q1),
        fn () => $q1->fresh()->markAsPaid('Transferencia', 'COBRO A'));
    tariff($types[1], '75.00');
    paid($q1, 60, 65, 'COBRO A');
    active($members[1], 225);
    counters(225, 65, 1);
    echo "PASS: tarifa nueva, cobro histórico intacto.\n";

    pair('2. Subir la tarifa antes de cobrar', args('pay', $types[2], $members[2], $q2),
        fn () => $types[2]->fresh()->update(['default_amount' => '75.00']),
        'datos económicos de la cuota han cambiado');
    tariff($types[2], '75.00');
    pending($q2, $types[2], '75.00');
    counters(225, 65, 1);
    $q2->fresh()->markAsPaid('Transferencia', 'COBRO ACTUALIZADO');
    paid($q2, 75, 66, 'COBRO ACTUALIZADO');
    active($members[2], 226);
    counters(226, 66, 2);
    echo "PASS: rechazo sin numeración; recarga y cobro válido de 75,00.\n";

    pair('3. Subir la tarifa antes de crear cuota', args('create', $types[3], $members[3]),
        fn () => $types[3]->fresh()->update(['default_amount' => '75.00']),
        'La tarifa ha cambiado');
    tariff($types[3], '75.00');
    check(Quota::where('member_id', $members[3]->id)->count() === 0, 'Alta desactualizada no rechazada.');
    $q3 = newQuota($members[3], $types[3]->fresh());
    pending($q3, $types[3], '75.00');
    echo "PASS: alta desactualizada rechazada; nueva alta válida tras recarga.\n";

    pair('4. Crear cuota antes de subir la tarifa', args('tariff', $types[4], $members[4]),
        fn () => newQuota($members[4], $types[4]->fresh()));
    $q4 = Quota::where('member_id', $members[4]->id)->sole();
    tariff($types[4], '75.00');
    pending($q4, $types[4], '75.00');
    echo "PASS: la tarifa incluye la cuota recién creada.\n";

    pair('5. Cambiar tipo de cuota antes de subir la tarifa de destino', args('tariff', $types[5], $members[5], $q5),
        fn () => $q5->fresh()->update(['quota_type_id' => $types[5]->id, 'amount' => '60.00']));
    tariff($types[5], '75.00');
    tariff($origin5, '40.00');
    pending($q5, $types[5], '75.00');
    echo "PASS: cuota reasignada incluida en la propagación.\n";

    pair('6. Subir tarifa de destino antes de cambiar tipo de cuota', args('change', $types[6], $members[6], $q6),
        fn () => $types[6]->fresh()->update(['default_amount' => '75.00']));
    tariff($types[6], '75.00');
    tariff($origin6, '40.00');
    pending($q6, $types[6], '75.00');
    echo "PASS: cambio de tipo aplica la tarifa vigente, no la antigua.\n";

    counters(226, 66, 2);
    check(Quota::count() === 6 && Quota::where('status', QuotaStatus::Pendiente->value)->count() === 4
        && Quota::where('status', QuotaStatus::Pagada->value)->count() === 2, 'Recuento de cuotas incorrecto.');
    check((string) DB::table('transactions')->whereNull('parent_transaction_id')->sum('amount') === '135'
        || (string) DB::table('transactions')->whereNull('parent_transaction_id')->sum('amount') === '135.00', 'Total contable incorrecto.');
    echo "Cuotas: 6; pagadas=2; pendientes=4; ingresos=135,00.\n";

    DB::transaction(function () use ($association, $members, $types, $origin5, $origin6, $q1, $q2, $q3, $q4, $q5, $q6): void {
        $quotas = [$q1, $q2, $q3, $q4, $q5, $q6];
        foreach ($quotas as $quota) {
            $quota->transactions()->whereNotNull('parent_transaction_id')->delete();
            $quota->transactions()->delete();
        }
        DB::table('quotas')->whereIn('id', array_map(fn ($q) => $q->id, $quotas))->delete();
        DB::table('members')->whereIn('id', array_map(fn ($m) => $m->id, $members))->delete();
        $allTypes = array_merge(array_values($types), [$origin5, $origin6]);
        DB::table('quota_types')->whereIn('id', array_map(fn ($t) => $t->id, $allTypes))->delete();
        DB::table('associations')->where('id', $association->id)->where('name', 'AUDITORIA TARIFAS')->delete();
    });
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "Limpieza incorrecta de {$table}.");
    }
    echo "PASS: limpieza de datos ficticios.\nRESULTADO: 6/6 pruebas de tarifas concurrentes superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';
    $mode = $argv[1] ?? 'run';
    if ($mode === 'worker') {
        worker(json_decode($argv[2] ?? '', true, 512, JSON_THROW_ON_ERROR));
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

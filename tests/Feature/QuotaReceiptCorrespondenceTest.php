<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\TransactionType;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\QuotasRelationManager;
use App\Models\Association;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionReceiptService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

function correspondenceQuota(bool $paid = true, bool $cancelled = false): Quota
{
    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'default_amount' => '60.25',
        'refund_days' => 5,
    ]);
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
    ]);
    $quota = Quota::createAtCurrentTariff([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth()->toDateString(),
        'period_end' => now()->endOfMonth()->toDateString(),
        'due_date' => now()->endOfMonth()->toDateString(),
        'amount' => '60.25',
        'status' => QuotaStatus::Pendiente,
    ]);
    if ($paid) {
        $quota->markAsPaid('Transferencia');
    }
    if ($cancelled) {
        $quota->update(['status' => QuotaStatus::Cancelada]);
    }

    return $quota->refresh();
}

function correspondenceMovement(Quota $quota, TransactionType $type): Transaction
{
    return $quota->transactions()->where('type', $type->value)->sole();
}

function correspondenceReceiptUrl(Quota $quota, string $type = 'full'): string
{
    return route('quotas.receipt.show', ['quota' => $quota->id, 'type' => $type]);
}

test('correspondencia permite justificante de cuota pagada correcta', function () {
    $quota = correspondenceQuota();
    $income = correspondenceMovement($quota, TransactionType::Ingreso);
    expect($quota->canPrintReceipt())->toBeTrue()
        ->and($quota->canPrintRefundReceipt())->toBeFalse()
        ->and(TransactionReceiptService::canPrint($income))->toBeTrue();
    $this->get(correspondenceReceiptUrl($quota))->assertOk();
    expect($this->get(correspondenceReceiptUrl($quota, 'refund'))->status())->toBeIn([403, 404]);
});

test('correspondencia permite justificantes de cobro y devolucion correctos', function () {
    $quota = correspondenceQuota(cancelled: true);
    $income = correspondenceMovement($quota, TransactionType::Ingreso);
    $refund = correspondenceMovement($quota, TransactionType::Gasto);
    expect($quota->canPrintReceipt())->toBeTrue()
        ->and($quota->canPrintRefundReceipt())->toBeTrue()
        ->and(TransactionReceiptService::canPrint($income))->toBeTrue()
        ->and(TransactionReceiptService::canPrint($refund))->toBeTrue();
    $this->get(correspondenceReceiptUrl($quota))->assertOk();
    $this->get(correspondenceReceiptUrl($quota, 'refund'))->assertOk();
});

test('correspondencia bloquea ambos justificantes si el ingreso no coincide', function (string $field, string $value) {
    $quota = correspondenceQuota(cancelled: true);
    $income = correspondenceMovement($quota, TransactionType::Ingreso);
    $refund = correspondenceMovement($quota, TransactionType::Gasto);

    // Simulate a historical inconsistency in the isolated test database.
    DB::table('transactions')->where('id', $income->id)->update([$field => $value]);

    expect($quota->refresh()->canPrintReceipt())->toBeFalse()
        ->and($quota->canPrintRefundReceipt())->toBeFalse()
        ->and(TransactionReceiptService::canPrint($income->fresh()))->toBeFalse()
        ->and(TransactionReceiptService::canPrint($refund->fresh()))->toBeFalse();
    expect($this->get(correspondenceReceiptUrl($quota))->status())->toBeIn([403, 404]);
    expect($this->get(correspondenceReceiptUrl($quota, 'refund'))->status())->toBeIn([403, 404]);
    expect($income->fresh()->getAttribute($field))->toBe($value);
    expect($quota->transactions()->count())->toBe(2);
})->with([
    'importe' => ['amount', '60.26'],
    'recibo' => ['receipt_number', '26-9999'],
    'metodo' => ['payment_method', 'Efectivo'],
]);

test('correspondencia bloquea solo el justificante de devolucion incoherente', function (string $field, string $value) {
    $quota = correspondenceQuota(cancelled: true);
    $income = correspondenceMovement($quota, TransactionType::Ingreso);
    $refund = correspondenceMovement($quota, TransactionType::Gasto);
    DB::table('transactions')->where('id', $refund->id)->update([$field => $value]);

    expect($quota->refresh()->canPrintReceipt())->toBeTrue()
        ->and($quota->canPrintRefundReceipt())->toBeFalse()
        ->and(TransactionReceiptService::canPrint($income->fresh()))->toBeTrue()
        ->and(TransactionReceiptService::canPrint($refund->fresh()))->toBeFalse();
    expect($this->get(correspondenceReceiptUrl($quota, 'refund'))->status())->toBeIn([403, 404]);
    expect($refund->fresh()->getAttribute($field))->toBe($value);
    expect($quota->transactions()->count())->toBe(2);
})->with([
    'importe' => ['amount', '60.26'],
    'recibo' => ['receipt_number', '26-9999'],
    'metodo' => ['payment_method', 'Efectivo'],
    'vinculo' => ['notes', 'Reembolso de transacción #999999'],
]);

test('correspondencia bloquea justificantes de una cuota con datos de cobro incompletos', function (string $field) {
    $quota = correspondenceQuota();
    $income = correspondenceMovement($quota, TransactionType::Ingreso);
    DB::table('quotas')->where('id', $quota->id)->update([$field => null]);
    expect($quota->refresh()->canPrintReceipt())->toBeFalse()
        ->and(TransactionReceiptService::canPrint($income->fresh()))->toBeFalse();
    expect($this->get(correspondenceReceiptUrl($quota))->status())->toBeIn([403, 404]);
    expect($quota->transactions()->count())->toBe(1);
})->with(['fecha' => ['paid_at'], 'recibo' => ['receipt_number'], 'metodo' => ['payment_method']]);

test('correspondencia conserva aviso pendiente y no permite justificante de cobro', function () {
    $quota = correspondenceQuota(paid: false);
    expect($quota->canPrintPendingNotice())->toBeTrue()
        ->and($quota->canPrintReceipt())->toBeFalse()
        ->and($quota->canPrintRefundReceipt())->toBeFalse()
        ->and($quota->transactions()->count())->toBe(0);
    expect($this->get(correspondenceReceiptUrl($quota))->status())->toBeIn([403, 404]);
    $this->get(correspondenceReceiptUrl($quota, 'pending_notice'))->assertOk();
});

test('la relación de cuotas del socio solo ofrece los documentos que permite el controlador', function (string $scenario, bool $receipt, bool $refund, bool $notice) {
    $quota = match ($scenario) {
        'pending', 'overdue' => correspondenceQuota(paid: false),
        'cancelled' => correspondenceQuota(paid: false, cancelled: true),
        'refunded', 'invalid_income', 'invalid_refund' => correspondenceQuota(cancelled: true),
        default => correspondenceQuota(),
    };

    if ($scenario === 'overdue') {
        $quota->update([
            'due_date' => now()->subDay()->toDateString(),
            'status' => QuotaStatus::Vencida,
        ]);
    }

    if (in_array($scenario, ['invalid_income', 'invalid_refund'], true)) {
        $movement = correspondenceMovement($quota, $scenario === 'invalid_income' ? TransactionType::Ingreso : TransactionType::Gasto);
        DB::table('transactions')->where('id', $movement->id)->update(['amount' => '60.26']);
    }

    $quota->refresh();
    $movements = $quota->transactions()->orderBy('id')->get()->toArray();

    $component = Livewire::test(QuotasRelationManager::class, [
        'ownerRecord' => $quota->member,
        'pageClass' => ViewMember::class,
    ])->assertCanSeeTableRecords([$quota]);

    foreach ([
        'printReceiptFull' => ['full', $receipt],
        'printReceiptAssociation' => ['association', $receipt],
        'printReceiptMember' => ['member', $receipt],
        'printRefundReceipt' => ['refund', $refund],
        'printRefundReceiptAssociation' => ['refund_association', $refund],
        'printRefundReceiptMember' => ['refund_member', $refund],
        'printPendingNotice' => ['pending_notice', $notice],
    ] as $action => [$type, $visible]) {
        if ($visible) {
            $component->assertTableActionVisible($action, $quota);
        } else {
            $component->assertTableActionHidden($action, $quota);
        }

        $this->get(correspondenceReceiptUrl($quota, $type))->assertStatus($visible ? 200 : 404);
    }

    expect($quota->transactions()->orderBy('id')->get()->toArray())->toBe($movements);
})->with([
    'pendiente' => ['pending', false, false, true],
    'vencida' => ['overdue', false, false, true],
    'pagada' => ['paid', true, false, false],
    'cancelada sin cobro' => ['cancelled', false, false, false],
    'cancelada con devolución' => ['refunded', true, true, false],
    'ingreso incoherente' => ['invalid_income', false, false, false],
    'devolución incoherente' => ['invalid_refund', true, false, false],
]);

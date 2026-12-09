<?php

use App\Enums\MemberStatus;
use App\Enums\QuotaStatus;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;

it('reactivates a former member only upon a new current payment', function () {
    $member = Member::create(['member_number' => '50', 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'joined_at' => '2020-01-01', 'left_at' => now()->toDateString(), 'status' => MemberStatus::Baja]);
    $type = QuotaType::create(['name' => 'Anual', 'period_type' => 'Anual', 'default_amount' => 25, 'grace_days' => 5, 'sort_order' => 1, 'align_period_start' => true]);
    $quota = Quota::create(['member_id' => $member->id, 'quota_type_id' => $type->id, 'period_start' => now()->startOfYear()->toDateString(), 'period_end' => now()->endOfYear()->toDateString(), 'amount' => 25, 'status' => QuotaStatus::Pendiente, 'due_date' => now()->toDateString()]);
    expect($member->refresh()->status)->toBe(MemberStatus::Baja);
    $quota->markAsPaid('Transferencia');
    expect($member->refresh()->status)->toBe(MemberStatus::Activo)
        ->and($member->left_at)->toBeNull()
        ->and($member->member_number)->toBe('50')
        ->and($member->joined_at->toDateString())->toBe('2020-01-01');
    expect($quota->transactions()->count())->toBe(1);
    $member->update(['status' => MemberStatus::Baja, 'left_at' => now()->toDateString()]);
    $quota->update(['notes' => 'Edición sin nuevo pago']);
    $quota->markAsPaid('Transferencia');
    expect($member->refresh()->status)->toBe(MemberStatus::Baja)
        ->and($quota->transactions()->count())->toBe(1);
});

it('does not reactivate a former member with payment outside the current period', function () {
    $member = Member::create(['member_number' => '51', 'first_name' => 'Luis', 'last_name' => 'Ruiz', 'status' => MemberStatus::Baja]);
    $type = QuotaType::create(['name' => 'Anual', 'period_type' => 'Anual', 'default_amount' => 25, 'grace_days' => 5, 'sort_order' => 1, 'align_period_start' => true]);
    foreach ([-1, 1] as $offset) {
        Quota::create(['member_id' => $member->id, 'quota_type_id' => $type->id, 'period_start' => now()->addYears($offset)->startOfYear()->toDateString(), 'period_end' => now()->addYears($offset)->endOfYear()->toDateString(), 'amount' => 25, 'status' => QuotaStatus::Pagada, 'paid_at' => now(), 'due_date' => now()->toDateString(), 'payment_method' => 'Transferencia']);
        expect($member->refresh()->status)->toBe(MemberStatus::Baja);
    }
});

it('reactivates on creation of a paid current quota and not for a nonmember', function () {
    $type = QuotaType::create(['name' => 'Anual', 'period_type' => 'Anual', 'default_amount' => 25, 'grace_days' => 5, 'sort_order' => 1, 'align_period_start' => true]);
    $former = Member::create(['member_number' => '52', 'first_name' => 'Lola', 'last_name' => 'Ruiz', 'status' => MemberStatus::Baja, 'left_at' => now()->toDateString()]);
    $guest = Member::create(['first_name' => 'Eva', 'last_name' => 'López', 'member_type' => 'No Socio', 'status' => MemberStatus::Pendiente]);
    foreach ([$former, $guest] as $member) {
        Quota::create(['member_id' => $member->id, 'quota_type_id' => $type->id, 'period_start' => now()->startOfYear()->toDateString(), 'period_end' => now()->endOfYear()->toDateString(), 'amount' => 25, 'status' => QuotaStatus::Pagada, 'paid_at' => now(), 'due_date' => now()->toDateString(), 'payment_method' => 'Transferencia']);
    }
    expect($former->refresh()->status)->toBe(MemberStatus::Activo)
        ->and($former->left_at)->toBeNull()
        ->and($guest->refresh()->status)->toBe(MemberStatus::Pendiente);
});

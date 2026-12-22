<?php

namespace App\Services\Documents;

use App\Models\DocumentTemplate;
use App\Models\Member;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class DocumentGenerationContext
{
    /** Build the validated context before creating any history entry or document. */
    public static function build(DocumentTemplate $template, Member $member, ?int $quotaId = null): array
    {
        $user = User::current();
        abort_unless($user?->isAssociationUser(), 403);

        $requiresQuota = $template->requiresQuota();

        if ($requiresQuota || $quotaId !== null) {
            abort_unless($user->hasPermission('quotas.view'), 403);
        }

        if ($requiresQuota && $quotaId === null) {
            throw ValidationException::withMessages(['quota_id' => 'Esta plantilla requiere seleccionar una cuota.']);
        }

        $context = ['member' => $member];

        if ($quotaId !== null) {
            $quota = $member->quotas()->with('quotaType')->find($quotaId);

            if ($quota === null) {
                throw ValidationException::withMessages(['quota_id' => 'La cuota seleccionada no pertenece al socio.']);
            }

            $context['quota'] = $quota;
            $context['quota_type'] = $quota->quotaType;
        }

        return $context;
    }
}

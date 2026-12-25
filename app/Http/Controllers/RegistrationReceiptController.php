<?php

namespace App\Http\Controllers;

use App\Enums\PdfEngine;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Registration;
use App\Services\PdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;

class RegistrationReceiptController extends Controller
{
    public function __construct(private readonly PdfService $pdfService) {}

    public function show(Request $request, Registration $registration): Response
    {
        $association = Association::firstOrFail();

        $receiptType = (string) $request->query('type', 'full');

        if (! in_array($receiptType, ['full', 'association', 'member', 'refund', 'refundA5', 'refund_association', 'refund_member'], true)) {
            $receiptType = 'full';
        }

        $isRefund = str_starts_with($receiptType, 'refund');

        abort_unless(
            $isRefund
                ? $registration->canPrintRefundReceipt()
                : $registration->canPrintReceipt(),
            404,
            'No existe un justificante disponible para esta inscripción.'
        );
        $refundDate = $isRefund
            ? $registration->transactions()
                ->where('type', TransactionType::Gasto->value)
                ->whereNull('parent_transaction_id')
                ->sole()
                ->date->format('d/m/Y')
            : null;
        if ($isRefund) {
            $refundA4View = 'documents.registrations.RegistrationRefundReceiptA4';
            $refundA5View = 'documents.registrations.RegistrationRefundReceiptA5';

            $view = ($receiptType === 'refund' && View::exists($refundA4View))
                ? $refundA4View
                : $refundA5View;

            $receiptLegendType = match ($receiptType) {
                'refund_member' => 'member',
                default => 'association',
            };
        } else {
            $view = match ($receiptType) {
                'full' => 'documents.registrations.RegistrationReceiptA4',
                default => 'documents.registrations.RegistrationReceiptA5',
            };

            $receiptLegendType = $receiptType;
        }

        $filename = sprintf(
            'recibo_inscripcion_%s_%s_%s.pdf',
            $registration->registration_number ?: $registration->id,
            $receiptType,
            now()->format('Y-m-d_His')
        );

        $rawPdf = $this->pdfService->renderView($view, [
            'registration' => $registration,
            'association' => $association,
            'receiptType' => $receiptLegendType,
            'refundDate' => $refundDate,
            'pdf_meta' => [
                'creator' => 'AsoVec',
                'author' => 'AsoVec',
                'title' => $registration->is_invitation ? 'Justificante de invitación' : 'Recibo de inscripción',
                'keywords' => 'AsoVec, recibo, inscripción',
                'filename' => $filename,
            ],
        ], PdfEngine::Dompdf);

        return $this->pdfService->inlineResponse($rawPdf, $filename);
    }
}

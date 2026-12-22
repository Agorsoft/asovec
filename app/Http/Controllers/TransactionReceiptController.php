<?php

namespace App\Http\Controllers;

use App\Enums\PdfEngine;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Transaction;
use App\Services\PdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TransactionReceiptController extends Controller
{
    public function __construct(
        private readonly PdfService $pdfService
    ) {}

    public function show(
        Request $request,
        Transaction $transaction
    ): Response {
        // Solo movimientos manuales principales con recibo asignado.
        abort_unless(
            $transaction->source_type === TransactionSourceType::Manual
            && $transaction->parent_transaction_id === null
            && filled($transaction->receipt_number),
            404
        );

        $association = Association::firstOrFail();

        $receiptType = (string) $request->query('type', 'full');

        if (! in_array($receiptType, [
            'full',
            'association',
            'recipient',
        ], true)) {
            $receiptType = 'full';
        }

        $isIncome = $transaction->type === TransactionType::Ingreso;

        $documentTitle = $isIncome
            ? 'Justificante de ingreso'
            : 'Justificante de gasto';

        $view = $receiptType === 'full'
            ? 'documents.transactions.TransactionReceiptA4'
            : 'documents.transactions.TransactionReceiptA5';

        $prefix = $isIncome ? 'ingreso' : 'gasto';

        $safeReceipt = preg_replace(
            '/[^a-zA-Z0-9_-]/',
            '-',
            (string) $transaction->receipt_number
        );

        $filename = sprintf(
            'justificante_%s_%s_%s.pdf',
            $prefix,
            $safeReceipt,
            $receiptType
        );

        $rawPdf = $this->pdfService->renderView($view, [
            'transaction' => $transaction,
            'association' => $association,
            'receiptType' => $receiptType,
            'documentTitle' => $documentTitle,
        ], PdfEngine::Dompdf);

        $response = $this->pdfService->inlineResponse(
            $rawPdf,
            $filename
        );

        $response->headers->set(
            'Cache-Control',
            'private, no-store'
        );

        return $response;
    }
}

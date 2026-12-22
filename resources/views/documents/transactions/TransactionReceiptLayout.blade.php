<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>{{ $documentTitle }}</title>

    <style>
        @page {
            size: {{ $fullPage ? 'A4 portrait' : 'A5 landscape' }};
            margin: 0;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Poppins', 'DejaVu Sans', sans-serif;
            color: #000;
        }

        .ereceipt-content {
            width: 180mm;
            height: 118mm;
            margin: 14mm;
            table-layout: fixed;
            border-collapse: collapse;
            page-break-inside: avoid;
        }

        .ereceipt-content td {
            padding: 0;
        }

        .ereceipt-header {
            font-size: 8pt;
            line-height: 1.2;
        }

        .ereceipt-header td {
            height: 20mm;
            vertical-align: middle;
        }

        .ereceipt-header img {
            max-height: 18mm;
            max-width: 75mm;
        }

        .header-contact {
            text-align: right;
        }

        .asociacion {
            font-size: 10pt;
            font-weight: bold;
        }

        .ereceipt-titulo td {
            height: 8mm;
            text-align: center;
            font-size: 12pt;
            font-weight: bold;
            border-top: 0.5mm solid #000;
            border-bottom: 0.5mm solid #000;
            vertical-align: middle;
        }

        .ereceipt-concepto td {
            height: 22mm;
            font-size: 11pt;
            line-height: 1.5;
            vertical-align: middle;
            overflow-wrap: break-word;
            word-wrap: break-word;
        }

        .ereceipt-concepto .label {
            font-size: 9pt;
        }

        .ereceipt-datos td {
            height: 38mm;
            vertical-align: middle;
            font-size: 10pt;
            line-height: 2;
        }

        .ereceipt-datos span {
            font-size: 12pt;
        }

        .ereceipt-footer td {
            height: 30mm;
            vertical-align: bottom;
        }

        .footer-left {
            text-align: center;
            font-size: 8pt;
        }

        .footer-right {
            text-align: right;
            font-size: 16pt;
            font-weight: bold;
        }

        .receipt-legend {
            text-align: left;
            margin-top: 2mm;
            font-weight: bold;
            color: #777;
        }

        .divider {
            width: 100%;
            border-top: 0.5mm dashed #000;
        }
    </style>
</head>

<body>

@php
    $logoPath = null;

    $logoDirectory = realpath(storage_path('app/public'));

    if ($association->logo_path && $logoDirectory) {
        $candidate = realpath(
            $logoDirectory . DIRECTORY_SEPARATOR
            . ltrim($association->logo_path, '/')
        );

        if (
            $candidate
            && str_starts_with(
                $candidate,
                $logoDirectory . DIRECTORY_SEPARATOR
            )
            && is_file($candidate)
        ) {
            $logoPath = $candidate;
        }
    }

    if (!$logoPath && is_file(public_path('logo.png'))) {
        $logoPath = public_path('logo.png');
    }

    $transactionDate = $transaction->date?->format('d/m/Y') ?? '-';

    $copies = $fullPage
        ? ['association', 'recipient']
        : [$receiptType === 'recipient' ? 'recipient' : 'association'];
@endphp

@foreach ($copies as $copy)

    <table class="ereceipt-content">
        <tbody>

            <tr class="ereceipt-header">
                <td>
                    @if ($logoPath)
                        <img
                            src="{{ $logoPath }}"
                            alt="Logo {{ $association->name }}"
                        >
                    @else
                        <strong>{{ $association->name }}</strong>
                    @endif
                </td>

                <td class="header-contact">
                    <p class="asociacion">
                        {{ $association->name }}
                    </p>

                    <p>CIF: {{ $association->tax_id }}</p>

                    <p>{{ $association->address }}</p>

                    <p>
                        {{ $association->postal_code }}
                        {{ $association->city }}
                    </p>

                    <p>
                        Tel: {{ $association->phone }}
                        Email: {{ $association->email }}
                    </p>
                </td>
            </tr>

            <tr class="ereceipt-titulo">
                <td colspan="2">
                    {{ mb_strtoupper($documentTitle, 'UTF-8') }}
                </td>
            </tr>

            <tr class="ereceipt-concepto">
                <td colspan="2">
                    <p class="label">Concepto:</p>
                    <p>
                        <strong>{{ $transaction->description }}</strong>
                    </p>
                </td>
            </tr>

            <tr class="ereceipt-datos">

                <td>
                    <p>
                        Recibo:<br>
                        <span>
                            <strong>{{ $transaction->receipt_number }}</strong>
                        </span>
                    </p>

                    <p>
                        Fecha:
                        <span>{{ $transactionDate }}</span>
                    </p>
                </td>

                <td>
                    <p>
                        Nº transacción:<br>
                        <span>
                            <strong>#{{ $transaction->id }}</strong>
                        </span>
                    </p>

                    <p>
                        Forma de pago:
                        <span>
                            {{ $transaction->payment_method ?: '-' }}
                        </span>
                    </p>
                </td>

            </tr>

            <tr class="ereceipt-footer">

                <td class="footer-left">
                    <p>Firma del responsable</p>

                    <p class="receipt-legend">
                        @if ($copy === 'association')
                            ORIGINAL PARA LA ASOCIACIÓN
                        @else
                            COPIA PARA EL INTERESADO
                        @endif
                    </p>
                </td>

                <td class="footer-right">
                    <p>
                        TOTAL:
                        {{ number_format(
                            (float) $transaction->amount,
                            2,
                            ',',
                            '.'
                        ) }}
                        EUR
                    </p>
                </td>

            </tr>

        </tbody>
    </table>

    @if (!$loop->last)
        <div class="divider"></div>
    @endif

@endforeach

</body>
</html>

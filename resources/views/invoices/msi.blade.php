<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>INVOICE - {{ $invoice->invoice_number }}</title>
    <style>
        @page {
            size: a4 portrait;
            margin: 40pt 51pt 42pt 51pt;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'Courier', 'Courier New', monospace;
            font-size: 7.5pt;
            color: #000000;
            line-height: 1.35;
            margin: 0;
            padding: 0;
        }
        table {
            border-collapse: collapse;
        }
        td, th {
            padding: 0;
            vertical-align: top;
        }
        .bold {
            font-weight: bold;
        }
        .doc-title {
            text-align: center;
            font-weight: bold;
            font-size: 11pt;
            letter-spacing: 0.3pt;
            margin: 0 0 24pt 0;
        }
        .layout-table {
            width: 100%;
        }
        .dealer-name {
            font-weight: bold;
            margin-bottom: 2pt;
        }
        .dealer-address {
            margin-bottom: 10pt;
        }
        .meta-right-table {
            width: 100%;
        }
        .meta-right-table td {
            padding-bottom: 4pt;
        }
        .meta-label {
            width: 56pt;
            font-weight: bold;
            white-space: nowrap;
        }
        .meta-colon {
            width: 12pt;
            font-weight: bold;
            text-align: left;
        }
        .recipient-row {
            margin-top: 4pt;
            margin-bottom: 14pt;
        }
        .recipient-title {
            font-weight: bold;
            margin-bottom: 4pt;
        }
        .recipient-lines div {
            margin-bottom: 1.5pt;
        }
        .items-table {
            width: 100%;
            margin-top: 8pt;
        }
        .items-table thead th {
            background-color: #00ADE6;
            color: #ffffff;
            font-weight: bold;
            text-align: center;
            vertical-align: middle;
            padding: 5pt 4pt;
            border-top: 0.75pt solid #000000;
            border-bottom: 0.75pt solid #000000;
        }
        .items-table thead th.col-divider,
        .items-table tbody td.col-divider {
            border-right: 0.75pt solid #000000;
        }
        .items-table tbody td {
            height: 68pt;
            padding: 6pt 5pt;
            border-bottom: 0.75pt solid #000000;
            vertical-align: top;
        }
        .text-center {
            text-align: center;
        }
        .text-right {
            text-align: right;
        }
        .summary-wrap {
            width: 100%;
            margin-top: 10pt;
        }
        .summary-table {
            width: 158pt;
            margin-left: auto;
            margin-right: 3pt;
        }
        .summary-table td {
            padding: 2.2pt 0;
        }
        .summary-label {
            font-weight: bold;
            white-space: nowrap;
        }
        .summary-val {
            text-align: right;
            padding-right: 3pt;
            white-space: nowrap;
        }
        .summary-rule-cell {
            padding: 2pt 0 2pt 16pt !important;
        }
        .summary-rule {
            border-top: 0.75pt solid #000000;
            height: 1pt;
        }
        .terbilang {
            margin-top: 18pt;
            font-size: 7.5pt;
        }
        .transfer {
            margin-top: 38pt;
            font-size: 7pt;
        }
        .transfer-title {
            font-weight: bold;
            margin-bottom: 5pt;
        }
        .transfer-table td {
            padding: 2.2pt 0;
            font-size: 7pt;
        }
        .signature-wrap {
            width: 100%;
            margin-top: 56pt;
        }
        .signature-box {
            width: 175pt;
            margin-left: auto;
            text-align: center;
            font-size: 7pt;
        }
        .signature-date {
            margin-bottom: 38pt;
        }
        .signature-name {
            font-weight: bold;
            padding: 0 6pt 4pt 6pt;
            border-bottom: 0.75pt solid #000000;
        }
        .footer-note {
            position: fixed;
            left: 0;
            right: 0;
            bottom: 0;
            font-size: 6.5pt;
            line-height: 1.4;
        }
    </style>
</head>
<body>
    @php
        $rupiah = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');

        $needsDealer = blank($invoice->address)
            || (blank($invoice->draft?->kode_bt) && blank($invoice->dealer_code))
            || blank($invoice->draft?->region)
            || (blank($invoice->dsa) && blank($invoice->draft?->dsa));
        $dealer = $needsDealer ? $invoice->dealer() : null;
        $dealerName = $invoice->dealer_name ?: ($dealer?->dealer_name ?: '-');
        $dealerAddress = ($invoice->address && trim($invoice->address) !== '')
            ? $invoice->address
            : ($dealer?->address ?: '-');
        $dealerNpwp = ($invoice->npwp && trim($invoice->npwp) !== '-' && trim($invoice->npwp) !== '')
            ? trim($invoice->npwp)
            : '';

        $cnNumber = $invoice->cn_number ?: $invoice->invoice_number;
        $poNumber = ($invoice->po_number ?? null) ?: '-';
        $referenceCode = $invoice->draft?->kode_bt
            ?: ($dealer?->kode_bt ?: ($invoice->dealer_code ?: '-'));
        $regionName = $invoice->draft?->region ?: ($dealer?->region ?: '-');
        $salesName = $invoice->dsa_name ?: '-';

        // Parse tanggal invoice (dukung Y-m-d dan d/m/Y) agar tidak tertukar bulan/hari
        $rawDate = trim((string) ($invoice->invoice_date ?? ''));
        $parsedDate = null;
        if ($rawDate !== '') {
            if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $rawDate)) {
                try {
                    $parsedDate = \Carbon\Carbon::createFromFormat('d/m/Y', $rawDate);
                } catch (\Throwable) {
                    $parsedDate = null;
                }
            } elseif (preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $rawDate)) {
                try {
                    $parsedDate = \Carbon\Carbon::createFromFormat('Y-m-d', $rawDate);
                } catch (\Throwable) {
                    $parsedDate = null;
                }
            }
            if (! $parsedDate) {
                try {
                    $parsedDate = \Carbon\Carbon::parse($rawDate);
                } catch (\Throwable) {
                    $parsedDate = null;
                }
            }
        }
        $parsedDate = ($parsedDate ?: now())->locale('id');
        $invoiceDateText = $parsedDate->format('d/m/Y');
        $signatureDateText = $parsedDate->translatedFormat('l, d/m/Y');

        // Informasi Ditujukan Kepada (Badan Usaha)
        $customerName = $invoice->customer_name ?: 'PT MEDIA SELULAR INDONESIA';
        $customerAddress = trim((string) ($invoice->customer_address ?: ''));
        $customerNpwp = trim((string) ($invoice->customer_npwp ?: ''));
        if ($customerNpwp === '-') {
            $customerNpwp = '';
        }
        $customerPhone = trim((string) ($invoice->customer_phone ?: ''));
        if ($customerPhone === '') {
            $matchedCustomer = \App\Models\Customer::withoutGlobalScopes()
                ->where('company_id', $invoice->company_id)
                ->where('name', $customerName)
                ->first();
            $customerPhone = trim((string) ($matchedCustomer?->phone ?: ''));
        }

        // Deskripsi item: gabungkan item_name + program_name tanpa menduplikasi teks yang sudah ada
        $itemName = trim((string) ($invoice->item_name ?? ''));
        $programName = trim((string) ($invoice->program_name ?? ''));
        if ($itemName !== '' && $programName !== '' && ! str_contains(strtolower($itemName), strtolower($programName))) {
            $description = "{$itemName} - {$programName}";
        } else {
            $description = $itemName !== '' ? $itemName : ($programName !== '' ? $programName : '-');
        }

        // Persentase PPh untuk label ringkasan (misal "2%", "2,5%", "15%")
        $pphRate = app(\App\Services\InvoiceCalculator::class)->determinePphRate($invoice->pph_type);
        $pphPercentNumber = $pphRate * 100;
        if ((float) $invoice->dpp > 0 && (float) $invoice->pph > 0 && empty($invoice->pph_type)) {
            $pphPercentNumber = round(((float) $invoice->pph / (float) $invoice->dpp) * 100, 1);
        }
        $pphPercentLabel = fmod($pphPercentNumber, 1.0) === 0.0
            ? (string) (int) $pphPercentNumber.'%'
            : str_replace('.', ',', rtrim(rtrim(number_format($pphPercentNumber, 2, '.', ''), '0'), '.')).'%';
    @endphp

    <div class="footer-note">
        <span class="bold">NOTE :</span>
        <span style="margin-left: 10pt;">Saldo program dapat digunakan maksimal 30 hari sejak tanggal terbit.</span>
    </div>

    <div class="doc-title">INVOICE</div>

    <!-- Header Dealer (Kiri) & Metadata Invoice (Kanan) -->
    <table class="layout-table">
        <tr>
            <td style="width: 61%; padding-right: 14pt;">
                <div class="dealer-name">{{ $dealerName }}</div>
                <div class="dealer-address">{!! nl2br(e($dealerAddress)) !!}</div>
                <div>
                    <span class="bold">NPWP :</span>@if($dealerNpwp !== '') {{ $dealerNpwp }}@endif
                </div>
            </td>
            <td style="width: 39%;">
                <table class="meta-right-table">
                    <tr>
                        <td class="meta-label">No.CN</td>
                        <td class="meta-colon">:</td>
                        <td>{{ $cnNumber }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Tanggal</td>
                        <td class="meta-colon">:</td>
                        <td>{{ $invoiceDateText }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">PO. No.</td>
                        <td class="meta-colon">:</td>
                        <td>{{ $poNumber }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Reference</td>
                        <td class="meta-colon">:</td>
                        <td>{{ $referenceCode }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">REGION</td>
                        <td class="meta-colon">:</td>
                        <td>{{ $regionName }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <!-- Ditujukan Kepada (Kiri) & Sales (Kanan) -->
    <table class="layout-table recipient-row">
        <tr>
            <td style="width: 61%; padding-right: 14pt;">
                <div class="recipient-title">Ditujukan Kepada:</div>
                <div class="recipient-lines">
                    <div>{{ $customerName }}</div>
                    @if($customerAddress !== '')
                        <div>{!! nl2br(e($customerAddress)) !!}</div>
                    @endif
                    @if($customerNpwp !== '')
                        <div>NPWP : {{ $customerNpwp }}</div>
                    @endif
                    @if($customerPhone !== '')
                        <div>Tlp : {{ $customerPhone }}</div>
                    @endif
                </div>
            </td>
            <td style="width: 39%;">
                <table class="meta-right-table">
                    <tr>
                        <td class="meta-label">Sales</td>
                        <td class="meta-colon">:</td>
                        <td>{{ $salesName }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <!-- Tabel Item -->
    <table class="items-table">
        <thead>
            <tr>
                <th class="col-divider" style="width: 6.3%;">No.</th>
                <th class="col-divider" style="width: 50.0%;">Deskripsi</th>
                <th class="col-divider" style="width: 10.3%;">Jumlah</th>
                <th class="col-divider" style="width: 13.8%;">Harga Satuan</th>
                <th style="width: 19.6%;">Total</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="col-divider text-center">1</td>
                <td class="col-divider">{{ $description }}</td>
                <td class="col-divider text-center">1</td>
                <td class="col-divider text-center">{{ $rupiah($invoice->dpp) }}</td>
                <td class="text-right" style="padding-right: 6pt;">{{ $rupiah($invoice->dpp) }}</td>
            </tr>
        </tbody>
    </table>

    <!-- Ringkasan Pajak & Total -->
    <div class="summary-wrap">
        <table class="summary-table">
            <tr>
                <td class="summary-label">DPP :</td>
                <td class="summary-val">{{ $rupiah($invoice->dpp) }}</td>
            </tr>
            <tr>
                <td class="summary-label">DPP LAIN :</td>
                <td class="summary-val">{{ $rupiah($invoice->dpp_lain) }}</td>
            </tr>
            <tr>
                <td class="summary-label">PPN 12% :</td>
                <td class="summary-val">{{ $rupiah($invoice->ppn) }}</td>
            </tr>
            <tr>
                <td colspan="2" class="summary-rule-cell"><div class="summary-rule"></div></td>
            </tr>
            <tr>
                <td class="summary-label">JUMLAH :</td>
                <td class="summary-val">{{ $rupiah((float) $invoice->dpp + (float) $invoice->ppn) }}</td>
            </tr>
            <tr>
                <td class="summary-label">PPH {{ $pphPercentLabel }} :</td>
                <td class="summary-val">{{ $rupiah($invoice->pph) }}</td>
            </tr>
            <tr>
                <td colspan="2" class="summary-rule-cell"><div class="summary-rule"></div></td>
            </tr>
            <tr>
                <td class="summary-label">NET PAY :</td>
                <td class="summary-val">{{ $rupiah($invoice->netpay) }}</td>
            </tr>
        </table>
    </div>

    <!-- Terbilang -->
    <div class="terbilang">
        <span class="bold">Terbilang :</span> {{ \Illuminate\Support\Str::lower($invoice->terbilang) }}
    </div>

    <!-- Informasi Rekening Transfer -->
    <div class="transfer">
        <div class="transfer-title">Mohon lakukan transfer ke rekening bank berikut:</div>
        <table class="transfer-table">
            <tr>
                <td style="width: 108pt;">Nama Pemilik Rekening</td>
                <td>:</td>
            </tr>
            <tr>
                <td>Nama Bank</td>
                <td>:</td>
            </tr>
            <tr>
                <td>Nomor Rekening</td>
                <td>:</td>
            </tr>
        </table>
    </div>

    <!-- Tanggal & Tanda Tangan Dealer -->
    <div class="signature-wrap">
        <div class="signature-box">
            <div class="signature-date">{{ $signatureDateText }}</div>
            <div class="signature-name">{{ $dealerName }}</div>
        </div>
    </div>
</body>
</html>

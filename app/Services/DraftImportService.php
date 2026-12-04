<?php

namespace App\Services;

use App\Area;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\Invoice;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class DraftImportService
{
    protected InvoiceCalculator $calculator;

    public function __construct(InvoiceCalculator $calculator)
    {
        $this->calculator = $calculator;
    }

    /**
     * Standard positional mapping fallback (27 columns).
     */
    protected array $standardOrder = [
        0 => 'no',
        1 => 'region',
        2 => 'rsm',
        3 => 'dealer_code',
        4 => 'kode_bt',
        5 => 'customer_name',
        6 => 'dealer_name',
        7 => 'real_qty',
        8 => 'npwp',
        9 => 'npwp_name',
        10 => 'npwp_type',
        11 => 'pph_type',
        12 => 'support_amount',
        13 => 'dpp',
        14 => 'dpp_lain',
        15 => 'ppn',
        16 => 'pph',
        17 => 'netpay',
        18 => 'item_code',
        19 => 'item_name',
        20 => 'address',
        21 => 'email',
        22 => 'whatsapp',
        23 => 'program_name',
        24 => 'program_period',
        25 => 'cn_number',
        26 => 'invoice_date',
        27 => 'ref_note',
        28 => 'dsa',
        29 => 'invoice_type',
    ];

    /**
     * Dictionary of column aliases to target fields.
     */
    protected array $aliases = [
        'no' => ['no', 'no.', 'nomor', 'num', 'no_'],
        'region' => ['region', 'wilayah', 'reg'],
        'rsm' => ['rsm', 'nama rsm'],
        'dsa' => [
            'dsa/nps fl', 'dsa / nps fl', 'dsa/npsfl', 'dsa / nps', 'dsa/nps', 'dsa / nps fl.',
            'dsa', 'nps fl', 'nama dsa', 'nama nps fl', 'dsa fl', 'nps', 'dsa_nps', 'dsa fl/regular',
            'dsa/nps fl/regular', 'sales person', 'sales',
        ],
        'dealer_code' => ['dealer code', 'dealer_code', 'dealercode', 'kode dealer', 'kd dealer', 'dealer'],
        'kode_bt' => ['kode bt', 'kode_bt', 'kodebt', 'bt'],
        'customer_name' => ['nama cust by csa', 'nama cust', 'customer by csa', 'customer name', 'nama customer', 'customer', 'cust by csa', 'cust'],
        'dealer_name' => ['dealer name', 'dealer_name', 'dealername', 'nama dealer'],
        'real_qty' => ['realqty', 'real qty', 'real_qty', 'qty', 'real quantity'],
        'npwp' => ['npwp', 'no npwp', 'nomor npwp'],
        'npwp_name' => ['nama npwp', 'nama_npwp', 'npwp name', 'nama di npwp'],
        'npwp_type' => ['jenis npwp', 'jenis_npwp', 'npwp type', 'tipe npwp'],
        'pph_type' => ['jenis pph', 'jenis_pph', 'pph type', 'tipe pph', 'pph rate'],
        'support_amount' => ['support amount', 'support_amount', 'supportamount', 'amount support', 'support'],
        'dpp' => ['dpp', 'dasar pengenaan pajak'],
        'dpp_lain' => ['dpp lain', 'dpp_lain', 'dpplain'],
        'ppn' => ['ppn', 'pajak pertambahan nilai'],
        'pph' => ['pph', 'pajak penghasilan'],
        'netpay' => ['netpay', 'net pay', 'net_pay', 'total netpay'],
        'item_code' => ['kode item', 'kode_item', 'kodeitem', 'item code', 'kd item'],
        'item_name' => ['nama item', 'nama_item', 'namaitem', 'item name', 'nama barang'],
        'address' => ['alamat', 'address', 'alamat dealer', 'alamat customer'],
        'email' => ['email', 'email dealer', 'email address', 'alamat email', 'e-mail', 'email cust', 'email customer'],
        'whatsapp' => ['whatsapp', 'no whatsapp', 'no_whatsapp', 'nomor whatsapp', 'wa', 'no wa', 'nomor wa', 'telepon', 'no telp', 'no hp', 'phone', 'phone number', 'whatsapp dealer', 'wa dealer', 'wa customer', 'whatsapp customer', 'no telepon'],
        'program_name' => ['nama program', 'nama_program', 'program name', 'program'],
        'program_period' => ['periode program', 'periode_program', 'program period', 'periode'],
        'cn_number' => ['no cn', 'no_cn', 'cn number', 'nomor cn', 'cn'],
        'invoice_date' => ['tanggal inv', 'tanggal_inv', 'tgl inv', 'invoice date', 'tgl invoice', 'tanggal invoice', 'tanggal'],
        'ref_note' => ['refnote', 'ref note', 'ref_note', 'reference note', 'catatan'],
        'invoice_type' => ['invoice type', 'tipe invoice', 'jenis invoice', 'type invoice'],
    ];

    /**
     * Header aliases khusus PT MEDIA SELULAR INDONESIA (INV TECNO / Sell Through).
     *
     * @var array<string, list<string>>
     */
    protected array $msiAliases = [
        'rsm' => ['asm'],
        'kode_bt' => ['shop code', 'shop_code', 'kode cust', 'kode_cust'],
        'dealer_name' => ['shop name', 'shop_name'],
        'support_amount' => ['ufp'],
        'region' => ['region code', 'region_code'],
        'item_name' => ['remark'],
        'program_name' => ['remark i', 'remark 1', 'remark_1'],
        'npwp_type' => ['remark ii', 'remark 2', 'remark_2'],
        'cn_number' => ['no. cn', 'no.cn'],
    ];

    /**
     * Import draft Excel file. With $previewOnly nothing is saved: the result also lists every row ("rows") with
     * whether it will become a draft or why not, so the file can be checked before importing it.
     */
    public function import(UploadedFile|string $file, string $defaultInvoiceType = 'NPS FL', bool $previewOnly = false): array
    {
        $filePath = is_string($file) ? $file : $file->getRealPath();
        $isMsi = ! app(CompanyContext::class)->isLegacy();
        $activeAliases = $this->resolveAliases($isMsi);

        $allRows = $this->loadWorksheetRows($filePath, $isMsi, $activeAliases);

        if (empty($allRows) || count($allRows) < 1) {
            return [
                'total_rows' => 0,
                'success' => 0,
                'failed' => 0,
                'warning' => 0,
                'errors' => [
                    [
                        'row' => 1,
                        'field' => 'File',
                        'value' => '',
                        'error' => 'File Excel kosong atau tidak memiliki baris data.',
                    ],
                ],
            ];
        }

        // 1. Detect header row by scanning first 15 rows
        $detected = $this->detectHeaderRow($allRows, $activeAliases);
        $headerRowIndex = $detected['index'];
        $columnMapping = $detected['mapping'];

        // If no header found with at least 3 matches, use positional fallback
        if (count($columnMapping) < 3) {
            $headerRowIndex = 0;
            $columnMapping = $this->standardOrder;
        }

        // Pada file INV TECNO MSI kolom A sering tidak diberi judul "No.", tetap baca sebagai nomor urut bila kosong
        if ($isMsi && ! in_array('no', $columnMapping, true) && ! empty($columnMapping) && min(array_keys($columnMapping)) > 0) {
            $columnMapping[0] = 'no';
            ksort($columnMapping);
        }

        $presentFields = array_flip(array_values($columnMapping));

        // Slice rows to only get data rows (rows strictly after the detected header row)
        $dataRows = array_slice($allRows, $headerRowIndex + 1);

        if (empty($dataRows)) {
            return [
                'total_rows' => 0,
                'success' => 0,
                'failed' => 0,
                'warning' => 0,
                'errors' => [
                    [
                        'row' => $headerRowIndex + 1,
                        'field' => 'Data',
                        'value' => '',
                        'error' => 'Tidak ada baris data setelah header.',
                    ],
                ],
            ];
        }

        $totalRows = 0;
        $successCount = 0;
        $failedCount = 0;
        $warningCount = 0;
        $errors = [];
        $importArea = app(AreaContext::class)->resolve()->value;
        $movedToArea = [];
        $cnNumbersInFile = [];
        $previewRows = [];

        foreach ($dataRows as $rowIndex => $rowData) {
            $excelRowNumber = $headerRowIndex + 1 + $rowIndex + 1; // 1-indexed Excel row

            // Skip entirely empty rows
            if (empty(array_filter($rowData, fn ($v) => ! is_null($v) && trim((string) $v) !== ''))) {
                continue;
            }

            // Also skip if the row is just column numbering like "1, 2, 3, 4..."
            if ($this->isNumberingRow($rowData)) {
                continue;
            }

            $data = [];

            foreach ($columnMapping as $colIndex => $field) {
                $data[$field] = $rowData[$colIndex] ?? null;
            }

            // Clean and parse data
            $cleanData = $this->sanitizeRowData($data);

            // Hentikan pembacaan jika masuk ke blok template cetak "INVOICE" di bagian bawah file CSV MSI
            if ($isMsi && $this->isEmbeddedInvoiceBlockRow($cleanData)) {
                break;
            }

            // Skip trailing template rows, grand totals, or rows without dealer / customer
            $hasDealerIdentifier = ! empty($cleanData['dealer_code']) || ! empty($cleanData['dealer_name']) || ! empty($cleanData['customer_name']);
            if (! $hasDealerIdentifier) {
                continue;
            }

            if ($isMsi && $this->isBlankMsiCnPlaceholder($cleanData['cn_number'] ?? null)) {
                $cleanData['cn_number'] = null;
            }

            $totalRows++;

            // Clean item_code if it starts with numbering like "1. 38000016"
            if (! empty($cleanData['item_code'])) {
                $cleanData['item_code'] = preg_replace('/^\d+\.\s*/', '', $cleanData['item_code']);
            }

            // Extract & clean DSA / NPS FL salesperson name and determine invoice_type
            $rowErrors = [];
            $rawType = strtoupper(trim((string) ($cleanData['invoice_type'] ?? '')));
            $rawDsa = trim((string) ($cleanData['dsa'] ?? ''));
            $dsaName = null;

            if ($rawType !== '') {
                // Explicit invoice_type column was present
                if (str_contains($rawType, 'DSA')) {
                    $cleanData['invoice_type'] = 'DSA';
                } elseif (str_contains($rawType, 'REGUL')) {
                    $cleanData['invoice_type'] = 'REGULAR';
                } elseif (str_contains($rawType, 'NPS')) {
                    $cleanData['invoice_type'] = 'NPS FL';
                } else {
                    $rowErrors[] = [
                        'row' => $excelRowNumber,
                        'field' => 'DSA/NPS FL/REGULAR',
                        'value' => (string) ($cleanData['invoice_type'] ?? ''),
                        'error' => "Nilai tipe invoice harus bernilai 'DSA', 'NPS FL', atau 'REGULAR'.",
                    ];
                }

                if ($rawDsa !== '') {
                    $cleanedName = preg_replace('/^(DSA|NPS(\s*FL)?|REGULAR)[_\s-]+/i', '', $rawDsa);
                    $cleanedName = ltrim($cleanedName, "_- \t\n\r\0\x0B");
                    if ($cleanedName !== '' && ! in_array(strtoupper($cleanedName), ['DSA', 'NPS', 'NPS FL', 'REGULAR', '-'])) {
                        $dsaName = $cleanedName;
                    }
                }
            } else {
                // No separate invoice_type column; evaluate rawDsa (mapped from DSA/NPS FL column)
                $upperDsa = strtoupper($rawDsa);
                $isKnownType = str_contains($upperDsa, 'DSA') || str_contains($upperDsa, 'NPS') || str_contains($upperDsa, 'REGUL');

                if ($isKnownType) {
                    if (str_contains($upperDsa, 'DSA')) {
                        $cleanData['invoice_type'] = 'DSA';
                    } elseif (str_contains($upperDsa, 'REGUL')) {
                        $cleanData['invoice_type'] = 'REGULAR';
                    } else {
                        $cleanData['invoice_type'] = 'NPS FL';
                    }

                    $cleanedName = preg_replace('/^(DSA|NPS(\s*FL)?|REGULAR)[_\s-]+/i', '', $rawDsa);
                    $cleanedName = ltrim($cleanedName, "_- \t\n\r\0\x0B");
                    if ($cleanedName !== '' && ! in_array(strtoupper($cleanedName), ['DSA', 'NPS', 'NPS FL', 'REGULAR', '-'])) {
                        $dsaName = $cleanedName;
                    }
                } elseif ($rawDsa === '') {
                    // Gracefully fallback to default invoice type
                    $normDefault = strtoupper(trim($defaultInvoiceType ?? ''));
                    if ($normDefault === 'DSA') {
                        $cleanData['invoice_type'] = 'DSA';
                    } elseif (str_contains($normDefault, 'REGUL')) {
                        $cleanData['invoice_type'] = 'REGULAR';
                    } else {
                        $cleanData['invoice_type'] = 'NPS FL';
                    }
                } elseif ($isMsi || str_starts_with($rawDsa, '_') || str_contains($rawDsa, ' ')) {
                    // Salesperson name like "_DODI SUPRIATNA", "DODI SUPRIATNA", or single-word MSI Sales ("WANDITO")
                    $cleanData['invoice_type'] = $this->normalizeDefaultInvoiceType($defaultInvoiceType);

                    $cleanedName = ltrim($rawDsa, "_- \t\n\r\0\x0B");
                    if ($cleanedName !== '' && $cleanedName !== '-') {
                        $dsaName = $cleanedName;
                    }
                } else {
                    $rowErrors[] = [
                        'row' => $excelRowNumber,
                        'field' => 'DSA/NPS FL/REGULAR',
                        'value' => $rawDsa,
                        'error' => "Nilai tipe invoice harus bernilai 'DSA', 'NPS FL', atau 'REGULAR'.",
                    ];
                }
            }

            // Area and salesperson fallback from Master Dealer
            $dealer = $this->findMasterDealer($cleanData['kode_bt'] ?? null, $cleanData['dealer_code'] ?? null, $isMsi);
            $cleanData['dsa'] = $dsaName ?: $dealer?->sales_person;
            $cleanData['area'] = $dealer?->area ?? $importArea;
            if ($cleanData['area'] !== $importArea) {
                $movedToArea[$cleanData['area']] = ($movedToArea[$cleanData['area']] ?? 0) + 1;
            }

            if ($isMsi) {
                $cleanData = $this->enrichMsiRow($cleanData, $dealer, $presentFields);
            }

            $calcResult = $this->calculator->calculateFromValues(
                (float) $cleanData['support_amount'],
                $cleanData['pph_type'] ?? null,
                $cleanData['npwp_type'] ?? null
            );

            if ($isMsi) {
                $cleanData = $this->applyMsiCalculatedFallbacks($cleanData, $calcResult, $presentFields);
            }

            // No CN dipakai sebagai nomor invoice, jadi wajib diisi dan tidak boleh dobel
            $cnNumber = trim((string) ($cleanData['cn_number'] ?? ''));
            if ($cnError = $this->cnNumberError($cnNumber, $cnNumbersInFile)) {
                $rowErrors[] = [
                    'row' => $excelRowNumber,
                    'field' => 'No CN',
                    'value' => $cnNumber,
                    'error' => $cnError,
                ];
            }
            if ($cnNumber !== '') {
                $cnNumbersInFile[$cnNumber] ??= $excelRowNumber;
            }

            // Baris yang error tidak masuk ke draft, cukup dilaporkan di hasil import
            if (! empty($rowErrors)) {
                $failedCount++;
                array_push($errors, ...$rowErrors);
                $previewRows[] = $this->previewRow($excelRowNumber, $cleanData, array_column($rowErrors, 'error'));

                continue;
            }

            // Compare system calculation with Excel values
            $comparison = [];
            $hasDiff = false;
            foreach (['dpp', 'dpp_lain', 'ppn', 'pph', 'netpay'] as $field) {
                if ($isMsi && ! isset($presentFields[$field])) {
                    $systemVal = (float) $calcResult[$field];
                    $comparison[$field] = [
                        'excel' => $systemVal,
                        'system' => $systemVal,
                        'diff' => 0.0,
                        'status' => 'MATCH',
                    ];

                    continue;
                }

                $excelVal = (float) ($cleanData[$field] ?? 0);
                $systemVal = (float) $calcResult[$field];
                $diff = round(abs($excelVal - $systemVal), 2);
                $isMatch = ($diff < 1.0);

                if (! $isMatch && $excelVal > 0) {
                    $hasDiff = true;
                }

                $comparison[$field] = [
                    'excel' => $excelVal,
                    'system' => $systemVal,
                    'diff' => $diff,
                    'status' => $isMatch ? 'MATCH' : 'DIFFERENT',
                ];
            }

            if ($hasDiff) {
                $warningCount++;
            }

            $cleanData['status'] = 'ready';
            $successCount++;

            $cleanData['validation_notes'] = [
                'is_matched' => ! $hasDiff,
                'comparison' => $comparison,
                'calculated' => $calcResult,
                'errors' => [],
            ];

            if ($previewOnly) {
                $previewRows[] = $this->previewRow($excelRowNumber, $cleanData, [], $hasDiff);

                continue;
            }

            // Save to database
            try {
                Draft::create($cleanData);
            } catch (Exception $e) {
                $failedCount++;
                $successCount = max(0, $successCount - 1);
                $errors[] = [
                    'row' => $excelRowNumber,
                    'field' => 'Database',
                    'value' => '',
                    'error' => 'Gagal menyimpan ke database: '.$e->getMessage(),
                ];
            }
        }

        return [
            'total_rows' => $totalRows,
            'success' => $successCount,
            'failed' => $failedCount,
            'warning' => $warningCount,
            'errors' => $errors,
            // Jumlah draft yang masuk ke area lain karena tokonya milik area itu di Master Dealer
            'moved_to_area' => collect($movedToArea)
                ->mapWithKeys(fn (int $count, string $area) => [Area::from($area)->label() => $count])
                ->all(),
            ...($previewOnly ? ['rows' => $previewRows] : []),
        ];
    }

    /**
     * One row of the import preview: what will become a draft, or why the row stays out.
     *
     * @param  array<string, mixed>  $cleanData
     * @param  list<string>  $errors
     * @return array{row: int, status: 'ready'|'error', dealer_code: ?string, dealer_name: ?string, program_name: ?string, cn_number: ?string, invoice_type: ?string, support_amount: float, netpay: float, area: ?string, formula_warning: bool, errors: list<string>}
     */
    protected function previewRow(int $excelRowNumber, array $cleanData, array $errors, bool $formulaWarning = false): array
    {
        return [
            'row' => $excelRowNumber,
            'status' => $errors === [] ? 'ready' : 'error',
            'dealer_code' => $cleanData['dealer_code'] ?? null,
            'dealer_name' => $cleanData['dealer_name'] ?: ($cleanData['customer_name'] ?? null),
            'program_name' => $cleanData['program_name'] ?? null,
            'cn_number' => $cleanData['cn_number'] ?? null,
            'invoice_type' => $cleanData['invoice_type'] ?? null,
            'support_amount' => (float) ($cleanData['support_amount'] ?? 0),
            'netpay' => (float) ($cleanData['netpay'] ?? 0),
            'area' => isset($cleanData['area']) ? Area::from($cleanData['area'])->label() : null,
            'formula_warning' => $formulaWarning,
            'errors' => $errors,
        ];
    }

    /**
     * Why a row's No CN can't become its invoice number (empty, or already used by another row, draft or invoice); null when it can.
     *
     * @param  array<string, int>  $cnNumbersInFile  No CN of earlier rows in the file => their Excel row number
     */
    protected function cnNumberError(string $cnNumber, array $cnNumbersInFile): ?string
    {
        if ($cnNumber === '') {
            return 'No CN wajib diisi karena dipakai sebagai nomor invoice.';
        }

        if (isset($cnNumbersInFile[$cnNumber])) {
            return "No CN {$cnNumber} sudah dipakai baris {$cnNumbersInFile[$cnNumber]} di file ini.";
        }

        if ($draft = Draft::withoutGlobalScopes(['area', 'brand'])->where('cn_number', $cnNumber)->first()) {
            return "No CN {$cnNumber} sudah dipakai draft {$draft->dealer_name} ({$draft->areaEnum()->label()}).";
        }

        if (Invoice::withoutGlobalScopes(['area', 'brand'])->where('invoice_number', $cnNumber)->exists()) {
            return "No CN {$cnNumber} sudah dipakai invoice lain.";
        }

        return null;
    }

    /**
     * The store of a draft row in Master Dealer: by kode BT first (unique), then by dealer code (ID Realme).
     */
    protected function findMasterDealer(?string $kodeBt, ?string $dealerCode, bool $isMsi = false): ?Dealer
    {
        $normalizedKodeBt = Dealer::normalizeKodeBt($kodeBt);
        if ($normalizedKodeBt && ($dealer = Dealer::withoutGlobalScope('area')->where('kode_bt', $normalizedKodeBt)->first())) {
            return $dealer;
        }

        // CSV tanpa text-quote dapat menghilangkan nol di depan kode toko MSI (mis. 004.046 -> 4.046)
        if ($isMsi && $normalizedKodeBt && preg_match('/^(\d{1,2})\.(\d{3})$/', $normalizedKodeBt, $m)) {
            $padded = sprintf('%03d.%s', (int) $m[1], $m[2]);
            if ($dealer = Dealer::withoutGlobalScope('area')->where('kode_bt', $padded)->first()) {
                return $dealer;
            }
        }

        $dealerCode = strtoupper(trim((string) $dealerCode));

        return $dealerCode !== '' ? Dealer::withoutGlobalScope('area')->where('id_realme', $dealerCode)->first() : null;
    }

    /**
     * Merge MSI-specific column aliases when importing in MSI company context.
     *
     * @return array<string, list<string>>
     */
    protected function resolveAliases(bool $isMsi): array
    {
        if (! $isMsi) {
            return $this->aliases;
        }

        $merged = $this->aliases;
        foreach ($this->msiAliases as $field => $extra) {
            $merged[$field] = array_values(array_unique([...($merged[$field] ?? []), ...$extra]));
        }

        return $merged;
    }

    /**
     * Load raw rows from spreadsheet or CSV. For MSI workbooks containing a separate print-preview sheet
     * named "Invoice", avoid parsing that VLOOKUP sheet and preserve leading zeroes on CSV uploads.
     *
     * @param  array<string, list<string>>  $aliases
     * @return array<int, array<int, mixed>>
     */
    protected function loadWorksheetRows(string $filePath, bool $isMsi, array $aliases): array
    {
        if (! $isMsi) {
            $spreadsheet = IOFactory::load($filePath);

            return $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
        }

        $reader = IOFactory::createReaderForFile($filePath);
        if ($reader instanceof Csv) {
            $reader->setValueBinder(new StringValueBinder);

            return $reader->load($filePath)->getActiveSheet()->toArray(null, true, false, false);
        }

        if (method_exists($reader, 'listWorksheetNames') && method_exists($reader, 'setLoadSheetsOnly')) {
            $sheetNames = $reader->listWorksheetNames($filePath);
            $dataSheets = array_values(array_filter(
                $sheetNames,
                fn (string $name): bool => strcasecmp(trim($name), 'Invoice') !== 0
            ));
            $sheetsToLoad = $dataSheets !== [] ? $dataSheets : $sheetNames;

            $reader->setLoadSheetsOnly($sheetsToLoad);
            $spreadsheet = $reader->load($filePath);

            // Jika sheet aktif bukan sheet transaksi (mis. terakhir disimpan pada sheet "Invoice"), cari sheet dengan header cocok
            $bestRows = $spreadsheet->getSheet(0)->toArray(null, true, false, false);
            $bestMatches = $this->detectHeaderRow($bestRows, $aliases)['matches'];

            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $rows = $sheet->toArray(null, true, false, false);
                $matches = $this->detectHeaderRow($rows, $aliases)['matches'];
                if ($matches > $bestMatches) {
                    $bestMatches = $matches;
                    $bestRows = $rows;
                }
            }

            return $bestRows;
        }

        return IOFactory::load($filePath)->getActiveSheet()->toArray(null, true, false, false);
    }

    protected function normalizeDefaultInvoiceType(?string $defaultInvoiceType): string
    {
        $normDefault = strtoupper(trim((string) $defaultInvoiceType));
        if ($normDefault === 'DSA') {
            return 'DSA';
        }
        if (str_contains($normDefault, 'REGUL')) {
            return 'REGULAR';
        }

        return 'NPS FL';
    }

    /**
     * Detect trailing embedded "INVOICE" preview block when an INV TECNO CSV includes both transaction and print sections.
     *
     * @param  array<string, mixed>  $cleanData
     */
    protected function isEmbeddedInvoiceBlockRow(array $cleanData): bool
    {
        $kodeBtUpper = strtoupper(trim((string) ($cleanData['kode_bt'] ?? '')));
        if (in_array($kodeBtUpper, ['INVOICE', 'DITUJUKAN KEPADA:', 'TERBILANG :', 'NOTE :'], true)
            && empty($cleanData['dsa'])
            && empty($cleanData['cn_number'])) {
            return true;
        }

        return false;
    }

    protected function isBlankMsiCnPlaceholder(?string $cnNumber): bool
    {
        return in_array(strtoupper(trim((string) $cnNumber)), ['TIDAK ADA', '-', 'N/A', 'NONE', 'KOSONG'], true);
    }

    /**
     * Enrich MSI INV TECNO rows with Master Dealer identifiers, Bill-To defaults, PKP/NON-PKP tax rules, and period.
     *
     * @param  array<string, mixed>  $cleanData
     * @param  array<string, int>  $presentFields
     * @return array<string, mixed>
     */
    protected function enrichMsiRow(array $cleanData, ?Dealer $dealer, array $presentFields): array
    {
        if (empty($cleanData['dealer_code']) && $dealer?->id_realme) {
            $cleanData['dealer_code'] = $dealer->id_realme;
        }
        if (empty($cleanData['region']) && $dealer?->region) {
            $cleanData['region'] = $dealer->region;
        }
        if (empty($cleanData['address']) && $dealer?->address) {
            $cleanData['address'] = $dealer->address;
        }
        if (empty($cleanData['npwp']) && $dealer?->npwp) {
            $cleanData['npwp'] = $dealer->npwp;
        }
        if (empty($cleanData['npwp_name'])) {
            $cleanData['npwp_name'] = $dealer?->npwp_name ?: $cleanData['dealer_name'];
        }
        if (empty($cleanData['email']) && $dealer?->email) {
            $cleanData['email'] = $dealer->email;
        }
        if (empty($cleanData['whatsapp']) && $dealer?->whatsapp) {
            $cleanData['whatsapp'] = $dealer->whatsapp;
        }
        if (empty($cleanData['customer_name'])) {
            $cleanData['customer_name'] = 'PT MEDIA SELULAR INDONESIA';
        }
        if (empty($cleanData['program_period']) && ! empty($cleanData['program_name'])) {
            $cleanData['program_period'] = $this->extractPeriodFromProgramName((string) $cleanData['program_name']);
        }

        $rawNpwpType = strtoupper(trim((string) ($cleanData['npwp_type'] ?: ($dealer?->npwp_type ?? ''))));
        if ($rawNpwpType !== '') {
            if (str_contains($rawNpwpType, 'NON')) {
                $cleanData['npwp_type'] = 'NON PKP';
                if (empty($cleanData['pph_type']) || ! isset($presentFields['pph_type'])) {
                    $cleanData['pph_type'] = 'PRIBADI';
                }
            } elseif (str_contains($rawNpwpType, 'PKP') || str_contains($rawNpwpType, 'BADAN')) {
                $cleanData['npwp_type'] = 'PKP';
                if (empty($cleanData['pph_type']) || ! isset($presentFields['pph_type'])) {
                    $cleanData['pph_type'] = 'BADAN';
                }
            }
        }

        return $cleanData;
    }

    /**
     * Backfill tax/total columns omitted in MSI INV TECNO sheets and round floating Excel DPP values cleanly.
     *
     * @param  array<string, mixed>  $cleanData
     * @param  array<string, mixed>  $calcResult
     * @param  array<string, int>  $presentFields
     * @return array<string, mixed>
     */
    protected function applyMsiCalculatedFallbacks(array $cleanData, array $calcResult, array $presentFields): array
    {
        if (isset($presentFields['dpp']) && (float) ($cleanData['dpp'] ?? 0) > 0) {
            $cleanData['dpp'] = round((float) $cleanData['dpp'], 2);
        }

        foreach (['dpp', 'dpp_lain', 'ppn', 'pph', 'netpay'] as $field) {
            if (! isset($presentFields[$field])) {
                $cleanData[$field] = $calcResult[$field];
            }
        }

        return $cleanData;
    }

    protected function extractPeriodFromProgramName(string $programName): ?string
    {
        if (preg_match('/\b(Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember|January|February|March|May|June|July|August|October|December)\s+20\d{2}\b/i', $programName, $matches)) {
            return ucwords(strtolower(trim($matches[0])));
        }

        return null;
    }

    /**
     * Dynamically detect which row contains the real table headers.
     *
     * @param  array<string, list<string>>|null  $aliases
     */
    protected function detectHeaderRow(array $rows, ?array $aliases = null): array
    {
        $aliases ??= $this->aliases;
        $bestIndex = 0;
        $bestMapping = [];
        $maxMatches = 0;

        $maxScan = min(count($rows), 15);

        for ($i = 0; $i < $maxScan; $i++) {
            $candidate = $rows[$i];
            $mapping = [];
            $matchCount = 0;

            foreach ($candidate as $colIndex => $cellValue) {
                $normalized = $this->normalizeString((string) $cellValue);
                if (empty($normalized)) {
                    continue;
                }

                foreach ($aliases as $field => $aliasList) {
                    if (in_array($normalized, $aliasList, true)) {
                        $mapping[$colIndex] = $field;
                        $matchCount++;
                        break;
                    }
                }
            }

            if ($matchCount > $maxMatches) {
                $maxMatches = $matchCount;
                $bestIndex = $i;
                $bestMapping = $mapping;
            }
        }

        return [
            'index' => $bestIndex,
            'mapping' => $bestMapping,
            'matches' => $maxMatches,
        ];
    }

    /**
     * Check if a row is just Excel column index numbers (e.g., 1, 2, 3, 4...).
     */
    protected function isNumberingRow(array $rowData): bool
    {
        $nonEmpty = array_values(array_filter($rowData, fn ($v) => ! is_null($v) && trim((string) $v) !== ''));
        if (count($nonEmpty) < 3) {
            return false;
        }

        $numericCount = 0;
        foreach ($nonEmpty as $val) {
            if (is_numeric(trim((string) $val))) {
                $numericCount++;
            }
        }

        // If more than 80% are sequential numbers, it's a helper numbering row
        return ($numericCount / count($nonEmpty)) >= 0.8;
    }

    /**
     * Normalize string for header comparison.
     */
    protected function normalizeString(string $val): string
    {
        // Replace non-breaking spaces and line breaks with regular space
        $clean = str_replace(["\xc2\xa0", "\xa0", "\r\n", "\n", "\r", "\t"], ' ', $val);
        $clean = preg_replace('/\s+/', ' ', $clean);

        return strtolower(trim($clean));
    }

    /**
     * Clean and parse values from raw Excel row.
     */
    protected function sanitizeRowData(array $data): array
    {
        $clean = [];

        // String fields
        $stringFields = [
            'no', 'region', 'rsm', 'dsa', 'dealer_code', 'kode_bt', 'customer_name',
            'dealer_name', 'npwp', 'npwp_name', 'npwp_type', 'pph_type',
            'item_code', 'item_name', 'address', 'email', 'whatsapp', 'program_name',
            'program_period', 'cn_number', 'ref_note', 'invoice_type',
        ];

        foreach ($stringFields as $f) {
            $val = $data[$f] ?? null;
            if (! is_null($val)) {
                $trimmed = trim((string) $val);
                if (in_array(strtoupper($trimmed), ['#N/A', '#VALUE!', '#REF!', '#NAME?', 'NULL', 'N/A'])) {
                    $clean[$f] = null;
                } elseif ($f === 'whatsapp') {
                    // Clean phone number: remove spaces, dashes, parentheses
                    $cleanedPhone = preg_replace('/[^\d+]/', '', $trimmed);
                    $clean[$f] = ! empty($cleanedPhone) ? $cleanedPhone : null;
                } else {
                    $clean[$f] = $trimmed;
                }
            } else {
                $clean[$f] = null;
            }
        }

        // Numeric fields
        $numericFields = [
            'real_qty', 'support_amount', 'dpp', 'dpp_lain', 'ppn', 'pph', 'netpay',
        ];

        foreach ($numericFields as $f) {
            $val = $data[$f] ?? 0;
            if (is_string($val)) {
                $val = preg_replace('/[^\d.-]/', '', $val);
            }
            $clean[$f] = (float) ($val ?: 0);
        }

        // Invoice Date handling
        $dateVal = $data['invoice_date'] ?? null;
        if (! empty($dateVal)) {
            if (is_numeric($dateVal)) {
                try {
                    $clean['invoice_date'] = Carbon::instance(ExcelDate::excelToDateTimeObject($dateVal))->format('Y-m-d');
                } catch (Exception) {
                    $clean['invoice_date'] = (string) $dateVal;
                }
            } else {
                try {
                    $clean['invoice_date'] = Carbon::parse($dateVal)->format('Y-m-d');
                } catch (Exception) {
                    $clean['invoice_date'] = (string) $dateVal;
                }
            }
        } else {
            $clean['invoice_date'] = null;
        }

        return $clean;
    }
}

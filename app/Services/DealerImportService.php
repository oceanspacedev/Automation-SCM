<?php

namespace App\Services;

use App\Area;
use App\Models\Brand;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Region;
use Exception;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Imports Master Dealer from the CV TOP master file (sheet "Master Dealer CV TOP").
 */
class DealerImportService
{
    /**
     * Big Area → area. Stores without a Big Area fall back to the DP in "Reffnote". A merged Big Area (BIG KARAWANG,
     * BIG CPS, BIG CISUKA) is read as its new name first, see Region::RENAMED.
     *
     * @var array<string, Area>
     */
    public const BIG_AREA_TO_AREA = [
        'BIG BANDUNG' => Area::Jabar,
        'BIG TASIK' => Area::Jabar,
        'BIG CIREBON' => Area::Jabar,
        'BIG KCPS' => Area::Jabar,
        'BIG SEMARANG' => Area::Jateng,
        'BIG SOLO' => Area::Jateng,
        'BIG PURWOKERTO' => Area::Jateng,
        'BIG TEGAL' => Area::Jateng,
        'BIG JOGJA' => Area::Jateng,
    ];

    /**
     * @var array<string, Area>
     */
    public const REFFNOTE_TO_AREA = [
        'REALME - DP BANDUNG' => Area::Jabar,
        'REALME - DP CIREBON' => Area::Jabar,
        'REALME - DP SEMARANG' => Area::Jateng,
        'REALME - DP PURWOKERTO' => Area::Jateng,
    ];

    /**
     * Excel header → dealer attribute (CV TOP).
     *
     * @var array<string, string>
     */
    protected const COLUMNS = [
        'ID CUSTOMER' => 'kode_bt',
        'NAMA CUSTOMER' => 'dealer_name',
        'ALIAS' => 'alias',
        'ALAMAT' => 'address',
        'ID GS' => 'id_realme',
        'NAMA GS' => 'gs_name',
        'STATUS GS' => 'status_gs',
        'NPWP/NIK' => 'npwp',
        'NAMA NPWP/NIK' => 'npwp_name',
        'REFFNOTE' => 'reffnote',
        'JENIS NPWP' => 'npwp_type',
        'TELEMARKETING' => 'telemarketing',
        'NO. WA TELEMARKETING' => 'telemarketing_phone',
        'BIG AREA' => 'region',
        'SALES AREA' => 'sales_person',
    ];

    /**
     * Excel/CSV header → dealer attribute (khusus PT MEDIA SELULAR INDONESIA / MSI).
     *
     * @var array<string, string>
     */
    protected const MSI_COLUMNS = [
        'KODE CUST' => 'kode_bt',
        'ALIAS NAME' => 'alias',
        'SALES' => 'sales_person',
        'SALES AREA' => 'sales_person',
        'ASM' => 'asm',
        'REGION' => 'region',
        'STATUS' => 'status',
        'KATEGORI DEALER' => 'dealer_category',
        'PROMOTOR' => 'promotor',
        'NON PROMOTOR' => 'non_promotor',
        'JUMLAH PROMOTOR' => 'non_promotor',
        'NPWP' => 'npwp',
        'DEALER NAME' => 'dealer_name',
        'KOTA' => 'city',
        'DAERAH' => 'daerah',
        'AREA' => 'msi_area',
        'IDE DCR' => 'id_realme',
        'ID DCR' => 'id_realme',
        'DEALER NAME DCR' => 'gs_name',
        'R NOTE' => 'reffnote',
        'REFFNOTE' => 'reffnote',
        'TELEMARKETING' => 'telemarketing',
        'NO. WA TELEMARKETING' => 'telemarketing_phone',
        'NO. TLP TELEMARKETING' => 'telemarketing_phone',
        'NO TLP TELEMARKETING' => 'telemarketing_phone',
        'NO. TLP REBATE' => 'rebate_phone',
        'NO TLP REBATE' => 'rebate_phone',
        'NO. WA REBATE' => 'rebate_phone',
        'DEALER TYPE' => 'npwp_type',
        'NPWP/NIK' => 'npwp',
        'NAMA NPWP/NIK' => 'npwp_name',
        'NAMA NPWP' => 'npwp_name',
        'ALAMAT' => 'address',
    ];

    /**
     * Normalisasi kode/singkatan AREA & REGION di file MSI ke nama Region konsisten.
     *
     * @var array<string, string>
     */
    protected const MSI_REGION_ALIASES = [
        'SUMSEL' => 'SUMATERA SELATAN',
        'SUMBAR' => 'SUMATERA BARAT',
        'SUMUT' => 'SUMATERA UTARA',
        'MEDAN' => 'SUMATERA UTARA',
        'BANGKA' => 'KEPULAUAN BANGKA BELITUNG',
        'KEPBABEL' => 'KEPULAUAN BANGKA BELITUNG',
        'BABEL' => 'KEPULAUAN BANGKA BELITUNG',
        'JABO' => 'JABODETABEK',
        'JABAR' => 'JAWA BARAT',
        'JATENG' => 'JAWA TENGAH',
        'JATIM' => 'JAWA TIMUR',
        'SULSEL' => 'SULAWESI SELATAN',
    ];

    /**
     * Fallback penentuan Region MSI dari kolom R NOTE bila REGION & AREA sama-sama kosong/0.
     *
     * @var array<string, string>
     */
    protected const MSI_RNOTE_TO_REGION = [
        'T-JAMBI' => 'JAMBI',
        'T-PALEMBANG' => 'SUMATERA SELATAN',
        'T-PEKANBARU' => 'RIAU',
        'T-LAMPUNG' => 'LAMPUNG',
        'T-PADANG' => 'SUMATERA BARAT',
        'T-BENGKULU' => 'BENGKULU',
        'T-JABODETABEK' => 'JABODETABEK',
    ];

    /**
     * Replace (or update) Master Dealer with the stores in the file.
     *
     * @return array{
     *     brand: string,
     *     imported: int,
     *     per_area: array<string, int>,
     *     skipped: array<int, array{row: int, kode_bt: ?string, dealer_name: ?string, reason: string, values: array<int, mixed>}>,
     *     duplicates: array<string, int>,
     *     normalized_kode_bt: int,
     *     kept_original_kode_bt: array<int, string>,
     *     regions_created: array<int, string>,
     *     header: array<int, string>
     * }
     */
    public function import(string $path, bool $replaceExisting = true, ?string $brand = null): array
    {
        // Baris header dicek dulu, supaya file lain (mis. Draft Program puluhan MB) ditolak tanpa memuat seluruh isinya
        $targetBrand = Dealer::resolveBrandForCurrentCompany($brand);
        $isLegacy = ! Brand::usesMsiStyle($targetBrand);
        $targetSheet = null;

        if (! $isLegacy) {
            ['header' => $normalizedHeaderPreview, 'sheet' => $targetSheet] = $this->inspectFirstMatchingSheet($path);
        } else {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row === 1;
                }
            });
            $headerSpreadsheet = $reader->load($path);
            $headerRow = $headerSpreadsheet->getActiveSheet()->toArray(null, false, false, false)[0] ?? [];
            $headerSpreadsheet->disconnectWorksheets();
            unset($headerSpreadsheet, $reader);
            $normalizedHeaderPreview = array_map(fn ($cell): string => $this->normalizeHeader((string) $cell), $headerRow);
        }

        $useMsiFormat = ! $isLegacy && $this->isMsiHeader($normalizedHeaderPreview);
        $useMsiFormat ? $this->mapMsiColumns($normalizedHeaderPreview) : $this->mapColumns($normalizedHeaderPreview);

        $fullReader = IOFactory::createReaderForFile($path);
        $fullReader->setReadDataOnly(true);
        if (! $isLegacy) {
            $fullReader->setReadEmptyCells(false);
            if ($targetSheet !== null && ! ($fullReader instanceof Csv)) {
                // Muat hanya sheet Master Dealer agar sheet lain berukuran puluhan MB tidak menghabiskan memori worker
                $fullReader->setLoadSheetsOnly([$targetSheet]);
            }
        }
        if ($useMsiFormat && $fullReader instanceof Csv) {
            // Cegah kode seperti "321.141" / "320.010" berubah menjadi float IEEE-754 ("321.14100000000002") saat baca CSV MSI
            $fullReader->setValueBinder(new StringValueBinder);
        }
        $spreadsheet = $fullReader->load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet, $fullReader);
        gc_collect_cycles();
        $detectedHeader = $this->detectHeaderRow($rows, $isLegacy);
        $header = $detectedHeader['header'];
        $rows = array_slice($rows, $detectedHeader['index'] + 1, null, true);
        $columns = $useMsiFormat ? $this->mapMsiColumns($header) : $this->mapColumns($header);

        $dealers = [];
        $skipped = [];
        $seen = [];
        $duplicates = [];
        $normalized = 0;
        $keptOriginal = [];

        if ($useMsiFormat) {
            $hasBlankFirstCol = ($header[0] ?? '') === '';

            foreach ($rows as $index => $row) {
                if (count(array_filter($row, fn ($value): bool => trim((string) $value) !== '')) === 0) {
                    continue;
                }

                $values = [];
                foreach ($columns as $attribute => $columnIndex) {
                    $values[$attribute] = $this->cleanMsiValue($row[$columnIndex] ?? null);
                }

                $rowNumber = $index + 1;
                $kodeCust = $this->normalizeMsiKodeCust($values['kode_bt']);
                if ($kodeCust === null) {
                    $skipped[] = $this->skippedRow($rowNumber, $values, 'Kode Cust kosong', $row);

                    continue;
                }

                $kodeBt = Dealer::normalizeKodeBt($kodeCust);
                if ($kodeBt === null) {
                    $skipped[] = $this->skippedRow($rowNumber, $values, 'Kode Cust kosong', $row);

                    continue;
                }

                $idDcr = $values['id_realme'];
                if ($idDcr === null && $hasBlankFirstCol) {
                    $firstCol = $this->cleanMsiValue($row[0] ?? null);
                    if ($firstCol !== null && preg_match('/^ID[A-Z0-9]+$/i', $firstCol)) {
                        $idDcr = $firstCol;
                    }
                }

                $dealerName = $values['dealer_name'] ?? $values['gs_name'] ?? $values['alias'] ?? $kodeBt;
                $daerah = $values['daerah'] ?? $values['msi_area'];
                $region = $this->resolveMsiRegion($values['region'], $daerah, $values['reffnote']);
                $dealerStatus = $values['status'] !== null ? strtoupper($values['status']) : null;
                $statusUpper = (string) ($dealerStatus ?? '');

                if (isset($seen[$kodeBt])) {
                    $duplicates[$kodeBt] = ($duplicates[$kodeBt] ?? 1) + 1;
                }
                $seen[$kodeBt] = true;

                // Baris terakhir untuk Kode Cust yang sama yang dipakai
                $dealers[$kodeBt] = [
                    'area' => Area::default()->value,
                    'kode_bt' => $kodeBt,
                    'dealer_name' => $dealerName,
                    'alias' => $values['alias'],
                    'address' => $values['address'],
                    'id_realme' => $idDcr !== null ? strtoupper($idDcr) : null,
                    'gs_name' => $values['gs_name'],
                    'npwp' => $values['npwp'],
                    'npwp_name' => $values['npwp_name'],
                    'npwp_type' => $values['npwp_type'] !== null ? strtoupper($values['npwp_type']) : null,
                    'reffnote' => $values['reffnote'],
                    'telemarketing' => $values['telemarketing'],
                    'telemarketing_phone' => $values['telemarketing_phone'],
                    'rebate_phone' => $values['rebate_phone'],
                    'sales_person' => $values['sales_person'],
                    'asm' => $values['asm'],
                    'region' => $region,
                    'city' => $values['city'],
                    'daerah' => $daerah,
                    'dealer_status' => $dealerStatus,
                    'dealer_category' => $values['dealer_category'],
                    'promotor' => $values['promotor'],
                    'non_promotor' => $values['non_promotor'],
                    'is_active' => ! in_array($statusUpper, ['DISABLED', 'NONAKTIF', 'NON AKTIF', 'INACTIVE', 'TUTUP'], true),
                ];
            }
        } else {
            // Kode BT asli di file: "BTO…" tidak diubah jadi "BT0…" kalau kode itu sudah dipakai toko lain
            $rawCodes = array_flip(array_map(
                fn ($row) => strtoupper(trim((string) ($row[$columns['kode_bt']] ?? ''))),
                $rows
            ));

            foreach ($rows as $index => $row) {
                if (count(array_filter($row, fn ($value) => trim((string) $value) !== '')) === 0) {
                    continue;
                }

                $values = [];
                foreach ($columns as $attribute => $columnIndex) {
                    $value = trim(preg_replace('/\s+/', ' ', (string) ($row[$columnIndex] ?? '')));
                    $values[$attribute] = ($value === '' || $value === '-') ? null : $value;
                }

                $rowNumber = $index + 1;
                $kodeBt = Dealer::normalizeKodeBt($values['kode_bt']);
                if ($kodeBt === null) {
                    $skipped[] = $this->skippedRow($rowNumber, $values, 'ID Customer kosong', $row);

                    continue;
                }
                $rawKodeBt = strtoupper((string) $values['kode_bt']);
                if ($kodeBt !== $rawKodeBt && isset($rawCodes[$kodeBt])) {
                    $keptOriginal[] = "{$rawKodeBt} ({$values['dealer_name']}): {$kodeBt} sudah dipakai toko lain";
                    $kodeBt = $rawKodeBt;
                } elseif ($kodeBt !== $rawKodeBt) {
                    $normalized++;
                }

                $bigArea = $values['region'] !== null ? Region::currentName(strtoupper($values['region'])) : null;
                $area = self::BIG_AREA_TO_AREA[$bigArea] ?? self::REFFNOTE_TO_AREA[strtoupper((string) $values['reffnote'])] ?? null;
                if ($area === null) {
                    $skipped[] = $this->skippedRow($rowNumber, $values, 'Big Area & Reffnote kosong / tidak dikenal', $row);

                    continue;
                }

                if (isset($seen[$kodeBt])) {
                    $duplicates[$kodeBt] = ($duplicates[$kodeBt] ?? 1) + 1;
                }
                $seen[$kodeBt] = true;

                // Baris terakhir untuk kode BT yang sama yang dipakai
                $dealers[$kodeBt] = [
                    'area' => $area->value,
                    'kode_bt' => $kodeBt,
                    'dealer_name' => $values['dealer_name'] ?? $kodeBt,
                    'alias' => $values['alias'],
                    'address' => $values['address'],
                    'id_realme' => $values['id_realme'] !== null ? strtoupper($values['id_realme']) : null,
                    'gs_name' => $values['gs_name'],
                    'npwp' => $values['npwp'],
                    'npwp_name' => $values['npwp_name'],
                    'npwp_type' => $values['npwp_type'] !== null ? strtoupper($values['npwp_type']) : null,
                    'reffnote' => $values['reffnote'],
                    'telemarketing' => $values['telemarketing'],
                    'telemarketing_phone' => $values['telemarketing_phone'],
                    'sales_person' => $values['sales_person'],
                    'region' => isset(self::BIG_AREA_TO_AREA[$bigArea]) ? $bigArea : null,
                    'is_active' => strtoupper((string) $values['status_gs']) !== 'DISABLED',
                ];
            }
        }

        if (! $isLegacy) {
            $dealers = $this->fillImportedMsiTelemarketingByRegion($dealers);
        }

        $regionsCreated = [];

        DB::transaction(function () use ($dealers, $replaceExisting, $isLegacy, $targetBrand, &$regionsCreated): void {
            // Agreement & email toko tidak ada di file master: saat "Ganti semua", simpan dulu lalu pasang lagi ke kode BT pada brand yang sama
            $brandScope = static fn ($query) => $query->withoutGlobalScopes(['area', 'brand'])->where('brand', $targetBrand);

            $kept = collect();
            if ($replaceExisting) {
                $kept = $brandScope(Dealer::query())
                    ->where(fn ($q) => $q->whereNotNull('agreement_url')->orWhereNotNull('email'))
                    ->get(['kode_bt', 'agreement_url', 'agreement_updated_at', 'email']);
                $brandScope(Dealer::query())->delete();
            }

            $now = now();
            $companyId = app(CompanyContext::class)->id();
            foreach (array_chunk(array_values($dealers), 500) as $chunk) {
                Dealer::withoutGlobalScopes(['area', 'brand'])->upsert(
                    array_map(fn (array $dealer) => $dealer + ['company_id' => $companyId, 'brand' => $targetBrand, 'created_at' => $now, 'updated_at' => $now], $chunk),
                    ['company_id', 'brand', 'kode_bt'],
                    [...array_diff(array_keys($chunk[0]), ['kode_bt', 'brand']), 'updated_at']
                );
            }

            foreach ($kept as $dealer) {
                $brandScope(Dealer::query())->where('kode_bt', $dealer->kode_bt)->update([
                    'agreement_url' => $dealer->agreement_url,
                    'agreement_updated_at' => $dealer->agreement_updated_at,
                    'email' => $dealer->email,
                ]);
            }

            $useNationalRegionBucket = $isLegacy && Brand::usesMsiStyle($targetBrand);
            $regionBrand = $isLegacy ? '' : strtolower(trim((string) $targetBrand));
            foreach (collect($dealers)->filter(fn (array $dealer) => $dealer['region'] !== null)->map(fn (array $dealer) => [$useNationalRegionBucket ? Region::NATIONAL_AREA : $dealer['area'], $dealer['region']])->unique() as [$area, $region]) {
                $created = Region::withoutGlobalScopes(['area', 'brand'])->firstOrCreate(
                    ['brand' => $regionBrand, 'area' => $area, 'name' => $region],
                    ['is_active' => true]
                );
                if ($created->wasRecentlyCreated) {
                    $regionsCreated[] = $isLegacy ? Region::masterAreaLabel($area, true).': '.$region : $region;
                }
            }

            // Region yang sudah digabung khusus CV TOP (mis. BIG CPS → BIG KCPS)
            if ($isLegacy) {
                foreach (Region::RENAMED as $oldName => $newName) {
                    Dealer::withoutGlobalScopes(['area', 'brand'])->where('region', $oldName)->update(['region' => $newName]);
                }
                foreach (Region::withoutGlobalScopes(['area', 'brand'])->whereIn('name', array_keys(Region::RENAMED))->where('is_active', true)->get() as $oldRegion) {
                    $newRegion = Region::withoutGlobalScopes(['area', 'brand'])->updateOrCreate(['area' => $oldRegion->area, 'name' => Region::RENAMED[$oldRegion->name]], ['is_active' => true]);
                    if ($newRegion->wasRecentlyCreated) {
                        $regionsCreated[] = Region::masterAreaLabel($oldRegion->area, true).': '.$newRegion->name;
                    }
                    $oldRegion->update(['is_active' => false]);
                }
            } else {
                Dealer::fillMissingTelemarketingByRegion(brand: $targetBrand);
                $this->backfillMsiDataProgramReffnotes($companyId, $targetBrand, $dealers);
            }
        });

        return [
            'brand' => $targetBrand,
            'imported' => count($dealers),
            'per_area' => collect($dealers)->countBy('area')->all(),
            'skipped' => $skipped,
            'duplicates' => $duplicates,
            'normalized_kode_bt' => $normalized,
            'kept_original_kode_bt' => $keptOriginal,
            'regions_created' => $regionsCreated,
            'header' => $header,
        ];
    }

    /**
     * Where the rows skipped by the last import are saved (see writeSkippedRows).
     */
    public function skippedRowsPath(): string
    {
        return storage_path('app/dealer-import/'.app(CompanyContext::class)->id().'-dealer-belum-diimport.xlsx');
    }

    /**
     * Save skipped rows (with the reason) to an Excel file so they can be completed and re-imported.
     *
     * @param  array<int, array{row: int, reason: string, values: array<int, mixed>}>  $skipped
     * @param  array<int, string>  $header
     */
    public function writeSkippedRows(array $skipped, array $header, string $path): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Belum Diimport');
        $sheet->fromArray([['Baris Excel', 'Alasan', ...$header]]);

        foreach ($skipped as $index => $item) {
            $sheet->fromArray([[$item['row'], $item['reason'], ...$item['values']]], null, 'A'.($index + 2), true);
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        (new Xlsx($spreadsheet))->save($path);
    }

    /**
     * Inspect sheets one by one (row 1 only) for MSI workbooks so huge secondary sheets are never loaded into memory.
     *
     * @return array{header: array<int, string>, sheet: ?string}
     */
    protected function inspectFirstMatchingSheet(string $path): array
    {
        $headerPreviewFilter = new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= 15;
            }
        };

        $probe = IOFactory::createReaderForFile($path);
        if ($probe instanceof Csv || ! method_exists($probe, 'listWorksheetNames')) {
            $probe->setReadDataOnly(true);
            $probe->setReadEmptyCells(false);
            $probe->setReadFilter($headerPreviewFilter);
            $spreadsheet = $probe->load($path);
            $previewRows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet, $probe);

            $detected = $this->detectHeaderRow($previewRows);

            return [
                'header' => $detected['header'],
                'sheet' => null,
            ];
        }

        $sheetNames = $probe->listWorksheetNames($path);
        unset($probe);

        $fallback = ['header' => [], 'sheet' => $sheetNames[0] ?? null];

        foreach ($sheetNames as $index => $sheetName) {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $reader->setLoadSheetsOnly([$sheetName]);
            $reader->setReadFilter($headerPreviewFilter);

            $spreadsheet = $reader->load($path);
            $previewRows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet, $reader);

            $detected = $this->detectHeaderRow($previewRows);
            if ($index === 0) {
                $fallback = ['header' => $detected['header'], 'sheet' => $sheetName];
            }

            if ($detected['matched']) {
                return ['header' => $detected['header'], 'sheet' => $sheetName];
            }
        }

        return $fallback;
    }

    /**
     * Locate the header row within the first 15 rows (supporting title banners above row 6 in MSI Master Customer files).
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @return array{index: int, header: array<int, string>, matched: bool}
     */
    protected function detectHeaderRow(array $rows, bool $isLegacy = false): array
    {
        $fallback = null;

        foreach (array_slice($rows, 0, 15, true) as $rowIndex => $candidateRow) {
            $normalized = array_map(fn ($cell): string => $this->normalizeHeader((string) $cell), $candidateRow);
            $hasContent = count(array_filter($normalized, fn (string $cell): bool => $cell !== '')) > 0;
            if (! $hasContent) {
                continue;
            }

            if ($fallback === null) {
                $fallback = ['index' => (int) $rowIndex, 'header' => $normalized, 'matched' => false];
            }

            $upper = array_map(static fn (string $name): string => strtoupper($name), $normalized);
            $matches = $isLegacy
                ? in_array('ID CUSTOMER', $upper, true)
                : ($this->isMsiHeader($normalized) || in_array('ID CUSTOMER', $upper, true));

            if ($matches) {
                return ['index' => (int) $rowIndex, 'header' => $normalized, 'matched' => true];
            }
        }

        return $fallback ?? ['index' => 0, 'header' => [], 'matched' => false];
    }

    /**
     * Populate empty R-NOTE (`noted`) cells on MSI Data Program rows from newly imported Master Dealer `reffnote` values.
     *
     * @param  array<string, array<string, mixed>>  $dealers
     */
    protected function backfillMsiDataProgramReffnotes(int $companyId, string $brand, array $dealers): void
    {
        $byKodeBt = [];
        $byIdRealme = [];
        foreach ($dealers as $kodeBt => $dealer) {
            $reffnote = trim((string) ($dealer['reffnote'] ?? ''));
            if (DataProgram::isBlankReference($reffnote)) {
                continue;
            }

            $byKodeBt[(string) $kodeBt] = $reffnote;
            $idRealme = strtoupper(trim((string) ($dealer['id_realme'] ?? '')));
            if ($idRealme !== '') {
                $byIdRealme[$idRealme] = $reffnote;
            }
        }

        if ($byKodeBt === [] && $byIdRealme === []) {
            return;
        }

        $now = now();

        DataProgram::withoutGlobalScopes(['area', 'brand', 'company'])
            ->where('company_id', $companyId)
            ->where('brand', $brand)
            ->where(function ($query): void {
                $query->whereNull('noted')
                    ->orWhere('noted', '')
                    ->orWhere('noted', '-');
            })
            ->get(['id', 'kode_bt', 'id_gs', 'noted'])
            ->each(function (DataProgram $dp) use ($byKodeBt, $byIdRealme, $now): void {
                $kodeBt = Dealer::normalizeKodeBt($dp->kode_bt);
                $idGs = strtoupper(trim((string) $dp->id_gs));
                $reffnote = ($kodeBt !== null ? ($byKodeBt[$kodeBt] ?? null) : null)
                    ?? ($idGs !== '' ? ($byIdRealme[$idGs] ?? null) : null);

                if (filled($reffnote)) {
                    DB::table('data_programs')
                        ->where('id', $dp->id)
                        ->update([
                            'noted' => $reffnote,
                            'updated_at' => $now,
                        ]);
                }
            });
    }

    protected function normalizeHeader(string $cell): string
    {
        $withoutBom = preg_replace('/^\xEF\xBB\xBF/', '', $cell);

        return trim((string) preg_replace('/\s+/u', ' ', (string) $withoutBom));
    }

    /**
     * Detect whether a header row follows the PT MEDIA SELULAR INDONESIA (MSI) Master Dealer format.
     *
     * @param  array<int, string>  $header
     */
    protected function isMsiHeader(array $header): bool
    {
        $upper = array_map(static fn (string $name): string => strtoupper($name), $header);

        return in_array('KODE CUST', $upper, true) && ! in_array('ID CUSTOMER', $upper, true);
    }

    /**
     * Map MSI Master Dealer headers to dealer attributes.
     *
     * @param  array<int, string>  $header
     * @return array<string, int>
     */
    protected function mapMsiColumns(array $header): array
    {
        $columns = [];
        foreach ($header as $index => $name) {
            $attribute = self::MSI_COLUMNS[strtoupper($name)] ?? null;
            if ($attribute === null) {
                continue;
            }

            if (! isset($columns[$attribute])) {
                $columns[$attribute] = $index;
            } elseif ($attribute === 'dealer_name' && ! isset($columns['gs_name'])) {
                // Sheet MASTER CUSTOMER MSI kadang memakai header "DEALER NAME" dua kali (nama toko utama & nama DCR di bawah CODE PRINCIPAL)
                $columns['gs_name'] = $index;
            }
        }

        if (! isset($columns['kode_bt'])) {
            throw new Exception('Kolom "KODE CUST" tidak ditemukan di baris header file.');
        }

        return $columns + array_fill_keys(array_diff(array_values(self::MSI_COLUMNS), array_keys($columns)), PHP_INT_MAX);
    }

    /**
     * Clean a cell value from MSI CSV/Excel files, turning placeholder values ("0", "-", "NaN", "`") into null.
     */
    protected function cleanMsiValue(mixed $raw): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) ($raw ?? '')));
        if ($value === '' || $value === '-' || $value === '0' || $value === '`') {
            return null;
        }

        if (in_array(strtoupper($value), ['NAN', 'N/A', 'NULL'], true)) {
            return null;
        }

        return $value;
    }

    /**
     * Preserve MSI KODE CUST values ("007.002", "321.141", "320.010") even if Excel stored them as floats.
     */
    protected function normalizeMsiKodeCust(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (preg_match('/^\d+\.\d{5,}$/', $raw)) {
            return sprintf('%.3f', round((float) $raw, 3));
        }

        return $raw;
    }

    /**
     * Resolve a consistent MSI Region name from REGION, falling back to AREA and R NOTE when REGION is empty/0.
     */
    protected function resolveMsiRegion(?string $region, ?string $msiArea, ?string $reffnote): ?string
    {
        if ($region !== null) {
            $upper = strtoupper($region);

            return self::MSI_REGION_ALIASES[$upper] ?? $upper;
        }

        if ($msiArea !== null) {
            $upper = strtoupper($msiArea);

            return self::MSI_REGION_ALIASES[$upper] ?? $upper;
        }

        if ($reffnote !== null) {
            $upper = strtoupper($reffnote);
            if (isset(self::MSI_RNOTE_TO_REGION[$upper])) {
                return self::MSI_RNOTE_TO_REGION[$upper];
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $header
     * @return array<string, int>
     */
    protected function mapColumns(array $header): array
    {
        $columns = [];
        foreach ($header as $index => $name) {
            $attribute = self::COLUMNS[strtoupper($name)] ?? null;
            // "Nama Customer" muncul dua kali di file; yang pertama dipakai
            if ($attribute !== null && ! isset($columns[$attribute])) {
                $columns[$attribute] = $index;
            }
        }

        foreach (['kode_bt', 'dealer_name'] as $required) {
            if (! isset($columns[$required])) {
                throw new Exception('Kolom "'.array_search($required, self::COLUMNS, true).'" tidak ditemukan di baris header file.');
            }
        }

        return $columns + array_fill_keys(array_diff(array_values(self::COLUMNS), array_keys($columns)), PHP_INT_MAX);
    }

    /**
     * Lengkapi telemarketing yang kosong di file import MSI dari baris lain atau Master Dealer pada region yang sama.
     *
     * @param  array<string, array<string, mixed>>  $dealers
     * @return array<string, array<string, mixed>>
     */
    protected function fillImportedMsiTelemarketingByRegion(array $dealers): array
    {
        $batchByRegion = [];
        foreach ($dealers as $dealer) {
            $region = trim((string) ($dealer['region'] ?? ''));
            $tele = trim((string) ($dealer['telemarketing'] ?? ''));
            if ($region === '' || $tele === '' || $tele === '-') {
                continue;
            }
            $batchByRegion[$region]['counts'][$tele] = ($batchByRegion[$region]['counts'][$tele] ?? 0) + 1;
            $phone = trim((string) ($dealer['telemarketing_phone'] ?? ''));
            if ($phone !== '' && $phone !== '-' && empty($batchByRegion[$region]['phones'][$tele])) {
                $batchByRegion[$region]['phones'][$tele] = $phone;
            }
        }

        $resolvedPerRegion = [];
        foreach ($dealers as $kodeBt => $dealer) {
            $region = trim((string) ($dealer['region'] ?? ''));
            $tele = trim((string) ($dealer['telemarketing'] ?? ''));
            if ($region === '' || ($tele !== '' && $tele !== '-')) {
                continue;
            }

            if (! array_key_exists($region, $resolvedPerRegion)) {
                if (! empty($batchByRegion[$region]['counts'])) {
                    arsort($batchByRegion[$region]['counts']);
                    $topName = (string) array_key_first($batchByRegion[$region]['counts']);
                    $resolvedPerRegion[$region] = [
                        'telemarketing' => $topName,
                        'telemarketing_phone' => $batchByRegion[$region]['phones'][$topName] ?? null,
                    ];
                } else {
                    $resolvedPerRegion[$region] = Dealer::defaultTelemarketingForRegion($region);
                }
            }

            $match = $resolvedPerRegion[$region];
            if ($match !== null) {
                $dealers[$kodeBt]['telemarketing'] = $match['telemarketing'];
                if (empty($dealers[$kodeBt]['telemarketing_phone']) && ! empty($match['telemarketing_phone'])) {
                    $dealers[$kodeBt]['telemarketing_phone'] = $match['telemarketing_phone'];
                }
            }
        }

        return $dealers;
    }

    /**
     * @param  array<string, ?string>  $values
     * @param  array<int, mixed>  $row
     * @return array{row: int, kode_bt: ?string, dealer_name: ?string, reason: string, values: array<int, mixed>}
     */
    protected function skippedRow(int $rowNumber, array $values, string $reason, array $row): array
    {
        return [
            'row' => $rowNumber,
            'kode_bt' => $values['kode_bt'],
            'dealer_name' => $values['dealer_name'],
            'reason' => $reason,
            'values' => $row,
        ];
    }
}

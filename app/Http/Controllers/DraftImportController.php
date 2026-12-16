<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\DraftImportService;
use App\Services\SpreadsheetExport;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DraftImportController extends Controller
{
    protected DraftImportService $importService;

    public function __construct(DraftImportService $importService)
    {
        $this->importService = $importService;
    }

    public function import(Request $request): JsonResponse
    {
        // Check for raw PHP upload errors before Laravel validation
        if (isset($_FILES['file']) && $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $errCode = $_FILES['file']['error'];
            $phpUploadErrors = [
                UPLOAD_ERR_INI_SIZE => 'Ukuran file melebihi batas upload PHP ('.ini_get('upload_max_filesize').').',
                UPLOAD_ERR_FORM_SIZE => 'Ukuran file melebihi batas form HTML.',
                UPLOAD_ERR_PARTIAL => 'File hanya terunggah sebagian. Silakan coba lagi.',
                UPLOAD_ERR_NO_FILE => 'Tidak ada file yang diunggah.',
                UPLOAD_ERR_NO_TMP_DIR => 'Direktori temporary PHP tidak ditemukan. Silakan restart php artisan serve.',
                UPLOAD_ERR_CANT_WRITE => 'Gagal menulis file ke disk temporary PHP. Silakan restart php artisan serve.',
                UPLOAD_ERR_EXTENSION => 'Upload file dihentikan oleh ekstensi PHP.',
            ];

            return response()->json([
                'success' => false,
                'message' => $phpUploadErrors[$errCode] ?? 'Gagal mengunggah file (Kode error PHP: '.$errCode.').',
            ], 422);
        }

        if (! $request->hasFile('file')) {
            return response()->json([
                'success' => false,
                'message' => 'File tidak ditemukan atau belum dipilih.',
            ], 422);
        }

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls', 'csv'])) {
            return response()->json([
                'success' => false,
                'message' => 'Format file .'.$ext.' tidak didukung. File harus berformat .xlsx, .xls, atau .csv.',
            ], 422);
        }

        try {
            $fallbackType = ! app(CompanyContext::class)->isLegacy() ? 'REGULAR' : 'NPS FL';
            $defaultType = $request->input('invoice_type') ?: $fallbackType;
            // preview=1: cek isi file tanpa menyimpan, untuk ditampilkan sebelum import
            $preview = $request->boolean('preview');
            $result = $this->importService->import($file, $defaultType, previewOnly: $preview);

            return response()->json([
                'success' => true,
                'message' => $preview ? 'Preview import siap.' : 'Proses import selesai.',
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memproses import: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Download Draft Excel upload template matching the active company's layout (MSI vs CV TOP).
     */
    public function template(SpreadsheetExport $export): StreamedResponse
    {
        if (! app(CompanyContext::class)->isLegacy()) {
            return $this->downloadMsiTemplate();
        }

        $headers = [
            'No.', 'Region', 'RSM', 'Dealer Code', 'Kode BT', 'Nama Cust by CSA',
            'Dealer Name', 'Realqty', 'NPWP', 'Nama NPWP', 'Jenis NPWP', 'Jenis Pph',
            'Support Amount', 'Dpp', 'Dpp Lain', 'Ppn', 'Pph', 'Netpay',
            'KODE ITEM', 'NAMA ITEM', 'Alamat', 'Nama Program', 'Periode Program',
            'No CN', 'Tanggal Inv', 'REFNOTE', 'DSA/NPS FL',
        ];

        $sampleRow = [
            1, 'JABO', 'RSM01', 'DLR001', 'BT001', 'PT TOP TELEMARKETING',
            'TOKO CONTOH', 1, '01.234.567.8-901.000', 'TOKO CONTOH', 'BADAN', 'BADAN',
            1000000, 900901, 825826, 99099, 18018, 981982,
            '38000016', 'MARKETING SERVICE FEE', 'Jl. Contoh No. 1', 'PROGRAM CONTOH', 'Januari 2026',
            'CN0001', now()->format('Y-m-d'), 'REALME - DP BANDUNG', 'NPS FL',
        ];

        return $export->download(
            'template_import_draft_cv_top.xlsx',
            'Draft CV TOP',
            $headers,
            [$sampleRow]
        );
    }

    /**
     * Build MSI's INV TECNO Draft Excel template while preserving leading-zero text cells and DPP formula.
     */
    protected function downloadMsiTemplate(): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Lembar1');

        $sheet->setCellValue('B1', 'INV TECNO');
        $sheet->setCellValue('B2', 'TRANSACTION');
        $sheet->setCellValue('H3', '(/1,11');
        $sheet->getStyle('B1:B2')->getFont()->setBold(true);

        $headers = [
            'No.', 'Shop Code', 'Shop Name', 'Sales', 'ASM', 'UFP', 'Region Code',
            'DPP', 'Remark', 'Remark I', 'Remark II', 'No. CN', 'No. ref', 'TANGGAL INVOICE', 'ALAMAT',
        ];
        $sheet->fromArray([$headers], null, 'A4');

        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $headerStyle = $sheet->getStyle("A4:{$lastColumn}4");
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF3F4F6');
        $headerStyle->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(24);

        $sample = [
            1,
            '004.046',
            'BSC PONSEL',
            'ANGGA FRANSISKA',
            'JOHAN ARIF',
            120000,
            'BENGKULU',
            '=F5/1.11',
            'Marketing Service Fee September 2026 Key Model Sell Through Program BSC PONSEL',
            'September 2026 Key Model Sell Through Program',
            'NON PKP',
            '2611000272',
            '2611000290',
            now()->format('Y-m-d'),
            'JL YOSS SUDARSO LUBUK LINGGAU',
        ];

        foreach ($sample as $index => $value) {
            $cell = $sheet->getCell([$index + 1, 5]);
            if ($index === 5) {
                $cell->setValue($value);
            } elseif ($index === 7) {
                $cell->setValue($value);
            } elseif ($index === 0) {
                $cell->setValue($value);
            } else {
                $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            }
        }

        foreach (range(1, count($headers)) as $column) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setAutoSize(true);
        }
        $sheet->freezePane('A5');

        $writer = new Xlsx($spreadsheet);

        return new StreamedResponse(fn () => $writer->save('php://output'), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="template_import_draft_msi.xlsx"',
            'Cache-Control' => 'max-age=0',
        ]);
    }
}

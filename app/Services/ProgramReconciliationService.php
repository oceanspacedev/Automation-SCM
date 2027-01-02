<?php

namespace App\Services;

use App\Area;
use App\Models\Brand;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\ProgramApprovalLog;
use App\Models\ProgramReconciliationLog;
use App\Models\ProgramSubmission;
use App\Models\Region;
use App\Models\TeamContact;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProgramReconciliationService
{
    /**
     * Tolerance for financial difference in Rupiah (due to tax rounding / minor differences).
     */
    public const FINANCIAL_TOLERANCE = 10.0;

    /**
     * Normalize dealer name for comparison.
     * Strips corporate prefixes/suffixes (PT, CV, UD, TOKO, STORE, etc.) and punctuation.
     */
    public function normalizeDealerName(?string $name): string
    {
        if (empty($name)) {
            return '';
        }

        $clean = strtoupper(trim($name));

        // Remove common legal prefixes/suffixes
        $clean = preg_replace('/\b(PT|CV|UD|PD|TB|TOKO|SHOP|STORE|CELL|CELLULAR|SELULER|KOMUNIKA|PHONE)\b\.?/i', ' ', $clean);

        // Remove punctuation and special characters
        $clean = preg_replace('/[^A-Z0-9\s]/', ' ', $clean);

        // Collapse multiple spaces
        $clean = trim(preg_replace('/\s+/', ' ', $clean));

        return $clean;
    }

    /**
     * Normalize program name for comparison.
     */
    public function normalizeProgramName(?string $name): string
    {
        if (empty($name)) {
            return '';
        }

        $clean = strtoupper(trim($name));
        $clean = preg_replace('/[^A-Z0-9\s]/', ' ', $clean);
        $clean = trim(preg_replace('/\s+/', ' ', $clean));

        return $clean;
    }

    /**
     * Map of Indonesian and English month names/abbreviations to month numbers (1..12).
     */
    public const MONTH_MAP = [
        'JANUARI' => 1, 'JANUAR' => 1, 'JANUARY' => 1, 'JAN' => 1,
        'FEBRUARI' => 2, 'FEBRUAR' => 2, 'FEBRUARY' => 2, 'FEB' => 2,
        'MARET' => 3, 'MARCH' => 3, 'MAR' => 3,
        'APRIL' => 4, 'APR' => 4,
        'MEI' => 5, 'MAY' => 5,
        'JUNI' => 6, 'JUNE' => 6, 'JUN' => 6,
        'JULI' => 7, 'JULY' => 7, 'JUL' => 7,
        'AGUSTUS' => 8, 'AUGUSTUS' => 8, 'AUGUST' => 8, 'AGU' => 8, 'AGT' => 8, 'AUG' => 8,
        'SEPTEMBER' => 9, 'SEPT' => 9, 'SEP' => 9,
        'OKTOBER' => 10, 'OCTOBER' => 10, 'OKT' => 10, 'OCT' => 10,
        'NOVEMBER' => 11, 'NOV' => 11,
        'DESEMBER' => 12, 'DECEMBER' => 12, 'DES' => 12, 'DEC' => 12,
    ];

    /**
     * Extract month numbers (1..12) present in a string.
     *
     * @return list<int>
     */
    public function extractMonths(?string $str): array
    {
        if (empty($str)) {
            return [];
        }

        $clean = strtoupper(trim((string) $str));
        $months = [];

        if (preg_match_all('/\b20[2-3][0-9][\-_\/.](0[1-9]|1[0-2])\b/', $clean, $m)) {
            foreach ($m[1] as $mon) {
                $months[] = (int) $mon;
            }
        }

        if (preg_match_all('/\b(0[1-9]|1[0-2])[\-_\/.](20[2-3][0-9])\b/', $clean, $m)) {
            foreach ($m[1] as $mon) {
                $months[] = (int) $mon;
            }
        }

        $cleanTokens = preg_replace('/[^A-Z0-9\s]/', ' ', $clean);
        $tokens = array_filter(explode(' ', $cleanTokens), fn ($t) => strlen($t) >= 3);

        foreach ($tokens as $token) {
            if (isset(self::MONTH_MAP[$token])) {
                $months[] = self::MONTH_MAP[$token];
            }
        }

        return array_values(array_unique($months));
    }

    /**
     * Extract quarter numbers (1..4) present in a string (e.g. Q1, Q2, KWARTAL 1).
     *
     * @return list<int>
     */
    public function extractQuarters(?string $str): array
    {
        if (empty($str)) {
            return [];
        }

        $clean = strtoupper(trim((string) $str));
        $quarters = [];

        if (preg_match_all('/\bQ([1-4])\b/', $clean, $m)) {
            foreach ($m[1] as $q) {
                $quarters[] = (int) $q;
            }
        }

        if (preg_match_all('/\b(?:KWARTAL|QUARTER)\s*([1-4])\b/', $clean, $m)) {
            foreach ($m[1] as $q) {
                $quarters[] = (int) $q;
            }
        }

        return array_values(array_unique($quarters));
    }

    /**
     * Extract 4-digit years (e.g. 2024, 2025, 2026) present in a string.
     *
     * @return list<int>
     */
    public function extractYears(?string $str): array
    {
        if (empty($str)) {
            return [];
        }

        preg_match_all('/\b(20[2-3][0-9])\b/', (string) $str, $matches);
        if (empty($matches[1])) {
            return [];
        }

        $years = array_map('intval', $matches[1]);

        return array_values(array_unique($years));
    }

    /**
     * Extract core program identifier tokens, removing generic structural words,
     * detected month names, and year numbers.
     *
     * @return list<string>
     */
    public function extractCoreProgramTokens(?string $str): array
    {
        if (empty($str)) {
            return [];
        }

        $clean = strtoupper(trim((string) $str));
        $clean = preg_replace('/[^A-Z0-9\s]/', ' ', $clean);
        $tokens = array_filter(explode(' ', $clean), fn ($t) => strlen($t) >= 1);

        $fillerWords = [
            'PROGRAM', 'PERIODE', 'PERIOD', 'BULAN', 'MONTH', 'TAHUN', 'YEAR', 'DATE', 'TANGGAL',
        ];

        $core = [];
        foreach ($tokens as $t) {
            if (in_array($t, $fillerWords, true)) {
                continue;
            }
            if (isset(self::MONTH_MAP[$t])) {
                continue;
            }
            if (preg_match('/^20[2-3][0-9]$/', $t)) {
                continue;
            }
            if (preg_match('/^Q[1-4]$/', $t)) {
                continue;
            }
            if (is_numeric($t) && strlen($t) <= 2) {
                continue;
            }
            $core[] = $t;
        }

        return array_values($core);
    }

    /**
     * Check if a Form Program submission's program matches a DataProgram's program.
     * Strictly verifies:
     * 1. Exact normalized match.
     * 2. Months / Periods: If both have month(s) specified, they MUST overlap (e.g. JUNI vs AGUSTUS will strictly return false).
     * 3. Quarters: If both have quarter(s) specified, they MUST overlap (e.g. Q2 vs Q3 will strictly return false).
     * 4. Years: If both have year(s) specified, they MUST overlap (e.g. 2025 vs 2026 will strictly return false).
     * 5. Core Program Tokens: Core program identifier (e.g. DSA, CASHBACK, 351, PRICE PROTECTION) MUST match.
     */
    public function isProgramMatch(
        ?string $subProg,
        ?string $dpProgName,
        ?string $dpPeriode = null,
        ?string $dpProgram = null
    ): bool {
        $normSub = $this->normalizeProgramName($subProg);
        $normDpName = $this->normalizeProgramName($dpProgName);
        $normDpProg = $this->normalizeProgramName($dpProgram);

        // If submission has no program name, we cannot verify match
        if (empty($normSub)) {
            return false;
        }

        // If DataProgram has neither program_name nor program, we cannot verify match
        if (empty($normDpName) && empty($normDpProg)) {
            return false;
        }

        // 1. Direct exact match with program_name or program
        if ($normSub === $normDpName || (! empty($normDpProg) && $normSub === $normDpProg)) {
            return true;
        }

        // 2. Strict Month Check
        $subMonths = $this->extractMonths($normSub);
        $dpMonths = array_values(array_unique([
            ...$this->extractMonths($dpProgName),
            ...$this->extractMonths($dpPeriode),
            ...$this->extractMonths($dpProgram),
        ]));

        if (! empty($subMonths) && ! empty($dpMonths)) {
            $sharedMonths = array_intersect($subMonths, $dpMonths);
            if (empty($sharedMonths)) {
                // Different months (e.g. JUNI vs AGUSTUS) - strictly NOT a match!
                return false;
            }
        }

        // 3. Strict Quarter Check
        $subQuarters = $this->extractQuarters($normSub);
        $dpQuarters = array_values(array_unique([
            ...$this->extractQuarters($dpProgName),
            ...$this->extractQuarters($dpPeriode),
            ...$this->extractQuarters($dpProgram),
        ]));

        if (! empty($subQuarters) && ! empty($dpQuarters)) {
            $sharedQuarters = array_intersect($subQuarters, $dpQuarters);
            if (empty($sharedQuarters)) {
                return false;
            }
        }

        // 4. Strict Year Check
        $subYears = $this->extractYears($normSub);
        $dpYears = array_values(array_unique([
            ...$this->extractYears($dpProgName),
            ...$this->extractYears($dpPeriode),
            ...$this->extractYears($dpProgram),
        ]));

        if (! empty($subYears) && ! empty($dpYears)) {
            $sharedYears = array_intersect($subYears, $dpYears);
            if (empty($sharedYears)) {
                return false;
            }
        }

        // 5. Core Program Tokens Check
        $subCore = $this->extractCoreProgramTokens($normSub);
        $dpNameCore = $this->extractCoreProgramTokens($dpProgName);
        $dpProgCore = $this->extractCoreProgramTokens($dpProgram);

        // If neither side has core tokens (e.g. only years/months), require month/year match
        if (empty($subCore) && empty($dpNameCore) && empty($dpProgCore)) {
            return ! empty($subMonths) || ! empty($subYears);
        }

        $matchesCore = function (array $tokensA, array $tokensB): bool {
            if (empty($tokensA) || empty($tokensB)) {
                return false;
            }
            if ($tokensA === $tokensB) {
                return true;
            }
            $strA = implode(' ', $tokensA);
            $strB = implode(' ', $tokensB);
            if ($strA === $strB || str_contains($strA, $strB) || str_contains($strB, $strA)) {
                return true;
            }
            $overlap = array_intersect($tokensA, $tokensB);
            $minCount = min(count($tokensA), count($tokensB));

            return count($overlap) >= 1 && (count($overlap) / $minCount >= 0.5);
        };

        if ($matchesCore($subCore, $dpNameCore)) {
            return true;
        }

        if (! empty($dpProgCore) && $matchesCore($subCore, $dpProgCore)) {
            return true;
        }

        return false;
    }

    /**
     * Check if a URL is a valid Google Drive or HTTP link.
     */
    public function isValidUrl(?string $url): bool
    {
        if (empty($url)) {
            return false;
        }

        $trimmed = trim($url);

        return str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://');
    }

    /**
     * Normalize region string for comparison (e.g. "BIG TASIK 2" -> "TASIK"). A merged region compares as its new
     * name, so "BIG KARAWANG", "BIG CPS" and "BIG CISUKA" all match "BIG KCPS" (see Region::RENAMED).
     */
    public function normalizeRegion(?string $region): string
    {
        $norm = $this->stripRegionWords($region);

        foreach (Region::RENAMED as $oldName => $newName) {
            if ($norm !== '' && $norm === $this->stripRegionWords($oldName)) {
                return $this->stripRegionWords($newName);
            }
        }

        return $norm;
    }

    /**
     * A region name without "BIG", "AREA", "REGION", digits and separators (e.g. "BIG KARAWANG 2" -> "KARAWANG").
     */
    private function stripRegionWords(?string $region): string
    {
        if (empty($region)) {
            return '';
        }

        $norm = strtoupper(trim((string) $region));
        $norm = str_replace(['BIG', 'AREA', 'BIGREG', 'REGION'], '', $norm);
        $norm = preg_replace('/[0-9_\-\.\/\\\\]+/', '', $norm);

        return trim(preg_replace('/\s+/', ' ', $norm));
    }

    /**
     * Check if submission region matches DataProgram region.
     * If region is strictly different, returns false.
     */
    public function isRegionMatch(?string $subRegion, ?string $dpRegion, ?string $dpBigRegion = null): bool
    {
        $normSub = $this->normalizeRegion($subRegion);
        if (empty($normSub)) {
            return true;
        }

        $normDp = $this->normalizeRegion($dpRegion);
        $normBig = $this->normalizeRegion($dpBigRegion);

        if (empty($normDp) && empty($normBig)) {
            return true;
        }

        if (! empty($normDp) && (str_contains($normDp, $normSub) || str_contains($normSub, $normDp))) {
            return true;
        }

        if (! empty($normBig) && (str_contains($normBig, $normSub) || str_contains($normSub, $normBig))) {
            return true;
        }

        return false;
    }

    /**
     * Check if ID Real (Form Program) matches Kode BT (Data Program).
     * Returns true if match, false if both exist but differ, or null if either is missing.
     */
    public function isBtMatch(?string $idReal, ?string $kodeBt, ?string $idGs = null): ?bool
    {
        // "BTO…" (huruf O) dan "BT0…" (angka nol) dianggap kode BT yang sama
        $clean = fn (?string $code) => (string) Dealer::normalizeKodeBt(preg_replace('/[^A-Za-z0-9]/', '', (string) $code));

        // ID REALME di Form Program bisa berisi kode BT atau ID Realme (ID GS) toko
        $cleanReal = $clean($idReal);
        $dataProgramCodes = array_filter([$clean($kodeBt), $clean($idGs)], fn (string $code) => $code !== '' && $code !== '-');

        if ($cleanReal === '' || $cleanReal === '-' || $dataProgramCodes === []) {
            return null;
        }

        if (in_array($cleanReal, $dataProgramCodes, true)) {
            return true;
        }

        // Beberapa data master memakai akhiran tipe program seperti BT05864DSA / DLBA7221DSA,
        // sementara di Form Program kadang tertulis kode dasarnya (BT05864 / DLBA7221) atau sebaliknya.
        $stripSuffix = fn (string $code): string => (string) preg_replace('/(DSA|NPSFL|NPS)$/', '', $code);
        $baseReal = $stripSuffix($cleanReal);
        if (strlen($baseReal) >= 5) {
            foreach ($dataProgramCodes as $dpCode) {
                if ($stripSuffix($dpCode) === $baseReal) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a document link is one of another Form Program submission's documents (CN, Agreement or Faktur Pajak),
     * e.g. left on a Data Program row by an earlier match with the same store's other program.
     */
    private function isDocumentOfAnotherSubmission(string $url, ProgramSubmission $submission): bool
    {
        return ProgramSubmission::withoutGlobalScopes(['area', 'brand'])
            ->whereKeyNot($submission->getKey())
            ->where(fn ($query) => $query->where('credit_note_url', $url)->orWhere('agreement_url', $url)->orWhere('tax_invoice_url', $url))
            ->exists();
    }

    /**
     * Whether a Data Program row belongs to the same store as the given form codes or dealer name.
     *
     * @param  list<?string>  $storeCodes
     */
    private function matchesStore(DataProgram $dataProgram, array $storeCodes, ?string $dealerName): bool
    {
        $codeMatches = array_map(fn (?string $code) => $this->isBtMatch($code, $dataProgram->kode_bt, $dataProgram->id_gs), $storeCodes);
        if (in_array(false, $codeMatches, true) && ! in_array(true, $codeMatches, true)) {
            return false;
        }
        if (! in_array(true, $codeMatches, true)) {
            $dealerNorm = $this->normalizeDealerName($dealerName);
            $rowDealer = $this->normalizeDealerName($dataProgram->dealer_name);
            if ($dealerNorm === '' || $rowDealer === '' || (! str_contains($rowDealer, $dealerNorm) && ! str_contains($dealerNorm, $rowDealer))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find Data Program rows in the scope that belong to the given store and (optionally) program.
     *
     * @param  list<?string>  $storeCodes
     * @return Collection<int, DataProgram>
     */
    public function findCandidateDataPrograms(
        Area $area,
        string $brand,
        array $storeCodes,
        ?string $dealerName,
        ?string $programName = null,
    ): Collection {
        $cleanedCodes = [];
        foreach ($storeCodes as $code) {
            $trimmed = trim((string) $code);
            if ($trimmed === '' || $trimmed === '-') {
                continue;
            }
            $cleanedCodes[] = $trimmed;
            $normalized = Dealer::normalizeKodeBt($trimmed);
            if ($normalized && $normalized !== $trimmed) {
                $cleanedCodes[] = $normalized;
            }
        }
        $cleanedCodes = array_values(array_unique($cleanedCodes));

        $dealerNorm = $this->normalizeDealerName($dealerName);
        $tokens = array_values(array_filter(explode(' ', $dealerNorm), fn ($t) => strlen($t) >= 3));

        if ($cleanedCodes === [] && trim((string) $dealerName) === '' && $tokens === []) {
            return collect();
        }

        return DataProgram::query()
            ->where('area', $area->value)
            ->where('brand', $brand)
            ->where(function ($q) use ($cleanedCodes, $dealerName, $tokens) {
                foreach ($cleanedCodes as $code) {
                    $q->orWhere('kode_bt', $code)->orWhere('id_gs', $code);
                    $base = preg_replace('/(DSA|NPSFL|NPS)$/i', '', $code);
                    if (is_string($base) && strlen($base) >= 5) {
                        $q->orWhere('kode_bt', 'like', "{$base}%")
                            ->orWhere('id_gs', 'like', "{$base}%");
                    }
                }
                if (filled($dealerName) && trim((string) $dealerName) !== '-') {
                    $q->orWhere('dealer_name', 'like', '%'.trim((string) $dealerName).'%');
                }
                foreach ($tokens as $token) {
                    $q->orWhere('dealer_name', 'like', "%{$token}%");
                }
            })
            ->orderByDesc('id')
            ->get()
            ->filter(function (DataProgram $dp) use ($storeCodes, $dealerName, $programName) {
                if (! $this->matchesStore($dp, $storeCodes, $dealerName)) {
                    return false;
                }
                if ($programName !== null && trim($programName) !== '' && ! $this->isProgramMatch($programName, $dp->program_name, $dp->periode, $dp->program)) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    /**
     * Extract Faktur Pajak amounts (Harga Jual / DPP, Dasar Pengenaan Pajak / DPP Lain-lain, Jumlah PPN) recorded on a submission.
     *
     * @return array{dpp: ?float, dpp_lain: ?float, ppn: ?float}
     */
    public function fakturAmountsForSubmission(ProgramSubmission $submission): array
    {
        $raw = is_array($submission->raw_data) ? $submission->raw_data : [];
        $stored = is_array($raw['faktur_amounts'] ?? null) ? $raw['faktur_amounts'] : [];
        $financial = is_array($raw['inspection']['financial'] ?? null) ? $raw['inspection']['financial'] : [];

        $pick = static function (mixed $primary, mixed $fallback): ?float {
            if ($primary !== null && $primary !== '' && is_numeric($primary)) {
                return (float) $primary;
            }
            if ($fallback !== null && $fallback !== '' && is_numeric($fallback)) {
                return (float) $fallback;
            }

            return null;
        };

        return [
            'dpp' => $pick($stored['dpp'] ?? null, $financial['faktur_dpp'] ?? null),
            'dpp_lain' => $pick($stored['dpp_lain'] ?? null, $financial['faktur_dpp_lain'] ?? null),
            'ppn' => $pick($stored['ppn'] ?? null, $financial['faktur_ppn'] ?? null),
        ];
    }

    /**
     * Extract Faktur Pajak amounts from a DocumentAnalysisService financial payload.
     *
     * @param  array<string, mixed>  $financial
     * @return array{dpp: ?float, dpp_lain: ?float, ppn: ?float}
     */
    public function fakturAmountsFromFinancial(array $financial): array
    {
        $num = static fn (mixed $value): ?float => ($value !== null && $value !== '' && is_numeric($value)) ? (float) $value : null;

        return [
            'dpp' => $num($financial['faktur_dpp'] ?? null),
            'dpp_lain' => $num($financial['faktur_dpp_lain'] ?? null),
            'ppn' => $num($financial['faktur_ppn'] ?? null),
        ];
    }

    /**
     * Compare Faktur Pajak amounts (DPP, DPP Lain-lain, PPN) against a Data Program row within FINANCIAL_TOLERANCE.
     * Small rounding differences (<= Rp 10, including Rp 0.xx or Rp 1) are accepted so claims can still be cut.
     *
     * @param  array{dpp?: ?float, dpp_lain?: ?float, ppn?: ?float}  $fakturAmounts
     * @return array{
     *     evaluated: bool,
     *     matches: bool,
     *     max_diff: float,
     *     mismatches: list<array{field: string, label: string, dp: float, faktur: float, diff: float}>,
     *     comparisons: list<array{field: string, label: string, dp: float, faktur: float, diff: float, matches: bool}>
     * }
     */
    public function compareFakturWithDataProgram(DataProgram $dataProgram, array $fakturAmounts): array
    {
        return $this->compareTotalsWithFaktur(
            (float) ($dataProgram->dpp ?? 0),
            (float) ($dataProgram->dpp_lain ?? 0),
            (float) ($dataProgram->ppn ?? 0),
            $fakturAmounts,
        );
    }

    /**
     * Format a human-readable summary of Faktur Pajak vs Data Program mismatches.
     *
     * @param  list<array{field: string, label: string, dp: float, faktur: float, diff: float}>  $mismatches
     */
    public function formatFakturMismatchSummary(array $mismatches): string
    {
        return implode('; ', array_map(static fn (array $item): string => sprintf(
            '%s Faktur Rp %s vs Data Rp %s',
            $item['label'],
            number_format($item['faktur'], 0, ',', '.'),
            number_format($item['dp'], 0, ',', '.')
        ), $mismatches));
    }

    /**
     * Validate Faktur Pajak amounts in an inspection payload against matching PKP Data Program rows for the store & program.
     *
     * @param  list<?string>  $storeCodes
     * @param  array<string, mixed>  $inspection
     * @param  array{name?: ?string, matches_dp?: bool}  $context
     * @return array<string, mixed>
     */
    public function applyFakturDataProgramValidation(
        Area $area,
        string $brand,
        array $storeCodes,
        ?string $dealerName,
        ?string $programName,
        array $inspection,
    ): array {
        $fakturSlot = $inspection['doc_validation']['faktur'] ?? null;
        if (! is_array($fakturSlot) || in_array($fakturSlot['status'] ?? 'empty', ['empty', 'swapped', 'invalid'], true)) {
            return $inspection;
        }

        if (! empty($inspection['dp_program_mismatch'])) {
            return $inspection;
        }

        if (Brand::usesMsiStyle($brand) && ! empty($inspection['cn_items']) && count((array) $inspection['cn_items']) > 1) {
            return $this->applyMultiProgramFakturValidation($area, $brand, $storeCodes, $dealerName, $inspection);
        }

        $fakturAmounts = $this->fakturAmountsFromFinancial((array) ($inspection['financial'] ?? []));
        if ($fakturAmounts['dpp'] === null && $fakturAmounts['dpp_lain'] === null && $fakturAmounts['ppn'] === null) {
            return $inspection;
        }

        $candidates = $this->findCandidateDataPrograms($area, $brand, $storeCodes, $dealerName, $programName)
            ->filter(fn (DataProgram $dp): bool => $this->isPkp($dp) || (float) ($dp->ppn ?? 0) > 0)
            ->values();

        if ($candidates->isEmpty()) {
            return $inspection;
        }

        $bestCandidate = null;
        $bestComparison = null;
        $cnNet = (float) ($inspection['financial']['net_pay'] ?? 0);
        $cnDpp = (float) ($inspection['financial']['dpp'] ?? 0);

        foreach ($candidates as $dp) {
            $comparison = $this->compareFakturWithDataProgram($dp, $fakturAmounts);
            if (! $comparison['evaluated']) {
                continue;
            }
            if ($comparison['matches']) {
                return [...$inspection, 'faktur_mismatch' => false, 'faktur_comparison' => $comparison];
            }

            $dpMatchesCn = ($cnNet > 0 && abs((float) ($dp->net_pay ?? 0) - $cnNet) <= self::FINANCIAL_TOLERANCE)
                || ($cnDpp > 0 && abs((float) ($dp->dpp ?? 0) - $cnDpp) <= self::FINANCIAL_TOLERANCE);

            if ($bestComparison === null
                || ($dpMatchesCn && empty($bestCandidate['matches_cn']))
                || ($dpMatchesCn === ($bestCandidate['matches_cn'] ?? false) && $comparison['max_diff'] < $bestComparison['max_diff'])
            ) {
                $bestCandidate = ['dp' => $dp, 'matches_cn' => $dpMatchesCn];
                $bestComparison = $comparison;
            }
        }

        if ($bestComparison === null || $bestCandidate === null) {
            return $inspection;
        }

        $dp = $bestCandidate['dp'];
        $summary = $this->formatFakturMismatchSummary($bestComparison['mismatches']);
        $message = "Nominal pada Faktur Pajak tidak sesuai dengan Data Program ({$summary}).";

        $inspection['doc_validation']['faktur'] = [
            'status' => 'invalid',
            'actual_type' => 'faktur',
            'message' => $message,
        ];
        $inspection['has_invalid'] = true;
        $inspection['is_clean'] = false;
        $inspection['status_potong_purchase'] = 'BELUM BISA POTONG';
        $inspection['cek_dokumen'] = 'SELISIH NOMINAL FAKTUR';
        $inspection['keterangan'] = $message;
        $inspection['faktur_mismatch'] = true;
        $inspection['faktur_comparison'] = [
            'dp_summary' => sprintf(
                'DPP Rp %s · DPP Lain Rp %s · PPN Rp %s',
                number_format((float) ($dp->dpp ?? 0), 0, ',', '.'),
                number_format((float) ($dp->dpp_lain ?? 0), 0, ',', '.'),
                number_format((float) ($dp->ppn ?? 0), 0, ',', '.')
            ),
            'faktur_summary' => sprintf(
                'DPP %s · DPP Lain %s · PPN %s',
                $fakturAmounts['dpp'] !== null ? 'Rp '.number_format($fakturAmounts['dpp'], 0, ',', '.') : '-',
                $fakturAmounts['dpp_lain'] !== null ? 'Rp '.number_format($fakturAmounts['dpp_lain'], 0, ',', '.') : '-',
                $fakturAmounts['ppn'] !== null ? 'Rp '.number_format($fakturAmounts['ppn'], 0, ',', '.') : '-'
            ),
            'details' => $bestComparison,
        ];

        return $inspection;
    }

    /**
     * Validate a single combined Faktur Pajak against multiple program items in an MSI invoice.
     *
     * @param  list<?string>  $storeCodes
     * @param  array<string, mixed>  $inspection
     * @return array<string, mixed>
     */
    protected function applyMultiProgramFakturValidation(
        Area $area,
        string $brand,
        array $storeCodes,
        ?string $dealerName,
        array $inspection,
    ): array {
        $fakturAmounts = $this->fakturAmountsFromFinancial((array) ($inspection['financial'] ?? []));
        if ($fakturAmounts['dpp'] === null && $fakturAmounts['dpp_lain'] === null && $fakturAmounts['ppn'] === null) {
            return $inspection;
        }

        $cnItems = array_values((array) ($inspection['cn_items'] ?? []));
        $storeCandidates = DataProgram::query()
            ->where('area', $area->value)
            ->where('brand', $brand)
            ->get()
            ->filter(fn (DataProgram $dp): bool => $this->matchesStore($dp, $storeCodes, $dealerName)
                && ($this->isPkp($dp) || (float) ($dp->ppn ?? 0) > 0))
            ->values();

        if ($storeCandidates->isEmpty()) {
            return $inspection;
        }

        $matchedDps = [];
        $usedDpIds = [];
        foreach ($cnItems as $item) {
            $itemProg = trim((string) ($item['program_name'] ?? ''));
            $itemDpp = (float) ($item['dpp'] ?? 0);
            $best = null;
            $bestDiff = null;

            foreach ($storeCandidates as $dp) {
                if (in_array($dp->id, $usedDpIds, true)) {
                    continue;
                }
                if ($itemProg !== '' && ! $this->isProgramMatch($itemProg, $dp->program_name, $dp->periode, $dp->program)) {
                    continue;
                }
                $diff = $itemDpp > 0 ? abs((float) ($dp->dpp ?? 0) - $itemDpp) : 0.0;
                if ($itemDpp > 0 && $diff > self::FINANCIAL_TOLERANCE) {
                    continue;
                }
                if ($best === null || $diff < $bestDiff) {
                    $best = $dp;
                    $bestDiff = $diff;
                }
            }

            if ($best !== null) {
                $matchedDps[] = $best;
                $usedDpIds[] = $best->id;
            }
        }

        $allItemsMatchedDp = count($matchedDps) === count($cnItems);
        $expectedDpp = $allItemsMatchedDp
            ? (float) collect($matchedDps)->sum(fn (DataProgram $dp): float => (float) ($dp->dpp ?? 0))
            : (float) array_sum(array_map(static fn (array $item): float => (float) ($item['dpp'] ?? 0), $cnItems));
        $expectedDppLain = $allItemsMatchedDp
            ? (float) collect($matchedDps)->sum(fn (DataProgram $dp): float => (float) ($dp->dpp_lain ?? 0))
            : (float) array_sum(array_map(static fn (array $item): float => (float) ($item['dpp_lain'] ?? 0), $cnItems));
        $expectedPpn = $allItemsMatchedDp
            ? (float) collect($matchedDps)->sum(fn (DataProgram $dp): float => (float) ($dp->ppn ?? 0))
            : (float) array_sum(array_map(static fn (array $item): float => (float) ($item['ppn'] ?? 0), $cnItems));

        $tolerance = max(self::FINANCIAL_TOLERANCE, count($cnItems) * self::FINANCIAL_TOLERANCE);
        $combinedComparison = $this->compareTotalsWithFaktur($expectedDpp, $expectedDppLain, $expectedPpn, $fakturAmounts, $tolerance);
        $evaluated = $combinedComparison['evaluated'];
        $mismatches = $combinedComparison['mismatches'];

        if (! $evaluated) {
            return $inspection;
        }

        if ($mismatches === []) {
            return [...$inspection, 'faktur_mismatch' => false, 'faktur_comparison' => $combinedComparison];
        }

        $summary = $this->formatFakturMismatchSummary($mismatches);
        $message = "Nominal gabungan pada Faktur Pajak tidak sesuai dengan total program ({$summary}).";

        $inspection['doc_validation']['faktur'] = [
            'status' => 'invalid',
            'actual_type' => 'faktur',
            'message' => $message,
        ];
        $inspection['has_invalid'] = true;
        $inspection['is_clean'] = false;
        $inspection['status_potong_purchase'] = 'BELUM BISA POTONG';
        $inspection['cek_dokumen'] = 'SELISIH NOMINAL FAKTUR';
        $inspection['keterangan'] = $message;
        $inspection['faktur_mismatch'] = true;
        $inspection['faktur_comparison'] = [
            'dp_summary' => sprintf(
                'DPP Rp %s · DPP Lain Rp %s · PPN Rp %s',
                number_format($expectedDpp, 0, ',', '.'),
                number_format($expectedDppLain, 0, ',', '.'),
                number_format($expectedPpn, 0, ',', '.')
            ),
            'faktur_summary' => sprintf(
                'DPP %s · DPP Lain %s · PPN %s',
                $fakturAmounts['dpp'] !== null ? 'Rp '.number_format($fakturAmounts['dpp'], 0, ',', '.') : '-',
                $fakturAmounts['dpp_lain'] !== null ? 'Rp '.number_format($fakturAmounts['dpp_lain'], 0, ',', '.') : '-',
                $fakturAmounts['ppn'] !== null ? 'Rp '.number_format($fakturAmounts['ppn'], 0, ',', '.') : '-'
            ),
            'details' => $combinedComparison,
        ];

        return $inspection;
    }

    /**
     * Compare Faktur Pajak values against a Data Program row, accounting for MSI multi-program split submissions.
     *
     * @return array{
     *     evaluated: bool,
     *     matches: bool,
     *     max_diff: float,
     *     mismatches: list<array{field: string, label: string, dp: float, faktur: float, diff: float}>,
     *     comparisons: list<array{field: string, label: string, dp: float, faktur: float, diff: float, matches: bool}>
     * }
     */
    public function compareFakturForSubmission(DataProgram $dataProgram, ProgramSubmission $submission): array
    {
        $totalFaktur = $this->fakturAmountsForSubmission($submission);
        $raw = is_array($submission->raw_data) ? $submission->raw_data : [];

        if (Brand::usesMsiStyle($dataProgram->brand ?: ($submission->brand ?: null))
            && ! empty($raw['is_multi_program_item'])
            && is_array($raw['item_faktur_amounts'] ?? null)
        ) {
            $cnItems = array_values((array) ($raw['cn_items'] ?? []));
            $itemCount = max(1, count($cnItems));
            $tolerance = max(self::FINANCIAL_TOLERANCE, $itemCount * self::FINANCIAL_TOLERANCE);

            if ($cnItems !== []) {
                $sumDpp = (float) array_sum(array_map(static fn (array $item): float => (float) ($item['dpp'] ?? 0), $cnItems));
                $sumDppLain = (float) array_sum(array_map(static fn (array $item): float => (float) ($item['dpp_lain'] ?? 0), $cnItems));
                $sumPpn = (float) array_sum(array_map(static fn (array $item): float => (float) ($item['ppn'] ?? 0), $cnItems));

                $combinedCheck = $this->compareTotalsWithFaktur($sumDpp, $sumDppLain, $sumPpn, $totalFaktur, $tolerance);
                if ($combinedCheck['evaluated'] && ! $combinedCheck['matches']) {
                    return $combinedCheck;
                }
            }

            return $this->compareFakturWithDataProgram($dataProgram, $raw['item_faktur_amounts']);
        }

        return $this->compareFakturWithDataProgram($dataProgram, $totalFaktur);
    }

    /**
     * Compare arbitrary target DPP/DPP Lain/PPN totals against extracted Faktur Pajak amounts.
     *
     * @param  array{dpp?: ?float, dpp_lain?: ?float, ppn?: ?float}  $fakturAmounts
     * @return array{
     *     evaluated: bool,
     *     matches: bool,
     *     max_diff: float,
     *     mismatches: list<array{field: string, label: string, dp: float, faktur: float, diff: float}>,
     *     comparisons: list<array{field: string, label: string, dp: float, faktur: float, diff: float, matches: bool}>
     * }
     */
    protected function compareTotalsWithFaktur(
        float $dpp,
        float $dppLain,
        float $ppn,
        array $fakturAmounts,
        float $tolerance = self::FINANCIAL_TOLERANCE,
    ): array {
        $fields = [
            'dpp' => ['label' => 'DPP', 'dp' => $dpp, 'faktur' => $fakturAmounts['dpp'] ?? null],
            'dpp_lain' => ['label' => 'DPP Lain-lain', 'dp' => $dppLain, 'faktur' => $fakturAmounts['dpp_lain'] ?? null],
            'ppn' => ['label' => 'PPN', 'dp' => $ppn, 'faktur' => $fakturAmounts['ppn'] ?? null],
        ];

        $evaluated = false;
        $maxDiff = 0.0;
        $mismatches = [];
        $comparisons = [];

        foreach ($fields as $field => $spec) {
            if ($spec['dp'] <= 0 || $spec['faktur'] === null) {
                continue;
            }

            $evaluated = true;
            $fakturValue = (float) $spec['faktur'];
            $diff = round(abs($spec['dp'] - $fakturValue), 2);
            $matches = $diff <= $tolerance;
            $maxDiff = max($maxDiff, $diff);

            $entry = [
                'field' => $field,
                'label' => $spec['label'],
                'dp' => $spec['dp'],
                'faktur' => $fakturValue,
                'diff' => $diff,
                'matches' => $matches,
            ];
            $comparisons[] = $entry;

            if (! $matches) {
                unset($entry['matches']);
                $mismatches[] = $entry;
            }
        }

        return [
            'evaluated' => $evaluated,
            'matches' => $mismatches === [],
            'max_diff' => $maxDiff,
            'mismatches' => $mismatches,
            'comparisons' => $comparisons,
        ];
    }

    /**
     * Data Program rows of a store whose amounts are those of a Credit Note: the Net Pay matches, and so does every other
     * amount (DPP, DPP Lain, PPN, Nilai PPh) that both the Credit Note and the row have. Incentive is left out: a Credit
     * Note seldom prints it, so it is often worked out from the DPP. The store is found by its codes (ID REALME / kode BT
     * against the row's kode BT or ID GS), or by dealer name when neither side has a code.
     *
     * @param  list<?string>  $storeCodes
     * @param  array{incentive?: ?float, dpp?: ?float, dpp_lain?: ?float, ppn?: ?float, nilai_pph?: ?float, net_pay?: ?float}  $amounts
     * @return Collection<int, DataProgram>
     */
    public function dataProgramsWithAmounts(Area $area, string $brand, array $storeCodes, ?string $dealerName, array $amounts): Collection
    {
        $netPay = (float) ($amounts['net_pay'] ?? 0);
        if ($netPay <= 0) {
            return collect();
        }

        $dealerNorm = $this->normalizeDealerName($dealerName);

        return DataProgram::query()
            ->where('area', $area->value)
            ->where('brand', $brand)
            ->whereBetween('net_pay', [$netPay - self::FINANCIAL_TOLERANCE, $netPay + self::FINANCIAL_TOLERANCE])
            ->get()
            ->filter(function (DataProgram $dataProgram) use ($storeCodes, $dealerName, $amounts) {
                if (! $this->matchesStore($dataProgram, $storeCodes, $dealerName)) {
                    return false;
                }

                foreach (['dpp', 'dpp_lain', 'ppn', 'nilai_pph'] as $field) {
                    $documentAmount = (float) ($amounts[$field] ?? 0);
                    $rowAmount = (float) ($dataProgram->{$field} ?? 0);
                    if ($documentAmount > 0 && $rowAmount > 0 && abs($documentAmount - $rowAmount) > self::FINANCIAL_TOLERANCE) {
                        return false;
                    }
                }

                return true;
            })
            ->values();
    }

    /**
     * The Data Program row of a Form Program submission (same area, store and program) by the matching rules;
     * without one, the first row of the area whose kode BT equals the submission's ID REALME.
     */
    public function dataProgramForSubmission(ProgramSubmission $submission): ?DataProgram
    {
        $idReal = trim((string) $submission->id_real);
        $hasIdReal = $idReal !== '' && $idReal !== '-';

        $best = DataProgram::query()
            ->where('area', $submission->areaEnum()->value)
            ->where('brand', $submission->brand)
            ->where(fn ($q) => $q->where('dealer_name', 'like', '%'.trim((string) $submission->dealer_name).'%')
                ->when($hasIdReal, fn ($q) => $q->orWhere('kode_bt', $idReal)->orWhere('id_gs', $idReal)))
            ->get()
            ->map(fn (DataProgram $dp) => ['dp' => $dp, 'score' => $this->evaluateMatchScore($dp, $submission)])
            ->whereNotNull('score')
            ->sortByDesc('score')
            ->first();

        return $best['dp'] ?? ($hasIdReal
            ? DataProgram::where('area', $submission->areaEnum()->value)->where('brand', $submission->brand)->where('kode_bt', $idReal)->first()
            : null);
    }

    /**
     * Determine if a DataProgram record is PKP (Pengusaha Kena Pajak).
     * PKP entities: BADAN, PRIBADI PKP, PKP, or any record where PPN > 0.
     * NON-PKP entities: ORANG PRIBADI, PRIBADI, NON, BADAN NON, BADAN NON PKP (with PPN == 0).
     */
    public function isPkp(DataProgram $dataProgram, ?ProgramSubmission $submission = null): bool
    {
        // Khusus PT MSI: REFUND, BONUS, NON PKP, dan baris tanpa PPN (PPN=0, DPP Lain=0, PPh=0) tidak wajib Faktur Pajak
        if ((int) $dataProgram->company_id !== 1) {
            $msiSpec = DataProgram::resolveMsiTaxSpec($dataProgram->wajib_pajak, $dataProgram->msi_remark_ii);
            if ($msiSpec !== null && ! $msiSpec['has_ppn']) {
                return false;
            }

            if ((float) ($dataProgram->ppn ?? 0) <= 0) {
                if (! empty($submission?->raw_data['inspection']['is_refund_no_faktur'])) {
                    return false;
                }

                if ((float) ($dataProgram->dpp_lain ?? 0) <= 0
                    && (float) ($dataProgram->nilai_pph ?? 0) <= 0
                    && (float) ($dataProgram->net_pay ?? 0) > 0
                ) {
                    return false;
                }
            }
        }

        $wp = strtoupper(trim((string) ($dataProgram->wajib_pajak ?? '')));

        // 1. Explicit NON-PKP & PP.55 (PPN 0%) overrides (e.g. BADAN NON, BADAN NON PKP, BADAN PP.55, PKP PP.55, NON)
        if (str_contains($wp, 'NON') || str_contains($wp, 'PP.55') || str_contains($wp, 'PP 55') || str_contains($wp, 'PP55')) {
            return false;
        }

        // 2. Explicit PKP or BADAN (user rule: "BADAN SAMA PRIBADI PKP")
        if (str_contains($wp, 'PKP') || $wp === 'BADAN') {
            return true;
        }

        // 3. PPN presence indicates PKP
        if ((float) ($dataProgram->ppn ?? 0) > 0) {
            return true;
        }

        if ($submission && (float) ($submission->ppn ?? 0) > 0) {
            return true;
        }

        return false;
    }

    /**
     * Check whether matching MSI Data Program rows for a store + selected program(s) exempt Faktur Pajak
     * (returns false when every matching row is REFUND / BONUS / non-PPN, else null).
     *
     * @param  list<?string>  $storeCodes
     * @param  list<string>  $programNames
     */
    public function msiDataProgramRequiresFaktur(
        Area $area,
        string $brand,
        array $storeCodes,
        ?string $dealerName,
        array $programNames,
    ): ?bool {
        if (! Brand::usesMsiStyle($brand)) {
            return null;
        }

        $programs = array_values(array_unique(array_filter(array_map(
            static fn (string $name): string => trim($name),
            $programNames
        ), static fn (string $name): bool => $name !== '')));

        if ($programs === []) {
            return null;
        }

        $matched = collect();
        foreach ($programs as $programName) {
            $matched = $matched->merge($this->findCandidateDataPrograms($area, $brand, $storeCodes, $dealerName, $programName));
        }

        $matched = $matched->unique('id')->values();
        if ($matched->isEmpty()) {
            return null;
        }

        return $matched->every(fn (DataProgram $dp): bool => ! $this->isPkp($dp)) ? false : null;
    }

    /**
     * Master Dealer record for the submitting store (null when not found).
     */
    public function masterDealer(ProgramSubmission $submission): ?Dealer
    {
        $resolve = fn (): ?Dealer => app(AreaContext::class)
            ->run($submission->areaEnum(), fn () => Dealer::findByIdReal($submission->id_real, $submission->dealer_name));

        return filled($submission->brand)
            ? app(BrandContext::class)->run($submission->brand, $resolve)
            : $resolve();
    }

    /**
     * PKP status of the submitting store from its Jenis NPWP in Master Dealer (null when the store or its type is unknown).
     */
    public function masterPkpStatus(ProgramSubmission $submission): ?bool
    {
        return $this->masterDealer($submission)?->isPkp();
    }

    /**
     * Determine if a ProgramSubmission is PKP: Jenis NPWP in Master Dealer first, then its PPN or matching DataProgram.
     */
    public function isPkpFromSubmission(ProgramSubmission $submission): bool
    {
        // Khusus PT MSI: pengajuan invoice REFUND / PPN Rp 0 tidak wajib Faktur Pajak walau Master Dealer PKP
        if ((int) $submission->company_id !== 1) {
            if (! empty($submission->raw_data['inspection']['is_refund_no_faktur'])) {
                return false;
            }

            if (! $this->isValidUrl($submission->tax_invoice_url)
                && blank($submission->no_faktur)
                && (float) ($submission->ppn ?? 0) <= 0
                && (float) ($submission->dpp_lain ?? 0) <= 0
                && (float) ($submission->nilai_pph ?? 0) <= 0
                && ((float) ($submission->net_pay ?? 0) > 0 || (float) ($submission->dpp ?? 0) > 0)
            ) {
                return false;
            }

            $matchedDp = $this->dataProgramForSubmission($submission);
            if ($matchedDp !== null && ! $this->isPkp($matchedDp, $submission)) {
                return false;
            }
        }

        $masterPkp = $this->masterPkpStatus($submission);
        if ($masterPkp !== null) {
            return $masterPkp;
        }

        if ((float) ($submission->ppn ?? 0) > 0) {
            return true;
        }

        $dp = $this->dataProgramForSubmission($submission);

        if (! $dp && ! empty($submission->dealer_name)) {
            $dp = DataProgram::where('area', $submission->areaEnum()->value)->where('brand', $submission->brand)->where('dealer_name', 'like', "%{$submission->dealer_name}%")->first();
        }

        if ($dp) {
            return $this->isPkp($dp, $submission);
        }

        return false;
    }

    /**
     * Evaluate strict compatibility and calculate score between a DataProgram and a ProgramSubmission.
     * Strictly requires 4 core criteria: Region, ID Real / Kode BT, Dealer Name, and Program Name.
     *
     * Returns null if candidate fails any of the 4 strict criteria.
     * Returns integer score (>= 70) if candidate passes.
     */
    public function evaluateMatchScore(DataProgram $dataProgram, ProgramSubmission $sub): ?int
    {
        // 0. Data Program & Form Program dari area (Jabar/Jateng) atau brand berbeda tidak boleh saling dicocokkan
        if ($dataProgram->company_id !== $sub->company_id || $dataProgram->areaEnum() !== $sub->areaEnum() || $dataProgram->brand !== $sub->brand) {
            return null;
        }

        // 1. Strict Region Check: Region MUST match. If different, immediately disqualify!
        if (! $this->isRegionMatch($sub->region, $dataProgram->region, $dataProgram->big_region)) {
            return null;
        }

        // 2. Strict ID Real / Kode BT Check: If both exist and differ, immediately disqualify!
        $btMatch = $this->isBtMatch($sub->id_real, $dataProgram->kode_bt, $dataProgram->id_gs);
        if ($btMatch === false) {
            return null;
        }

        $score = 0;
        if ($btMatch === true) {
            $score += 50;
        }

        // 3. Strict Dealer Name Check: Dealer name MUST match.
        // Even if Kode BT matches, different dealers (e.g. M2 Cell vs Kosambi) are strictly disqualified!
        $dpDealerNorm = $this->normalizeDealerName($dataProgram->dealer_name);
        $subDealerNorm = $this->normalizeDealerName($sub->dealer_name);

        if (empty($dpDealerNorm) || empty($subDealerNorm)) {
            return null;
        }

        $dealerMatched = false;
        if ($dpDealerNorm === $subDealerNorm) {
            $score += 50;
            $dealerMatched = true;
        } elseif (str_contains($subDealerNorm, $dpDealerNorm) || str_contains($dpDealerNorm, $subDealerNorm)) {
            $score += 35;
            $dealerMatched = true;
        } else {
            $dpTokens = array_filter(explode(' ', $dpDealerNorm), fn ($t) => strlen($t) >= 3);
            $subTokens = array_filter(explode(' ', $subDealerNorm), fn ($t) => strlen($t) >= 3);
            $overlap = array_intersect($dpTokens, $subTokens);
            if (count($overlap) >= 1 && count($overlap) / max(1, count($dpTokens)) >= 0.5) {
                $score += min(30, count($overlap) * 15);
                $dealerMatched = true;
            }
        }

        if (! $dealerMatched) {
            return null;
        }

        // 4. Strict Program Name Check: Program name MUST match.
        // Different programs or different periods (e.g. JUNI vs AGUSTUS) are strictly disqualified!
        if (! $this->isProgramMatch($sub->program_name, $dataProgram->program_name, $dataProgram->periode, $dataProgram->program)) {
            return null;
        }

        $normSub = $this->normalizeProgramName($sub->program_name);
        $normDp = $this->normalizeProgramName($dataProgram->program_name);
        if ($normSub === $normDp) {
            $score += 40;
        } else {
            $score += 25;
        }

        // 5. Financial Amount Match (Net Pay or DPP)
        $dpNet = (float) ($dataProgram->net_pay ?? 0);
        $subNet = (float) ($sub->net_pay ?? 0);
        $dpDpp = (float) ($dataProgram->dpp ?? 0);
        $subDpp = (float) ($sub->dpp ?? 0);

        $isMsiMultiItem = Brand::usesMsiStyle($dataProgram->brand ?: ($sub->brand ?: null)) && ! empty($sub->raw_data['is_multi_program_item']);
        if ($isMsiMultiItem && (($dpDpp > 0 && $subDpp > 0) || ($dpNet > 0 && $subNet > 0))) {
            $dppMatches = $dpDpp > 0 && $subDpp > 0 && abs($dpDpp - $subDpp) <= self::FINANCIAL_TOLERANCE;
            $netMatches = $dpNet > 0 && $subNet > 0 && abs($dpNet - $subNet) <= self::FINANCIAL_TOLERANCE;
            if (! $dppMatches && ! $netMatches) {
                return null;
            }
        }

        if ($dpNet > 0 && $subNet > 0 && abs($dpNet - $subNet) <= self::FINANCIAL_TOLERANCE) {
            $score += 45;
        } elseif ($dpDpp > 0 && $subDpp > 0 && abs($dpDpp - $subDpp) <= self::FINANCIAL_TOLERANCE) {
            $score += 40;
        } elseif ($dpNet > 0 && $subNet > 0) {
            $diff = abs($dpNet - $subNet);
            if ($diff > 1000) {
                $score -= 10;
            }
        }

        // 6. Sales Person Match (e.g. Dimas Aji Pratama)
        $dpSalesNorm = $this->normalizeDealerName($dataProgram->sales_person);
        $subSalesNorm = $this->normalizeDealerName($sub->sales_name);
        if (! empty($dpSalesNorm) && ! empty($subSalesNorm)) {
            if ($dpSalesNorm === $subSalesNorm) {
                $score += 25;
            } elseif (str_contains($subSalesNorm, $dpSalesNorm) || str_contains($dpSalesNorm, $subSalesNorm)) {
                $score += 15;
            }
        }

        // 7. Document Availability & Completeness
        // Submissions that provide actual documents (especially Faktur Pajak for PKP) must score higher
        $hasCn = $this->isValidUrl($sub->credit_note_url);
        $hasAgr = $this->isValidUrl($sub->agreement_url);
        $hasFaktur = $this->isValidUrl($sub->tax_invoice_url);

        if ($hasCn) {
            $score += 10;
        }
        if ($hasAgr) {
            $score += 10;
        }
        if ($hasFaktur) {
            $score += 15;
        }
        if (! empty(trim((string) ($sub->no_faktur ?? '')))) {
            $score += 10;
        }

        $isPkp = $this->isPkp($dataProgram, $sub);
        $requireAgr = Brand::requiresAgreement(
            $dataProgram->brand ?: $sub->brand,
            (int) ($dataProgram->company_id ?: $sub->company_id ?: app(CompanyContext::class)->id())
        );
        if ($isPkp && $hasFaktur) {
            $fakturComparison = $this->compareFakturForSubmission($dataProgram, $sub);
            if ($fakturComparison['evaluated']) {
                $score += $fakturComparison['matches'] ? 15 : -15;
            }
        }
        if ($isPkp && $hasCn && (! $requireAgr || $hasAgr) && $hasFaktur) {
            $score += 30; // Complete documents for PKP
        } elseif (! $isPkp && $hasCn && (! $requireAgr || $hasAgr)) {
            $score += 25; // Complete documents for Non-PKP
        }

        // Prioritize Test Program submissions (web_form) over other sources
        if (($sub->raw_data['source'] ?? '') === 'web_form') {
            $score += 50;
        }

        // Candidate must meet strict confidence score threshold >= 70
        if ($score < 70) {
            return null;
        }

        return $score;
    }

    /**
     * Find best candidate ProgramSubmission for a given DataProgram.
     * Strictly requires Region, Kode BT/ID Real, Dealer Name, and Program Name compatibility.
     * Prioritizes Test Program (web_form) submissions.
     */
    public function findMatchingSubmission(DataProgram $dataProgram, ?Collection $preloadedSubmissions = null): ?ProgramSubmission
    {
        $dpDealerNorm = $this->normalizeDealerName($dataProgram->dealer_name);

        if (empty($dpDealerNorm)) {
            return null;
        }

        $candidates = $preloadedSubmissions;

        if ($candidates === null) {
            $query = ProgramSubmission::query()->where('area', $dataProgram->areaEnum()->value)->where('brand', $dataProgram->brand);
            $tokens = array_filter(explode(' ', $dpDealerNorm), fn ($t) => strlen($t) >= 3);
            $kodeBt = trim((string) ($dataProgram->kode_bt ?? ''));

            $query->where(function ($q) use ($kodeBt, $dataProgram, $tokens) {
                if (! empty($kodeBt) && $kodeBt !== '-') {
                    $q->where('id_real', $kodeBt);
                }
                if (! empty($dataProgram->id_gs) && $dataProgram->id_gs !== '-') {
                    $q->orWhere('id_real', $dataProgram->id_gs);
                }
                $q->orWhere('dealer_name', 'like', "%{$dataProgram->dealer_name}%");
                foreach ($tokens as $token) {
                    $q->orWhere('dealer_name', 'like', "%{$token}%");
                }
            });

            $candidates = $query->orderByDesc('id')->get();
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        // Prioritize candidates from Test Program (source: web_form)
        $testProgramCandidates = $candidates->filter(function ($sub) {
            return ($sub->raw_data['source'] ?? '') === 'web_form';
        });

        $evalPool = $testProgramCandidates->isNotEmpty() ? $testProgramCandidates : $candidates;

        $bestCandidate = null;
        $bestScore = 0;

        foreach ($evalPool as $sub) {
            $score = $this->evaluateMatchScore($dataProgram, $sub);
            if ($score === null) {
                continue;
            }

            if ($bestCandidate === null || $score > $bestScore) {
                $bestScore = $score;
                $bestCandidate = $sub;
            } elseif ($score === $bestScore) {
                // Tie breaker: prioritize submission with more valid documents (especially Faktur for PKP)
                $currentDocs = ($this->isValidUrl($sub->credit_note_url) ? 1 : 0)
                    + ($this->isValidUrl($sub->agreement_url) ? 1 : 0)
                    + ($this->isValidUrl($sub->tax_invoice_url) ? 1 : 0);
                $bestDocs = ($this->isValidUrl($bestCandidate->credit_note_url) ? 1 : 0)
                    + ($this->isValidUrl($bestCandidate->agreement_url) ? 1 : 0)
                    + ($this->isValidUrl($bestCandidate->tax_invoice_url) ? 1 : 0);

                if ($currentDocs > $bestDocs) {
                    $bestScore = $score;
                    $bestCandidate = $sub;
                }
            }
        }

        // If no candidate from Test Program met the threshold, fallback to full pool
        if ($bestCandidate === null && $testProgramCandidates->isNotEmpty() && $candidates->count() > $testProgramCandidates->count()) {
            foreach ($candidates as $sub) {
                $score = $this->evaluateMatchScore($dataProgram, $sub);
                if ($score === null) {
                    continue;
                }

                if ($bestCandidate === null || $score > $bestScore) {
                    $bestScore = $score;
                    $bestCandidate = $sub;
                }
            }
        }

        return $bestCandidate;
    }

    /**
     * Reconcile a single DataProgram record with a matching ProgramSubmission.
     *
     * @return array{
     *     success: bool,
     *     data_program_id: int,
     *     submission_id: ?int,
     *     status: string,
     *     cek_dokumen: string,
     *     keterangan: string,
     *     drive_transferred: array<string, bool>,
     *     selisih: float,
     *     is_financial_match: bool
     * }
     */
    public function reconcileSingle(
        DataProgram $dataProgram,
        ?ProgramSubmission $submission = null,
        bool $force = false,
        ?string $batchId = null,
        string $triggeredBy = 'manual_row',
        ?Collection $preloadedSubmissions = null
    ): array {
        if ($submission === null) {
            $submission = $this->findMatchingSubmission($dataProgram, $preloadedSubmissions);
        }

        // Strictly verify that the submission's program matches the DataProgram's program
        if ($submission && ! $this->isProgramMatch($submission->program_name, $dataProgram->program_name, $dataProgram->periode, $dataProgram->program)) {
            $submission = null;
        }

        if (! $submission) {
            $hadOldMatch = str_contains((string) $dataProgram->match_note, 'MATCH Test Program')
                || str_contains((string) $dataProgram->match_note, 'SELISIH Test Program');

            if ($force || $hadOldMatch) {
                if ($dataProgram->status_potong_purchase === 'BISA DI POTONG' || $hadOldMatch) {
                    $dataProgram->status_potong_purchase = 'BELUM BISA POTONG';
                }
                $dataProgram->cek_dokumen = 'BELUM MATCH TEST';
                $dataProgram->match_note = 'Belum ditemukan data matching di Test Program.';

                // Reset foreign drive documents that belong to a submission of a different program
                foreach (['cn', 'agrement', 'cek_fp'] as $col) {
                    $url = trim((string) $dataProgram->{$col});
                    if ($url !== '' && $url !== '-') {
                        $isForeign = ProgramSubmission::withoutGlobalScopes(['area', 'brand'])
                            ->where(fn ($q) => $q->where('credit_note_url', $url)->orWhere('agreement_url', $url)->orWhere('tax_invoice_url', $url))
                            ->get()
                            ->contains(fn ($ps) => ! $this->isProgramMatch($ps->program_name, $dataProgram->program_name, $dataProgram->periode, $dataProgram->program));

                        if ($isForeign) {
                            $dataProgram->{$col} = null;
                        }
                    }
                }

                $dataProgram->save();
            }

            $log = ProgramReconciliationLog::create([
                'batch_id' => $batchId,
                'data_program_id' => $dataProgram->id,
                'program_submission_id' => null,
                'dealer_name' => $dataProgram->dealer_name,
                'kode_bt' => $dataProgram->kode_bt,
                'program_name' => $dataProgram->program_name,
                'status' => ProgramReconciliationLog::STATUS_NO_MATCH,
                'dp_amount' => (float) ($dataProgram->net_pay ?: $dataProgram->dpp),
                'submission_amount' => null,
                'selisih' => 0.0,
                'status_potong_purchase' => $dataProgram->status_potong_purchase ?? 'BELUM BISA POTONG',
                'cek_dokumen' => $dataProgram->cek_dokumen ?? 'BELUM MATCH TEST',
                'missing_docs' => null,
                'drive_transferred' => null,
                'notes' => 'Belum ditemukan data matching di Test Program.',
                'triggered_by' => $triggeredBy,
            ]);

            return [
                'success' => false,
                'data_program_id' => $dataProgram->id,
                'submission_id' => null,
                'status' => $dataProgram->status_potong_purchase ?? 'BELUM BISA POTONG',
                'cek_dokumen' => $dataProgram->cek_dokumen ?? 'BELUM MATCH TEST',
                'keterangan' => 'Belum ditemukan data matching di Test Program.',
                'drive_transferred' => ['cn' => false, 'agrement' => false, 'cek_fp' => false],
                'selisih' => 0.0,
                'is_financial_match' => false,
                'log_id' => $log->id,
                'match_status' => ProgramReconciliationLog::STATUS_NO_MATCH,
            ];
        }

        // 1. Evaluate Document Availability & Smart AI Document Mapping
        $rawCn = trim((string) $submission->credit_note_url);
        $rawAgr = trim((string) $submission->agreement_url);
        $rawFaktur = trim((string) $submission->tax_invoice_url);

        $docValidation = (array) ($submission->doc_validation ?? []);
        $agrValidation = $docValidation['agr'] ?? [];
        $taxValidation = $docValidation['faktur'] ?? ($docValidation['tax'] ?? []);

        $actualCn = $this->isValidUrl($rawCn) ? $rawCn : null;
        $actualAgr = $this->isValidUrl($rawAgr) ? $rawAgr : null;
        $actualFaktur = $this->isValidUrl($rawFaktur) ? $rawFaktur : null;

        // If slot Agreement actually contains Faktur Pajak and Faktur slot is empty, smart-route:
        if (! $actualFaktur && ($agrValidation['actual_type'] ?? '') === 'faktur' && $actualAgr) {
            $actualFaktur = $actualAgr;
        }

        // If slot Faktur actually contains Agreement and Agr slot is empty, smart-route:
        if (! $actualAgr && ($taxValidation['actual_type'] ?? '') === 'agreement' && $actualFaktur) {
            $actualAgr = $actualFaktur;
        }

        // 2. Transfer Google Drive URLs & Tax Invoice to DataProgram: when empty, '-', forced, or still the document of
        // another Form Program submission (e.g. the same store's other program matched earlier)
        $transferred = [
            'cn' => false,
            'agrement' => false,
            'cek_fp' => false,
        ];
        $fromOtherSubmission = [];

        foreach (['cn' => $actualCn, 'agrement' => $actualAgr, 'cek_fp' => $actualFaktur] as $column => $document) {
            $current = trim((string) $dataProgram->{$column});
            $isEmpty = $current === '' || $current === '-';
            if (! $isEmpty && $current !== $document && $this->isDocumentOfAnotherSubmission($current, $submission)) {
                $fromOtherSubmission[] = $column;
            }

            if ($document && ($force || $isEmpty || in_array($column, $fromOtherSubmission, true))) {
                $dataProgram->{$column} = $document;
                $transferred[$column] = true;
            } elseif (in_array($column, $fromOtherSubmission, true)) {
                // Pengajuan yang cocok tidak punya dokumen ini: dokumen pengajuan lain tidak boleh ikut terbawa
                $dataProgram->{$column} = null;
            }
        }

        // Faktur Pajak lama milik pengajuan lain: nomornya juga, jadi diganti nomor dari pengajuan yang cocok (di bawah)
        if (in_array('cek_fp', $fromOtherSubmission, true)) {
            $dataProgram->no_faktur_pajak = null;
        }

        $hasCn = ! empty($actualCn) || $this->isValidUrl($dataProgram->cn);
        $hasAgr = ! empty($actualAgr) || $this->isValidUrl($dataProgram->agrement);
        $hasFaktur = ! empty($actualFaktur) || $this->isValidUrl($dataProgram->cek_fp) || (! empty($dataProgram->no_faktur_pajak) && $dataProgram->no_faktur_pajak !== '-');

        $isPkp = $this->isPkp($dataProgram, $submission);
        $fakturComparison = ['evaluated' => false, 'matches' => true, 'max_diff' => 0.0, 'mismatches' => [], 'comparisons' => []];
        if ($isPkp && $hasFaktur) {
            $fakturComparison = $this->compareFakturForSubmission($dataProgram, $submission);
        }
        $hasFakturMatch = $fakturComparison['matches'];

        // Jika nomor atau tanggal Faktur Pajak belum terisi pada Form Program padahal dokumen PDF-nya ada, baca fallback dari teks PDF
        if ($isPkp && $actualFaktur && (empty($submission->no_faktur) || trim((string) $submission->no_faktur) === '-' || empty($submission->tgl_faktur))) {
            $recoveredMeta = app(DocumentAnalysisService::class)->extractFakturMetaFromUrl($actualFaktur);
            $subUpdates = [];
            if ((empty($submission->no_faktur) || trim((string) $submission->no_faktur) === '-') && ! empty($recoveredMeta['no_faktur'])) {
                $submission->no_faktur = $recoveredMeta['no_faktur'];
                $subUpdates['no_faktur'] = $recoveredMeta['no_faktur'];
            }
            if (empty($submission->tgl_faktur) && ! empty($recoveredMeta['tgl_faktur'])) {
                $submission->tgl_faktur = $recoveredMeta['tgl_faktur'];
                $subUpdates['tgl_faktur'] = $recoveredMeta['tgl_faktur'];
            }
            if ($subUpdates !== []) {
                $submission->update($subUpdates);
            }
        }

        if (! empty($submission->no_faktur) && trim((string) $submission->no_faktur) !== '-' && ($force || empty($dataProgram->no_faktur_pajak) || $dataProgram->no_faktur_pajak === '-')) {
            $dataProgram->no_faktur_pajak = trim((string) $submission->no_faktur);
        }

        $currentKetFaktur = trim((string) $dataProgram->ket_faktur_pajak);
        if (! $hasFakturMatch) {
            if ($currentKetFaktur === '' || $currentKetFaktur === '-' || strtoupper($currentKetFaktur) === 'FP SESUAI') {
                $dataProgram->ket_faktur_pajak = 'FP TIDAK SESUAI';
            }
        } elseif ((! empty($submission->no_faktur) || ! empty($fakturComparison['evaluated'])) && ($currentKetFaktur === '' || $currentKetFaktur === '-' || strtoupper($currentKetFaktur) === 'FP TIDAK SESUAI')) {
            $dataProgram->ket_faktur_pajak = 'FP SESUAI';
        }

        // 3. Evaluate Financial Match
        $dpNet = (float) ($dataProgram->net_pay ?? 0);
        $subNet = (float) ($submission->net_pay ?? 0);
        $dpDpp = (float) ($dataProgram->dpp ?? 0);
        $subDpp = (float) ($submission->dpp ?? 0);

        $hasFinancialMatch = false;
        $selisih = 0.0;

        if ($dpNet > 0 && $subNet > 0) {
            $selisih = abs($dpNet - $subNet);
            $hasFinancialMatch = $selisih <= self::FINANCIAL_TOLERANCE;
        } elseif ($dpDpp > 0 && $subDpp > 0) {
            $selisih = abs($dpDpp - $subDpp);
            $hasFinancialMatch = $selisih <= self::FINANCIAL_TOLERANCE;
        } elseif ($subNet == 0 && $subDpp == 0) {
            // Submission has not been analyzed by AI yet or has 0 extracted
            $hasFinancialMatch = true; // tentative match based on dealer & program
        }

        // Auto-reconcile when submission net_pay (e.g. 998.919) was calculated using DPP Nilai Lain + PPN
        // instead of actual Net Pay (DPP + PPN - PPh = 972.973 + 107.027 - 19.459 = 1.060.541)
        if (! $hasFinancialMatch && $dpNet > 0 && $subNet > 0) {
            $dppLain = (float) ($dataProgram->dpp_lain ?: round($dpDpp * (11 / 12), 2));
            $ppn = (float) ($dataProgram->ppn ?: round($dpDpp * 0.11, 2));
            if ($dppLain > 0 && abs($subNet - ($dppLain + $ppn)) <= 5.0) {
                $hasFinancialMatch = true;
                $selisih = 0.0;
                $submission->update([
                    'net_pay' => $dpNet,
                    'dpp' => $dpDpp,
                    'dpp_lain' => $dppLain,
                    'ppn' => $ppn,
                    'nilai_pph' => (float) ($dataProgram->nilai_pph ?: 0),
                ]);
                $subNet = $dpNet;
            }
        }

        // 4. Missing Documents Summary based on PKP status
        // PKP (Badan & Pribadi PKP) requires CN and FAKTUR (plus AGR in CV TOP Realme; optional in MSI & Motopad).
        // NON-PKP requires CN (plus AGR in CV TOP Realme; Faktur Pajak is not required).
        $requireAgr = Brand::requiresAgreement(
            $dataProgram->brand ?: $submission->brand,
            (int) ($dataProgram->company_id ?: $submission->company_id ?: app(CompanyContext::class)->id())
        );
        $missingDocs = [];
        if (! $hasCn) {
            $missingDocs[] = 'CN';
        }
        if ($requireAgr && ! $hasAgr) {
            $missingDocs[] = 'AGR';
        }
        if ($isPkp && ! $hasFaktur) {
            $missingDocs[] = 'FAKTUR';
        }

        $allDocsPresent = count($missingDocs) === 0;

        // Jika pengajuan Form Program sendiri sudah dinyatakan BISA DI POTONG / SUDAH POTONG / DONE TRANSFER
        // dengan cek_dokumen LENGKAP/OK dan CN tidak berstatus invalid (mis. sudah lolos verifikasi / diedit manual / dianalisis ulang),
        // jangan sampai flag has_signature lama di raw_data menurunkan status Data Program kembali menjadi BELUM BISA POTONG.
        $subStatusUpper = strtoupper(trim((string) $submission->status_potong_purchase));
        $subCekUpper = strtoupper(trim((string) $submission->cek_dokumen));
        $subCnInvalid = ($submission->doc_validation['cn']['status'] ?? '') === 'invalid';
        $submissionAlreadyApproved = in_array($subStatusUpper, ['BISA DI POTONG', 'SUDAH POTONG', 'DONE TRANSFER'], true)
            && in_array($subCekUpper, ['LENGKAP', 'OK'], true)
            && ! $subCnInvalid;

        // Check if submission document has valid signature or official stamp
        $hasSignature = true;
        if (! $submissionAlreadyApproved) {
            $submissionRaw = is_array($submission->raw_data) ? $submission->raw_data : [];
            $rawStamp = $submissionRaw['has_stamp']
                ?? $submissionRaw['audit']['has_stamp']
                ?? $submissionRaw['inspection']['audit']['has_stamp']
                ?? null;
            $hasStamp = $rawStamp !== null ? (bool) $rawStamp : false;

            if (isset($submissionRaw['has_signature'])) {
                $hasSignature = (bool) $submissionRaw['has_signature'] || $hasStamp;
            } elseif (isset($submissionRaw['audit']['has_signature'])) {
                $hasSignature = (bool) $submissionRaw['audit']['has_signature'] || $hasStamp;
            } elseif (isset($submissionRaw['inspection']['audit']['has_signature'])) {
                $hasSignature = (bool) $submissionRaw['inspection']['audit']['has_signature'] || $hasStamp;
            } elseif (! empty($submission->note_pph) && str_contains(strtoupper((string) $submission->note_pph), 'TTD') && ! $hasStamp) {
                $hasSignature = false;
            } elseif (! empty($submission->cek_dokumen) && str_contains(strtoupper((string) $submission->cek_dokumen), 'TTD')) {
                $hasSignature = false;
            } elseif ($subCnInvalid && str_contains(strtolower((string) ($submission->doc_validation['cn']['message'] ?? '')), 'tanda tangan')) {
                $hasSignature = false;
            }
        }

        $fakturMismatchSummary = ! $hasFakturMatch ? $this->formatFakturMismatchSummary($fakturComparison['mismatches']) : '';

        // 5. Determine Status Potong Purchase & Cek Dokumen
        if (! $hasSignature) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = $allDocsPresent ? 'TTD BELUM ADA' : 'TTD & '.implode(' & ', $missingDocs).' BELUM ADA';
            $keterangan = sprintf(
                'MATCH Test Program #%d (Finansial Sesuai, Dokumen Belum Ditandatangani: %s)',
                $submission->id,
                $cekDokumen
            );
        } elseif (! empty($submission->status_potong_purchase) && $submission->status_potong_purchase === 'BELUM BISA POTONG' && ! empty($submission->cek_dokumen) && $submission->cek_dokumen !== 'LENGKAP' && ! str_contains($submission->cek_dokumen, 'MATCH')) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = $submission->cek_dokumen;
            $keterangan = sprintf(
                'MATCH Test Program #%d (Dokumen Bermasalah: %s)',
                $submission->id,
                $cekDokumen
            );
        } elseif (! $hasFinancialMatch) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'SELISIH NOMINAL';
            $keterangan = sprintf(
                'SELISIH Test Program #%d (Data: Rp %s vs Test: Rp %s, Selisih: Rp %s)',
                $submission->id,
                number_format($dpNet, 0, ',', '.'),
                number_format($subNet, 0, ',', '.'),
                number_format($selisih, 0, ',', '.')
            );
        } elseif (! $hasFakturMatch) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'SELISIH NOMINAL FAKTUR';
            $keterangan = sprintf(
                'SELISIH FAKTUR Test Program #%d (%s)',
                $submission->id,
                $fakturMismatchSummary
            );
        } elseif ($hasFinancialMatch && $hasFakturMatch && $allDocsPresent) {
            $statusPurchase = 'BISA DI POTONG';
            $cekDokumen = 'LENGKAP';
            $keterangan = sprintf(
                'MATCH Test Program #%d (Finansial Sesuai: Net Pay Rp %s, Dokumen Lengkap%s)',
                $submission->id,
                number_format($dataProgram->net_pay, 0, ',', '.'),
                $isPkp ? '' : ' - NON PKP'
            );
        } else {
            $statusPurchase = 'BELUM BISA POTONG';
            $missingStr = implode(' & ', $missingDocs).' BELUM ADA';
            $cekDokumen = $missingStr;
            $keterangan = sprintf(
                'MATCH Test Program #%d (Finansial Sesuai, Dokumen Belum Lengkap: %s%s)',
                $submission->id,
                $missingStr,
                $isPkp ? ' [PKP]' : ' [NON PKP]'
            );
        }

        // Only update status and cek_dokumen if not already locked to 'SUDAH POTONG' or 'DONE TRANSFER'
        $existingStatus = (string) $dataProgram->status_potong_purchase;
        $wasTaxRejected = strtoupper(trim($existingStatus)) === DataProgram::TAX_REJECTED;
        if (! str_contains($existingStatus, 'SUDAH') && ! str_contains($existingStatus, 'DONE')) {
            if (! empty($submission->status_potong_purchase) && (str_contains((string) $submission->status_potong_purchase, 'SUDAH') || str_contains((string) $submission->status_potong_purchase, 'DONE'))) {
                $dataProgram->status_potong_purchase = $submission->status_potong_purchase;
            } elseif (($submission->status_potong_ar ?? '') === 'DONE') {
                $dataProgram->status_potong_purchase = 'SUDAH POTONG';
            } else {
                $dataProgram->status_potong_purchase = $statusPurchase;
                if ($wasTaxRejected && $statusPurchase === 'BISA DI POTONG') {
                    $dataProgram->status_potong_ar = null;
                    $dataProgram->tax_checked_at = null;
                    $dataProgram->cek_pajak_tarif = null;
                    $dataProgram->selisih = 0;
                    $dataProgram->note_pph = null;
                    $dataProgram->ket_faktur_pajak = null;
                    $dataProgram->scm_notified_at = null;
                }
            }
        }

        // Transfer status_potong_ar & tgl_potong_tf from submission if present
        if (! empty($submission->status_potong_ar) && ($force || empty($dataProgram->status_potong_ar) || $dataProgram->status_potong_ar === '-')) {
            $dataProgram->status_potong_ar = trim((string) $submission->status_potong_ar);
        }
        if (! empty($submission->tgl_potong_tf) && ($force || empty($dataProgram->tgl_potong_tf) || $dataProgram->tgl_potong_tf === '-')) {
            $dataProgram->tgl_potong_tf = trim((string) $submission->tgl_potong_tf);
        } elseif (($dataProgram->status_potong_ar === 'DONE' || $dataProgram->status_potong_purchase === 'SUDAH POTONG') && empty($dataProgram->tgl_potong_tf)) {
            $dataProgram->tgl_potong_tf = date('n/j/Y');
        }

        // Transfer note_pph from submission if present
        if (! empty($submission->note_pph) && ($force || empty($dataProgram->note_pph) || $dataProgram->note_pph === '-')) {
            $dataProgram->note_pph = trim((string) $submission->note_pph);
        }

        $dataProgram->cek_dokumen = $cekDokumen;
        // 'keterangan' (aging/manual) dan 'noted' (Refnote dari Excel) tidak boleh ditimpa hasil pencocokan;
        // catatan hasil pencocokan disimpan terpisah di 'match_note'
        $dataProgram->match_note = $keterangan;

        // Salin tanggal pengisian form (KET TGL STATUS) serta data Bank, No. Rekening, Nama Pemilik Rekening & KTP dari Form Program MSI (walau status masih belum bisa potong)
        $isMsi = $dataProgram->usesMsiFlow();
        if ($isMsi) {
            if ($force || DataProgram::isBlankReference($dataProgram->msi_ket_tgl_status)) {
                $dataProgram->msi_ket_tgl_status = $this->resolveMsiSubmissionDate($submission);
            }

            $settlement = $submission->raw_data['settlement'] ?? null;
            if (is_array($settlement) && ($settlement['method'] ?? null) === 'transfer') {
                if (filled($settlement['bank'] ?? null)) {
                    $dataProgram->bank = trim((string) $settlement['bank']);
                }
                if (filled($settlement['norek'] ?? null)) {
                    $dataProgram->norek = trim((string) $settlement['norek']);
                }
                if (filled($settlement['namrek'] ?? null)) {
                    $dataProgram->namrek = trim((string) $settlement['namrek']);
                }
                if (filled($settlement['ktp_npwp_url'] ?? null)) {
                    $dataProgram->cek_evidance = trim((string) $settlement['ktp_npwp_url']);
                }
            }
        }

        $dataProgram->save();

        if ($isMsi && $dataProgram->status_potong_purchase === 'BISA DI POTONG') {
            $this->applyMsiDirectSettlement($dataProgram, $submission);
        }

        $allFinancialMatch = $hasFinancialMatch && $hasFakturMatch;
        $reportedSelisih = ! $hasFinancialMatch ? $selisih : ($fakturComparison['max_diff'] > 0 && ! $hasFakturMatch ? $fakturComparison['max_diff'] : $selisih);

        if (! $hasSignature) {
            $matchLogStatus = ProgramReconciliationLog::STATUS_DOC_INCOMPLETE;
        } elseif (! $allFinancialMatch) {
            $matchLogStatus = ProgramReconciliationLog::STATUS_NOMINAL_MISMATCH;
        } elseif ($allDocsPresent) {
            $matchLogStatus = ProgramReconciliationLog::STATUS_MATCHED;
        } else {
            $matchLogStatus = ProgramReconciliationLog::STATUS_DOC_INCOMPLETE;
        }

        $log = ProgramReconciliationLog::create([
            'batch_id' => $batchId,
            'data_program_id' => $dataProgram->id,
            'program_submission_id' => $submission->id,
            'dealer_name' => $dataProgram->dealer_name,
            'kode_bt' => $dataProgram->kode_bt ?: $submission->id_real,
            'program_name' => $dataProgram->program_name ?: $submission->program_name,
            'status' => $matchLogStatus,
            'dp_amount' => $dpNet > 0 ? $dpNet : $dpDpp,
            'submission_amount' => $subNet > 0 ? $subNet : $subDpp,
            'selisih' => $reportedSelisih,
            'status_potong_purchase' => $dataProgram->status_potong_purchase,
            'cek_dokumen' => $dataProgram->cek_dokumen,
            'missing_docs' => $missingDocs,
            'drive_transferred' => $transferred,
            'notes' => $keterangan,
            'triggered_by' => $triggeredBy,
        ]);

        return [
            'success' => true,
            'data_program_id' => $dataProgram->id,
            'submission_id' => $submission->id,
            'status' => $dataProgram->status_potong_purchase,
            'cek_dokumen' => $dataProgram->cek_dokumen,
            'keterangan' => $dataProgram->keterangan,
            'noted' => $dataProgram->noted,
            'match_note' => $keterangan,
            'ai_note' => $keterangan,
            'drive_transferred' => $transferred,
            'selisih' => $reportedSelisih,
            'is_financial_match' => $hasFinancialMatch,
            'is_faktur_match' => $hasFakturMatch,
            'requires_agreement' => $requireAgr,
            'faktur_comparison' => $fakturComparison,
            'log_id' => $log->id,
            'match_status' => $matchLogStatus,
        ];
    }

    /**
     * Batch reconciliation for DataProgram records.
     *
     * @param  array{
     *     limit?: int,
     *     year?: string,
     *     force?: bool,
     *     only_unreconciled?: bool,
     *     search?: string,
     *     program?: string
     * }  $options
     * @return array{
     *     total_evaluated: int,
     *     matched_count: int,
     *     bisa_potong_count: int,
     *     belum_bisa_potong_count: int,
     *     selisih_count: int,
     *     drive_transferred_count: int,
     *     results: array
     * }
     */
    public function reconcileBatch(array $options = []): array
    {
        $limit = max(0, (int) ($options['limit'] ?? 100));
        $force = (bool) ($options['force'] ?? false);
        $onlyUnreconciled = (bool) ($options['only_unreconciled'] ?? false);
        $year = (string) ($options['year'] ?? '2026');

        $query = DataProgram::query();

        if ($year) {
            $query->where(function ($q) use ($year) {
                $q->where('periode', 'like', "%{$year}%")
                    ->orWhere('program_name', 'like', "%{$year}%")
                    ->orWhere('created_at', 'like', "{$year}%");
            });
        }

        if ($onlyUnreconciled) {
            $query->where(function ($q) {
                $q->whereNull('status_potong_purchase')
                    ->orWhere('status_potong_purchase', '')
                    ->orWhere('status_potong_purchase', '-')
                    ->orWhereNull('cn')
                    ->orWhere('cn', '')
                    ->orWhere('cn', '-');
            });
        }

        if (! empty($options['search'])) {
            $search = trim($options['search']);
            $query->where(function ($q) use ($search) {
                $q->where('dealer_name', 'like', "%{$search}%")
                    ->orWhere('kode_bt', 'like', "%{$search}%")
                    ->orWhere('program_name', 'like', "%{$search}%");
            });
        }

        if (! empty($options['program'])) {
            $query->where('program_name', $options['program']);
        }

        $query->orderByDesc('id');

        if ($limit > 0) {
            $query->limit($limit);
        }

        $dataPrograms = $query->get();

        if ($dataPrograms->isEmpty()) {
            return [
                'total_evaluated' => 0,
                'matched_count' => 0,
                'bisa_potong_count' => 0,
                'belum_bisa_potong_count' => 0,
                'selisih_count' => 0,
                'drive_transferred_count' => 0,
                'results' => [],
            ];
        }

        // Preload recent/analyzed submissions to avoid N+1 queries
        $subQuery = ProgramSubmission::query();
        if ($year) {
            $subQuery->where(function ($q) use ($year) {
                $q->where('submission_timestamp', 'like', "{$year}%")
                    ->orWhere('created_at', 'like', "{$year}%");
            });
        }
        $submissionsPool = $subQuery->orderByDesc('id')->get();

        $matchedCount = 0;
        $bisaPotongCount = 0;
        $belumBisaPotongCount = 0;
        $selisihCount = 0;
        $driveCount = 0;
        $results = [];
        $rowsToPush = [];

        $batchId = (string) Str::uuid();
        foreach ($dataPrograms as $dp) {
            try {
                // Auto-retry up to 3 times on transient MySQL deadlocks/locks with 100ms delay
                $res = retry(3, function () use ($dp, $force, $batchId, $submissionsPool) {
                    return $this->reconcileSingle($dp, null, $force, $batchId, 'manual_batch', $submissionsPool);
                }, 100);

                if ($res['success']) {
                    $matchedCount++;
                    if ($res['status'] === 'BISA DI POTONG') {
                        $bisaPotongCount++;
                    } else {
                        $belumBisaPotongCount++;
                    }

                    if (! $res['is_financial_match'] || ! ($res['is_faktur_match'] ?? true)) {
                        $selisihCount++;
                    }

                    if (in_array(true, $res['drive_transferred'], true)) {
                        $driveCount++;
                    }

                    $results[] = [
                        'dp_id' => $dp->id,
                        'dealer' => $dp->dealer_name,
                        'program' => $dp->program_name,
                        'sub_id' => $res['submission_id'],
                        'status' => $res['status'],
                        'cek_dokumen' => $res['cek_dokumen'],
                        'keterangan' => $res['keterangan'],
                        'drive_transferred' => $res['drive_transferred'],
                        'match_status' => $res['match_status'] ?? 'MATCHED',
                    ];

                    $rowIndex = (int) str_replace('row_', '', (string) $dp->row_hash);
                    $rowsToPush[$dp->brand.'|'.$dp->areaEnum()->value][] = [
                        'row_index' => $rowIndex > 0 ? $rowIndex : null,
                        'kode_bt' => $dp->kode_bt,
                        'dealer_name' => $dp->dealer_name,
                        'program' => $dp->program,
                        'program_name' => $dp->program_name,
                        'periode' => $dp->periode,
                        'status_potong_purchase' => $dp->status_potong_purchase,
                        'status_potong_ar' => $dp->status_potong_ar,
                        'tgl_potong_tf' => $dp->tgl_potong_tf,
                        'cek_dokumen' => $dp->cek_dokumen,
                        'keterangan' => $dp->keterangan,
                        'cn' => $dp->cn,
                        'agrement' => $dp->agrement,
                        'cek_fp' => $dp->cek_fp,
                        'no_faktur_pajak' => $dp->no_faktur_pajak,
                        'ket_faktur_pajak' => $dp->ket_faktur_pajak,
                        'noted' => $dp->noted,
                    ];
                } else {
                    $results[] = [
                        'dp_id' => $dp->id,
                        'dealer' => $dp->dealer_name,
                        'program' => $dp->program_name,
                        'sub_id' => null,
                        'status' => $res['status'],
                        'cek_dokumen' => $res['cek_dokumen'],
                        'keterangan' => $res['keterangan'],
                        'drive_transferred' => $res['drive_transferred'],
                        'match_status' => 'NO_MATCH',
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning("Gagal rekonsiliasi row ID {$dp->id}: ".$e->getMessage());
                try {
                    ProgramReconciliationLog::create([
                        'batch_id' => $batchId,
                        'data_program_id' => $dp->id,
                        'dealer_name' => $dp->dealer_name,
                        'kode_bt' => $dp->kode_bt,
                        'program_name' => $dp->program_name,
                        'status' => ProgramReconciliationLog::STATUS_ERROR,
                        'dp_amount' => (float) ($dp->net_pay ?: $dp->dpp),
                        'notes' => 'Error: '.$e->getMessage(),
                        'triggered_by' => 'manual_batch',
                    ]);
                } catch (\Throwable) {
                }
            }
        }

        $sheetPushResult = null;
        if (! empty($rowsToPush) && ! empty($options['push_to_sheet'])) {
            // Tiap brand & area dikirim ke spreadsheet Data Program masing-masing
            foreach ($rowsToPush as $scope => $areaRows) {
                [$brand, $areaValue] = explode('|', (string) $scope);
                try {
                    $sheetPushResult = app(DataProgramSyncService::class)->pushUpdatesToSpreadsheet($areaRows, null, Area::from($areaValue), $brand);
                } catch (\Throwable $e) {
                    Log::warning('Push to spreadsheet failed: '.$e->getMessage());
                }
            }
        }

        return [
            'batch_id' => $batchId,
            'total_evaluated' => $dataPrograms->count(),
            'matched_count' => $matchedCount,
            'bisa_potong_count' => $bisaPotongCount,
            'belum_bisa_potong_count' => $belumBisaPotongCount,
            'selisih_count' => $selisihCount,
            'drive_transferred_count' => $driveCount,
            'sheet_push' => $sheetPushResult,
            'results' => $results,
        ];
    }

    /**
     * Auto-reconcile a ProgramSubmission whenever it is analyzed or created.
     */
    public function reconcileFromSubmission(ProgramSubmission $submission): ?DataProgram
    {
        $subDealerNorm = $this->normalizeDealerName($submission->dealer_name);
        $subProgNorm = $this->normalizeProgramName($submission->program_name);

        if (empty($subDealerNorm)) {
            return null;
        }

        $idReal = trim((string) ($submission->id_real ?? ''));

        // Find candidate DataProgram by Kode BT or Dealer Name (hanya dalam area & brand yang sama)
        $query = DataProgram::query()->where('area', $submission->areaEnum()->value)->where('brand', $submission->brand);
        $tokens = array_filter(explode(' ', $subDealerNorm), fn ($t) => strlen($t) >= 3);

        $query->where(function ($q) use ($idReal, $submission, $tokens) {
            if (! empty($idReal) && $idReal !== '-') {
                $q->where('kode_bt', $idReal)->orWhere('id_gs', $idReal);
                $normalizedId = Dealer::normalizeKodeBt($idReal);
                if ($normalizedId && $normalizedId !== $idReal) {
                    $q->orWhere('kode_bt', $normalizedId)->orWhere('id_gs', $normalizedId);
                }
                $baseId = preg_replace('/(DSA|NPSFL|NPS)$/i', '', (string) ($normalizedId ?: $idReal));
                if (is_string($baseId) && strlen($baseId) >= 5) {
                    $q->orWhere('kode_bt', 'like', "{$baseId}%")
                        ->orWhere('id_gs', 'like', "{$baseId}%");
                }
            }
            $q->orWhere('dealer_name', 'like', "%{$submission->dealer_name}%");
            foreach ($tokens as $token) {
                $q->orWhere('dealer_name', 'like', "%{$token}%");
            }
        });

        $candidates = $query->orderByDesc('id')->limit(50)->get();

        if ($candidates->isEmpty()) {
            try {
                ProgramReconciliationLog::create([
                    'program_submission_id' => $submission->id,
                    'dealer_name' => $submission->dealer_name,
                    'kode_bt' => $submission->id_real,
                    'program_name' => $submission->program_name,
                    'status' => ProgramReconciliationLog::STATUS_NO_MATCH,
                    'submission_amount' => (float) ($submission->net_pay ?: $submission->dpp),
                    'notes' => 'Belum ditemukan data master Data Program (56 kolom) yang sesuai.',
                    'triggered_by' => 'auto_submission',
                ]);
            } catch (\Throwable) {
            }

            return null;
        }

        $bestDp = null;
        $bestScore = 0;
        $bestIsPending = false;

        foreach ($candidates as $dp) {
            $score = $this->evaluateMatchScore($dp, $submission);
            if ($score === null) {
                continue;
            }

            $statusUpper = strtoupper(trim((string) $dp->status_potong_purchase));
            $isPending = ! in_array($statusUpper, ['BISA DI POTONG', 'SUDAH POTONG', 'DONE TRANSFER'], true)
                && ! str_contains($statusUpper, 'DONE');

            if ($bestDp === null || $score > $bestScore || ($score === $bestScore && $isPending && ! $bestIsPending)) {
                $bestScore = $score;
                $bestDp = $dp;
                $bestIsPending = $isPending;
            }
        }

        if ($bestDp) {
            $this->reconcileSingle($bestDp, $submission, false, null, 'auto_submission');

            // Push updated row directly to Google Spreadsheet master if configured
            try {
                $rowIndex = (int) str_replace('row_', '', (string) $bestDp->row_hash);
                app(DataProgramSyncService::class)->pushUpdatesToSpreadsheet(area: $bestDp->areaEnum(), brand: $bestDp->brand, rowsToUpdate: [[
                    'row_index' => $rowIndex > 0 ? $rowIndex : null,
                    'kode_bt' => $bestDp->kode_bt,
                    'dealer_name' => $bestDp->dealer_name,
                    'program' => $bestDp->program,
                    'program_name' => $bestDp->program_name,
                    'periode' => $bestDp->periode,
                    'status_potong_purchase' => $bestDp->status_potong_purchase,
                    'status_potong_ar' => $bestDp->status_potong_ar,
                    'tgl_potong_tf' => $bestDp->tgl_potong_tf,
                    'cek_dokumen' => $bestDp->cek_dokumen,
                    'keterangan' => $bestDp->keterangan,
                    'cn' => $bestDp->cn,
                    'agrement' => $bestDp->agrement,
                    'cek_fp' => $bestDp->cek_fp,
                    'no_faktur_pajak' => $bestDp->no_faktur_pajak,
                    'ket_faktur_pajak' => $bestDp->ket_faktur_pajak,
                    'noted' => $bestDp->noted,
                ]]);
            } catch (\Throwable $e) {
                Log::warning('Push single reconciliation to spreadsheet failed: '.$e->getMessage());
            }

            return $bestDp;
        }

        try {
            ProgramReconciliationLog::create([
                'program_submission_id' => $submission->id,
                'dealer_name' => $submission->dealer_name,
                'kode_bt' => $submission->id_real,
                'program_name' => $submission->program_name,
                'status' => ProgramReconciliationLog::STATUS_NO_MATCH,
                'submission_amount' => (float) ($submission->net_pay ?: $submission->dpp),
                'notes' => 'Kandidat Data Program ditemukan tetapi kriteria (Region/BT/Finansial) tidak cocok.',
                'triggered_by' => 'auto_submission',
            ]);
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * In MSI, when the form already chose Potong or Transfer, record the method and route to Tim Pajak first (to verify
     * PPN & PPh) before forwarding to AR or SCM.
     */
    protected function applyMsiDirectSettlement(DataProgram $dp, ProgramSubmission $submission): void
    {
        $settlement = $submission->raw_data['settlement'] ?? null;
        $method = is_array($settlement) ? ($settlement['method'] ?? null) : null;
        if (! in_array($method, ['potong', 'transfer'], true)) {
            return;
        }

        $arUpper = strtoupper(trim((string) $dp->status_potong_ar));
        $purchaseUpper = strtoupper(trim((string) $dp->status_potong_purchase));
        if (
            in_array($purchaseUpper, ['SUDAH POTONG', DataProgram::DONE_TRANSFER], true)
            || in_array($arUpper, ['DEALER SETUJU (PROSES AR)', DataProgram::TRANSFER_APPROVED, 'DONE', 'SUDAH POTONG', DataProgram::DONE_TRANSFER], true)
        ) {
            return;
        }

        $whatsApp = app(WhatsAppService::class);

        if ($method === 'potong') {
            $dp->update([
                'tf_status' => 'POTONG',
            ]);
            if (! ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::APPROVED)->exists()) {
                ProgramApprovalLog::record(
                    $dp,
                    ProgramApprovalLog::APPROVED,
                    actor: 'Form Program',
                    note: 'Potong tagihan (dipilih di Form Program — menunggu cek Pajak)',
                    submission: $submission,
                );
            }
        } else {
            $ktpUrl = trim((string) ($settlement['ktp_npwp_url'] ?? ''));
            $dp->update([
                'tf_status' => 'TF',
                'bank' => trim((string) ($settlement['bank'] ?? '')),
                'norek' => trim((string) ($settlement['norek'] ?? '')),
                'namrek' => trim((string) ($settlement['namrek'] ?? '')),
                'cek_evidance' => $ktpUrl !== '' ? $ktpUrl : $dp->cek_evidance,
            ]);
            if (! ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::TRANSFER_APPROVED)->exists()) {
                ProgramApprovalLog::record(
                    $dp,
                    ProgramApprovalLog::TRANSFER_APPROVED,
                    actor: 'Form Program',
                    note: "Transfer ke {$dp->bank} {$dp->norek} a.n. {$dp->namrek} (menunggu cek Pajak)",
                    submission: $submission,
                );
            }
        }

        $latestTaxNotifiedId = ProgramApprovalLog::query()
            ->where('data_program_id', $dp->id)
            ->where('event', ProgramApprovalLog::TAX_NOTIFIED)
            ->where('success', true)
            ->max('id');
        $latestTaxRejectedId = ProgramApprovalLog::query()
            ->where('data_program_id', $dp->id)
            ->where('event', ProgramApprovalLog::TAX_REJECTED)
            ->max('id');

        $alreadyTaxNotified = $latestTaxNotifiedId !== null
            && ($latestTaxRejectedId === null || $latestTaxNotifiedId > $latestTaxRejectedId);

        if (! $alreadyTaxNotified) {
            try {
                $taxNotification = $whatsApp->sendDataProgramTaxCheckNotification($dp);
            } catch (\Throwable $e) {
                $taxNotification = ['success' => false, 'message' => $e->getMessage()];
            }

            if ($taxNotification['success'] ?? false) {
                $dp->forceFill(['tax_notified_at' => now()])->save();
            } else {
                Log::warning("Gagal auto-forward WA cek pajak untuk DataProgram ID {$dp->id}: ".($taxNotification['message'] ?? 'Unknown error'));
            }

            ProgramApprovalLog::record(
                $dp,
                ProgramApprovalLog::TAX_NOTIFIED,
                (bool) ($taxNotification['success'] ?? false),
                actor: ProgramApprovalLog::AUTOMATIC,
                recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::TAX),
                note: $taxNotification['message'] ?? null,
                submission: $submission,
            );
        }
    }

    /**
     * Format a Form Program submission timestamp ("d/m/Y H:i:s" or created_at) as MSI's M/d/Y grid date.
     */
    private function resolveMsiSubmissionDate(ProgramSubmission $submission): string
    {
        $raw = trim((string) $submission->submission_timestamp);
        if ($raw !== '') {
            foreach (['d/m/Y H:i:s', 'd/m/Y', 'Y-m-d H:i:s', 'Y-m-d'] as $format) {
                try {
                    return Carbon::createFromFormat($format, $raw)->format('n/j/Y');
                } catch (\Throwable) {
                }
            }
        }

        return ($submission->created_at ?? now())->format('n/j/Y');
    }
}

<?php

namespace App\Services;

use App\Models\DataProgram;
use App\Models\Draft;

class InvoiceCalculator
{
    /**
     * Calculate tax and payments based on Excel formulas.
     */
    public function calculateFromValues(float $supportAmount, ?string $pphType, ?string $npwpType = null): array
    {
        $pphRate = $this->determinePphRate($pphType);

        // DPP Calculation
        $normalizedPphType = strtoupper(trim((string) $pphType));
        $normalizedNpwpType = strtoupper(trim((string) $npwpType));

        if ($normalizedPphType === 'REFUND' || $normalizedNpwpType === 'REFUND') {
            return [
                'support_amount' => (float) round($supportAmount, 2),
                'pph_rate' => 0.0,
                'dpp' => 0.0,
                'dpp_lain' => 0.0,
                'ppn' => 0.0,
                'pph' => 0.0,
                'netpay' => (float) round($supportAmount, 0),
            ];
        }

        if ($normalizedPphType === 'BONUS' || $normalizedNpwpType === 'BONUS') {
            $pphRate = 0.15;
            $dpp = $supportAmount;
        } else {
            if ($this->isPp55($normalizedNpwpType, $normalizedPphType)) {
                $pphRate = 0.005;
            }
            $dpp = (float) round($supportAmount / 1.11, 0);
        }

        // DPP Lain Calculation
        if ($this->isDppLainEligible($npwpType, $pphType)) {
            $dppLain = (float) round(($dpp * 11) / 12, 0);
        } else {
            $dppLain = 0.0;
        }

        // PPN (12% of DPP Lain)
        $ppn = (float) round($dppLain * 0.12, 0);

        // PPh (Tarif PPh of DPP)
        $pph = (float) round($dpp * $pphRate, 0);

        // Netpay (DPP + PPN - PPh)
        $netpay = (float) round($dpp + $ppn - $pph, 0);

        return [
            'support_amount' => (float) round($supportAmount, 2),
            'pph_rate' => $pphRate,
            'dpp' => $dpp,
            'dpp_lain' => $dppLain,
            'ppn' => $ppn,
            'pph' => $pph,
            'netpay' => $netpay,
        ];
    }

    /**
     * Calculate based on a Draft model.
     */
    public function calculate(Draft $draft): array
    {
        return $this->calculateFromValues(
            (float) $draft->support_amount,
            $draft->pph_type,
            $draft->npwp_type
        );
    }

    /**
     * Determine PPh Rate based on rules.
     * BADAN       = 2%
     * BADAN NON   = 2%
     * PRIBADI     = 2.5%
     * BONUS       = 15%
     * Default     = 2.5%
     */
    public function determinePphRate(?string $pphType): float
    {
        $type = strtoupper(trim((string) $pphType));

        // If numeric like 0.005, 0.02 or 0.025
        if (is_numeric($type)) {
            $val = (float) $type;
            if ($val == 0.5) {
                return 0.005;
            }
            if ($val > 0 && $val < 1) {
                return $val;
            }
            if ($val == 2) {
                return 0.02;
            }
            if ($val == 15) {
                return 0.15;
            }
            if ($val == 2.5) {
                return 0.025;
            }
        }

        return match ($type) {
            'REFUND', '0%', '0' => 0.0,
            'PP.55', 'PP 55', 'PP55', 'PKP PP.55', 'PKP PP 55', 'PKP PP55', 'BADAN PP.55', 'BADAN PP 55', 'BADAN PP55', 'PPH FINAL', 'PPH FINAL 0,5%', 'PPH FINAL 0.5%', '0.5%', '0,5%', '0.005', '0,005' => 0.005,
            'BADAN', 'BADAN NON', 'NON PKP BADAN', 'BADAN NON PKP', 'PPH 23 2%', '2%', '2', '0.02', '0,02' => 0.02,
            'BONUS', 'PPH 23 15%', '15%', '15', '0.15', '0,15' => 0.15,
            'PRIBADI', 'PKP PRIBADI', 'PRIBADI PKP', 'NON PKP', 'PPH 21 2,5%', 'PPH 21 2.5%', '2.5%', '2,5%', '0.025', '0,025' => 0.025,
            default => 0.025,
        };
    }

    /**
     * Check whether the given NPWP / PPh type represents PKP PP.55 (PPh Final 0.5%, without PPN / DPP Lain).
     */
    public function isPp55(?string $npwpType, ?string $pphType = null): bool
    {
        $combined = strtoupper(trim((string) $npwpType.' '.(string) $pphType));

        return str_contains($combined, 'PP.55')
            || str_contains($combined, 'PP 55')
            || str_contains($combined, 'PP55')
            || str_contains($combined, 'PPH FINAL');
    }

    /**
     * Check if customer/tax qualifies for DPP Lain (BADAN or PRIBADI PKP).
     */
    public function isDppLainEligible(?string $npwpType, ?string $pphType): bool
    {
        $npwp = strtoupper(trim((string) $npwpType));
        $pph = strtoupper(trim((string) $pphType));

        if (in_array($npwp, ['BONUS', 'REFUND'], true) || in_array($pph, ['BONUS', 'REFUND'], true)) {
            return false;
        }

        if ($this->isPp55($npwp, $pph)) {
            return false;
        }

        $isNonPkp = str_contains($npwp, 'NON PKP')
            || str_contains($npwp, 'NON-PKP')
            || str_contains($npwp, 'NON NPWP')
            || str_contains($npwp, 'BADAN NON')
            || $npwp === 'NON';
        if ($isNonPkp) {
            return false;
        }

        $isPphNonPkp = str_contains($pph, 'NON PKP')
            || str_contains($pph, 'NON-PKP')
            || str_contains($pph, 'NON NPWP')
            || str_contains($pph, 'BADAN NON')
            || $pph === 'NON';

        if (str_contains($npwp, 'BADAN') || str_contains($npwp, 'PKP')) {
            return true;
        }

        if (! $isPphNonPkp && (str_contains($pph, 'BADAN') || str_contains($pph, 'PKP'))) {
            return true;
        }

        return false;
    }

    /**
     * Compare Excel values stored on Draft vs System calculation.
     */
    public function compare(Draft $draft): array
    {
        $calculated = $this->calculate($draft);

        $fields = ['dpp', 'dpp_lain', 'ppn', 'pph', 'netpay'];
        $comparison = [];
        $allMatch = true;

        foreach ($fields as $field) {
            $excelVal = (float) $draft->{$field};
            $systemVal = (float) $calculated[$field];
            $diff = round(abs($excelVal - $systemVal), 2);
            $isMatch = ($diff < 1.0); // allow fractional rounding tolerance < 1

            if (! $isMatch) {
                $allMatch = false;
            }

            $comparison[$field] = [
                'excel' => $excelVal,
                'system' => $systemVal,
                'diff' => $diff,
                'status' => $isMatch ? 'MATCH' : 'DIFFERENT',
            ];
        }

        return [
            'is_matched' => $allMatch,
            'fields' => $comparison,
            'calculated' => $calculated,
        ];
    }

    /**
     * Resolve updated tax categories (canonicalizing MSI presets such as PKP -> BONUS) and financial figures
     * for an edited Draft or Invoice, recalculating via system rules when inputs changed or requested.
     *
     * @param  array<string, mixed>  $validated
     * @param  array{npwp_type: ?string, pph_type: ?string, support_amount: float|string|null, dpp: float|string|null, dpp_lain: float|string|null, ppn: float|string|null, pph: float|string|null, netpay: float|string|null}  $current
     * @return array{npwp_type: ?string, pph_type: ?string, support_amount: float, dpp: float, dpp_lain: float, ppn: float, pph: float, netpay: float}
     */
    public function resolveUpdatedTaxValues(array $validated, array $current, bool $isLegacy, bool $hasExplicitBreakdown): array
    {
        $npwpType = array_key_exists('npwp_type', $validated)
            ? strtoupper(trim((string) $validated['npwp_type']))
            : (string) ($current['npwp_type'] ?? '');
        $pphType = array_key_exists('pph_type', $validated)
            ? strtoupper(trim((string) $validated['pph_type']))
            : (string) ($current['pph_type'] ?? '');

        if ($spec = DataProgram::resolveMsiTaxSpec($npwpType, array_key_exists('pph_type', $validated) ? $pphType : null)) {
            if (! $isLegacy || in_array($spec['category'], ['BONUS', 'REFUND'], true)) {
                $npwpType = $spec['npwp_type'];
                $currentPphUpper = strtoupper(trim((string) ($current['pph_type'] ?? '')));
                if (! array_key_exists('pph_type', $validated) || $pphType === '' || $pphType === $currentPphUpper) {
                    $pphType = $spec['pph_type'];
                }
            }
        }

        $fallbackSupport = (float) ($current['support_amount'] ?? 0) > 0
            ? (float) $current['support_amount']
            : ((float) ($current['dpp'] ?? 0) + (float) ($current['ppn'] ?? 0));

        $supportAmount = array_key_exists('support_amount', $validated) && $validated['support_amount'] !== null
            ? (float) $validated['support_amount']
            : $fallbackSupport;

        $taxInputChanged = array_key_exists('npwp_type', $validated)
            || array_key_exists('pph_type', $validated)
            || array_key_exists('support_amount', $validated);

        $shouldRecalculate = (bool) ($validated['recalculate'] ?? false)
            || ($taxInputChanged && ! $hasExplicitBreakdown);

        $calc = $this->calculateFromValues($supportAmount, $pphType, $npwpType);

        $pick = static fn (string $key): float => $shouldRecalculate
            ? (float) $calc[$key]
            : (array_key_exists($key, $validated) && $validated[$key] !== null ? (float) $validated[$key] : (float) ($current[$key] ?? 0));

        return [
            'npwp_type' => $npwpType !== '' ? $npwpType : null,
            'pph_type' => $pphType !== '' ? $pphType : null,
            'support_amount' => $supportAmount,
            'dpp' => $pick('dpp'),
            'dpp_lain' => $pick('dpp_lain'),
            'ppn' => $pick('ppn'),
            'pph' => $pick('pph'),
            'netpay' => $pick('netpay'),
        ];
    }
}

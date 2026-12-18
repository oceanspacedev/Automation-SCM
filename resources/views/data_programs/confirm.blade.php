@extends('data_programs.layout')

@section('title', 'Konfirmasi Klaim Program')
@section('card_width', $role === 'pajak' ? 'max-w-2xl' : 'max-w-lg')
@section('tag', match ($role) { 'ar' => 'Tim AR', 'pajak' => 'Tim Pajak', 'scm' => 'Tim SCM', default => 'Telemarketing' })
@section('footer', 'Keputusan tersimpan dan tersinkron otomatis ke Google Spreadsheet master')

@php
    $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
    // Tarif PPh 0.025 ditampilkan 2,5%
    $tarif = is_numeric($dp->trf_pph) && (float) $dp->trf_pph > 0 && (float) $dp->trf_pph < 1
        ? str_replace('.', ',', rtrim(rtrim(number_format((float) $dp->trf_pph * 100, 2, '.', ''), '0'), '.')).'%'
        : $dp->trf_pph;
    $pphDisplay = (int) $dp->company_id !== 1
        ? $dp->msiPphDisplay()
        : ['label' => 'PPh', 'amount' => (float) ($dp->nilai_pph ?? 0), 'rate' => null];
    $periode = preg_replace('/^periode\s+/i', '', (string) $dp->periode);
    $program = $dp->program_name ?: $dp->program;
    $transfer = $dp->isTransfer();

    $stage ??= app(\App\Services\ProgramApprovalFlow::class)->stage($dp);
    $settled = in_array($stage, ['cut', 'tax_checked'], true);
    $isMsi = (int) $dp->company_id !== 1;
    $isPkp ??= app(\App\Services\ProgramReconciliationService::class)->isPkp($dp);
    $isCvTopPkp = ! $isMsi && $isPkp;
    $isPreSettlementMsi = $isMsi && ! $settled;
    $taxCanAct = in_array($stage, ['waiting_tax', 'waiting_telemarketing', 'cut', 'tax_checked'], true);
    $canAct = match ($role) {
        'pajak' => $taxCanAct,
        'ar' => $stage === 'approved',
        'scm' => $stage === 'awaiting_transfer' && filled($dp->bank) && filled($dp->norek) && filled($dp->namrek),
        default => ! $settled,
    };

    $npwpDisplay = collect([
        filled($dp->npwp) && trim((string) $dp->npwp) !== '-' ? trim((string) $dp->npwp) : null,
        filled($dp->nama_npwp) && trim((string) $dp->nama_npwp) !== '-' ? trim((string) $dp->nama_npwp) : null,
    ])->filter()->implode(' · ');

    $taxCells = $role === 'pajak' ? [
        ['label' => 'DPP', 'value' => $rupiah($dp->dpp)],
        ['label' => 'DPP Lainnya', 'value' => $rupiah($dp->dpp_lain)],
        ['label' => 'PPN', 'value' => $rupiah($dp->ppn)],
        ['label' => $pphDisplay['label'], 'value' => $rupiah($pphDisplay['amount'])],
    ] : [];

    $rows = match ($role) {
        'pajak' => [
            ['label' => 'Program', 'value' => $program, 'sub' => $periode],
            ['label' => 'Net Pay', 'value' => $rupiah($dp->net_pay), 'strong' => true],
            ['label' => 'Wajib Pajak', 'value' => $dp->wajib_pajak, 'sub' => $pphDisplay['rate'] ?: $tarif],
            ...(! $isMsi || filled($dp->no_faktur_pajak) ? [['label' => 'No. Faktur Pajak', 'value' => $dp->no_faktur_pajak ?: '-']] : []),
            ...($isPreSettlementMsi
                ? [['label' => 'Metode Pencairan', 'value' => $transfer ? 'Transfer Tim SCM' : 'Potong Tagihan AR']]
                : ($settled
                    ? [['label' => $transfer ? 'Tgl / No. Ref' : ($isMsi ? 'Tgl / Ref CN' : 'Tgl / No. Bayar'), 'value' => trim(($dp->tgl_potong_tf ?: '-').' / '.($transfer ? ($dp->no_pembayaran ?: '-') : ($isMsi ? ($dp->msi_no_referensi_cn ?: ($dp->no_pembayaran ?: '-')) : ($dp->no_pembayaran ?: '-'))))]]
                    : [])),
            ...($npwpDisplay !== '' ? [['label' => 'NPWP', 'value' => $npwpDisplay]] : []),
        ],
        'scm' => [
            ['label' => 'Program', 'value' => $program, 'sub' => $periode, 'wide' => true],
            ['label' => 'Nominal Transfer', 'value' => $rupiah($dp->net_pay), 'strong' => true],
            ['label' => 'Bank', 'value' => $dp->bank],
            ['label' => 'No. Rekening', 'value' => $dp->norek],
            ['label' => 'Atas Nama', 'value' => $dp->namrek, 'wide' => true],
        ],
        default => [
            ['label' => 'Program', 'value' => $program, 'sub' => $periode, 'wide' => true],
            ['label' => 'Nominal Potongan', 'value' => $rupiah($dp->net_pay), 'strong' => true],
            ...((int) $dp->company_id !== 1 ? [['label' => $pphDisplay['label'], 'value' => $rupiah($pphDisplay['amount'])]] : []),
            ['label' => 'Status Dokumen', 'value' => $dp->cek_dokumen ?: 'LENGKAP'],
        ],
    };
    if (! in_array($role, ['pajak', 'scm', 'ar'], true)) {
        $rows[1]['label'] = 'Nominal Klaim';
    }

    // Aksi tautan ini hanya tampil di tahap yang diterima controller (tautan lama tidak memproses klaim dua kali)
    $blockedNote = match (true) {
        $canAct, $settled && $role !== 'pajak' => null,
        $role === 'ar' && $stage === 'awaiting_transfer' => 'Klaim ini dialihkan ke transfer lewat Tim SCM, jadi tidak perlu dipotong.',
        $role === 'ar' && $stage === 'waiting_tax' => 'Klaim ini sedang menunggu pengecekan PPN & PPh oleh Tim Pajak sebelum diteruskan ke Tim AR.',
        $role === 'scm' && $stage === 'awaiting_transfer' => 'Rekening dealer belum lengkap. Minta telemarketing mengisinya lewat tautan WA klaim ini.',
        $role === 'scm' && $stage === 'waiting_tax' => 'Klaim ini sedang menunggu pengecekan PPN & PPh oleh Tim Pajak sebelum diteruskan ke Tim SCM.',
        $role === 'scm' && $stage === 'approved' => 'Klaim ini dipotong lewat AR, jadi tidak perlu ditransfer.',
        $role === 'pajak' && $stage === 'tax_rejected' => 'Klaim ini telah ditolak oleh Tim Pajak dan menunggu pengajuan ulang. Setelah diajukan ulang, status akan kembali ke DICEK PAJAK.',
        $role === 'pajak' => 'Klaim ini sedang ditawarkan ke dealer / diproses AR atau SCM, cek pajak lanjutan tersedia setelah klaim selesai.',
        default => 'Klaim ini belum menunggu konfirmasi dari tautan ini.',
    };

    $inputClass = 'w-full h-9 px-3 text-sm bg-white text-gray-900 placeholder:text-gray-400 border rounded-[10px] focus:outline-none focus:ring-1 focus:ring-[#1769e0] focus:border-[#1769e0] transition-colors';
    // Satu warna aksen (biru logo SCM) untuk aksi utama di semua peran; fokus keyboard terlihat
    $buttonClass = 'w-full h-10 px-4 rounded-[10px] text-sm font-medium transition-colors cursor-pointer focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#1769e0]';
@endphp

@section('content')
    <div>
        <h1 class="text-base font-medium leading-6 text-gray-950">
            @if($role === 'pajak')
                @if($isPreSettlementMsi)
                    Cek pajak (PPN &amp; PPh) sebelum diteruskan ke Tim {{ $transfer ? 'SCM' : 'AR' }}
                @else
                    {{ $settled ? 'Cek pajak klaim yang sudah '.($transfer ? 'ditransfer' : 'dipotong') : 'Cek pajak klaim program (PPN & PPh)' }}
                @endif
            @elseif($role === 'ar')
                Konfirmasi pemotongan piutang (AR)
            @elseif($role === 'scm')
                Konfirmasi transfer klaim
            @else
                Konfirmasi klaim program dealer
            @endif
        </h1>
        <p class="mt-1 text-sm leading-5 text-gray-500">
            @if($role === 'pajak')
                @if($isPreSettlementMsi)
                    Verifikasi PPN &amp; PPh klaim terlebih dahulu, lalu simpan untuk diteruskan ke Tim {{ $transfer ? 'SCM' : 'AR' }}
                @elseif($isCvTopPkp)
                    Cek PPh &amp; PPN-nya, lalu isi Cek Pajak (PPh), Cek PPN, Selisih, serta Note PPh &amp; Note PPN
                @else
                    Cek PPh-nya, lalu isi Cek Pajak, Selisih, dan Note PPh
                @endif
            @elseif($role === 'ar')
                Konfirmasi bila pemotongan saldo sudah diproses pada invoice order dealer
            @elseif($role === 'scm')
                Konfirmasi bila saldo insentif sudah ditransfer ke rekening dealer
            @else
                Apakah dealer setuju saldo insentif klaim ini dipotong pada order pembeliannya, atau ditransfer?
            @endif
        </p>
    </div>

    @if($role === 'pajak')
        @if($stage === 'tax_rejected')
            <p class="rounded-[10px] px-4 py-3 bg-rose-50 text-xs text-rose-800 leading-5">
                Klaim ini berstatus <strong>REJECT &amp; AJUKAN ULANG</strong>. Menunggu perbaikan / pengajuan ulang agar kembali masuk tahap <strong>DICEK PAJAK</strong>.
            </p>
        @elseif($dp->tax_checked_at)
            <p class="rounded-[10px] px-4 py-3 bg-emerald-50 text-xs text-emerald-800 leading-5">
                Sudah dicek pada {{ $dp->tax_checked_at->format('d/m/Y H:i') }} WIB. Simpan lagi bila ingin mengubah isinya.
            </p>
        @endif
    @elseif($dp->status_potong_purchase === 'SUDAH POTONG')
        <p class="rounded-[10px] px-4 py-3 bg-emerald-50 text-xs text-emerald-800 leading-5">
            Klaim ini sudah selesai dipotong pada tanggal {{ $dp->tgl_potong_tf ?: 'sebelumnya' }}.
        </p>
    @elseif($dp->status_potong_purchase === \App\Models\DataProgram::DONE_TRANSFER)
        <p class="rounded-[10px] px-4 py-3 bg-emerald-50 text-xs text-emerald-800 leading-5">
            Klaim ini sudah ditransfer pada tanggal {{ $dp->tgl_potong_tf ?: 'sebelumnya' }}.
        </p>
    @elseif($dp->status_potong_ar === 'DEALER SETUJU (PROSES AR)' && $role !== 'ar')
        <p class="rounded-[10px] px-4 py-3 bg-gray-50 text-xs text-gray-700 leading-5">
            Pengajuan ini sudah disetujui sebelumnya dan telah diteruskan ke Tim AR.
        </p>
    @elseif($dp->status_potong_ar === \App\Models\DataProgram::TRANSFER_APPROVED && $role !== 'scm')
        <p class="rounded-[10px] px-4 py-3 bg-gray-50 text-xs text-gray-700 leading-5">
            Pengajuan ini sudah disetujui untuk ditransfer dan telah diteruskan ke Tim SCM.
        </p>
    @endif

    @include('data_programs.partials.claim', [
        'status' => $isMsi
            ? [
                'label' => app(\App\Services\ProgramApprovalFlow::class)->msiApprovalLabel($dp) ?: 'DICEK PAJAK',
                'tone' => $stage === 'tax_rejected' ? 'rose' : ($stage === 'waiting_tax' ? 'amber' : 'emerald'),
            ]
            : ['label' => $dp->status_potong_purchase ?: 'BISA DI POTONG', 'tone' => 'emerald'],
        'rows' => $rows,
        'taxCells' => $taxCells,
        'documents' => $documents,
        'compact' => $role === 'pajak',
    ])

    @if($blockedNote)
        <p class="rounded-[10px] px-4 py-3 bg-gray-50 text-xs text-gray-700 leading-5">{{ $blockedNote }}</p>
    @endif

    @if($canAct)
    <form method="POST" action="{{ request()->fullUrl() }}" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="role" value="{{ $role }}">

        @if($role === 'pajak')
            <div class="space-y-3">
                <div class="grid grid-cols-1 {{ (int) $dp->company_id !== 1 ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }} gap-2.5">
                    @if((int) $dp->company_id !== 1)
                        <div>
                            <label for="cek_ppn" class="block text-xs font-medium text-gray-700 mb-1">Cek PPN</label>
                            <input type="text" id="cek_ppn" name="cek_ppn" maxlength="100" autocomplete="off"
                                   value="{{ old('cek_ppn', $dp->ket_faktur_pajak) }}"
                                   placeholder="mis. FP SESUAI"
                                   class="{{ $inputClass }} {{ $errors->has('cek_ppn') ? 'border-red-400' : 'border-gray-200' }}">
                            @error('cek_ppn')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    <div>
                        <label for="cek_pajak_tarif" class="block text-xs font-medium text-gray-700 mb-1">{{ (int) $dp->company_id !== 1 ? 'Cek PPh' : 'Cek Pajak' }}</label>
                        <input type="text" id="cek_pajak_tarif" name="cek_pajak_tarif" required maxlength="100" autocomplete="off"
                               value="{{ old('cek_pajak_tarif', $dp->cek_pajak_tarif) }}"
                               placeholder="mis. {{ number_format((float) ($dp->nilai_pph ?? 0), 0, ',', '.') }}"
                               class="{{ $inputClass }} {{ $errors->has('cek_pajak_tarif') ? 'border-red-400' : 'border-gray-200' }}">
                        @error('cek_pajak_tarif')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="selisih" class="block text-xs font-medium text-gray-700 mb-1">Selisih <span class="font-normal text-gray-400">(otomatis)</span></label>
                        <input type="text" id="selisih" name="selisih" inputmode="decimal" maxlength="30" autocomplete="off"
                               value="{{ old('selisih', $dp->tax_checked_at || $dp->selisih ? number_format((float) $dp->selisih, 0, ',', '.') : '') }}"
                               placeholder="mis. 0"
                               class="{{ $inputClass }} {{ $errors->has('selisih') ? 'border-red-400' : 'border-gray-200' }}">
                        @error('selisih')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div>
                    <label for="note_pph" class="block text-xs font-medium text-gray-700 mb-1">Note PPh</label>
                    <input type="text" id="note_pph" name="note_pph" maxlength="255" autocomplete="off"
                           value="{{ old('note_pph', $dp->note_pph) }}"
                           placeholder="mis. OK, kurang potong, salah tarif"
                           class="{{ $inputClass }} {{ $errors->has('note_pph') ? 'border-red-400' : 'border-gray-200' }}">
                    @error('note_pph')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                @if($isCvTopPkp)
                    <div class="pt-3 border-t border-gray-100 space-y-3">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                                <label for="cek_ppn" class="block text-xs font-medium text-gray-700 mb-1">Cek PPN</label>
                                <input type="text" id="cek_ppn" name="cek_ppn" maxlength="100" autocomplete="off"
                                       value="{{ old('cek_ppn', $dp->cek_ppn) }}"
                                       placeholder="mis. {{ number_format((float) ($dp->ppn ?? 0), 0, ',', '.') }}"
                                       class="{{ $inputClass }} {{ $errors->has('cek_ppn') ? 'border-red-400' : 'border-gray-200' }}">
                                @error('cek_ppn')
                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="selisih_ppn" class="block text-xs font-medium text-gray-700 mb-1">Selisih PPN <span class="font-normal text-gray-400">(otomatis)</span></label>
                                <input type="text" id="selisih_ppn" name="selisih_ppn" inputmode="decimal" maxlength="30" autocomplete="off"
                                       value="{{ old('selisih_ppn', $dp->selisih_ppn !== null ? number_format((float) $dp->selisih_ppn, 0, ',', '.') : '') }}"
                                       placeholder="mis. 0"
                                       class="{{ $inputClass }} {{ $errors->has('selisih_ppn') ? 'border-red-400' : 'border-gray-200' }}">
                                @error('selisih_ppn')
                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <div>
                            <label for="note_ppn" class="block text-xs font-medium text-gray-700 mb-1">Note PPN</label>
                            <input type="text" id="note_ppn" name="note_ppn" maxlength="255" autocomplete="off"
                                   value="{{ old('note_ppn', $dp->note_ppn) }}"
                                   placeholder="mis. OK, faktur sesuai, selisih PPN"
                                   class="{{ $inputClass }} {{ $errors->has('note_ppn') ? 'border-red-400' : 'border-gray-200' }}">
                            @error('note_ppn')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                @endif

                <button type="submit" name="action" value="cek_pajak" id="btn-submit-cek-pajak"
                        class="{{ $buttonClass }} bg-[#1769e0] hover:bg-[#1257c2] text-white">
                    {{ $isPreSettlementMsi ? 'Simpan cek pajak & teruskan ke Tim '.($transfer ? 'SCM' : 'AR') : 'Simpan cek pajak' }}
                </button>

                @if($isPreSettlementMsi && $stage === 'waiting_tax')
                <!-- Pilihan tolak & minta ajukan ulang khusus PT MSI saat cek pajak -->
                <div class="pt-3 border-t border-gray-100">
                    <button type="button" id="btn-toggle-tolak" onclick="toggleTolakForm()"
                            class="w-full text-center text-xs text-rose-700 hover:text-rose-800 font-medium py-1.5 transition-colors cursor-pointer">
                        Ada kendala dokumen / pajak? Tolak &amp; minta ajukan ulang
                    </button>
                    <div id="form-tolak" class="{{ $errors->has('alasan_tolak') ? '' : 'hidden' }} mt-2 p-3 bg-rose-50 rounded-[10px] border border-rose-200 space-y-3">
                        <div>
                            <label for="alasan_tolak" class="block text-xs font-medium text-rose-950 mb-1">
                                Alasan Penolakan <span class="text-rose-600">*</span>
                            </label>
                            <textarea id="alasan_tolak" name="alasan_tolak" rows="2" maxlength="500"
                                      placeholder="mis. Faktur pajak belum sesuai / nominal PPh atau PPN keliru"
                                      class="w-full p-2.5 text-xs bg-white text-gray-900 border border-rose-300 rounded-[8px] focus:outline-none focus:ring-1 focus:ring-rose-500">{{ old('alasan_tolak') }}</textarea>
                            @error('alasan_tolak')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="flex items-center justify-end gap-2">
                            <button type="button" onclick="toggleTolakForm(false)"
                                    class="h-8 px-3 text-xs bg-white text-gray-700 border border-gray-200 rounded-[8px] hover:bg-gray-50">
                                Batal
                            </button>
                            <button type="submit" name="action" value="tolak_pajak" formnovalidate
                                    class="h-8 px-3 text-xs font-medium bg-rose-600 hover:bg-rose-700 text-white rounded-[8px] transition-colors cursor-pointer">
                                Konfirmasi Tolak &amp; Ajukan Ulang
                            </button>
                        </div>
                    </div>
                </div>
                @endif

                @if($settled)
                <!-- Pilihan kembalikan ke AR bila dokumen/nominal bermasalah (khusus klaim yang sudah dipotong AR) -->
                <div class="pt-3 border-t border-gray-100">
                    <button type="button" id="btn-toggle-kembalikan" onclick="toggleKembalikanForm()"
                            class="w-full text-center text-xs text-amber-700 hover:text-amber-800 font-medium py-1.5 transition-colors cursor-pointer">
                        Ada kendala dokumen / selisih? Kembalikan ke Tim AR
                    </button>
                    <div id="form-kembalikan" class="{{ $errors->has('alasan_kembali') ? '' : 'hidden' }} mt-2 p-3 bg-amber-50 rounded-[10px] border border-amber-200 space-y-3">
                        <div>
                            <label for="alasan_kembali" class="block text-xs font-medium text-amber-950 mb-1">
                                Alasan Pengembalian ke AR <span class="text-rose-600">*</span>
                            </label>
                            <textarea id="alasan_kembali" name="alasan_kembali" rows="2" maxlength="500"
                                      placeholder="mis. Faktur pajak tidak valid / nominal potong keliru"
                                      class="w-full p-2.5 text-xs bg-white text-gray-900 border border-amber-300 rounded-[8px] focus:outline-none focus:ring-1 focus:ring-amber-500">{{ old('alasan_kembali') }}</textarea>
                            @error('alasan_kembali')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="flex items-center justify-end gap-2">
                            <button type="button" onclick="toggleKembalikanForm(false)"
                                    class="h-8 px-3 text-xs bg-white text-gray-700 border border-gray-200 rounded-[8px] hover:bg-gray-50">
                                Batal
                            </button>
                            <button type="submit" name="action" value="kembalikan_ke_ar" formnovalidate
                                    class="h-8 px-3 text-xs font-medium bg-amber-600 hover:bg-amber-700 text-white rounded-[8px] transition-colors cursor-pointer">
                                Konfirmasi Kembalikan ke AR
                            </button>
                        </div>
                    </div>
                </div>
                @endif
            </div>

            <script>
                function toggleKembalikanForm(forceState) {
                    const form = document.getElementById('form-kembalikan');
                    const btn = document.getElementById('btn-toggle-kembalikan');
                    if (!form || !btn) return;
                    const isHidden = forceState !== undefined ? !forceState : form.classList.contains('hidden');
                    form.classList.toggle('hidden', !isHidden);
                    btn.classList.toggle('hidden', isHidden);
                    if (isHidden) {
                        document.getElementById('alasan_kembali')?.focus();
                    }
                }

                function toggleTolakForm(forceState) {
                    const form = document.getElementById('form-tolak');
                    const btn = document.getElementById('btn-toggle-tolak');
                    if (!form || !btn) return;
                    const isHidden = forceState !== undefined ? !forceState : form.classList.contains('hidden');
                    form.classList.toggle('hidden', !isHidden);
                    btn.classList.toggle('hidden', isHidden);
                    if (isHidden) {
                        document.getElementById('alasan_tolak')?.focus();
                    }
                }

                // Selisih = PPh − Cek Pajak (dan Selisih PPN = PPN − Cek PPN untuk PKP CV TOP), selama belum diubah sendiri
                (function () {
                    const parseAmount = (text) => {
                        const clean = text.replace(/Rp|\s/gi, '');
                        if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(clean)) return Number(clean.replace(/\./g, '').replace(',', '.'));
                        if (/^\d+([.,]\d+)?$/.test(clean)) return Number(clean.replace(',', '.'));
                        return NaN;
                    };

                    const bindAutoDiff = (baseAmount, inputId, diffId) => {
                        const input = document.getElementById(inputId);
                        const diff = document.getElementById(diffId);
                        if (!input || !diff) return;
                        let edited = diff.value.trim() !== '';

                        diff.addEventListener('input', () => { edited = diff.value.trim() !== ''; });
                        input.addEventListener('input', () => {
                            const amount = parseAmount(input.value);
                            if (edited || Number.isNaN(amount)) return;
                            diff.value = Math.round(baseAmount - amount).toLocaleString('id-ID');
                        });
                    };

                    bindAutoDiff({{ (float) ($dp->nilai_pph ?? 0) }}, 'cek_pajak_tarif', 'selisih');
                    @if($isCvTopPkp)
                        bindAutoDiff({{ (float) ($dp->ppn ?? 0) }}, 'cek_ppn', 'selisih_ppn');
                    @endif
                })();
            </script>
        @elseif($role === 'ar')
            @php($isMsi = (int) $dp->company_id !== 1)
            @php($showPaymentForm = $errors->hasAny(['no_pembayaran', 'tgl_potong_tf']) || old('no_pembayaran') || old('tgl_potong_tf'))
            @php($defaultCutDate = old('tgl_potong_tf') ?: (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', trim((string) $dp->tgl_potong_tf)) ? \Illuminate\Support\Carbon::createFromFormat('n/j/Y', trim((string) $dp->tgl_potong_tf))->format('Y-m-d') : date('Y-m-d')))

            <!-- Langkah 1: pilihan aksi -->
            <div id="ar-actions" class="space-y-2 {{ $showPaymentForm ? 'hidden' : '' }}">
                <button type="button" id="btn-show-payment-form" onclick="togglePaymentForm(true)"
                        class="{{ $buttonClass }} bg-[#1769e0] hover:bg-[#1257c2] text-white">
                    Iya, sudah dipotong
                </button>
                <button type="submit" name="action" value="tunda" formnovalidate id="btn-tunda" {{ $showPaymentForm ? 'disabled' : '' }}
                        class="{{ $buttonClass }} bg-white hover:bg-gray-50 text-gray-900 border border-gray-200">
                    Tunda pemotongan
                </button>
            </div>

            <!-- Langkah 2: isi No. Referensi CN / No. Pembayaran & Tanggal Potong -->
            <div id="payment-form" class="{{ $showPaymentForm ? '' : 'hidden' }} space-y-4">
                <div class="{{ $isMsi ? 'grid grid-cols-1 sm:grid-cols-2 gap-3' : '' }}">
                    <div>
                        <label for="no_pembayaran" class="block text-xs font-medium text-gray-700 mb-2">{{ $isMsi ? 'No. Referensi CN' : 'No. Pembayaran' }}</label>
                        <input type="text" id="no_pembayaran" name="no_pembayaran"
                               value="{{ old('no_pembayaran', $isMsi ? ($dp->msi_no_referensi_cn ?: $dp->no_pembayaran) : $dp->no_pembayaran) }}"
                               placeholder="{{ $isMsi ? 'mis. 20210910147' : 'mis. PAY/2026/10/0001' }}"
                               maxlength="255"
                               autocomplete="off"
                               {{ $showPaymentForm ? 'required' : '' }}
                               class="{{ $inputClass }} {{ $errors->has('no_pembayaran') ? 'border-red-400' : 'border-gray-200' }}">
                        @error('no_pembayaran')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    @if($isMsi)
                        <div>
                            <label for="tgl_potong_tf" class="block text-xs font-medium text-gray-700 mb-2">Tanggal Potong</label>
                            <input type="date" id="tgl_potong_tf" name="tgl_potong_tf"
                                   value="{{ $defaultCutDate }}"
                                   class="{{ $inputClass }} {{ $errors->has('tgl_potong_tf') ? 'border-red-400' : 'border-gray-200' }}">
                            @error('tgl_potong_tf')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <button type="button" onclick="togglePaymentForm(false)" id="btn-batal"
                            class="{{ $buttonClass }} bg-white hover:bg-gray-50 text-gray-900 border border-gray-200">
                        Batal
                    </button>
                    <button type="submit" name="action" value="potong" id="btn-submit-potong"
                            class="{{ $buttonClass }} bg-[#1769e0] hover:bg-[#1257c2] text-white">
                        Simpan &amp; selesaikan
                    </button>
                </div>
            </div>

            <script>
                function togglePaymentForm(show) {
                    const actions = document.getElementById('ar-actions');
                    const form = document.getElementById('payment-form');
                    const input = document.getElementById('no_pembayaran');

                    actions.classList.toggle('hidden', show);
                    form.classList.toggle('hidden', !show);
                    input.required = show;
                    // Enter di isian hanya boleh menekan "Simpan", bukan tombol tunda yang tersembunyi
                    actions.querySelectorAll('button[type=submit]').forEach((button) => { button.disabled = show; });

                    if (show) {
                        input.focus();
                    }
                }
            </script>
        @elseif($role === 'scm')
            @php($showTransferForm = $errors->hasAny(['no_pembayaran', 'bukti_transfer']) || old('no_pembayaran'))
            @php($hasTransferProof = filter_var(trim((string) $dp->program_2), FILTER_VALIDATE_URL) !== false)

            <!-- Langkah 1: konfirmasi -->
            <div id="scm-actions" class="{{ $showTransferForm ? 'hidden' : '' }}">
                <button type="button" id="btn-show-transfer-form" onclick="toggleStep('scm-actions', 'transfer-form', true)"
                        class="{{ $buttonClass }} bg-[#1769e0] hover:bg-[#1257c2] text-white">
                    Sudah ditransfer
                </button>
            </div>

            <!-- Langkah 2: isi No. Referensi transfer -->
            <div id="transfer-form" class="{{ $showTransferForm ? '' : 'hidden' }} space-y-4">
                <div>
                    <label for="no_pembayaran" class="block text-xs font-medium text-gray-700 mb-2">No. Referensi Transfer</label>
                    <input type="text" id="no_pembayaran" name="no_pembayaran" data-step-required
                           value="{{ old('no_pembayaran', $dp->no_pembayaran) }}"
                           placeholder="mis. no. referensi dari bukti transfer"
                           maxlength="255"
                           autocomplete="off"
                           {{ $showTransferForm ? 'required' : '' }}
                           class="{{ $inputClass }} {{ $errors->has('no_pembayaran') ? 'border-red-400' : 'border-gray-200' }}">
                    @error('no_pembayaran')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="bukti_transfer" class="block text-xs font-medium text-gray-700 mb-2">Bukti transfer</label>
                    <input type="file" id="bukti_transfer" name="bukti_transfer" accept=".pdf,.jpg,.jpeg,.png,.webp"
                           @unless($hasTransferProof) data-step-required {{ $showTransferForm ? 'required' : '' }} @endunless
                           class="block w-full text-sm text-gray-700 file:mr-3 file:h-9 file:px-3 file:rounded-[10px] file:border-0 file:bg-gray-100 file:text-sm file:font-medium file:text-gray-800 hover:file:bg-gray-200 file:cursor-pointer">
                    @if($hasTransferProof)
                        <p class="mt-1 text-xs text-gray-500">Sudah ada. Unggah lagi untuk mengganti.</p>
                    @endif
                    @error('bukti_transfer')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <button type="button" onclick="toggleStep('scm-actions', 'transfer-form', false)"
                            class="{{ $buttonClass }} bg-white hover:bg-gray-50 text-gray-900 border border-gray-200">
                        Batal
                    </button>
                    <button type="submit" name="action" value="transfer" id="btn-submit-transfer"
                            class="{{ $buttonClass }} bg-[#1769e0] hover:bg-[#1257c2] text-white">
                        Simpan &amp; selesaikan
                    </button>
                </div>
            </div>
        @else
            @php($showAccountForm = $errors->hasAny(['bank', 'norek', 'namrek', 'ktp_npwp']) || old('norek'))
            @php($hasEvidence = filter_var(trim((string) $dp->cek_evidance), FILTER_VALIDATE_URL) !== false)

            <!-- Langkah 1: keputusan dealer -->
            <div id="telemarketing-actions" class="space-y-2 {{ $showAccountForm ? 'hidden' : '' }}">
                <button type="submit" name="action" value="setuju" formnovalidate {{ $showAccountForm ? 'disabled' : '' }}
                        class="{{ $buttonClass }} bg-[#1769e0] hover:bg-[#1257c2] text-white">
                    Dealer setuju dipotong (kirim ke AR)
                </button>
                <button type="button" id="btn-show-account-form" onclick="toggleStep('telemarketing-actions', 'account-form', true)"
                        class="{{ $buttonClass }} bg-white hover:bg-gray-50 text-gray-900 border border-gray-200">
                    Dealer setuju ditransfer (kirim ke SCM)
                </button>
                <button type="submit" name="action" value="tunda" formnovalidate {{ $showAccountForm ? 'disabled' : '' }}
                        class="{{ $buttonClass }} bg-white hover:bg-gray-50 text-gray-900 border border-gray-200">
                    Dealer menolak / tunda dulu
                </button>
            </div>

            <!-- Langkah 2: rekening dealer untuk transfer -->
            <div id="account-form" class="{{ $showAccountForm ? '' : 'hidden' }} space-y-4">
                @foreach ([['bank', 'Bank', 'mis. BCA', 100], ['norek', 'No. Rekening', 'mis. 1234567890', 100], ['namrek', 'Atas Nama', 'Nama pemilik rekening', 255]] as [$field, $label, $placeholder, $max])
                    <div>
                        <label for="{{ $field }}" class="block text-xs font-medium text-gray-700 mb-2">{{ $label }}</label>
                        <input type="text" id="{{ $field }}" name="{{ $field }}" data-step-required
                               value="{{ old($field, $dp->{$field}) }}"
                               placeholder="{{ $placeholder }}"
                               maxlength="{{ $max }}"
                               autocomplete="off"
                               @if($field === 'norek') inputmode="numeric" @endif
                               {{ $showAccountForm ? 'required' : '' }}
                               class="{{ $inputClass }} {{ $errors->has($field) ? 'border-red-400' : 'border-gray-200' }}">
                        @error($field)
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                @endforeach

                <div>
                    <label for="ktp_npwp" class="block text-xs font-medium text-gray-700 mb-2">KTP / NPWP pemilik rekening</label>
                    <input type="file" id="ktp_npwp" name="ktp_npwp" accept=".pdf,.jpg,.jpeg,.png,.webp"
                           @unless($hasEvidence) data-step-required {{ $showAccountForm ? 'required' : '' }} @endunless
                           class="block w-full text-sm text-gray-700 file:mr-3 file:h-9 file:px-3 file:rounded-[10px] file:border-0 file:bg-gray-100 file:text-sm file:font-medium file:text-gray-800 hover:file:bg-gray-200 file:cursor-pointer">
                    @if($hasEvidence)
                        <p class="mt-1 text-xs text-gray-500">Sudah ada. Unggah lagi untuk mengganti.</p>
                    @endif
                    @error('ktp_npwp')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <button type="button" onclick="toggleStep('telemarketing-actions', 'account-form', false)"
                            class="{{ $buttonClass }} bg-white hover:bg-gray-50 text-gray-900 border border-gray-200">
                        Batal
                    </button>
                    <button type="submit" name="action" value="setuju_transfer" id="btn-submit-transfer-request"
                            class="{{ $buttonClass }} bg-[#1769e0] hover:bg-[#1257c2] text-white">
                        Kirim ke SCM
                    </button>
                </div>
            </div>
        @endif

        @if(! in_array($role, ['ar', 'pajak'], true))
            <script>
                // Tampilkan langkah kedua (isian wajib) atau kembali ke pilihan aksi
                function toggleStep(actionsId, formId, show) {
                    const form = document.getElementById(formId);
                    const actions = document.getElementById(actionsId);
                    actions.classList.toggle('hidden', show);
                    form.classList.toggle('hidden', !show);
                    form.querySelectorAll('[data-step-required]').forEach((input) => { input.required = show; });
                    // Enter di isian hanya boleh menekan tombol kirim langkah ini, bukan tombol tersembunyi di langkah 1
                    actions.querySelectorAll('button[type=submit]').forEach((button) => { button.disabled = show; });

                    if (show) {
                        form.querySelector('input')?.focus();
                    }
                }
            </script>
        @endif
    </form>
    @endif
@endsection

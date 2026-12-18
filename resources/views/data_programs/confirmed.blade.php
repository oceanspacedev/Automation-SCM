@extends('data_programs.layout')

@section('title', 'Konfirmasi Selesai')
@section('tag', 'Konfirmasi sukses')
@section('tag_class', 'text-emerald-700')
@section('footer', 'Halaman ini boleh ditutup. Data sudah tersimpan dan tersinkron ke Google Spreadsheet.')

@php
    $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
    $alreadyTaxChecked = $dp->tax_checked_at !== null || ! in_array(trim((string) $dp->cek_pajak_tarif), ['', '-'], true);
    $apSuccessTitle = (int) $dp->company_id !== 1 ? 'Hasil terkirim ke WhatsApp Tim AP' : 'Hasil cek pajak terkirim ke WhatsApp Tim AP';
    $wasSettled = $wasSettledBeforeTaxCheck ?? ($wasSettledBeforeCheck ?? false);

    $isTransfer = in_array($action, ['setuju_transfer', 'transfer'], true) || $dp->isTransfer();
    $forwardedToMsiTeamFromTax = $action === 'cek_pajak' && (int) $dp->company_id !== 1 && ! $wasSettled;
    $forwardedToTelemarketingFromTax = $action === 'cek_pajak' && (int) $dp->company_id === 1 && ! $wasSettled;

    [$title, $description, $status] = match ($action) {
        'setuju' => ['Dealer setuju dipotong', 'Pengajuan dicatat dan otomatis diteruskan ke WhatsApp Tim AR untuk proses pemotongan piutang.', ['label' => 'DEALER SETUJU (PROSES AR)', 'tone' => 'blue']],
        'setuju_transfer' => ['Dealer setuju ditransfer', 'Pengajuan dicatat dan otomatis diteruskan ke WhatsApp Tim SCM untuk proses transfer.', ['label' => \App\Models\DataProgram::TRANSFER_APPROVED, 'tone' => 'blue']],
        'potong' => [
            'Pemotongan selesai diproses',
            ($taxNotification ?? null)
                ? 'Status klaim menjadi SUDAH POTONG, otomatis diinfokan ke Tim SCM'.(($scmManagerCutNotification ?? null) ? ', Manager SCM,' : '').' dan diteruskan ke Tim Pajak untuk cek PPh.'
                : (($apNotification ?? null)
                    ? (($scmCutNotification ?? null)
                        ? 'Status klaim menjadi SUDAH POTONG, otomatis diinfokan ke Tim SCM'.(($scmManagerCutNotification ?? null) ? ', Manager SCM,' : '').(($telemarketingCutNotification ?? null) ? ', Telemarketing,' : '').' dan hasil cek pajak diteruskan ke Tim AP.'
                        : 'Status klaim menjadi SUDAH POTONG, otomatis diinfokan ke '.(($scmManagerCutNotification ?? null) ? 'Manager SCM, ' : '').(($telemarketingCutNotification ?? null) ? 'Telemarketing, ' : '').'dan hasil cek pajak diteruskan ke Tim AP.')
                    : (($telemarketingCutNotification ?? null)
                        ? (($scmCutNotification ?? null)
                            ? 'Status klaim menjadi SUDAH POTONG, otomatis diinfokan ke Tim SCM'.(($scmManagerCutNotification ?? null) ? ', Manager SCM,' : '').' dan Telemarketing.'
                            : 'Status klaim menjadi SUDAH POTONG dan otomatis diinfokan ke '.(($scmManagerCutNotification ?? null) ? 'Manager SCM serta ' : '').'Telemarketing.')
                        : 'Status klaim menjadi SUDAH POTONG dan otomatis diinfokan ke Tim SCM.')),
            ['label' => 'SUDAH POTONG', 'tone' => 'emerald'],
        ],
        'transfer' => [
            'Transfer selesai dicatat',
            ($taxNotification ?? null)
                ? 'Status klaim menjadi DONE TRANSFER'.(($scmManagerCutNotification ?? null) ? ', otomatis diinfokan ke Manager SCM' : '').(($telemarketingCutNotification ?? null) ? ' & Telemarketing,' : ',').' lalu diteruskan ke Tim Pajak untuk cek PPh.'
                : (($apNotification ?? null)
                    ? (($scmManagerCutNotification ?? null)
                        ? 'Status klaim menjadi DONE TRANSFER, otomatis diinfokan ke Manager SCM, Telemarketing, dan hasil cek pajak diteruskan ke Tim AP.'
                        : (($telemarketingCutNotification ?? null)
                            ? 'Status klaim menjadi DONE TRANSFER, info hasil diteruskan ke Tim AP dan Telemarketing.'
                            : 'Status klaim menjadi DONE TRANSFER, lalu hasil cek pajak diteruskan ke Tim AP.'))
                    : 'Status klaim menjadi DONE TRANSFER.'),
            ['label' => \App\Models\DataProgram::DONE_TRANSFER, 'tone' => 'emerald'],
        ],
        'cek_pajak' => [
            'Cek pajak tersimpan',
            $forwardedToMsiTeamFromTax
                ? ($isTransfer
                    ? 'Verifikasi PPN & PPh tersimpan, lalu klaim otomatis diteruskan ke Tim SCM.'
                    : 'Verifikasi PPN & PPh tersimpan, diinfokan ke Tim SCM, dan klaim otomatis diteruskan ke Tim AR.')
                : ($forwardedToTelemarketingFromTax
                    ? 'Cek Pajak, Selisih, dan Note PPh tersimpan, lalu penawaran klaim diteruskan otomatis ke WhatsApp Telemarketing.'
                    : 'Cek Pajak, Selisih, dan Note PPh tersimpan, lalu hasilnya diteruskan ke Tim AP.'),
            ['label' => 'SUDAH DICEK PAJAK', 'tone' => 'emerald'],
        ],
        'kembalikan_ke_ar' => ['Klaim dikembalikan ke Tim AR', 'Status pemotongan telah dibatalkan dan pengajuan dikembalikan ke antrean Tim AR untuk ditinjau ulang.', ['label' => 'DIKEMBALIKAN KE AR', 'tone' => 'amber']],
        'tolak_pajak' => ['Klaim ditolak & diminta ajukan ulang', 'Keterangan Approval diubah menjadi REJECT & AJUKAN ULANG. Setelah diajukan ulang, proses approval akan kembali ke tahap DICEK PAJAK.', ['label' => 'REJECT & AJUKAN ULANG', 'tone' => 'rose']],
        default => ['Klaim ditunda', 'Status dicatat sebagai pending. Tawarkan kembali pada pesanan dealer berikutnya.', ['label' => 'PENDING DEALER', 'tone' => 'gray']],
    };

    // Daftar notifikasi WA lanjutan yang ditampilkan setelah konfirmasi
    $notifications = match ($action) {
        'setuju' => [
            [$arNotification ?? null, 'WhatsApp terkirim ke Tim AR', 'WhatsApp ke Tim AR gagal terkirim', 'Status di sistem tetap tersimpan.'],
        ],
        'setuju_transfer' => [
            [$scmTransferNotification ?? null, 'WhatsApp terkirim ke Tim SCM', 'WhatsApp ke Tim SCM gagal terkirim', 'Status di sistem tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
        ],
        'potong' => array_values(array_filter([
            [$scmCutNotification ?? null, 'Info potong terkirim ke WhatsApp Tim SCM', 'Info potong ke Tim SCM gagal terkirim', 'Status potong tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
            [$scmManagerCutNotification ?? null, 'Info potong terkirim ke WhatsApp Manager SCM', 'Info potong ke Manager SCM gagal terkirim', 'Status potong tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
            [$telemarketingCutNotification ?? null, 'Info potong terkirim ke WhatsApp Telemarketing', 'Info potong ke Telemarketing gagal terkirim', 'Status potong tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
            $alreadyTaxChecked
                ? [$apNotification ?? null, $apSuccessTitle, 'WhatsApp ke Tim AP gagal terkirim', 'Status potong tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.']
                : [$taxNotification ?? null, 'WhatsApp terkirim ke Tim Pajak', 'WhatsApp ke Tim Pajak gagal terkirim', 'Status potong tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
        ])),
        'transfer' => [
            [$scmManagerCutNotification ?? null, 'Info transfer terkirim ke WhatsApp Manager SCM', 'Info transfer ke Manager SCM gagal terkirim', 'Status transfer tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
            [$telemarketingCutNotification ?? null, 'Info transfer terkirim ke WhatsApp Telemarketing', 'Info transfer ke Telemarketing gagal terkirim', 'Status transfer tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
            [$apNotification ?? null, $apSuccessTitle, 'WhatsApp ke Tim AP gagal terkirim', 'Status transfer tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
            [$taxNotification ?? null, 'WhatsApp terkirim ke Tim Pajak', 'WhatsApp ke Tim Pajak gagal terkirim', 'Status transfer tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
        ],
        'cek_pajak' => $forwardedToMsiTeamFromTax
            ? [
                [$scmNotification ?? null, 'Info hasil cek pajak terkirim ke WhatsApp Tim SCM', 'Info hasil cek pajak ke Tim SCM gagal terkirim', 'Cek pajak tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
                [$arNotification ?? null, 'WhatsApp diteruskan ke Tim AR', 'WhatsApp ke Tim AR gagal terkirim', 'Cek pajak tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
                [$scmTransferNotification ?? null, 'WhatsApp diteruskan ke Tim SCM', 'WhatsApp ke Tim SCM gagal terkirim', 'Cek pajak tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
            ]
            : ($forwardedToTelemarketingFromTax
                ? [
                    [$telemarketingNotification ?? null, 'WhatsApp penawaran terkirim ke Telemarketing', 'WhatsApp ke Telemarketing gagal terkirim', 'Cek pajak tetap tersimpan. Bisa dikirim ulang dari menu Data Program atau Riwayat Approval.'],
                ]
                : [
                    [$apNotification ?? null, 'Hasil terkirim ke WhatsApp Tim AP', 'WhatsApp ke Tim AP gagal terkirim', 'Cek pajak tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
                    [$telemarketingCutNotification ?? null, 'Info transfer terkirim ke WhatsApp Telemarketing', 'Info transfer ke Telemarketing gagal terkirim', 'Cek pajak tetap tersimpan. Bisa dikirim ulang dari menu Riwayat Approval.'],
                ]),
        'tolak_pajak' => [
            [$telemarketingRejectNotification ?? null, 'Info penolakan terkirim ke WhatsApp Telemarketing', 'Info penolakan ke Telemarketing gagal terkirim', 'Status penolakan tetap tersimpan di Data Program dan Riwayat Approval.'],
        ],
        default => [],
    };
    $rows = [['label' => 'Program', 'value' => $dp->program_name ?: $dp->program, 'sub' => preg_replace('/^periode\s+/i', '', (string) $dp->periode), 'wide' => true]];
    if ($action === 'cek_pajak') {
        if ((int) $dp->company_id !== 1 && filled($dp->ket_faktur_pajak)) {
            $rows[] = ['label' => 'Cek PPN', 'value' => $dp->ket_faktur_pajak];
        }
        $rows[] = ['label' => 'Cek Pajak (PPh)', 'value' => $dp->cek_pajak_tarif];
        $rows[] = ['label' => 'Selisih', 'value' => $rupiah($dp->selisih)];
        $rows[] = ['label' => 'Note PPh', 'value' => $dp->note_pph, 'wide' => true];
        if ((int) $dp->company_id === 1 && (filled($dp->cek_ppn) || $dp->selisih_ppn !== null || filled($dp->note_ppn))) {
            if (filled($dp->cek_ppn)) {
                $rows[] = ['label' => 'Cek PPN', 'value' => $dp->cek_ppn];
            }
            if ($dp->selisih_ppn !== null) {
                $rows[] = ['label' => 'Selisih PPN', 'value' => $rupiah($dp->selisih_ppn)];
            }
            if (filled($dp->note_ppn)) {
                $rows[] = ['label' => 'Note PPN', 'value' => $dp->note_ppn, 'wide' => true];
            }
        }
    }
    if ($action === 'kembalikan_ke_ar') {
        $rows[] = ['label' => 'Alasan Pengembalian', 'value' => $alasan ?? '-', 'wide' => true];
    }
    if ($action === 'tolak_pajak') {
        $rows[] = ['label' => 'Alasan Penolakan', 'value' => $alasan ?? '-', 'wide' => true];
    }
    $rows[] = ['label' => $isTransfer ? 'Nominal Transfer' : 'Nominal Potongan', 'value' => $rupiah($dp->net_pay), 'strong' => true];
    if ($action === 'setuju_transfer') {
        $rows[] = ['label' => 'Rekening', 'value' => trim("{$dp->bank} {$dp->norek}"), 'sub' => $dp->namrek];
    }
    $rows[] = match ($action) {
        'potong' => [
            'label' => (int) $dp->company_id !== 1 ? 'No. Referensi CN' : 'No. Pembayaran',
            'value' => (int) $dp->company_id !== 1 ? ($dp->msi_no_referensi_cn ?: $dp->no_pembayaran) : $dp->no_pembayaran,
        ],
        'transfer' => ['label' => 'No. Referensi', 'value' => $dp->no_pembayaran],
        default => ['label' => 'Waktu (WIB)', 'value' => date('d/m/Y H:i')],
    };
    if (in_array($action, ['potong', 'transfer'], true)) {
        $rows[] = ['label' => $action === 'potong' ? 'Tanggal Potong' : 'Waktu (WIB)', 'value' => $action === 'potong' ? ($dp->tgl_potong_tf ?: date('n/j/Y')) : date('d/m/Y H:i'), 'wide' => true];
    }
@endphp

@section('content')
    <div>
        <h1 class="text-base font-medium leading-6 text-gray-950">{{ $title }}</h1>
        <p class="mt-1 text-sm leading-5 text-gray-500">{{ $description }}</p>
    </div>

    @foreach($notifications as [$notification, $sentTitle, $failedTitle, $failedNote])
        @if($notification)
            @if($notification['success'] ?? false)
                <div class="rounded-[10px] px-4 py-3 bg-emerald-50 text-xs leading-5">
                    <p class="font-medium text-emerald-900">{{ $sentTitle }}</p>
                    <p class="mt-1 text-emerald-800">{{ $notification['message'] ?? '' }}</p>
                </div>
            @else
                <div class="rounded-[10px] px-4 py-3 bg-amber-50 text-xs leading-5">
                    <p class="font-medium text-amber-900">{{ $failedTitle }}</p>
                    <p class="mt-1 text-amber-800">{{ $notification['message'] ?? '' }} {{ $failedNote }}</p>
                </div>
            @endif
        @endif
    @endforeach

    @include('data_programs.partials.claim', ['status' => $status, 'rows' => $rows])
@endsection

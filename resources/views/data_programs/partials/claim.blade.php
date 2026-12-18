{{--
    Ringkasan klaim di halaman link WA: nama toko & status, satu angka besar (baris 'strong', mis. Nominal Potongan),
    lalu tabel label | isi tanpa kotak, hanya garis tipis antar baris.
    $dp: baris Data Program; $status: ['label' => ..., 'tone' => 'emerald'|'blue'|'gray'];
    $rows: list of ['label' => ..., 'value' => ..., 'strong' => bool, 'sub' => ?string, 'wide' => bool];
    $compact (opsional): rincian dalam grid tiga kolom, untuk daftar panjang seperti halaman Tim Pajak ('wide' = dua kolom);
    $documents (opsional): list of ['label' => ..., 'url' => ?string, 'note' => string]
--}}
@php
    // Status: titik berwarna + teks kalimat biasa (BISA DI POTONG → Bisa di potong; AR tetap kapital)
    $tones = [
        'emerald' => ['text-emerald-700 bg-emerald-50 ring-emerald-200/70', 'bg-emerald-500'],
        'blue' => ['text-[#1257c2] bg-blue-50 ring-blue-200/70', 'bg-[#1769e0]'],
        'amber' => ['text-amber-700 bg-amber-50 ring-amber-200/70', 'bg-amber-500'],
        'rose' => ['text-rose-700 bg-rose-50 ring-rose-200/70', 'bg-rose-500'],
        'gray' => ['text-gray-600 bg-gray-100 ring-gray-200/70', 'bg-gray-400'],
    ];
    [$statusBadge, $statusDot] = $tones[$status['tone']] ?? $tones['gray'];
    $statusLabel = preg_replace('/\bar\b/u', 'AR', ucfirst(mb_strtolower($status['label'])));
    $rows = collect($rows);
    $figure = $rows->first(fn (array $row) => $row['strong'] ?? false);
    $meta = collect([$dp->kode_bt, $dp->region ?: $dp->big_region, $dp->sales_person])->filter()->implode(' · ');
    $tableRows = $rows->reject(fn (array $row) => $row['strong'] ?? false);
    $taxCells = collect($taxCells ?? []);
    $labelClass = 'w-32 sm:w-36 py-2 px-3 bg-gray-50/70 text-left align-top text-xs font-medium leading-5 text-gray-500 whitespace-nowrap';
@endphp

<section class="space-y-3">
    <div class="rounded-xl border border-gray-200/90 bg-gray-50/60 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <p class="text-sm font-semibold leading-5 text-gray-950">{{ $dp->dealer_name ?: '-' }}</p>
                <span class="shrink-0 inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-medium ring-1 ring-inset {{ $statusBadge }}">
                    <span class="w-1.5 h-1.5 rounded-full {{ $statusDot }}" aria-hidden="true"></span>{{ $statusLabel }}
                </span>
            </div>
            @if($meta !== '')
                <p class="mt-0.5 text-xs leading-4 text-gray-500">{{ $meta }}</p>
            @endif
        </div>

        @if($figure)
            <div class="text-left sm:text-right shrink-0">
                <p class="text-[11px] leading-4 text-gray-500">{{ $figure['label'] }}</p>
                <p class="text-xl leading-6 font-semibold tabular-nums text-gray-950">{{ filled($figure['value']) ? $figure['value'] : '-' }}</p>
            </div>
        @endif
    </div>

    @if(($compact ?? false) && $taxCells->isNotEmpty())
        <div class="rounded-xl border border-gray-200/90 overflow-hidden bg-white">
            <table class="w-full text-xs border-collapse">
                <thead>
                    <tr class="bg-gray-50/90 border-b border-gray-200/80">
                        @foreach($taxCells as $cell)
                            <th scope="col" class="py-1.5 px-3 text-left font-medium text-gray-500 whitespace-nowrap {{ ! $loop->first ? 'border-l border-gray-200/70' : '' }}">
                                {{ $cell['label'] }}
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-b border-gray-200/80">
                        @foreach($taxCells as $cell)
                            <td class="py-2 px-3 font-semibold tabular-nums text-gray-950 whitespace-nowrap {{ ! $loop->first ? 'border-l border-gray-100' : '' }}">
                                {{ filled($cell['value']) ? $cell['value'] : '-' }}
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </table>

            <table class="w-full text-xs border-collapse">
                <tbody class="divide-y divide-gray-100">
                    @foreach($tableRows as $row)
                        <tr>
                            <th scope="row" class="w-32 sm:w-36 py-1.5 px-3 bg-gray-50/60 text-left align-top font-medium leading-5 text-gray-500 whitespace-nowrap">{{ $row['label'] }}</th>
                            <td class="py-1.5 px-3 align-top leading-5 tabular-nums break-words text-gray-900">
                                <span class="font-medium">{{ filled($row['value']) ? $row['value'] : '-' }}</span>
                                @if(! empty($row['sub']))
                                    <span class="text-gray-500"> · {{ $row['sub'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach

                    @if(! empty($documents))
                        <tr>
                            <th scope="row" class="w-32 sm:w-36 py-1.5 px-3 bg-gray-50/60 text-left align-top font-medium leading-5 text-gray-500 whitespace-nowrap">Dokumen</th>
                            <td class="py-1.5 px-3 align-top leading-5">@include('data_programs.partials.document-links', ['documents' => $documents])</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    @else
        <div class="rounded-xl border border-gray-200/90 overflow-hidden bg-white">
            <table class="w-full text-xs sm:text-sm border-collapse">
                <tbody class="divide-y divide-gray-100">
                    @foreach($tableRows as $row)
                        <tr>
                            <th scope="row" class="{{ $labelClass }}">{{ $row['label'] }}</th>
                            <td class="py-2 px-3 align-top leading-5 tabular-nums break-words text-gray-900">
                                {{ filled($row['value']) ? $row['value'] : '-' }}
                                @if(! empty($row['sub']))
                                    <span class="block text-xs text-gray-500">{{ $row['sub'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach

                    @if(! empty($documents))
                        <tr>
                            <th scope="row" class="{{ $labelClass }}">Dokumen</th>
                            <td class="py-2 px-3 align-top leading-5">@include('data_programs.partials.document-links', ['documents' => $documents])</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    @endif
</section>

@if(! empty($documents))
    @once
        {{-- Pratinjau dokumen: PDF di bingkai, gambar langsung; perangkat tanpa penampil PDF diarahkan membuka file --}}
        <div id="document-preview" class="hidden fixed inset-0 z-50 bg-black/60 p-3 sm:p-6 items-center justify-center" role="dialog" aria-modal="true" aria-labelledby="document-preview-title">
            <div class="w-full max-w-3xl h-full max-h-[90vh] bg-white rounded-xl shadow-xl flex flex-col overflow-hidden">
                <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between gap-3">
                    <p id="document-preview-title" class="text-sm font-medium text-gray-950 truncate"></p>
                    <div class="flex items-center gap-1 shrink-0">
                        <a id="document-preview-open" href="#" target="_blank" rel="noopener noreferrer"
                           class="h-8 px-3 inline-flex items-center rounded-lg text-xs font-medium text-gray-600 hover:bg-gray-100 transition-colors">Buka di tab baru</a>
                        <button type="button" data-preview-close aria-label="Tutup"
                                class="h-8 w-8 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 transition-colors">
                            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                        </button>
                    </div>
                </div>
                <div id="document-preview-body" class="flex-1 min-h-0 bg-gray-100 flex items-center justify-center overflow-auto"></div>
            </div>
        </div>

        <script>
            (() => {
                const modal = document.getElementById('document-preview');
                const title = document.getElementById('document-preview-title');
                const openLink = document.getElementById('document-preview-open');
                const body = document.getElementById('document-preview-body');
                let opener = null;

                const show = (link) => {
                    const label = link.dataset.previewLabel;
                    const isPdf = /\.pdf$/i.test(new URL(link.href).pathname);
                    opener = link;
                    title.textContent = label;
                    openLink.href = link.href;
                    body.replaceChildren();

                    if (link.dataset.preview === 'image') {
                        const image = new Image();
                        image.src = link.href;
                        image.alt = label;
                        image.className = 'max-w-full max-h-full object-contain';
                        body.append(image);
                    } else if (isPdf && navigator.pdfViewerEnabled === false) {
                        const message = document.createElement('div');
                        message.className = 'p-6 text-center space-y-3';
                        message.innerHTML = '<p class="text-xs text-gray-500">Pratinjau PDF tidak tersedia di perangkat ini.</p>';
                        const button = openLink.cloneNode(true);
                        button.removeAttribute('id');
                        button.textContent = 'Buka dokumen';
                        button.className = 'inline-flex h-10 px-4 items-center rounded-[10px] bg-[#1769e0] hover:bg-[#1257c2] text-white text-sm font-medium transition-colors';
                        message.append(button);
                        body.append(message);
                    } else {
                        // PDF langsung selebar jendela, tanpa toolbar dan panel halaman penampil PDF browser
                        const frame = document.createElement('iframe');
                        frame.src = isPdf ? `${link.href.split('#')[0]}#toolbar=0&navpanes=0&view=FitH` : link.href;
                        frame.title = label;
                        frame.className = 'w-full h-full bg-white';
                        body.append(frame);
                    }

                    modal.classList.replace('hidden', 'flex');
                    document.body.style.overflow = 'hidden';
                    modal.querySelector('[data-preview-close]').focus();
                };

                const hide = () => {
                    modal.classList.replace('flex', 'hidden');
                    body.replaceChildren();
                    document.body.style.overflow = '';
                    opener?.focus();
                };

                document.addEventListener('click', (event) => {
                    const link = event.target.closest('[data-preview]');
                    if (link) {
                        event.preventDefault();
                        show(link);
                    }
                });
                modal.addEventListener('click', (event) => {
                    if (event.target === modal || event.target.closest('[data-preview-close]')) {
                        hide();
                    }
                });
                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape' && modal.classList.contains('flex')) {
                        hide();
                    }
                });
            })();
        </script>
    @endonce
@endif

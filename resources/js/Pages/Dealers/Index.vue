<template>
  <div class="space-y-4">
    <!-- Breadcrumbs -->
    <div class="flex items-center gap-1.5 text-xs text-gray-500 font-medium">
      <span>Master Data</span>
      <ChevronRightIcon class="w-3.5 h-3.5 text-gray-400" />
      <span class="text-gray-800">Master Dealer</span>
    </div>

    <AreaTabs />

    <!-- Header Page -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-gray-950">Master Dealer</h1>
        <p class="text-xs text-gray-500 mt-0.5">
          {{ isMsi ? `Daftar data toko/dealer ${companyName} — brand ${brand.name}.` : 'Daftar data toko/outlet fisik Realme dan ID Realme resmi.' }}
        </p>
      </div>

      <!-- Tombol aksi; di layar kecil tiga tombol sama lebar -->
      <div class="grid sm:flex sm:items-center gap-2" :class="canEdit ? 'grid-cols-3' : 'grid-cols-1'">
        <!-- Import: tiga jenis file, masing-masing dengan jendelanya sendiri -->
        <div v-if="canCreate && canEdit" class="relative" ref="importMenuRef">
          <button v-if="canCreate && canEdit"
            type="button"
            @click="showImportMenu = !showImportMenu"
            class="h-9 w-full px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
          >
            <span>Import</span>
            <ChevronDownIcon class="w-3.5 h-3.5 text-gray-400 transition-transform duration-150" :class="showImportMenu && 'rotate-180'" />
          </button>
          <div v-if="showImportMenu" class="absolute left-0 sm:left-auto sm:right-0 top-full mt-1.5 w-56 bg-white rounded-lg shadow-lg border border-gray-200 p-1 z-50">
            <button v-if="canCreate && canEdit"
              v-for="option in IMPORT_OPTIONS"
              :key="option.type"
              type="button"
              @click="openImport(option.type)"
              class="w-full text-left px-2.5 py-1.5 rounded-md text-xs hover:bg-gray-100 cursor-pointer"
            >
              <span class="block font-medium text-gray-800">{{ option.label }}</span>
              <span class="block text-[11px] text-gray-500">{{ option.hint }}</span>
            </button>
          </div>
        </div>
        <button
          type="button"
          @click="downloadExport('/api/dealers/export', { search: searchQuery, region: filterRegion, agreement: filterAgreement, email: filterEmail, brand: isMsi ? brand.slug : undefined })"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
          :title="isMsi ? 'Export dealer MSI sesuai pencarian & filter (format MSI)' : 'Export dealer area ini sesuai pencarian & filter (format sama dengan file import CV TOP)'"
        >
          <span class="sm:hidden">Export</span><span class="hidden sm:inline">Export Excel</span>
        </button>
        <button
          v-if="canCreate"
          type="button"
          @click="openCreateModal"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span class="sm:hidden">Tambah</span><span class="hidden sm:inline">Tambah Dealer</span>
        </button>
      </div>
    </div>

    <DealerImportModal
      :is-open="isImportModalOpen"
      :type="importType"
      @close="isImportModalOpen = false"
      @started="handleImportStarted"
    />

    <DealerEmailImportModal
      :is-open="isEmailImportOpen"
      @close="isEmailImportOpen = false"
      @imported="fetchDealers(currentPage)"
    />

    <!-- Import yang berjalan di background: status, progres, lalu hasilnya -->
    <div
      v-if="isImportStatusVisible"
      class="rounded-xl border px-4 py-3 text-xs flex items-start justify-between gap-3"
      :class="{
        'border-gray-200 bg-white': isImportActive,
        'border-emerald-200 bg-emerald-50/60': importStatus.state === 'done',
        'border-red-200 bg-red-50/60': importStatus.state === 'failed' || isImportStalled,
      }"
    >
      <div class="min-w-0 space-y-1.5">
        <template v-if="isImportActive">
          <p class="font-medium text-gray-900 flex items-center gap-2">
            <span class="w-3.5 h-3.5 border-2 border-gray-300 border-t-gray-900 rounded-full animate-spin shrink-0"></span>
            <template v-if="importStatus.state === 'queued'">Import {{ importStatus.file_name }}{{ importBrandBadge }} menunggu diproses...</template>
            <template v-else-if="importStatus.type === 'agreements'">Mengecek agreement {{ importStatus.file_name }}{{ importBrandBadge }} dengan AI...</template>
            <template v-else-if="importStatus.type === 'dealers'">Mengimport data toko {{ importStatus.file_name }}{{ importBrandBadge }}...</template>
            <template v-else>Membaca {{ importStatus.file_name }}{{ importBrandBadge }}...</template>
          </p>
          <div v-if="importStatus.progress" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-gray-600">
            <div class="h-1.5 w-40 rounded-full bg-gray-200 overflow-hidden">
              <div class="h-full bg-gray-900 transition-all" :style="{ width: `${importProgressPercent}%` }"></div>
            </div>
            <span class="tabular-nums">
              {{ formatCount(importStatus.progress.checked) }} dokumen dianalisis ·
              {{ formatCount(importStatus.progress.done) }} / {{ formatCount(importStatus.progress.total) }} toko selesai
            </span>
          </div>
          <p v-else-if="importStatus.type === 'agreements'" class="text-gray-600">Menyiapkan daftar link agreement per toko...</p>
          <div v-if="isImportWaitingLong" class="text-amber-700 space-y-0.5">
            <p>Belum mulai juga? Antrean import belum dijalankan.</p>
            <p>
              Lokal: jalankan <code>composer run dev</code>. Server: pastikan cron <code>php artisan schedule:run</code> aktif setiap menit,
              atau jalankan <code>php artisan queue:work --stop-when-empty --tries=1 --timeout=3600</code> di folder aplikasi.
            </p>
          </div>
          <p v-else class="text-gray-500">Halaman boleh ditinggal; hasilnya muncul di sini setelah selesai.</p>
        </template>

        <template v-else-if="importStatus.state === 'done' && importStatus.type === 'agreements'">
          <p class="font-medium text-emerald-800">Agreement dari {{ importStatus.file_name }} selesai diimport.</p>
          <p class="text-gray-700">
            {{ importStatus.result.filled }} toko diisi, {{ importStatus.result.replaced }} diganti, {{ importStatus.result.same }} sudah sama,
            {{ importStatus.result.removed }} dihapus dan {{ importStatus.result.none }} tetap kosong karena tidak ada agreement yang memenuhi (nama toko, atau TTD dengan cap toko).
            {{ importStatus.result.kept }} toko tetap memakai agreement dari Form Program; {{ importStatus.result.not_found }} kode BT tidak ada di Master Dealer.
          </p>
          <p v-if="importStatus.result.unchecked" class="text-amber-700">
            {{ importStatus.result.unchecked }} toko belum bisa dicek AI. Import ulang file yang sama nanti; dokumen yang sudah dicek tidak dicek lagi.
          </p>
        </template>

        <template v-else-if="importStatus.state === 'done'">
          <p class="font-medium text-emerald-800">
            {{ importStatus.result.imported }} dealer dari {{ importStatus.file_name }}{{ importBrandBadge }} berhasil diimport<template v-if="importAreaSummary"> ({{ importAreaSummary }})</template>.
          </p>
          <p v-if="importStatus.result.regions_created?.length" class="text-gray-700">Region baru di Master Region: {{ importStatus.result.regions_created.join(', ') }}</p>
          <p v-if="importStatus.result.skipped?.length" class="text-amber-700">
            {{ importStatus.result.skipped.length }} baris dilewati {{ isMsi ? '(Kode Cust kosong)' : '(Big Area / Reffnote kosong atau tidak dikenal)' }}.
            <a :href="skippedRowsUrl" class="underline text-gray-800 hover:text-gray-950">Unduh daftar baris</a>,
            lengkapi, lalu import lagi dengan "Tambah & perbarui".
          </p>
        </template>

        <template v-else>
          <p class="font-medium text-red-700">Import {{ importStatus.file_name }} {{ isImportStalled ? 'berhenti' : 'gagal' }}.</p>
          <p v-if="importStatus.message" class="text-gray-700">{{ importStatus.message }}</p>
          <!-- Toko yang sudah selesai tetap tersimpan; lanjutkan dari situ tanpa unggah ulang -->
          <div v-if="canResumeImport" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 pt-0.5">
            <span class="text-gray-700 tabular-nums">
              {{ formatCount(importStatus.resume?.from) }} dari {{ formatCount(importStatus.progress?.total) }} toko sudah tersimpan.
            </span>
            <button
              v-if="canEdit"
              type="button"
              @click="resumeImport"
              :disabled="isResumingImport"
              class="h-7 px-3 rounded-md bg-gray-900 hover:bg-gray-800 text-white text-xs font-medium transition cursor-pointer disabled:opacity-50"
            >
              Lanjutkan
            </button>
          </div>
        </template>
      </div>
      <button v-if="!isImportActive" type="button" @click="dismissImportStatus" class="text-gray-400 hover:text-gray-600 cursor-pointer shrink-0" title="Tutup">
        <XIcon class="w-4 h-4" />
      </button>
    </div>

    <!-- Table Card (Matching Form Program Plain Ordinary Table Style) -->
    <div class="rounded-xl border border-gray-200 bg-white shadow-xs overflow-hidden">
      <!-- Toolbar -->
      <div class="p-3 sm:px-4 border-b border-gray-200 flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-2.5 lg:gap-3">
        <div class="text-xs text-gray-600 font-medium shrink-0">
          <span>Total: {{ totalRows }} data</span>
        </div>

        <!-- Filter & pencarian; menyesuaikan ukuran layar tanpa meluap ke samping -->
        <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap lg:flex-nowrap sm:items-center">
          <!-- Region Filter -->
          <div class="relative min-w-0 sm:min-w-[125px] xl:min-w-[140px]">
            <select
              v-model="filterRegion"
              @change="fetchDealers(1)"
              class="h-9 w-full rounded-lg border border-gray-300 bg-white px-2.5 xl:px-3 pr-7 xl:pr-8 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer appearance-none shadow-2xs"
            >
              <option value="all">Semua Region</option>
              <option v-for="r in availableRegions" :key="r" :value="r">{{ r }}</option>
            </select>
            <ChevronDownIcon class="pointer-events-none absolute right-2 xl:right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
          </div>

          <!-- Agreement Filter -->
          <div class="relative min-w-0 sm:min-w-[125px] xl:min-w-[140px]">
            <select
              v-model="filterAgreement"
              @change="fetchDealers(1)"
              class="h-9 w-full rounded-lg border border-gray-300 bg-white px-2.5 xl:px-3 pr-7 xl:pr-8 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer appearance-none shadow-2xs"
            >
              <option value="all">Semua Agreement</option>
              <option value="yes">Ada agreement</option>
              <option value="no">Belum ada agreement</option>
            </select>
            <ChevronDownIcon class="pointer-events-none absolute right-2 xl:right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
          </div>

          <!-- Email Filter -->
          <div class="relative min-w-0 sm:min-w-[120px] xl:min-w-[135px]">
            <select
              v-model="filterEmail"
              @change="fetchDealers(1)"
              class="h-9 w-full rounded-lg border border-gray-300 bg-white px-2.5 xl:px-3 pr-7 xl:pr-8 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer appearance-none shadow-2xs"
            >
              <option value="all">Semua Email</option>
              <option value="yes">Ada email</option>
              <option value="no">Belum ada email</option>
            </select>
            <ChevronDownIcon class="pointer-events-none absolute right-2 xl:right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
          </div>

          <!-- Search Input -->
          <div class="relative w-full sm:w-52 xl:w-64 col-span-2 order-first sm:order-none">
            <SearchIcon class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
            <input
              type="text"
              v-model="searchQuery"
              @input="handleSearchInput"
              :placeholder="isMsi ? 'Cari IDE DCR, nama dealer, Kode Cust, ASM, R Note...' : 'Cari ID Realme, nama dealer, BT...'"
              class="h-9 w-full rounded-lg border border-gray-300 bg-white pl-8 pr-7 text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:ring-1 focus:ring-gray-900 shadow-2xs"
            />
            <button
              v-if="searchQuery"
              type="button"
              @click="searchQuery = ''; fetchDealers(1)"
              class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 text-xs cursor-pointer"
            >
              <XIcon class="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      </div>

      <!-- Layar kecil: satu kartu per dealer -->
      <div class="md:hidden">
        <p v-if="isLoading" class="py-8 text-center text-xs text-gray-500">Memuat data...</p>
        <p v-else-if="dealers.length === 0" class="py-8 px-4 text-center text-xs text-gray-500">Tidak ada data dealer yang ditemukan.</p>
        <ul v-else class="divide-y divide-gray-100">
          <li v-for="d in dealers" :key="d.id" class="p-4 space-y-2 text-xs text-gray-700">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <p class="text-sm font-medium text-gray-900 break-words">{{ d.kode_bt || '-' }} · {{ d.dealer_name || '-' }}</p>
                <p class="mt-0.5 text-gray-500 break-words">
                  {{ d.region || '-' }}<template v-if="isMsi && (d.city || d.daerah)"> · {{ [d.city, d.daerah].filter(Boolean).join(' / ') }}</template> · {{ isMsi ? 'Tipe' : 'NPWP' }} {{ d.npwp_type || '-' }}
                </p>
              </div>
              <button
                v-if="canEdit"
                type="button"
                @click="toggleDealerStatus(d)"
                class="text-xs hover:underline cursor-pointer shrink-0"
                :class="d.is_active ? 'text-gray-700' : 'text-gray-400'"
              >
                {{ isMsi ? (d.dealer_status || (d.is_active ? 'ACTIVE' : 'INACTIVE')) : (d.is_active ? 'Aktif' : 'Nonaktif') }}
              </button>
              <span v-else class="text-xs shrink-0" :class="d.is_active ? 'text-gray-700' : 'text-gray-400'">
                {{ isMsi ? (d.dealer_status || (d.is_active ? 'ACTIVE' : 'INACTIVE')) : (d.is_active ? 'Aktif' : 'Nonaktif') }}
              </span>
            </div>
            <p class="text-gray-500 break-words">{{ isMsi ? 'IDE DCR' : 'ID Realme' }} {{ d.id_realme || '-' }}<template v-if="d.gs_name"> · {{ d.gs_name }}</template></p>
            <p v-if="isMsi" class="text-gray-500 break-words">
              Kategori {{ d.dealer_category || '-' }} · Promotor {{ d.promotor || '-' }} · Non Promotor {{ d.non_promotor || '-' }}
            </p>
            <p v-if="isMsi" class="text-gray-500 break-words">R Note {{ d.reffnote || '-' }} · Sales {{ d.sales_person || '-' }} · ASM {{ d.asm || '-' }}</p>
            <p v-if="isMsi && (d.npwp || d.rebate_phone)" class="text-gray-500 break-words">
              NPWP {{ d.npwp || '-' }} · Tlp Rebate {{ d.rebate_phone || '-' }}
            </p>
            <p class="text-gray-500 break-words">Email <template v-if="d.email">{{ emailParts(d.email)[0] }}<wbr>{{ emailParts(d.email)[1] }}</template><template v-else>belum ada</template></p>
            <p class="text-gray-500">
              Agreement
              <a v-if="d.agreement_url" :href="d.agreement_url" target="_blank" rel="noopener" class="text-gray-900 underline">Lihat</a>
              <template v-else>belum ada</template>
            </p>
            <div class="flex items-end justify-between gap-3">
              <p class="min-w-0 text-gray-500 break-words">
                Telemarketing {{ d.telemarketing || '-' }}<template v-if="d.telemarketing_phone"> · {{ d.telemarketing_phone }}</template>
              </p>
              <div v-if="canEdit || canDelete" class="flex items-center gap-1.5 shrink-0">
                <button v-if="canEdit"
                  type="button"
                  @click="openEditModal(d)"
                  class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-gray-700 font-medium cursor-pointer"
                >
                  Edit
                </button>
                <button v-if="canDelete"
                  type="button"
                  @click="confirmDelete(d)"
                  class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-red-600 font-medium cursor-pointer"
                >
                  Hapus
                </button>
              </div>
            </div>
          </li>
        </ul>
      </div>

      <!-- Plain Ordinary Table: PT MSI menampilkan seluruh kolom template Excel tanpa diringkas; CV TOP tetap ringkas -->
      <div class="hidden md:block overflow-x-auto">
        <table v-if="isMsi" class="w-full text-left text-xs text-gray-900 border-collapse">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
              <th scope="col" rowspan="2" class="py-2 px-2.5 text-center border-r border-gray-200">NO</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">KODE CUST</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">ALIAS NAME</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">SALES</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">ASM</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">REGION</th>
              <th scope="col" rowspan="2" class="py-2 px-3 text-center border-r border-gray-200">STATUS</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">KATEGORI DEALER</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">PROMOTOR</th>
              <th scope="col" rowspan="2" class="py-2 px-3 text-center border-r border-gray-200">NON PROMOTOR</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">NPWP</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">DEALER NAME</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">KOTA</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">DAERAH</th>
              <th scope="colgroup" colspan="2" class="py-1.5 px-3 text-center border-r border-b border-gray-200 text-[11px] tracking-wide">CODE PRINCIPAL</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">R NOTE</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">TELEMARKETING</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">ALAMAT</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">DEALER TYPE</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">No. Tlp Telemarketing</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">No. Tlp Rebate</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">Email</th>
              <th scope="col" rowspan="2" class="py-2 px-3 border-r border-gray-200">Agreement</th>
              <th
                v-if="canEdit || canDelete"
                scope="col"
                rowspan="2"
                class="py-2 px-3 text-center bg-gray-50 border-l border-gray-200 sticky right-0 z-20 shadow-[-3px_0_6px_-2px_rgba(0,0,0,0.06)]"
              >
                Aksi
              </th>
            </tr>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
              <th scope="col" class="py-1.5 px-3 border-r border-gray-200">IDE DCR</th>
              <th scope="col" class="py-1.5 px-3 border-r border-gray-200">DEALER NAME</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-200 bg-white">
            <tr v-if="isLoading">
              <td :colspan="24 + ((canEdit || canDelete) ? 1 : 0)" class="py-8 text-center text-gray-500">
                Memuat data...
              </td>
            </tr>
            <tr v-else-if="dealers.length === 0">
              <td :colspan="24 + ((canEdit || canDelete) ? 1 : 0)" class="py-8 text-center text-gray-500">
                Tidak ada data dealer yang ditemukan.
              </td>
            </tr>
            <tr
              v-else
              v-for="(d, idx) in dealers"
              :key="d.id"
              class="group hover:bg-gray-50/70 text-gray-700 font-normal"
            >
              <!-- 1. NO -->
              <td class="py-2 px-2.5 text-center border-r border-gray-100 whitespace-nowrap tabular-nums text-gray-600">
                {{ (currentPage - 1) * perPage + idx + 1 }}
              </td>
              <!-- 2. KODE CUST -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap text-gray-900 font-medium tabular-nums">
                {{ d.kode_bt || '-' }}
              </td>
              <!-- 3. ALIAS NAME -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap max-w-[240px] truncate" :title="d.alias || ''">
                {{ d.alias || '-' }}
              </td>
              <!-- 4. SALES -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.sales_person || '-' }}
              </td>
              <!-- 5. ASM -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.asm || '-' }}
              </td>
              <!-- 6. REGION -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.region || '-' }}
              </td>
              <!-- 7. STATUS -->
              <td class="py-2 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <button
                  v-if="canEdit"
                  type="button"
                  @click="toggleDealerStatus(d)"
                  class="text-xs hover:underline cursor-pointer"
                  :class="d.is_active ? 'text-gray-800' : 'text-gray-400'"
                  title="Klik untuk ubah status aktif/nonaktif"
                >
                  {{ d.dealer_status || (d.is_active ? 'ACTIVE' : 'INACTIVE') }}
                </button>
                <span v-else class="text-xs" :class="d.is_active ? 'text-gray-800' : 'text-gray-400'">
                  {{ d.dealer_status || (d.is_active ? 'ACTIVE' : 'INACTIVE') }}
                </span>
              </td>
              <!-- 8. KATEGORI DEALER -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.dealer_category || '-' }}
              </td>
              <!-- 9. PROMOTOR -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.promotor || '-' }}
              </td>
              <!-- 10. NON PROMOTOR -->
              <td class="py-2 px-3 text-center border-r border-gray-100 whitespace-nowrap tabular-nums">
                {{ d.non_promotor || '-' }}
              </td>
              <!-- 11. NPWP -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap tabular-nums">
                {{ d.npwp || '-' }}
              </td>
              <!-- 12. DEALER NAME -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap max-w-[240px] truncate text-gray-900" :title="d.dealer_name || ''">
                {{ d.dealer_name || '-' }}
              </td>
              <!-- 13. KOTA -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.city || '-' }}
              </td>
              <!-- 14. DAERAH -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.daerah || '-' }}
              </td>
              <!-- 15. CODE PRINCIPAL: IDE DCR -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap tabular-nums">
                {{ d.id_realme || '-' }}
              </td>
              <!-- 16. CODE PRINCIPAL: DEALER NAME -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap max-w-[240px] truncate" :title="d.gs_name || ''">
                {{ d.gs_name || '-' }}
              </td>
              <!-- 17. R NOTE -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.reffnote || '-' }}
              </td>
              <!-- 18. TELEMARKETING -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.telemarketing || '-' }}
              </td>
              <!-- 19. ALAMAT -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap max-w-[280px] truncate" :title="d.address || ''">
                {{ d.address || '-' }}
              </td>
              <!-- 20. DEALER TYPE -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ d.npwp_type || '-' }}
              </td>
              <!-- 21. No. Tlp Telemarketing -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap tabular-nums">
                {{ d.telemarketing_phone || '-' }}
              </td>
              <!-- 22. No. Tlp Rebate -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap tabular-nums">
                {{ d.rebate_phone || '-' }}
              </td>
              <!-- 23. Email -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap max-w-[220px] truncate" :title="d.email || ''">
                <span v-if="d.email" class="text-gray-900">{{ d.email }}</span>
                <span v-else class="text-gray-400">-</span>
              </td>
              <!-- 24. Agreement -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                <template v-if="d.agreement_url">
                  <a :href="d.agreement_url" target="_blank" rel="noopener" class="text-gray-900 underline">Lihat</a>
                  <span v-if="d.agreement_updated_at" class="ml-1.5 text-[11px] text-gray-500">{{ formatDate(d.agreement_updated_at) }}</span>
                </template>
                <span v-else class="text-gray-400">-</span>
              </td>
              <!-- 25. Aksi (Sticky Right) -->
              <td
                v-if="canEdit || canDelete"
                class="py-2 px-2.5 text-center whitespace-nowrap bg-white group-hover:bg-gray-50 border-l border-gray-200 sticky right-0 z-10 shadow-[-3px_0_6px_-2px_rgba(0,0,0,0.06)]"
              >
                <div class="inline-flex items-center justify-center gap-1">
                  <button
                    v-if="canEdit"
                    type="button"
                    @click="openEditModal(d)"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-gray-500 hover:text-gray-900 hover:bg-gray-100 transition cursor-pointer"
                    title="Edit Dealer"
                  >
                    <PencilIcon class="w-3.5 h-3.5" />
                  </button>
                  <button
                    v-if="canDelete"
                    type="button"
                    @click="confirmDelete(d)"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-gray-400 hover:text-red-600 hover:bg-red-50 transition cursor-pointer"
                    title="Hapus Dealer"
                  >
                    <Trash2Icon class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>

        <table v-else class="w-full text-left text-[11px] xl:text-xs text-gray-900 border-collapse">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold leading-tight">
              <th scope="col" class="py-2 px-1.5 lg:px-2 text-center w-8 xl:w-10 border-r border-gray-200 whitespace-nowrap">No</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200 whitespace-nowrap">Kode BT</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200">Nama Dealer</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200">ID Realme / Nama GS</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200">Jenis NPWP</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200">Region</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200">Email</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200">Telemarketing</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200">Sales</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-200 whitespace-nowrap">Agreement</th>
              <th scope="col" class="py-2 px-1.5 lg:px-2 text-center border-r border-gray-200 whitespace-nowrap">Status</th>
              <th v-if="canEdit || canDelete" scope="col" class="py-2 px-1.5 lg:px-2 text-right whitespace-nowrap">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-200 bg-white">
            <tr v-if="isLoading">
              <td :colspan="11 + ((canEdit || canDelete) ? 1 : 0)" class="py-8 text-center text-gray-500">
                Memuat data...
              </td>
            </tr>
            <tr v-else-if="dealers.length === 0">
              <td :colspan="11 + ((canEdit || canDelete) ? 1 : 0)" class="py-8 text-center text-gray-500">
                Tidak ada data dealer yang ditemukan.
              </td>
            </tr>
            <tr
              v-else
              v-for="(d, idx) in dealers"
              :key="d.id"
              class="hover:bg-gray-50/70 text-gray-700 font-normal"
            >
              <!-- 1. No -->
              <td class="py-2 px-1.5 lg:px-2 text-center border-r border-gray-100 whitespace-nowrap tabular-nums">
                {{ (currentPage - 1) * perPage + idx + 1 }}
              </td>

              <!-- 2. Kode BT -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-nowrap text-gray-900 tabular-nums">
                {{ d.kode_bt || '-' }}
              </td>

              <!-- 3. Nama Dealer -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-normal min-w-[105px] xl:min-w-[140px] max-w-[230px] 2xl:max-w-none break-words leading-snug" :title="d.dealer_name">
                <div class="text-gray-900">{{ d.dealer_name || '-' }}</div>
                <div v-if="d.alias && d.alias !== d.dealer_name" class="text-[10px] xl:text-[11px] text-gray-500">{{ d.alias }}</div>
              </td>

              <!-- 4. ID Realme -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-normal min-w-[90px] xl:min-w-[120px] max-w-[190px] 2xl:max-w-none break-words leading-snug">
                <div>{{ d.id_realme || '-' }}</div>
                <div v-if="d.gs_name" class="text-[10px] xl:text-[11px] text-gray-500">{{ d.gs_name }}</div>
              </td>

              <!-- Jenis NPWP -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-normal lg:whitespace-nowrap leading-snug">
                {{ d.npwp_type || '-' }}
              </td>

              <!-- 5. Region -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-normal break-words leading-snug max-w-[130px] xl:max-w-[165px] 2xl:max-w-none">
                {{ d.region || '-' }}
              </td>

              <!-- Email toko -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-normal [overflow-wrap:anywhere] leading-snug max-w-[140px] xl:max-w-[180px] 2xl:max-w-[260px]" :title="d.email || ''">
                <span v-if="d.email" class="text-gray-900">{{ d.email }}</span>
                <span v-else class="text-gray-400">-</span>
              </td>

              <!-- 6. Telemarketing -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-normal break-words leading-snug max-w-[125px] xl:max-w-[155px] 2xl:max-w-none">
                <div>{{ d.telemarketing || '-' }}</div>
                <div v-if="d.telemarketing_phone" class="text-[10px] xl:text-[11px] text-gray-500 whitespace-nowrap tabular-nums">{{ d.telemarketing_phone }}</div>
              </td>

              <!-- 7. Sales -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-normal break-words leading-snug max-w-[115px] xl:max-w-[145px] 2xl:max-w-none">
                {{ d.sales_person || '-' }}
              </td>

              <!-- Agreement toko -->
              <td class="py-2 px-1.5 lg:px-2 xl:px-2.5 border-r border-gray-100 whitespace-nowrap leading-snug">
                <template v-if="d.agreement_url">
                  <a :href="d.agreement_url" target="_blank" rel="noopener" class="text-gray-900 underline">Lihat</a>
                  <div v-if="d.agreement_updated_at" class="text-[10px] xl:text-[11px] text-gray-500">{{ formatDate(d.agreement_updated_at) }}</div>
                </template>
                <span v-else class="text-gray-400">-</span>
              </td>

              <!-- 8. Status -->
              <td class="py-2 px-1.5 lg:px-2 text-center border-r border-gray-100 whitespace-nowrap">
                <button
                  v-if="canEdit"
                  type="button"
                  @click="toggleDealerStatus(d)"
                  class="text-[11px] xl:text-xs hover:underline cursor-pointer"
                  :class="d.is_active ? 'text-gray-700' : 'text-gray-400'"
                >
                  {{ d.is_active ? 'Aktif' : 'Nonaktif' }}
                </button>
                <span v-else class="text-[11px] xl:text-xs" :class="d.is_active ? 'text-gray-700' : 'text-gray-400'">
                  {{ d.is_active ? 'Aktif' : 'Nonaktif' }}
                </span>
              </td>

              <!-- 9. Aksi -->
              <td v-if="canEdit || canDelete" class="py-2 px-1.5 lg:px-2 text-right whitespace-nowrap">
                <div class="flex items-center justify-end gap-0.5 xl:gap-1">
                  <button v-if="canEdit"
                    type="button"
                    @click="openEditModal(d)"
                    class="h-6 w-6 xl:h-7 xl:w-7 inline-flex items-center justify-center rounded-md text-gray-500 hover:text-gray-900 hover:bg-gray-100 transition cursor-pointer"
                    title="Edit Dealer"
                  >
                    <PencilIcon class="w-3.5 h-3.5" />
                  </button>
                  <button v-if="canDelete"
                    type="button"
                    @click="confirmDelete(d)"
                    class="h-6 w-6 xl:h-7 xl:w-7 inline-flex items-center justify-center rounded-md text-gray-400 hover:text-red-600 hover:bg-red-50 transition cursor-pointer"
                    title="Hapus Dealer"
                  >
                    <Trash2Icon class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Pagination (Matching Form Program exact typography and buttons) -->
      <div
        v-if="totalRows > 0"
        class="p-3 sm:px-4 border-t border-gray-200 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-gray-600"
      >
        <!-- Layar kecil: label "Menampilkan" disembunyikan agar tidak melebar -->
        <div class="flex items-center gap-2">
          <span><span class="hidden sm:inline">Menampilkan </span>{{ fromRow }} - {{ toRow }} dari {{ totalRows }} data</span>
          <select
            v-model="perPage"
            @change="fetchDealers(1)"
            class="h-7 px-2 border border-gray-300 rounded bg-white text-xs cursor-pointer focus:outline-none"
          >
            <option :value="15">15 / hal</option>
            <option :value="25">25 / hal</option>
            <option :value="50">50 / hal</option>
            <option :value="100">100 / hal</option>
          </select>
        </div>

        <div class="flex items-center gap-1">
          <button
            type="button"
            @click="fetchDealers(currentPage - 1)"
            :disabled="currentPage <= 1 || isLoading"
            class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 disabled:opacity-40 transition cursor-pointer flex items-center gap-1"
          >
            <ChevronLeftIcon class="w-3.5 h-3.5" />
            <span>Sebelumnya</span>
          </button>
          <button
            type="button"
            @click="fetchDealers(currentPage + 1)"
            :disabled="currentPage >= totalPages || isLoading"
            class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 disabled:opacity-40 transition cursor-pointer flex items-center gap-1"
          >
            <span>Selanjutnya</span>
            <ChevronRightIcon class="w-3.5 h-3.5" />
          </button>
        </div>
      </div>
    </div>

    <!-- ================= MODAL TAMBAH / EDIT DEALER ================= -->
    <div
      v-if="isModalOpen"
      class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs"
    >
      <div class="bg-white rounded-xl max-w-2xl w-full p-5 shadow-xl border border-gray-200 space-y-4 max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
          <h3 class="text-sm font-bold text-gray-950">
            {{ isEditMode ? 'Edit Master Dealer' : 'Tambah Master Dealer' }}{{ isMsi ? ` · ${brand.name}` : '' }}
          </h3>
          <button
            type="button"
            @click="isModalOpen = false"
            class="text-gray-400 hover:text-gray-600 cursor-pointer"
          >
            <XIcon class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="submitForm" class="space-y-3.5 text-xs">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block font-medium text-gray-900 mb-1">
                {{ isMsi ? 'Kode Cust' : 'Kode BT (ID Customer)' }} <span class="text-rose-500">*</span>
              </label>
              <input
                type="text"
                v-model="formData.kode_bt"
                required
                :placeholder="isMsi ? 'cth: 321.068' : 'cth: BT02657'"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 uppercase"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">
                Nama Dealer / Toko <span class="text-rose-500">*</span>
              </label>
              <input
                type="text"
                v-model="formData.dealer_name"
                required
                placeholder="cth: AWEI CELL"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">{{ isMsi ? 'Alias Name' : 'Alias' }}</label>
              <input
                type="text"
                v-model="formData.alias"
                placeholder="Nama panggilan toko"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">{{ isMsi ? 'IDE DCR' : 'ID Realme (ID GS)' }}</label>
              <input
                type="text"
                v-model="formData.id_realme"
                :placeholder="isMsi ? 'cth: ID427802' : 'cth: DLDF6507'"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 uppercase"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">{{ isMsi ? 'Nama DCR' : 'Nama GS' }}</label>
              <input
                type="text"
                v-model="formData.gs_name"
                :placeholder="isMsi ? 'Nama toko sesuai IDE DCR' : 'Nama toko sesuai ID Realme'"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">Region</label>
              <input
                type="text"
                v-model="formData.region"
                list="region-datalist"
                :placeholder="isMsi ? 'cth: SUMATERA SELATAN' : 'cth: BIG BANDUNG'"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
              <datalist id="region-datalist">
                <option v-for="r in masterRegions" :key="r" :value="r" />
              </datalist>
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">{{ isMsi ? 'R Note' : 'Reffnote (DP)' }}</label>
              <input
                type="text"
                v-model="formData.reffnote"
                :placeholder="isMsi ? 'cth: T-PALEMBANG' : 'cth: REALME - DP BANDUNG'"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">Kota</label>
              <input
                type="text"
                v-model="formData.city"
                placeholder="cth: PALEMBANG"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">Daerah</label>
              <input
                type="text"
                v-model="formData.daerah"
                placeholder="cth: SUMATERA SELATAN"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">Status Dealer</label>
              <input
                type="text"
                v-model="formData.dealer_status"
                @input="syncActiveFromMsiStatus"
                list="msi-status-datalist"
                placeholder="cth: ACTIVE / IDLE / PASSIVE"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 uppercase"
              />
              <datalist id="msi-status-datalist">
                <option v-for="s in ['ACTIVE', 'IDLE', 'PASSIVE', 'INACTIVE', 'PROSPECT', 'NOO VILLAON', 'DEALER NOO']" :key="s" :value="s" />
              </datalist>
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">Kategori Dealer</label>
              <input
                type="text"
                v-model="formData.dealer_category"
                list="msi-category-datalist"
                placeholder="cth: RKA / GOLDEN DEALER / IR DEALER"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
              <datalist id="msi-category-datalist">
                <option v-for="c in ['RKA', 'GOLDEN DEALER', 'IR DEALER', 'NOO VILLAON']" :key="c" :value="c" />
              </datalist>
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">Promotor</label>
              <input
                type="text"
                v-model="formData.promotor"
                list="msi-promotor-datalist"
                placeholder="cth: PROMOTOR"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
              <datalist id="msi-promotor-datalist">
                <option value="PROMOTOR" />
              </datalist>
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">Non Promotor</label>
              <input
                type="text"
                v-model="formData.non_promotor"
                placeholder="cth: 2"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div class="sm:col-span-2">
              <label for="dealer-agreement-url" class="block font-medium text-gray-900 mb-1">Link Agreement</label>
              <input
                id="dealer-agreement-url"
                type="url"
                v-model="formData.agreement_url"
                placeholder="https://drive.google.com/..."
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
              <p class="mt-1 text-[11px] text-gray-500">
                {{ isMsi
                  ? `Agreement toko untuk brand ${brand.name}.`
                  : 'Satu agreement bertanda tangan per toko, dipakai otomatis di Form Program Realme.' }}
              </p>
            </div>
          </div>

          <div class="pt-1 grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label class="block font-medium text-gray-900 mb-1">NPWP / NIK</label>
              <input
                type="text"
                v-model="formData.npwp"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">Nama NPWP / NIK</label>
              <input
                type="text"
                v-model="formData.npwp_name"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">{{ isMsi ? 'Tipe Dealer' : 'Jenis NPWP' }}</label>
              <input
                type="text"
                v-model="formData.npwp_type"
                list="npwp-type-datalist"
                :placeholder="isMsi ? 'PKP / NON PKP' : 'PRIBADI / BADAN'"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 uppercase"
              />
              <datalist id="npwp-type-datalist">
                <option v-for="t in (isMsi ? ['PKP', 'NON PKP', 'PKP PRIBADI', 'NON PKP BADAN', 'PKP PP.55'] : ['PRIBADI', 'PRIBADI PKP', 'BADAN', 'BADAN NON', 'BADAN PP.55', 'NON'])" :key="t" :value="t" />
              </datalist>
            </div>
          </div>

          <div class="pt-1 grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block font-medium text-gray-900 mb-1">Telemarketing</label>
              <input
                type="text"
                v-model="formData.telemarketing"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">{{ isMsi ? 'No. Tlp Telemarketing' : 'No. WA Telemarketing' }}</label>
              <input
                type="text"
                v-model="formData.telemarketing_phone"
                placeholder="08xxxxxxxxxx"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">No. Tlp Rebate</label>
              <input
                type="text"
                v-model="formData.rebate_phone"
                placeholder="+62 8xx-xxxx-xxxx"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">{{ isMsi ? 'Sales Area' : 'Sales' }}</label>
              <input
                type="text"
                v-model="formData.sales_person"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div v-if="isMsi">
              <label class="block font-medium text-gray-900 mb-1">ASM</label>
              <input
                type="text"
                v-model="formData.asm"
                placeholder="Nama ASM"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">No. WhatsApp Toko</label>
              <input
                type="text"
                v-model="formData.whatsapp"
                placeholder="08xxxxxxxxxx"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">Email Toko</label>
              <input
                type="text"
                v-model="formData.email"
                placeholder="cth: toko@gmail.com"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 lowercase"
              />
            </div>
            <div>
              <label class="block font-medium text-gray-900 mb-1">Nama PIC Toko</label>
              <input
                type="text"
                v-model="formData.pic_name"
                placeholder="Nama PIC toko"
                class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
          </div>

          <!-- Alamat -->
          <div>
            <label class="block font-medium text-gray-900 mb-1">Alamat Fisik Toko</label>
            <textarea
              v-model="formData.address"
              rows="2"
              placeholder="Alamat toko..."
              class="w-full p-2.5 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
            ></textarea>
          </div>

          <!-- Status Aktif Checkbox -->
          <div class="flex items-center gap-2 pt-1">
            <input
              type="checkbox"
              id="is_active_dealer"
              v-model="formData.is_active"
              class="w-4 h-4 rounded text-gray-900 focus:ring-gray-900 border-gray-300 cursor-pointer"
            />
            <label for="is_active_dealer" class="text-xs text-gray-700 cursor-pointer select-none">
              Status Aktif
            </label>
          </div>

          <!-- Buttons -->
          <div class="pt-3 flex items-center justify-end gap-2 border-t border-gray-100">
            <button
              type="button"
              @click="isModalOpen = false"
              class="h-8 px-3 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 text-xs font-medium cursor-pointer"
            >
              Batal
            </button>
            <button
              type="submit"
              :disabled="isSaving"
              class="h-8 px-4 rounded-lg bg-gray-900 hover:bg-gray-800 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
            >
              <span>{{ isSaving ? 'Menyimpan...' : 'Simpan Dealer' }}</span>
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- ================= MODAL HAPUS ================= -->
    <div
      v-if="dealerToDelete"
      class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs"
    >
      <div class="bg-white rounded-xl max-w-sm w-full p-5 shadow-lg border border-gray-200 space-y-3">
        <h3 class="text-sm font-bold text-gray-950">Hapus Master Dealer</h3>
        <p class="text-xs text-gray-600">
          Hapus dealer <strong class="text-gray-900">{{ dealerToDelete.dealer_name }}</strong> (ID: {{ dealerToDelete.id_realme }})?
        </p>
        <div class="flex items-center justify-end gap-2 pt-2">
          <button v-if="canDelete"
            type="button"
            @click="dealerToDelete = null"
            class="h-8 px-3 rounded-lg border border-gray-300 hover:bg-gray-50 text-xs font-medium text-gray-700 cursor-pointer"
          >
            Batal
          </button>
          <button v-if="canDelete"
            type="button"
            @click="executeDelete"
            :disabled="isDeleting"
            class="h-8 px-3 rounded-lg bg-red-600 hover:bg-red-700 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
          >
            <span>{{ isDeleting ? 'Menghapus...' : 'Hapus' }}</span>
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onUnmounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import axios from 'axios';
import { notify } from '@/composables/useNotify';
import { useAuth } from '@/composables/useAuth';
import { useBrands, brandName } from '@/composables/useBrands';
import { companySlug, companyUrl, useCompany } from '@/composables/useCompany';
import AreaTabs from '@/components/AreaTabs.vue';
import DealerImportModal from '@/components/DealerImportModal.vue';
import DealerEmailImportModal from '@/components/DealerEmailImportModal.vue';
import { useAutoRefresh, createRequestTracker } from '@/composables/useAutoRefresh';
import { downloadExport } from '@/lib/download';
import {
  ChevronRightIcon,
  ChevronLeftIcon,
  ChevronDownIcon,
  SearchIcon,
  XIcon,
  PencilIcon,
  Trash2Icon,
} from 'lucide-vue-next';

const route = useRoute();
const router = useRouter();
const { canEdit , canCreate, canDelete } = useAuth();
const { companyName } = useCompany();
const { brand } = useBrands();
const isMsi = computed(() => companySlug === 'msi' || route.params.brand === 'motopad');
const skippedRowsUrl = companyUrl('/api/dealers/import/skipped');

const isImportModalOpen = ref(false);
const isEmailImportOpen = ref(false);

// Menu Import: data toko dan agreement memakai import di background, email langsung dengan preview
const IMPORT_OPTIONS = computed(() => [
  { type: 'dealers', label: 'Data Dealer', hint: isMsi.value ? 'File Master Dealer MSI' : 'File Master Customer CV TOP' },
  { type: 'agreements', label: 'Agreement', hint: 'File Draft Program (Kode BT + AGREMENT)' },
  { type: 'email', label: 'Email', hint: isMsi.value ? 'Kode Cust / IDE DCR / Nama + Email' : 'Kode BT / ID GS / Nama + Email' },
]);
const importType = ref('dealers');
const showImportMenu = ref(false);
const importMenuRef = ref(null);

const openImport = (type) => {
  showImportMenu.value = false;
  if (!(canCreate.value && canEdit.value)) return;
  if (type === 'email') {
    isEmailImportOpen.value = true;
    return;
  }
  importType.value = type;
  isImportModalOpen.value = true;
};

const closeImportMenuOnOutsideClick = (event) => {
  if (importMenuRef.value && !importMenuRef.value.contains(event.target)) {
    showImportMenu.value = false;
  }
};
const dealers = ref([]);
const totalRows = ref(0);
const currentPage = ref(1);
const totalPages = ref(1);
const perPage = ref(25);
const isLoading = ref(false);

const fromRow = computed(() => (totalRows.value === 0 ? 0 : (currentPage.value - 1) * perPage.value + 1));
const toRow = computed(() => Math.min(currentPage.value * perPage.value, totalRows.value));

const availableRegions = ref([]);

// Pilihan region dari Master Region area yang sedang dibuka
const masterRegions = ref([]);
const fetchMasterRegions = async () => {
  try {
    const res = await axios.get('/api/regions/options');
    masterRegions.value = res.data?.data || [];
  } catch (err) {
    // Ignore error
  }
};

const searchQuery = ref('');
const filterRegion = ref('all');
const filterAgreement = ref('all');
const filterEmail = ref('all');
let searchTimeout = null;

const isModalOpen = ref(false);
const isEditMode = ref(false);
const isSaving = ref(false);
const dealerToDelete = ref(null);
const isDeleting = ref(false);

const formData = reactive({
  id: null,
  id_realme: '',
  dealer_name: '',
  kode_bt: '',
  alias: '',
  gs_name: '',
  npwp: '',
  npwp_name: '',
  npwp_type: '',
  reffnote: '',
  telemarketing: '',
  telemarketing_phone: '',
  rebate_phone: '',
  sales_person: '',
  asm: '',
  region: '',
  city: '',
  daerah: '',
  dealer_status: '',
  dealer_category: '',
  promotor: '',
  non_promotor: '',
  address: '',
  whatsapp: '',
  email: '',
  pic_name: '',
  agreement_url: '',
  is_active: true,
});

const formatDate = (value) => {
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
};

// Email dipecah di depan "@" supaya bila kolom sempit turun baris di situ, bukan di tengah kata
const emailParts = (email) => {
  const at = email.indexOf('@');
  return at > 0 ? [email.slice(0, at), email.slice(at)] : [email, ''];
};

const startDealersRequest = createRequestTracker();

async function fetchDealers(page = 1, { silent = false } = {}) {
  const isLatest = startDealersRequest();
  if (!silent) isLoading.value = true;
  currentPage.value = page;

  try {
    const params = {
      page,
      per_page: perPage.value,
      search: searchQuery.value.trim() || undefined,
      region: filterRegion.value !== 'all' ? filterRegion.value : undefined,
      agreement: filterAgreement.value !== 'all' ? filterAgreement.value : undefined,
      email: filterEmail.value !== 'all' ? filterEmail.value : undefined,
    };
    const res = await axios.get('/api/dealers', { params });
    if (!isLatest()) return;
    if (res.data?.success) {
      dealers.value = res.data.data.data || [];
      totalRows.value = res.data.data.total || 0;
      totalPages.value = res.data.data.last_page || 1;
      perPage.value = res.data.data.per_page || 25;
      availableRegions.value = res.data.regions || [];
    }
  } catch (e) {
    if (!silent) notify.error(e.response?.data?.message || e.message, { title: 'Gagal memuat data dealer' });
  } finally {
    if (!silent && isLatest()) isLoading.value = false;
  }
}

// Berhenti selama modal terbuka atau import berjalan (selesai import, daftar dimuat ulang sendiri)
useAutoRefresh(() => fetchDealers(currentPage.value, { silent: true }), {
  isPaused: () => isLoading.value || isModalOpen.value || isImportModalOpen.value || dealerToDelete.value !== null
    || isSaving.value || isDeleting.value || isImportActive.value,
});

function handleSearchInput() {
  if (searchTimeout) clearTimeout(searchTimeout);
  searchTimeout = setTimeout(() => {
    fetchDealers(1);
  }, 300);
}

function openCreateModal() {
  isEditMode.value = false;
  Object.assign(formData, {
    id: null,
    id_realme: '',
    dealer_name: '',
    kode_bt: '',
    alias: '',
    gs_name: '',
    npwp: '',
    npwp_name: '',
    npwp_type: '',
    reffnote: '',
    telemarketing: '',
    telemarketing_phone: '',
    rebate_phone: '',
    sales_person: '',
    asm: '',
    region: filterRegion.value !== 'all' ? filterRegion.value : '',
    city: '',
    daerah: '',
    dealer_status: isMsi.value ? 'ACTIVE' : '',
    dealer_category: '',
    promotor: '',
    non_promotor: '',
    address: '',
    whatsapp: '',
    email: '',
    pic_name: '',
    agreement_url: '',
    is_active: true,
  });
  isModalOpen.value = true;
}

function openEditModal(d) {
  isEditMode.value = true;
  Object.assign(formData, {
    id: d.id,
    id_realme: d.id_realme || '',
    dealer_name: d.dealer_name,
    kode_bt: d.kode_bt || '',
    alias: d.alias || '',
    gs_name: d.gs_name || '',
    npwp: d.npwp || '',
    npwp_name: d.npwp_name || '',
    npwp_type: d.npwp_type || '',
    reffnote: d.reffnote || '',
    telemarketing: d.telemarketing || '',
    telemarketing_phone: d.telemarketing_phone || '',
    rebate_phone: d.rebate_phone || '',
    sales_person: d.sales_person || '',
    asm: d.asm || '',
    region: d.region || '',
    city: d.city || '',
    daerah: d.daerah || '',
    dealer_status: d.dealer_status || '',
    dealer_category: d.dealer_category || '',
    promotor: d.promotor || '',
    non_promotor: d.non_promotor || '',
    address: d.address || '',
    whatsapp: d.whatsapp || '',
    email: d.email || '',
    pic_name: d.pic_name || '',
    agreement_url: d.agreement_url || '',
    is_active: Boolean(d.is_active),
  });
  isModalOpen.value = true;
}

async function submitForm() {
  if (!(isEditMode.value ? canEdit.value : canCreate.value)) return;
  isSaving.value = true;
  try {
    const payload = {
      ...formData,
      ...(isMsi.value ? { brand: brand.value.slug } : {}),
    };
    if (isEditMode.value) {
      await axios.put(`/api/dealers/${formData.id}`, payload);
    } else {
      await axios.post('/api/dealers', payload);
    }
    isModalOpen.value = false;
    await fetchDealers(currentPage.value);
  } catch (e) {
    notify.error(e.response?.data?.message || 'Gagal menyimpan data dealer.');
  } finally {
    isSaving.value = false;
  }
}

function syncActiveFromMsiStatus() {
  if (!isMsi.value) return;
  const status = String(formData.dealer_status || '').trim().toUpperCase();
  if (!status) return;
  formData.is_active = !['DISABLED', 'NONAKTIF', 'NON AKTIF', 'INACTIVE', 'TUTUP'].includes(status);
}

async function toggleDealerStatus(d) {
  if (!canEdit.value) return;
  try {
    const res = await axios.patch(`/api/dealers/${d.id}/toggle-status`);
    if (res.data?.success) {
      d.is_active = res.data.data.is_active;
      if (isMsi.value) {
        d.dealer_status = res.data.data.dealer_status;
      }
    }
  } catch (e) {
    notify.error(e.response?.data?.message || e.message, { title: 'Gagal mengubah status' });
  }
}

function confirmDelete(d) {
  dealerToDelete.value = d;
}

async function executeDelete() {
  if (!canDelete.value || !dealerToDelete.value) return;
  isDeleting.value = true;
  try {
    const res = await axios.delete(`/api/dealers/${dealerToDelete.value.id}`);
    if (res.data?.success) {
      dealerToDelete.value = null;
      await fetchDealers(currentPage.value);
    }
  } catch (e) {
    notify.error(e.response?.data?.message || 'Gagal menghapus dealer.');
  } finally {
    isDeleting.value = false;
  }
}

// Import di background: status dicek berkala selama masih menunggu / berjalan
const DISMISSED_IMPORT_KEY = 'dealer-import-dismissed';
const importStatus = ref(null);
// Import agreement yang gagal / berhenti di tengah bisa dilanjutkan dari kelompok toko terakhir yang tersimpan
const canResumeImport = ref(false);
const isResumingImport = ref(false);
const dismissedImportAt = ref(readDismissedImport());
let importPollTimer = null;

// Masih tercatat berjalan, tapi lama tidak ada kabar (mis. proses mati): dianggap berhenti
const isImportStalled = computed(() => ['queued', 'running'].includes(importStatus.value?.state) && canResumeImport.value);
const isImportActive = computed(() => ['queued', 'running'].includes(importStatus.value?.state) && !canResumeImport.value);
const isImportStatusVisible = computed(() => importStatus.value && (isImportActive.value || importStatus.value.queued_at !== dismissedImportAt.value));
const importProgressPercent = computed(() => {
  const progress = importStatus.value?.progress;
  return progress?.total ? Math.round((progress.done / progress.total) * 100) : 0;
});
const isImportWaitingLong = computed(() => importStatus.value?.state === 'queued' && Date.now() - new Date(importStatus.value.queued_at).getTime() > 2 * 60 * 1000);
const formatCount = (value) => Number(value || 0).toLocaleString('id-ID');
const importAreaSummary = computed(() =>
  Object.entries(importStatus.value?.result?.per_area || {}).map(([area, count]) => `${area}: ${count}`).join(' · ')
);
const importBrandBadge = computed(() => {
  const slug = importStatus.value?.brand || importStatus.value?.result?.brand;
  if (!isMsi.value || !slug) return '';
  return ` [${brandName(slug)}]`;
});

function handleImportStarted(status) {
  applyImportStatus(status);
  if (isMsi.value && status?.brand && status.brand !== brand.value.slug) {
    router.push({ name: route.name, params: { ...route.params, brand: status.brand }, query: route.query });
  }
}

function readDismissedImport() {
  try {
    return localStorage.getItem(DISMISSED_IMPORT_KEY);
  } catch {
    return null;
  }
}

function dismissImportStatus() {
  dismissedImportAt.value = importStatus.value?.queued_at || null;
  try {
    localStorage.setItem(DISMISSED_IMPORT_KEY, dismissedImportAt.value || '');
  } catch {
    // Tanpa penyimpanan browser, status tetap tertutup sampai halaman dimuat ulang
  }
}

function applyImportStatus(status, canResume = false) {
  const wasActive = isImportActive.value;
  importStatus.value = status || null;
  canResumeImport.value = Boolean(canResume);

  clearTimeout(importPollTimer);
  if (isImportActive.value) {
    importPollTimer = setTimeout(fetchImportStatus, 3000);
  } else if (wasActive) {
    // Baru selesai: tampilkan data terbaru
    fetchDealers(1);
    fetchMasterRegions();
  }
}

async function fetchImportStatus() {
  try {
    const res = await axios.get('/api/dealers/import/status');
    applyImportStatus(res.data.status, res.data.can_resume);
  } catch {
    if (isImportActive.value) importPollTimer = setTimeout(fetchImportStatus, 10000);
  }
}

async function resumeImport() {
  if (!(canCreate.value && canEdit.value)) return;
  isResumingImport.value = true;
  try {
    const res = await axios.post('/api/dealers/import/resume');
    applyImportStatus(res.data.status, res.data.can_resume);
  } catch (e) {
    notify.error(e.response?.data?.message || e.message, { title: 'Import tidak bisa dilanjutkan' });
    fetchImportStatus();
  } finally {
    isResumingImport.value = false;
  }
}

watch(
  () => [route.params.brand, route.params.area],
  () => {
    filterRegion.value = 'all';
    fetchMasterRegions();
    fetchDealers(1);
  },
);

onMounted(() => {
  fetchMasterRegions();
  fetchDealers(1);
  fetchImportStatus();
  document.addEventListener('click', closeImportMenuOnOutsideClick);
});

onUnmounted(() => {
  clearTimeout(importPollTimer);
  document.removeEventListener('click', closeImportMenuOnOutsideClick);
});
</script>

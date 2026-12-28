<template>
  <div class="space-y-4 font-sans">
    <!-- Breadcrumbs (Filament style) -->
    <div class="flex items-center gap-1.5 text-xs text-gray-500 font-medium">
      <span>Data Program</span>
      <template v-if="hasMultiArea">
        <ChevronRightIcon class="w-4 h-4 text-gray-400" />
        <span>{{ area.label }}</span>
      </template>
      <ChevronRightIcon class="w-4 h-4 text-gray-400" />
      <span class="text-gray-800 font-medium">List</span>
    </div>

    <AreaTabs />

    <!-- Header Page (Filament style) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-gray-950">Data Program{{ hasMultiArea ? ` ${area.label}` : '' }}</h1>
      </div>

      <!-- Menu Export / Import -->
      <div class="flex items-center gap-2">
        <!-- Dropdown Export / Import -->
        <div class="relative" ref="spreadsheetDropdownRef">
          <button
            type="button"
            @click="showSpreadsheetDropdown = !showSpreadsheetDropdown"
            class="h-9 px-3 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white text-xs font-medium text-gray-700 hover:bg-gray-50 transition shadow-2xs cursor-pointer whitespace-nowrap"
            title="Menu Export & Import Data Program"
          >
            <FileSpreadsheetIcon class="hidden sm:block w-3.5 h-3.5 text-gray-500" />
            <span>Export / Import</span>
            <ChevronDownIcon class="w-3.5 h-3.5 text-gray-400 ml-0.5 transition-transform duration-150" :class="showSpreadsheetDropdown && 'rotate-180'" />
          </button>

          <!-- Dropdown Menu; di layar kecil rata kiri agar tidak keluar layar -->
          <div
            v-if="showSpreadsheetDropdown"
            class="absolute left-0 sm:left-auto sm:right-0 top-full mt-1.5 w-48 bg-white rounded-lg shadow-lg border border-gray-200 p-1 z-50 font-sans"
          >
            <!-- Sinkronkan Sekarang, Buka Spreadsheet & Atur Link Spreadsheet disembunyikan; isi tabel dikelola dari aplikasi -->
            <button
              type="button"
              @click="handleExportExcel"
              :disabled="isExporting"
              class="w-full text-left px-2.5 py-1.5 text-xs font-normal text-gray-700 hover:bg-gray-100 hover:text-gray-900 rounded-md flex items-center gap-2 cursor-pointer disabled:opacity-50"
            >
              <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" class="w-3.5 h-3.5 shrink-0">
                <path fill="#166e40" d="M37 6H17a2 2 0 0 0-2 2v32a2 2 0 0 0 2 2h20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2z"/>
                <path fill="#23a455" d="M37 6H24v36h13a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2z"/>
                <path fill="#2ecc71" opacity=".35" d="M24 13h15v4H24zm0 7h15v4H24zm0 7h15v4H24zm0 7h15v4H24z"/>
                <path fill="#107c41" d="M22 13H8a2 2 0 0 0-2 2v18a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V15a2 2 0 0 0-2-2z"/>
                <path fill="#ffffff" d="M12.4 28.5l2.4-4.8 2.4 4.8h2.3l-3.5-6.5 3.3-6.5h-2.3l-2.2 4.7-2.2-4.7h-2.3l3.3 6.5-3.5 6.5h2.3z"/>
              </svg>
              <span>{{ isExporting ? 'Mengekspor...' : 'Export Excel (.xlsx)' }}</span>
            </button>

            <button
              type="button"
              @click="handleExportCsv"
              :disabled="isExporting"
              class="w-full text-left px-2.5 py-1.5 text-xs font-normal text-gray-700 hover:bg-gray-100 hover:text-gray-900 rounded-md flex items-center gap-2 cursor-pointer disabled:opacity-50"
            >
              <DownloadIcon class="w-3.5 h-3.5 text-gray-500 shrink-0" />
              <span>{{ isExporting ? 'Mengekspor...' : 'Export CSV (.csv)' }}</span>
            </button>

            <button
              v-if="canEdit"
              type="button"
              @click="openPoImport"
              class="w-full text-left px-2.5 py-1.5 text-xs font-normal text-gray-700 hover:bg-gray-100 hover:text-gray-900 rounded-md flex items-center gap-2 cursor-pointer"
            >
              <UploadIcon class="w-3.5 h-3.5 text-gray-500 shrink-0" />
              <span>Import No PO/SJ</span>
            </button>
          </div>
        </div>

      </div>
    </div>

    <!-- Alert Status Sinkronisasi / Update -->
    <div
      v-if="syncMessage"
      :class="[
        'p-3 rounded-lg border text-xs flex items-center justify-between transition',
        syncError
          ? 'bg-white border-rose-200 text-rose-700'
          : 'bg-white border-gray-200 text-gray-800'
      ]"
    >
      <div class="flex items-center gap-2">
        <AlertCircleIcon v-if="syncError" class="w-4 h-4 shrink-0 text-rose-500" />
        <CheckCircleIcon v-else class="w-4 h-4 shrink-0 text-emerald-600" />
        <span>{{ syncMessage }}</span>
      </div>
      <button @click="syncMessage = ''" class="text-xs font-medium text-gray-400 hover:text-gray-700 ml-4 cursor-pointer">
        &times;
      </button>
    </div>

    <!-- Filament Table Card -->
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm overflow-hidden">
      <!-- Toolbar (Search & Filter like Filament); daftar tetap diperbarui otomatis tanpa kontrol yang tampil -->
      <div class="p-3 sm:px-4 sm:py-3.5 border-b border-gray-100 grid grid-cols-[1fr_auto] items-center sm:flex sm:flex-row sm:justify-end gap-2">
        <!-- Region & Program Filters (tampil langsung di luar agar mudah terlihat) -->
        <div class="col-span-2 sm:col-span-1 relative sm:w-44">
          <select
            v-model="filters.region"
            @change="fetchData(1)"
            aria-label="Filter region"
            class="h-9 w-full rounded-lg border border-gray-300 bg-white px-3 pr-8 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer appearance-none shadow-2xs"
          >
            <option value="">Semua Region</option>
            <option v-for="reg in filterOptions.regions" :key="reg" :value="reg">{{ reg }}</option>
          </select>
          <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
        </div>
        <div class="col-span-2 sm:col-span-1 sm:w-56">
          <SearchableFilterSelect
            v-model="filters.program"
            :options="filterOptions.programs"
            label="Nama Program"
            all-label="Semua Program"
            search-placeholder="Cari program..."
            empty-text="Tidak ada program yang cocok"
            popover
            align="end"
            @change="fetchData(1)"
          />
        </div>

        <!-- Search Box & Filter Popover -->
        <div class="contents sm:flex items-center gap-2 sm:self-auto sm:w-auto">
          <!-- Search box with Magnifying glass -->
          <div class="relative flex-1 sm:w-72">
            <SearchIcon class="w-4 h-4 text-gray-400 absolute left-3 top-2.5 pointer-events-none" />
            <input
              v-model="filters.search"
              @input="debounceFetch"
              type="text"
              placeholder="Search dealer, program, kode BT, PO..."
              class="h-9 w-full pl-9 pr-3 text-xs text-gray-900 bg-white border border-gray-300 rounded-lg placeholder:text-gray-400 focus:outline-none focus:ring-1 focus:ring-gray-950 focus:border-gray-950 transition"
            />
          </div>

          <!-- Filter Popover with Active Badge Count (funnel with badge) -->
          <Popover v-model:open="isFilterOpen">
            <PopoverTrigger as-child>
              <button
                type="button"
                :class="[
                  'h-9 px-2.5 rounded-lg border text-xs font-medium inline-flex items-center gap-1.5 transition shadow-2xs cursor-pointer',
                  activeFilterCount > 0
                    ? 'border-gray-900 bg-gray-50 text-gray-950'
                    : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                ]"
                title="Buka Filter"
              >
                <FilterIcon class="w-4 h-4 text-gray-600" />
                <span
                  :class="[
                    'w-4 h-4 rounded-full text-[10px] font-semibold flex items-center justify-center',
                    activeFilterCount > 0 ? 'bg-gray-950 text-white' : 'bg-gray-100 text-gray-600'
                  ]"
                >
                  {{ activeFilterCount }}
                </span>
              </button>
            </PopoverTrigger>
            <PopoverContent class="w-80 p-3 space-y-3 max-h-[85vh] overflow-y-auto" align="end">
              <div class="text-xs font-semibold text-gray-900 border-b border-gray-100 pb-2 flex items-center justify-between">
                <span>Filter Data Program</span>
                <button
                  v-if="activeFilterCount > 0"
                  @click="resetFilters"
                  class="text-[11px] font-normal text-rose-600 hover:underline cursor-pointer"
                >
                  Reset
                </button>
              </div>

              <!-- Dealer Filter (pilihan yang bisa dicari) -->
              <SearchableFilterSelect
                v-model="filters.dealer"
                :options="filterOptions.dealers"
                label="Dealer"
                all-label="Semua Dealer"
                search-placeholder="Cari dealer..."
                empty-text="Tidak ada dealer yang cocok"
                @change="fetchData(1)"
              />

              <!-- Filter Status Purchase / Keterangan Approval -->
              <div class="space-y-1">
                <label class="text-[11px] font-medium text-gray-700">{{ isMsi ? 'Keterangan Approval' : 'Status Purchase' }}</label>
                <select
                  v-model="filters.status_purchase"
                  @change="fetchData(1)"
                  class="h-8 w-full rounded-md border border-gray-200 bg-white px-2.5 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-black cursor-pointer"
                >
                  <option value="">{{ isMsi ? 'Semua Keterangan Approval' : 'Semua Status Purchase' }}</option>
                  <option v-for="opt in filterOptions.status_purchase" :key="opt" :value="opt">{{ opt }}</option>
                </select>
              </div>

              <!-- Filter Status AR -->
              <div class="space-y-1">
                <label class="text-[11px] font-medium text-gray-700">Status AR</label>
                <select
                  v-model="filters.status_ar"
                  @change="fetchData(1)"
                  class="h-8 w-full rounded-md border border-gray-200 bg-white px-2.5 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-black cursor-pointer"
                >
                  <option value="">Semua Status AR</option>
                  <option v-for="opt in filterOptions.status_ar" :key="opt" :value="opt">{{ opt }}</option>
                </select>
              </div>
            </PopoverContent>
          </Popover>
        </div>
      </div>

      <!-- Layar kecil: satu kartu per data program -->
      <div v-if="!isMsi" class="md:hidden">
        <p v-if="isLoading && items.length === 0" class="py-8 text-center text-xs text-gray-500">Memuat data program...</p>
        <div v-else-if="items.length === 0" class="py-8 px-4 space-y-1.5 text-center text-xs text-gray-500">
          <p class="font-medium text-gray-800">Belum ada data program yang tersimpan.</p>
        </div>
        <ul v-else class="divide-y divide-gray-100">
          <li v-for="row in items" :key="row.id" class="p-4 space-y-2 text-xs text-gray-700">
            <div class="min-w-0">
              <p class="text-sm font-medium text-gray-900 break-words">{{ row.dealer_name || '-' }}</p>
              <p class="mt-0.5 text-gray-500 break-words">{{ row.kode_bt || '-' }} · {{ row.program || '-' }}</p>
            </div>
            <p class="text-gray-900 break-words">{{ row.program_name || '-' }}</p>
            <p class="text-gray-500 break-words">{{ row.region || '-' }} · {{ row.telemarketing || '-' }}</p>
            <div v-if="row.status_potong_purchase || row.cek_dokumen" class="flex flex-wrap items-center gap-x-4 gap-y-1 text-gray-900">
              <span v-if="row.status_potong_purchase" class="inline-flex items-center gap-1.5">
                <span
                  class="w-1.5 h-1.5 rounded-full shrink-0"
                  :class="
                    row.status_potong_purchase === 'BISA DI POTONG'
                      ? 'bg-emerald-500'
                      : row.status_potong_purchase === 'SUDAH POTONG'
                      ? 'bg-sky-500'
                      : row.status_potong_purchase === 'DONE TRANSFER'
                      ? 'bg-violet-500'
                      : row.status_potong_purchase === 'BELUM BISA POTONG'
                      ? 'bg-rose-500'
                      : 'bg-gray-400'
                  "
                ></span>
                {{ row.status_potong_purchase }}
              </span>
              <span v-if="row.cek_dokumen" class="inline-flex items-center gap-1.5">
                <span
                  class="w-1.5 h-1.5 rounded-full shrink-0"
                  :class="row.cek_dokumen === 'LENGKAP' || row.cek_dokumen === 'OK' ? 'bg-emerald-500' : 'bg-amber-500'"
                ></span>
                <span><span class="text-gray-500">Dokumen</span> {{ row.cek_dokumen }}</span>
              </span>
            </div>
            <p v-if="row.no_po" class="text-gray-500 break-words">No PO <span class="text-gray-900">{{ row.no_po }}</span></p>

            <div class="flex items-end justify-between gap-3">
              <div class="min-w-0">
                <p class="text-sm font-semibold text-gray-950">{{ formatRupiah(row.net_pay) }}</p>
                <p class="text-gray-500">Net Pay</p>
              </div>
              <div class="flex items-center gap-1 shrink-0">
                <button
                  type="button"
                  @click="viewRow(row)"
                  :disabled="reconcilingRowId === row.id"
                  class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 dark:bg-slate-800/80 dark:border-slate-700 dark:text-slate-200 text-[11px] font-medium transition cursor-pointer disabled:opacity-50"
                  :title="canEdit ? 'Cek kecocokan data dengan Test Program' : 'Lihat data program ini'"
                >
                  <RefreshCwIcon v-if="reconcilingRowId === row.id" class="w-3 h-3 animate-spin text-gray-400" />
                  <EyeIcon v-else class="w-3 h-3 text-gray-500 dark:text-slate-400" />
                  <span>Lihat</span>
                </button>
                <button
                  v-if="!canEdit"
                  type="button"
                  @click="openHistoryModal(row)"
                  class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 dark:bg-slate-800/80 dark:border-slate-700 dark:text-slate-200 text-[11px] font-medium transition cursor-pointer"
                >
                  <HistoryIcon class="w-3 h-3 text-gray-500 dark:text-slate-400" />
                  <span>Riwayat</span>
                </button>
                <button
                  v-if="canEdit"
                  type="button"
                  @click="openEditModal(row)"
                  class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 dark:bg-slate-800/80 dark:border-slate-700 dark:text-slate-200 text-[11px] font-medium transition cursor-pointer"
                >
                  <PencilIcon class="w-3 h-3 text-gray-500 dark:text-slate-400" />
                  <span>Edit</span>
                </button>
                <button
                  v-if="canEdit && canSendWaRow(row)"
                  type="button"
                  @click="sendWaToTelemarketing(row)"
                  :disabled="sendingWaId === row.id"
                  class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-emerald-300 bg-emerald-50/70 hover:bg-emerald-100 text-emerald-700 dark:bg-emerald-950/40 dark:border-emerald-800/80 dark:text-emerald-300 text-[11px] font-medium transition cursor-pointer disabled:opacity-50"
                >
                  <RefreshCwIcon v-if="sendingWaId === row.id" class="w-3 h-3 animate-spin text-emerald-600" />
                  <WhatsAppIcon v-else class="w-3 h-3 text-[#25D366]" />
                  <span>WA</span>
                </button>
                <button
                  v-if="canDelete"
                  type="button"
                  class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-rose-200 bg-rose-50/70 hover:bg-rose-100 text-rose-700 dark:bg-rose-950/40 dark:border-rose-800/80 dark:text-rose-300 text-[11px] font-medium transition cursor-pointer"
                  @click.stop="deleteRecord(row)"
                  title="Hapus data ini"
                >
                  <Trash2Icon class="w-3 h-3" />
                  <span>Hapus</span>
                </button>
              </div>
            </div>
          </li>
        </ul>
      </div>

      <!-- Table: Styled identically to Test Program for clean spreadsheet look -->
      <div ref="gridContainer" :class="isMsi ? 'block' : 'hidden md:block'" class="relative isolate overflow-auto max-h-[calc(100vh-330px)] min-h-[280px]" @scroll="refreshBoxes">
        <table class="w-full text-left text-xs text-gray-900 border-separate border-spacing-0">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
              <template v-if="isMsi">
                <th
                  v-for="column in msiColumns"
                  :key="column.field"
                  scope="col"
                  class="sticky top-0 border-r border-b border-gray-200 bg-gray-50 px-3 py-2.5 text-center"
                  :class="[
                    column.field === 'kode_bt'
                      ? 'sticky-th left-0 z-[45] w-[95px] min-w-[95px] max-w-[95px] shadow-[0_1px_0_0_#e5e7eb]'
                      : column.field === 'dealer_name'
                      ? 'sticky-th sticky-bridge-end z-[44]'
                      : 'z-30',
                  ]"
                  :style="column.field === 'kode_bt' ? 'left: 0px;' : column.field === 'dealer_name' ? 'left: 95px;' : undefined"
                >{{ column.label }}</th>
              </template>
              <template v-else>
              <!-- 1. No (Locked Top-Left) -->
              <th scope="col" class="sticky-th sticky-col-1 py-2.5 px-3 text-center w-[50px] min-w-[50px] max-w-[50px] border-r border-b border-gray-200 bg-gray-50 sticky left-0 top-0 z-[45] shadow-[0_1px_0_0_#e5e7eb]" style="left: 0px; top: 0px;">No</th>
              <!-- 2. Nama Dealer (Locked Top-Left) -->
              <th scope="col" class="sticky-th sticky-bridge sticky-col-2 py-2.5 px-3 w-[180px] min-w-[180px] max-w-[180px] border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-[44]" style="left: 50px; top: 0px;">
                <span class="inline-flex items-center gap-1">Nama Dealer <ChevronDownIcon class="w-3.5 h-3.5 text-gray-400" /></span>
              </th>
              <!-- 3. Program (Locked Top-Left) -->
              <th scope="col" class="sticky-th sticky-bridge sticky-col-3 py-2.5 px-3 w-[130px] min-w-[130px] max-w-[130px] border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-[43]" style="left: 230px; top: 0px;">
                <span class="inline-flex items-center gap-1">Program <ChevronDownIcon class="w-3.5 h-3.5 text-gray-400" /></span>
              </th>
              <!-- 4. Kode BT (Locked Top-Left) -->
              <th scope="col" class="sticky-th sticky-bridge sticky-col-4 py-2.5 px-3 w-[100px] min-w-[100px] max-w-[100px] border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-[42]" style="left: 360px; top: 0px;">
                <span class="inline-flex items-center gap-1">Kode BT <ChevronDownIcon class="w-3.5 h-3.5 text-gray-400" /></span>
              </th>
              <!-- 5. Nama Program (Locked Top-Left with divider shadow) -->
              <th scope="col" class="sticky-th sticky-bridge-end sticky-col-5 py-2.5 px-3 w-[240px] min-w-[240px] max-w-[240px] border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-[41]" style="left: 460px; top: 0px;">
                <span class="inline-flex items-center gap-1">Nama Program <ChevronDownIcon class="w-3.5 h-3.5 text-gray-400" /></span>
              </th>
              <!-- 6. Periode -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Periode</th>
              <!-- 8. Region -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Region</th>
              <!-- 9. No PO -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">No PO</th>
              <!-- 10. ID GS -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">ID GS</th>
              <!-- 12. Status DL -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Status DL</th>
              <!-- 13. Sales Person -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Sales Person</th>
              <!-- 14. Telemarketing -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Telemarketing</th>
              <!-- 15. Wajib Pajak -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Wajib Pajak</th>
              <!-- 16. TRF PPh -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">TRF PPh</th>
              <!-- 17-27. Finansial & Pajak -->
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Incentive</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">DPP</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">DPP Lain</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">PPN</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Nilai PPh</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Net Pay</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Cek Pajak</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Selisih</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Note PPh</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Cek PPN</th>
              <th scope="col" class="py-2.5 px-3 text-right border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Selisih PPN</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Note PPN</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">No Faktur</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Tgl FP</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Ket Faktur</th>
              <!-- 28-34. Administrasi & Status -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">No PO/SJ</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">No Transaksi</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Tgl Input</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Tgl Share CN</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Pending</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Keterangan</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Cek Dokumen</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Status Potong Purchase</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Status AR</th>
              <!-- 37-46. Tanggal, Bank & Rekening -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Tgl Potong/TF</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">No. UID</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">No. Pembayaran</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Tgl Bank PPh</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">T/F</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Tgl Proses</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Tgl SJ</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">No. SJ</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Info Bank</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Pending Potongan</th>
              <!-- 47-49. NPWP & Bukti TF (kolom program_2) -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">NPWP</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Nama NPWP</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Bukti TF</th>
              <!-- 50-53. Dokumen Lampiran -->
              <th scope="col" class="py-2.5 px-3 text-center border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">CN</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Agr</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">FP</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Evid</th>
              <!-- 54-58. Catatan, Bank & Big Region -->
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Noted</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Norek</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Namrek</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Bank</th>
              <th scope="col" class="py-2.5 px-3 border-r border-b border-gray-200 bg-gray-50 sticky top-0 z-30 shadow-[0_1px_0_0_#e5e7eb]" style="top: 0px;">Big Region</th>
              </template>
              <!-- Kolom Aksi (Sticky Right di pojok kanan) -->
              <th scope="col" class="py-2.5 px-3 text-center border-l border-b border-gray-200 bg-gray-50 sticky md:right-0 top-0 z-40 min-w-[205px] shadow-[-3px_0_6px_-2px_rgba(0,0,0,0.08),0_1px_0_0_#e5e7eb]" style="top: 0px;">Aksi</th>
            </tr>
          </thead>
          <tbody class="bg-white dark:bg-[#131D2F] [&>tr>td]:border-b [&>tr>td]:border-gray-200" @click="canEdit && onGridClick($event)">
            <!-- Loading State -->
            <tr v-if="isLoading && items.length === 0">
              <td :colspan="isMsi ? msiColumns.length + 1 : 62" class="py-8 text-center text-gray-500">
                <div class="inline-flex items-center gap-2">
                  <RefreshCwIcon class="w-4 h-4 animate-spin text-gray-400" />
                  <span>Memuat data program...</span>
                </div>
              </td>
            </tr>

            <!-- Empty State -->
            <tr v-else-if="items.length === 0">
              <td :colspan="isMsi ? msiColumns.length + 1 : 62" class="py-8 text-center text-gray-500">
                <div class="max-w-md mx-auto space-y-1.5 text-center">
                  <p class="font-medium text-gray-800 text-xs">Belum ada data program yang tersimpan.</p>
                </div>
              </td>
            </tr>

            <!-- Data Rows (Exact Test Program aesthetic) -->
            <tr
              v-else
              v-for="(row, idx) in items"
              :key="row.id"
              :data-row-index="idx"
              @dblclick="(canEdit && onGridDblClick($event)) || openEditModal(row)"
              class="group hover:bg-gray-50/70 text-gray-700 font-normal cursor-cell"
            >
              <template v-if="isMsi">
                <td
                  v-for="column in msiColumns"
                  :key="column.field"
                  :data-field="column.editable ? column.field : undefined"
                  :title="column.truncate ? msiCellValue(row, column) : undefined"
                  class="border-r border-gray-100 px-3 py-2.5 whitespace-nowrap"
                  :class="[
                    (column.type === 'amount' || column.field === 'npwp') && 'tabular-nums',
                    !['dealer_name', 'sales_person', 'asm', 'telemarketing', 'region', 'msi_remark', 'msi_remark_ii', 'noted', 'program_name', 'namrek'].includes(column.field) && 'text-center',
                    column.truncate && 'max-w-[260px] truncate',
                    column.field === 'kode_bt' && 'sticky-td sticky left-0 z-[25] w-[95px] min-w-[95px] max-w-[95px] bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D]',
                    column.field === 'dealer_name' && 'sticky-td sticky-bridge-end sticky z-[24] bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D]',
                  ]"
                  :style="column.field === 'kode_bt' ? 'left: 0px;' : column.field === 'dealer_name' ? 'left: 95px;' : undefined"
                >
                  <a v-if="column.type === 'link' && isValidUrl(row[column.field])" :href="row[column.field]" target="_blank" rel="noopener noreferrer" class="underline">Lihat dokumen</a>
                  <template v-else-if="column.type === 'cn_check'">
                    <CheckIcon v-if="isValidUrl(row.cn)" class="w-4 h-4 mx-auto text-emerald-600 dark:text-emerald-400 stroke-[2.5]" title="CN / Invoice tersedia" />
                    <span v-else class="text-gray-300">-</span>
                  </template>
                  <template v-else-if="column.badge">
                    <span
                      v-if="msiBadgeValue(row, column)"
                      :class="[
                        'px-2 py-0.5 rounded text-xs border inline-block',
                        column.field === 'cek_dokumen' ? 'font-medium' : 'font-normal',
                        msiBadgeClass(msiBadgeValue(row, column), column.field),
                      ]"
                    >
                      {{ msiBadgeValue(row, column) }}
                    </span>
                    <span v-else class="text-gray-300">-</span>
                  </template>
                  <template v-else>{{ msiCellValue(row, column) }}</template>
                </td>
              </template>
              <template v-else>
              <!-- 1. No (Locked) -->
              <td class="sticky-td py-2.5 px-3 text-center w-[50px] min-w-[50px] max-w-[50px] overflow-hidden border-r border-gray-100 whitespace-nowrap sticky left-0 z-[25] bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D]" style="left: 0px;">
                {{ (pagination.current_page - 1) * pagination.per_page + idx + 1 }}
              </td>

              <!-- 2. Nama Dealer (Locked) -->
              <td class="sticky-td sticky-bridge py-2.5 px-3 w-[180px] min-w-[180px] max-w-[180px] overflow-hidden border-r border-gray-100 whitespace-normal sticky z-[24] bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D]" style="left: 50px;">
                <div class="text-gray-700 break-words leading-snug" :title="row.dealer_name">{{ row.dealer_name || '-' }}</div>
              </td>

              <!-- 3. Program (Locked) -->
              <td class="sticky-td sticky-bridge py-2.5 px-3 w-[130px] min-w-[130px] max-w-[130px] overflow-hidden border-r border-gray-100 whitespace-nowrap sticky z-[23] bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D]" style="left: 230px;">
                <div class="truncate" :title="row.program">{{ row.program || '-' }}</div>
              </td>

              <!-- 4. Kode BT (Locked) -->
              <td class="sticky-td sticky-bridge py-2.5 px-3 w-[100px] min-w-[100px] max-w-[100px] overflow-hidden border-r border-gray-100 whitespace-nowrap sticky z-[22] bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D]" style="left: 360px;">
                <div class="truncate" :title="row.kode_bt">{{ row.kode_bt || '-' }}</div>
              </td>

              <!-- 5. Nama Program (Locked with divider shadow) -->
              <td class="sticky-td sticky-bridge-end py-2.5 px-3 w-[240px] min-w-[240px] max-w-[240px] overflow-hidden border-r border-gray-100 whitespace-normal sticky z-[21] bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D]" style="left: 460px;">
                <div class="text-gray-700 break-words leading-snug" :title="row.program_name">{{ row.program_name || '-' }}</div>
              </td>

              <!-- 6. Periode -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.periode || '-' }}
              </td>

              <!-- 8. Region -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.region || '-' }}
              </td>

              <!-- 9. No PO -->
              <td data-field="no_po" class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.no_po || '-' }}
              </td>

              <!-- 10. ID GS -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.id_gs || '-' }}
              </td>

              <!-- 12. Status DL -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.status_dl || '-' }}
              </td>

              <!-- 13. Sales Person -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.sales_person || '-' }}
              </td>

              <!-- 14. Telemarketing -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                <div>{{ row.telemarketing || '-' }}</div>
                <div v-if="row.telemarketing_phone" class="text-[11px] text-gray-500">{{ row.telemarketing_phone }}</div>
              </td>

              <!-- 15. Wajib Pajak -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.wajib_pajak || '-' }}
              </td>

              <!-- 16. TRF PPH -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.trf_pph || '-' }}
              </td>

              <!-- 17. Incentive -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap font-medium text-gray-900">
                {{ formatRupiah(row.incentive) }}
              </td>

              <!-- 18. DPP -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ formatRupiah(row.dpp) }}
              </td>

              <!-- 19. DPP Lain -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ formatRupiah(row.dpp_lain) }}
              </td>

              <!-- 20. PPN -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ formatRupiah(row.ppn) }}
              </td>

              <!-- 21. Nilai PPh -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ formatRupiah(row.nilai_pph) }}
              </td>

              <!-- 22. Net Pay -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap font-bold text-gray-950">
                {{ formatRupiah(row.net_pay) }}
              </td>

              <!-- 23. Cek Pajak Tarif PPh -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ formatRupiah(row.cek_pajak_tarif) }}
              </td>

              <!-- 24. Selisih -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap">
                <span v-if="row.selisih === 0 || row.selisih === '0' || row.selisih === 0.0" class="text-gray-400">0</span>
                <span v-else-if="row.selisih !== null && row.selisih !== undefined && row.selisih !== ''" class="font-medium text-rose-600">
                  {{ formatRupiah(row.selisih) }}
                </span>
                <span v-else class="text-gray-300">-</span>
              </td>

              <!-- 25. Note PPh -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-700">
                <span v-if="row.note_pph === 'ok'" class="text-emerald-700 font-medium">ok</span>
                <span v-else-if="row.note_pph" class="text-amber-700">{{ row.note_pph }}</span>
                <span v-else class="text-gray-300">-</span>
              </td>

              <!-- 25b. Cek PPN (khusus CV TOP PKP) -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ row.cek_ppn ? formatRupiah(row.cek_ppn) : '-' }}
              </td>

              <!-- 25c. Selisih PPN -->
              <td class="py-2.5 px-3 text-right border-r border-gray-100 whitespace-nowrap">
                <span v-if="row.selisih_ppn === 0 || row.selisih_ppn === '0' || row.selisih_ppn === 0.0" class="text-gray-400">0</span>
                <span v-else-if="row.selisih_ppn !== null && row.selisih_ppn !== undefined && row.selisih_ppn !== ''" class="font-medium text-rose-600">
                  {{ formatRupiah(row.selisih_ppn) }}
                </span>
                <span v-else class="text-gray-300">-</span>
              </td>

              <!-- 25d. Note PPN -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-700">
                <span v-if="row.note_ppn && row.note_ppn.toLowerCase() === 'ok'" class="text-emerald-700 font-medium">{{ row.note_ppn }}</span>
                <span v-else-if="row.note_ppn" class="text-amber-700">{{ row.note_ppn }}</span>
                <span v-else class="text-gray-300">-</span>
              </td>

              <!-- 26. No Faktur Pajak -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.no_faktur_pajak || '-' }}
              </td>

              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                {{ row.tgl_fp || '-' }}
              </td>

              <!-- 27. Ket Faktur Pajak -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ row.ket_faktur_pajak || '-' }}
              </td>

              <!-- 28. No PO/SJ -->
              <td data-field="no_po_sj" class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ row.no_po_sj || '-' }}
              </td>

              <!-- 29. No Transaksi -->
              <td data-field="no_transaksi" class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ row.no_transaksi || '-' }}
              </td>

              <!-- 30. Tgl Input -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ row.tgl_input || '-' }}
              </td>

              <!-- 31. Tgl Share CN -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-800">
                {{ row.tgl_share_cn || '-' }}
              </td>

              <!-- 32. Lama Pending -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.lama_pending || '-' }}
              </td>

              <!-- 33. Keterangan -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap max-w-[200px] truncate text-gray-700" :title="row.keterangan">
                {{ row.keterangan || '-' }}
              </td>

              <!-- 34. Cek Dokumen -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                <span
                  v-if="row.cek_dokumen"
                  :class="['px-2 py-0.5 rounded text-xs font-medium border inline-block', cekDokumenBadgeClass(row.cek_dokumen)]"
                >
                  {{ row.cek_dokumen }}
                </span>
                <span v-else class="text-gray-300">-</span>
              </td>

              <!-- 35. Status Potong By Purchase -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                <span
                  v-if="row.status_potong_purchase"
                  :class="['px-2 py-0.5 rounded text-xs font-normal border inline-block', purchaseStatusBadgeClass(row.status_potong_purchase)]"
                >
                  {{ row.status_potong_purchase }}
                </span>
                <span v-else class="text-gray-300">-</span>
              </td>

              <!-- 36. Status Potong By AR -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                <span
                  v-if="row.status_potong_ar"
                  :class="['px-2 py-0.5 rounded text-xs font-normal border inline-block', arStatusBadgeClass(row.status_potong_ar)]"
                >
                  {{ row.status_potong_ar }}
                </span>
                <span v-else class="text-gray-300">-</span>
              </td>

              <!-- 37. Tanggal Potong/TF -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.tgl_potong_tf || '-' }}
              </td>

              <!-- 38. No. UID -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.no_uid || '-' }}
              </td>

              <!-- 39. No. Pembayaran -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.no_pembayaran || '-' }}
              </td>

              <!-- 40. Tgl Input Bank PPh -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.tgl_input_bank_pph || '-' }}
              </td>

              <!-- 41. T/F -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.tf_status || '-' }}
              </td>

              <!-- 42. Tgl Proses -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.tgl_proses || '-' }}
              </td>

              <!-- 43. Tgl SJ -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.tgl_sj || '-' }}
              </td>

              <!-- 44. No. SJ -->
              <td data-field="no_sj" class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.no_sj || '-' }}
              </td>

              <!-- 45. Info Bank -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.info_bank || '-' }}
              </td>

              <!-- 46. Pending Potongan -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.pending_potongan || '-' }}
              </td>

              <!-- 47. NPWP -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.npwp || '-' }}
              </td>

              <!-- 48. Nama NPWP -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap max-w-[180px] truncate text-gray-700" :title="row.nama_npwp">
                {{ row.nama_npwp || '-' }}
              </td>

              <!-- 49. Bukti TF (kolom program_2: bukti transfer dari Tim SCM untuk klaim yang ditransfer) -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap max-w-[180px] truncate text-gray-700" :title="row.program_2">
                <a
                  v-if="isValidUrl(row.program_2)"
                  :href="row.program_2"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-gray-700 underline hover:text-gray-900"
                >
                  Bukti TF
                </a>
                <template v-else>{{ row.program_2 || '-' }}</template>
              </td>

              <!-- 50. CN -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <a
                  v-if="isValidUrl(row.cn)"
                  :href="row.cn"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-gray-700 underline hover:text-gray-900"
                >
                  CN
                </a>
                <span v-else-if="row.cn" class="text-xs text-gray-700">{{ row.cn }}</span>
                <span v-else class="text-gray-400">-</span>
              </td>

              <!-- 51. Agrement -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <a
                  v-if="isValidUrl(row.agrement)"
                  :href="row.agrement"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-gray-700 underline hover:text-gray-900"
                >
                  Agr
                </a>
                <span v-else-if="row.agrement" class="text-xs text-gray-700">{{ row.agrement }}</span>
                <span v-else class="text-gray-400">-</span>
              </td>

              <!-- 52. Cek FP -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <a
                  v-if="isValidUrl(row.cek_fp)"
                  :href="row.cek_fp"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-gray-700 underline hover:text-gray-900"
                >
                  FP
                </a>
                <span v-else-if="row.cek_fp" class="text-xs text-gray-700">{{ row.cek_fp }}</span>
                <span v-else class="text-gray-400">-</span>
              </td>

              <!-- 53. Cek Evidance -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <a
                  v-if="isValidUrl(row.cek_evidance)"
                  :href="row.cek_evidance"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-gray-700 underline hover:text-gray-900"
                >
                  Evid
                </a>
                <span v-else-if="row.cek_evidance" class="text-xs text-gray-700">{{ row.cek_evidance }}</span>
                <span v-else class="text-gray-400">-</span>
              </td>

              <!-- 54. Noted -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap max-w-[200px] truncate text-gray-700" :title="row.noted">
                {{ row.noted || '-' }}
              </td>

              <!-- 55. Norek -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.norek || '-' }}
              </td>

              <!-- 56. Namrek -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap max-w-[180px] truncate text-gray-700" :title="row.namrek">
                {{ row.namrek || '-' }}
              </td>

              <!-- 57. Bank -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.bank || '-' }}
              </td>

              <!-- 58. Big Region -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ row.big_region || '-' }}
              </td>

              </template>
              <!-- Kolom Aksi (Sticky Right di pojok kanan) -->
              <td
                class="py-2 px-2.5 text-center border-l border-gray-100 whitespace-nowrap md:sticky md:right-0 z-20 bg-white dark:bg-[#131D2F] group-hover:bg-gray-50 dark:group-hover:bg-[#1B273D] transition-colors shadow-[-3px_0_6px_-2px_rgba(0,0,0,0.08)] dark:shadow-[-3px_0_8px_-2px_rgba(0,0,0,0.45)] min-w-[205px]"
                style="right: 0px;"
              >
                <div class="flex items-center justify-center gap-1">
                  <!-- 1. Lihat / Cek Kecocokan -->
                  <button
                    type="button"
                    @click.stop="viewRow(row)"
                    :disabled="reconcilingRowId === row.id"
                    class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-gray-200 bg-gray-50 hover:bg-gray-100 text-gray-700 dark:bg-slate-800/80 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-700/80 text-[11px] font-medium transition cursor-pointer shadow-2xs disabled:opacity-50"
                    :title="canEdit ? 'Cek kecocokan data dengan Test Program' : 'Lihat data program ini'"
                  >
                    <RefreshCwIcon v-if="reconcilingRowId === row.id" class="w-3 h-3 animate-spin text-gray-400" />
                    <EyeIcon v-else class="w-3 h-3 text-gray-500 dark:text-slate-400" />
                    <span>Lihat</span>
                  </button>

                  <!-- 2. Riwayat (jika readonly) -->
                  <button
                    v-if="!canEdit"
                    type="button"
                    @click.stop="openHistoryModal(row)"
                    class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 dark:bg-slate-800/80 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-700/80 text-[11px] font-medium transition cursor-pointer shadow-2xs"
                    title="Riwayat pencocokan baris ini"
                  >
                    <HistoryIcon class="w-3 h-3 text-gray-500 dark:text-slate-400" />
                    <span>Riwayat</span>
                  </button>

                  <!-- 3. Edit (jika canEdit) -->
                  <button
                    v-if="canEdit"
                    type="button"
                    @click.stop="openEditModal(row)"
                    class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 dark:bg-slate-800/80 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-700/80 text-[11px] font-medium transition cursor-pointer shadow-2xs"
                    title="Edit data program ini di web"
                  >
                    <PencilIcon class="w-3 h-3 text-gray-500 dark:text-slate-400" />
                    <span>Edit</span>
                  </button>

                  <!-- 4. Kirim WA ke Tim Pajak (jika belum dicek pajak) atau Telemarketing (jika BISA DI POTONG & sudah dicek pajak) -->
                  <button
                    v-if="canEdit && canSendWaRow(row)"
                    type="button"
                    @click.stop="sendWaToTelemarketing(row)"
                    :disabled="sendingWaId === row.id"
                    class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-emerald-300 bg-emerald-50/70 hover:bg-emerald-100 text-emerald-700 dark:bg-emerald-950/40 dark:border-emerald-800/80 dark:text-emerald-300 dark:hover:bg-emerald-900/50 text-[11px] font-medium transition cursor-pointer shadow-2xs disabled:opacity-50"
                    :title="isRowTaxChecked(row) ? (row.telemarketing_notified_at ? `WA telemarketing terkirim ${formatDateTime(row.telemarketing_notified_at)}. Klik untuk kirim ulang.` : 'Kirim ke WhatsApp Telemarketing') : (row.tax_notified_at ? `WA Tim Pajak terkirim ${formatDateTime(row.tax_notified_at)}. Klik untuk kirim ulang.` : 'Kirim ke WhatsApp Tim Pajak')"
                  >
                    <RefreshCwIcon v-if="sendingWaId === row.id" class="w-3 h-3 animate-spin text-emerald-600" />
                    <WhatsAppIcon v-else class="w-3 h-3 text-[#25D366]" />
                    <span>WA</span>
                  </button>

                  <!-- 5. Hapus -->
                  <button
                    v-if="canDelete"
                    type="button"
                    @click.stop="deleteRecord(row)"
                    class="h-6 px-1.5 inline-flex items-center gap-1 rounded border border-rose-200 bg-rose-50/70 hover:bg-rose-100 text-rose-700 dark:bg-rose-950/40 dark:border-rose-800/80 dark:text-rose-300 dark:hover:bg-rose-900/50 text-[11px] font-medium transition cursor-pointer shadow-2xs"
                    title="Hapus data ini"
                  >
                    <Trash2Icon class="w-3 h-3" />
                    <span>Hapus</span>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>

        <!-- Sel terpilih, editor & fill handle (klik dua kali untuk mengisi, tarik kotak kecil ke bawah untuk mengisi baris berikutnya) -->
        <div
          v-if="selectionBox && !cellEditor.open"
          class="pointer-events-none absolute z-[25] ring-2 ring-inset ring-gray-900"
          :style="boxStyle(selectionBox)"
        ></div>
        <div
          v-if="fillBox"
          class="pointer-events-none absolute z-[25] border border-dashed border-gray-900 bg-gray-900/5"
          :style="boxStyle(fillBox)"
        ></div>
        <div
          v-if="selectionBox && !cellEditor.open"
          class="absolute z-[26] size-2 bg-gray-900 ring-2 ring-white cursor-crosshair"
          :style="{ top: `${selectionBox.top + selectionBox.height - 5}px`, left: `${selectionBox.left + selectionBox.width - 5}px` }"
          title="Tarik ke bawah untuk mengisi baris di bawahnya (tahan Ctrl untuk menyalin tanpa menambah angka)"
          @mousedown.prevent.stop="startFill"
        ></div>
        <input
          v-if="cellEditor.open && selectionBox"
          ref="cellEditorInput"
          v-model="cellEditor.text"
          type="text"
          class="absolute z-[26] min-w-[160px] px-3 text-xs text-gray-900 bg-white border-2 border-gray-900 outline-none shadow-sm"
          :style="boxStyle(selectionBox)"
          @keydown="onEditorKeydown"
          @blur="commitEdit"
        />
      </div>

      <!-- Filament Pagination Footer -->
      <FilamentPagination
        :total="pagination.total"
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :per-page="pagination.per_page"
        :per-page-options="[15, 25, 50, 100]"
        @page-change="fetchData"
        @per-page-change="changePerPage"
      />
    </div>

    <!-- Modal Hasil Uji Kecocokan Satu-per-Satu (Single Row Test Match) -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition duration-200 ease-out"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition duration-150 ease-in"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
      >
        <div
          v-if="showTestModal"
          class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-6 bg-black/40 backdrop-blur-xs font-sans"
          @click.self="showTestModal = false"
        >
          <div class="w-full max-w-3xl bg-white rounded-xl shadow-xl border border-gray-200 flex flex-col max-h-[90vh]">
            <!-- Header -->
            <div class="px-4 sm:px-6 pt-5 pb-4 border-b border-gray-100 flex items-start justify-between gap-4 shrink-0">
              <div class="min-w-0">
                <h3 class="text-base font-semibold text-gray-950">Hasil Uji Kecocokan</h3>
                <p class="mt-0.5 text-xs text-gray-500 truncate">
                  {{ testRow?.dealer_name || '-' }}<template v-if="testRow?.kode_bt"> · {{ testRow.kode_bt }}</template> · {{ testRow?.program_name || '-' }}
                </p>
              </div>
              <button type="button" @click="showTestModal = false" class="p-1 -m-1 text-gray-400 hover:text-gray-700 cursor-pointer shrink-0" title="Tutup">
                <XIcon class="w-4 h-4" />
              </button>
            </div>

            <div class="px-4 sm:px-6 py-5 space-y-5 overflow-y-auto text-xs">
              <!-- Ringkasan -->
              <div class="space-y-1">
                <p class="flex items-center gap-2 text-sm font-medium text-gray-950">
                  <span class="w-2 h-2 rounded-full shrink-0" :class="testResult?.matched ? 'bg-emerald-500' : 'bg-amber-500'"></span>
                  <span>{{ testResult?.matched ? `Cocok dengan Form Program #${testResult.details?.submission_id}` : 'Belum ada Form Program yang cocok' }}</span>
                </p>
                <p class="pl-4 text-gray-500">
                  Status potong <span class="text-gray-900">{{ testResult?.details?.status_potong_purchase || testRow?.status_potong_purchase || '-' }}</span>
                  <span class="mx-1.5 text-gray-300">·</span>
                  Cek dokumen <span class="text-gray-900">{{ testResult?.details?.cek_dokumen || testRow?.cek_dokumen || '-' }}</span>
                  <span class="mx-1.5 text-gray-300">·</span>
                  <span class="text-gray-900">{{ testResult?.details?.is_pkp ? 'PKP' : 'Non-PKP' }}</span><template v-if="testRow?.wajib_pajak && testRow.wajib_pajak !== '-'"> ({{ testRow.wajib_pajak }})</template>
                </p>
                <p v-if="testRow?.telemarketing_notified_at" class="pl-4 text-gray-500">
                  WA telemarketing terkirim <span class="text-gray-900">{{ formatDateTime(testRow.telemarketing_notified_at) }}</span>
                </p>
              </div>

              <!-- Perbandingan Data Program vs Form Program; di layar kecil tabel digeser di dalam kotaknya -->
              <div class="overflow-x-auto">
                <table class="w-full text-left">
                  <thead class="border-b border-gray-200 text-gray-500">
                    <tr>
                      <th class="py-2 pr-4 w-[22%] font-medium"></th>
                      <th class="py-2 pr-4 w-[32%] font-medium">Data Program</th>
                      <th class="py-2 pr-4 w-[32%] font-medium">Form Program</th>
                      <th class="py-2 text-right font-medium">Hasil</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-gray-100 text-gray-900">
                    <tr v-for="item in testComparisonRows" :key="item.label">
                      <td class="py-2.5 pr-4 text-gray-500">{{ item.label }}</td>
                      <td class="py-2.5 pr-4">{{ item.dataProgram || '-' }}</td>
                      <td class="py-2.5 pr-4">{{ item.form || '-' }}</td>
                      <td class="py-2.5 text-right whitespace-nowrap" :class="testResultClass(item.result)">{{ item.result }}</td>
                    </tr>
                    <tr v-for="doc in testDocumentRows" :key="doc.label">
                      <td class="py-2.5 pr-4 text-gray-500">{{ doc.label }}</td>
                      <td class="py-2.5 pr-4">
                        <a v-if="isValidUrl(doc.dataProgram)" :href="doc.dataProgram" target="_blank" rel="noopener noreferrer" class="underline hover:text-gray-600">Lihat berkas</a>
                        <span v-else class="text-gray-400">-</span>
                      </td>
                      <td class="py-2.5 pr-4">
                        <a v-if="isValidUrl(doc.form)" :href="doc.form" target="_blank" rel="noopener noreferrer" class="underline hover:text-gray-600">Lihat berkas</a>
                        <span v-else class="text-gray-400">-</span>
                      </td>
                      <td class="py-2.5 text-right whitespace-nowrap" :class="testResultClass(doc.result)">{{ doc.result }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <p v-if="testRow?.match_note" class="text-gray-500 leading-relaxed break-words">
                <span class="text-gray-900">Hasil cocok:</span> {{ testRow.match_note }}
              </p>

              <p
                v-if="canEdit && testResult?.matched && testModalStatus !== 'BISA DI POTONG'"
                class="rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200"
              >
                <template v-if="testModalStatus.includes('SUDAH') || testModalStatus.includes('DONE')">
                  Status klaim ini sudah <strong>{{ testModalStatus }}</strong>, sehingga tidak perlu kirim WA penawaran potong lagi.
                </template>
                <template v-else>
                  Tombol <strong>Kirim WA</strong> belum tampil karena status potong saat ini <strong>{{ testModalStatus || 'BELUM BISA POTONG' }}</strong> ({{ testResult?.details?.cek_dokumen || testRow?.cek_dokumen || 'periksa kelengkapan dokumen / nominal' }}). Klik <strong>Uji Ulang</strong> jika dokumen sudah diperbaiki.
                </template>
              </p>
            </div>

            <!-- Footer -->
            <div class="px-4 sm:px-6 py-3.5 border-t border-gray-100 flex flex-wrap items-center justify-between gap-2 text-xs shrink-0">
              <div class="flex items-center gap-2">
                <button
                  v-if="canEdit"
                  type="button"
                  @click="testMatchSingleRow(testRow, true)"
                  :disabled="reconcilingRowId === testRow?.id"
                  class="h-8 px-3 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-medium transition cursor-pointer disabled:opacity-50"
                  title="Cocokkan ulang baris ini dengan Form Program"
                >
                  {{ reconcilingRowId === testRow?.id ? 'Menguji...' : 'Uji Ulang' }}
                </button>
                <button
                  type="button"
                  @click="openHistoryModal(testRow)"
                  class="h-8 px-3 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-medium transition cursor-pointer"
                  title="Riwayat pencocokan baris ini"
                >
                  Riwayat
                </button>
              </div>
              <div class="ml-auto flex items-center gap-2">
                <button
                  type="button"
                  @click="showTestModal = false"
                  class="h-8 px-3 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-medium transition cursor-pointer"
                >
                  Tutup
                </button>
                <button
                  v-if="canEdit && canSendWaRow(testRow)"
                  type="button"
                  @click="sendWaToTelemarketing(testRow)"
                  :disabled="sendingWaId === testRow?.id"
                  class="h-8 px-4 inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-medium transition cursor-pointer disabled:opacity-50"
                >
                  <RefreshCwIcon v-if="sendingWaId === testRow?.id" class="w-3.5 h-3.5 animate-spin" />
                  <WhatsAppIcon v-else class="w-3.5 h-3.5 text-white" />
                  <span class="sm:hidden">{{ sendingWaId === testRow?.id ? 'Mengirim...' : 'Kirim WA' }}</span>
                  <span class="hidden sm:inline">{{ sendingWaId === testRow?.id ? 'Mengirim...' : (isRowTaxChecked(testRow) ? 'Kirim ke WA Telemarketing' : 'Kirim ke WA Tim Pajak') }}</span>
                </button>
              </div>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Modal Riwayat Pencocokan Test Program -->
    <ReconciliationHistoryModal
      v-model="showHistoryModal"
      :initial-data-program-id="historyInitialRowId"
      :initial-batch-id="historyInitialBatchId"
      :filtered-row-name="historyFilteredRowName"
    />

    <!-- Modal Pilihan Kontak Telemarketing -->
    <TelemarketingSelectModal
      :is-open="telemarketingModal.isOpen"
      :target-data="telemarketingModal.target"
      :is-submitting="isSendingTelemarketing"
      @close="telemarketingModal.isOpen = false"
      @send="handleConfirmSendTelemarketing"
    />

    <!-- Modal Atur Link Spreadsheet (per area) -->
    <div
      v-if="urlModal.isOpen"
      class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs"
    >
      <div class="bg-white rounded-xl max-w-lg w-full p-5 shadow-xl border border-gray-200 space-y-4">
        <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
          <h3 class="text-sm font-bold text-gray-950">Link Spreadsheet Data Program {{ area.label }}</h3>
          <button type="button" @click="urlModal.isOpen = false" class="text-gray-400 hover:text-gray-600 cursor-pointer">
            <XIcon class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="saveUrlConfig" class="space-y-3.5 text-xs">
          <div>
            <label class="block font-medium text-gray-900 mb-1">Link Google Spreadsheet</label>
            <input
              v-model="urlModal.url"
              type="url"
              placeholder="https://docs.google.com/spreadsheets/d/.../edit#gid=0"
              class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
            />
            <p class="text-[11px] text-gray-500 mt-1">Pastikan akses spreadsheet "Siapa saja yang memiliki link". Dipakai untuk Sinkronkan Sekarang.</p>
          </div>

          <div>
            <label class="block font-medium text-gray-900 mb-1">URL Google Apps Script Web App</label>
            <input
              v-model="urlModal.webappUrl"
              type="url"
              placeholder="https://script.google.com/macros/s/.../exec"
              class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
            />
            <p class="text-[11px] text-gray-500 mt-1">Dipakai untuk mengirim data draft & hasil pencocokan ke spreadsheet {{ area.label }}.</p>
          </div>

          <p v-if="urlModal.message" class="text-[11px]" :class="urlModal.success ? 'text-emerald-700' : 'text-red-600'">{{ urlModal.message }}</p>

          <div class="pt-3 flex items-center justify-end gap-2 border-t border-gray-100">
            <button
              type="button"
              @click="urlModal.isOpen = false"
              class="h-8 px-3 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 text-xs font-medium cursor-pointer"
            >
              Batal
            </button>
            <button
              type="submit"
              :disabled="urlModal.isSaving"
              class="h-8 px-4 rounded-lg bg-gray-900 hover:bg-gray-800 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
            >
              {{ urlModal.isSaving ? 'Menyimpan...' : 'Simpan' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Modal Edit Data Program -->
    <EditDataProgramModal
      :is-open="editModal.isOpen"
      :data-program="editModal.data"
      @close="editModal.isOpen = false"
      @saved="handleDataProgramSaved"
    />

    <!-- Modal Import No PO/SJ & No Transaksi -->
    <DataProgramPoImportModal
      :is-open="showPoImportModal"
      @close="showPoImportModal = false"
      @imported="fetchData(pagination.current_page, { silent: true })"
    />
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, nextTick } from 'vue';
import axios from 'axios';
import { notify } from '@/composables/useNotify';
import AreaTabs from '@/components/AreaTabs.vue';
import WhatsAppIcon from '@/components/WhatsAppIcon.vue';
import TelemarketingSelectModal from '@/components/TelemarketingSelectModal.vue';
import { useArea } from '@/composables/useArea';
import { companySlug } from '@/composables/useCompany';
import { useAuth } from '@/composables/useAuth';
import EditDataProgramModal from '@/components/EditDataProgramModal.vue';
import SearchableFilterSelect from '@/components/SearchableFilterSelect.vue';
import { useSpreadsheetGrid } from '@/composables/useSpreadsheetGrid';
import { useAutoRefresh, createRequestTracker } from '@/composables/useAutoRefresh';
import { downloadExport } from '@/lib/download';
import {
  Search as SearchIcon,
  RefreshCw as RefreshCwIcon,
  ExternalLink as ExternalLinkIcon,
  AlertCircle as AlertCircleIcon,
  Check as CheckIcon,
  CheckCircle as CheckCircleIcon,
  FileSpreadsheet as FileSpreadsheetIcon,
  FileText as FileTextIcon,
  Download as DownloadIcon,
  ChevronDown as ChevronDownIcon,
  ChevronRight as ChevronRightIcon,
  Filter as FilterIcon,
  X as XIcon,
  Zap as ZapIcon,
  Info as InfoIcon,
  ArrowRight as ArrowRightIcon,
  Eye as EyeIcon,
  Pencil as PencilIcon,
  History as HistoryIcon,
  Settings as SettingsIcon,
  Upload as UploadIcon,
  Trash2 as Trash2Icon,
} from 'lucide-vue-next';
import { useRoute } from 'vue-router';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import FilamentPagination from '@/components/ui/FilamentPagination.vue';
import ReconciliationHistoryModal from '@/components/ReconciliationHistoryModal.vue';
import DataProgramPoImportModal from '@/components/DataProgramPoImportModal.vue';

// ===== AREA (Jabar/Jateng) =====
const { area, hasMultiArea } = useArea();
const { canEdit, canDelete, canCreate } = useAuth();
const deleteRecord = async (record) => {
  if (!canDelete.value || !confirm('Hapus data ini? Tindakan ini tidak dapat dibatalkan.')) return;
  try {
    await axios.delete('/api/data-program/' + record.id);
    await fetchData(1);
  } catch (error) {
    alert(error.response?.data?.message || 'Gagal menghapus data.');
  }
};

// ===== LINK SPREADSHEET PER AREA =====
const urlModal = reactive({
  isOpen: false,
  isSaving: false,
  url: '',
  webappUrl: '',
  message: '',
  success: false,
});

const openUrlModal = async () => {
  if (!canEdit.value) return;
  showSpreadsheetDropdown.value = false;
  urlModal.message = '';
  urlModal.isOpen = true;
  try {
    const res = await axios.get('/api/data-program/url');
    urlModal.url = res.data?.url || '';
    urlModal.webappUrl = res.data?.webapp_url || '';
  } catch {
    // Keep current values
  }
};

const saveUrlConfig = async () => {
  if (!canEdit.value) return;
  urlModal.isSaving = true;
  urlModal.message = '';
  try {
    const res = await axios.post('/api/data-program/url', {
      url: urlModal.url.trim() || null,
      webapp_url: urlModal.webappUrl.trim() || null,
    });
    urlModal.success = true;
    urlModal.message = res.data?.message || 'Link spreadsheet berhasil disimpan.';
    googleSheetUrl.value = res.data?.url || '';
    setTimeout(() => {
      urlModal.isOpen = false;
    }, 1000);
  } catch (err) {
    urlModal.success = false;
    urlModal.message = err.response?.data?.message || 'Gagal menyimpan link spreadsheet.';
  } finally {
    urlModal.isSaving = false;
  }
};

const isValidUrl = (url) => {
  if (!url) return false;
  return typeof url === 'string' && (url.startsWith('http://') || url.startsWith('https://'));
};

// Link bawaan hanya untuk Jawa Barat; area lain diatur lewat "Atur Link Spreadsheet"
const googleSheetUrl = ref(area.value.value === 'jabar' ? 'https://docs.google.com/spreadsheets/d/1AFEAxjycq50heaxJeAH9YjpVWFs3GeprplJDOJMzjSU/edit?gid=241795572#gid=241795572' : '');

const items = ref([]);
const isLoading = ref(false);
const isSyncing = ref(false);
const isExporting = ref(false);
const syncMessage = ref('');
const syncError = ref(false);

// Modal Edit Data Program
const editModal = reactive({
  isOpen: false,
  data: null,
});

const openEditModal = (row) => {
  editModal.data = { ...row };
  editModal.isOpen = true;
};

const handleDataProgramSaved = (updatedRow) => {
  if (!updatedRow?.id) return;
  const index = items.value.findIndex((item) => item.id === updatedRow.id);
  if (index !== -1) {
    items.value[index] = { ...items.value[index], ...updatedRow };
  }
  syncMessage.value = `Data program #${updatedRow.id} (${updatedRow.dealer_name || ''}) berhasil diperbarui!`;
  syncError.value = false;
  setTimeout(() => {
    if (syncMessage.value.startsWith('Data program #')) {
      syncMessage.value = '';
    }
  }, 4000);
};

// Kolom No PO, No PO/SJ, No Transaksi & No SJ diisi langsung di tabel seperti spreadsheet: klik dua kali untuk mengisi, tarik fill handle ke bawah
const gridContainer = ref(null);

const saveCells = async (field, changes) => {
  if (!canEdit.value) return;
  const previousValues = changes.map(({ row }) => row[field]);
  changes.forEach(({ row, value }) => { row[field] = value; });

  try {
    const res = await axios.put('/api/data-program/bulk', {
      field,
      rows: changes.map(({ row, value }) => ({ id: row.id, value })),
    });
    (res.data?.data || []).forEach((updated) => {
      const item = items.value.find((row) => row.id === updated.id);
      if (item) Object.assign(item, updated);
    });
    if (changes.length > 1) {
      syncError.value = false;
      syncMessage.value = res.data?.message || `${changes.length} baris berhasil diisi.`;
    }
  } catch (err) {
    changes.forEach(({ row }, index) => { row[field] = previousValues[index]; });
    syncError.value = true;
    syncMessage.value = 'Gagal menyimpan isian: ' + (err.response?.data?.message || err.message);
  } finally {
    nextTick(refreshBoxes);
  }
};

const {
  activeCell,
  cellEditor,
  cellEditorInput,
  selectionBox,
  fillBox,
  boxStyle,
  refreshBoxes,
  onGridClick,
  onGridDblClick,
  onEditorKeydown,
  commitEdit,
  startFill,
} = useSpreadsheetGrid({
  container: gridContainer,
  rows: items,
  save: saveCells,
});

// Dropdown Spreadsheet state
const showSpreadsheetDropdown = ref(false);
const spreadsheetDropdownRef = ref(null);

const handleClickOutsideSpreadsheetDropdown = (e) => {
  if (spreadsheetDropdownRef.value && !spreadsheetDropdownRef.value.contains(e.target)) {
    showSpreadsheetDropdown.value = false;
  }
};

const handleTriggerSync = () => {
  showSpreadsheetDropdown.value = false;
  triggerSync();
};

const handleExportExcel = () => {
  showSpreadsheetDropdown.value = false;
  exportExcel();
};

const handleExportCsv = () => {
  showSpreadsheetDropdown.value = false;
  exportCsv();
};

// Import No PO/SJ & No Transaksi dari Excel (dicocokkan dari Kode BT + Nama Program)
const showPoImportModal = ref(false);

const openPoImport = () => {
  if (!canEdit.value) return;
  showSpreadsheetDropdown.value = false;
  showPoImportModal.value = true;
};

// Filter states
const filters = reactive({
  search: '',
  region: '',
  program: '',
  dealer: '',
  status_purchase: '',
  status_ar: '',
});

const filterOptions = reactive({
  regions: [],
  programs: [],
  dealers: [],
  status_purchase: [],
  status_ar: [],
});

const isFilterOpen = ref(false);

const activeFilterCount = computed(() => {
  let count = 0;
  if (filters.dealer) count++;
  if (filters.status_purchase) count++;
  if (filters.status_ar) count++;
  return count;
});

const changePerPage = (newPerPage) => {
  pagination.per_page = Number(newPerPage);
  fetchData(1);
};

const pagination = reactive({
  current_page: 1,
  last_page: 1,
  per_page: 50,
  total: 0,
});

const hasActiveFilters = computed(() => {
  return !!(filters.search || filters.region || filters.program || filters.status_purchase || filters.status_ar);
});

// Formatting functions (Consistent with Form Program)
const formatDateTime = (value) => {
  if (!value) return '-';
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? String(value)
    : `${date.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })} ${date.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })}`;
};

const route = useRoute();
const isMsi = computed(() => companySlug === 'msi' || route.params.brand === 'motopad');
const msiColumns = [
  { label: 'CODE SHOP', field: 'kode_bt' },
  { label: 'DEALER', field: 'dealer_name' },
  { label: 'SALES', field: 'sales_person' },
  { label: 'ASM', field: 'asm' },
  { label: 'TELEMARKETING', field: 'telemarketing' },
  { label: 'REGION', field: 'region' },
  { label: 'REBATE PROGRAM', field: 'incentive', type: 'amount' },
  { label: 'DPP', field: 'dpp', type: 'amount' },
  { label: 'DPP LAINNYA', field: 'dpp_lain', type: 'amount' },
  { label: 'PPN', field: 'ppn', type: 'amount' },
  { label: 'PPH 23 2%', field: 'pph23_2', type: 'amount' },
  { label: 'PPH 23 15%', field: 'pph23_15', type: 'amount' },
  { label: 'PPH 21 2,5%', field: 'pph21', type: 'amount' },
  { label: 'PPH FINAL 0,5%', field: 'pph_final_05', type: 'amount' },
  { label: 'NETPAY', field: 'net_pay', type: 'amount' },
  { label: 'REMARK', field: 'msi_remark', truncate: true },
  { label: 'TANGGAL PROGRAM', field: 'msi_tanggal_program', editable: true },
  { label: 'REMARK II', field: 'msi_remark_ii', editable: true },
  { label: 'NPWP', field: 'npwp' },
  { label: 'STATUS', field: 'wajib_pajak', badge: true },
  { label: 'TANGGAL POTONG CN', field: 'tgl_potong_tf' },
  { label: 'NO REFERENSI CN', field: 'msi_no_referensi_cn', editable: true },
  { label: 'KETERANGAN POTONG CN', field: 'msi_keterangan_potong_cn', editable: true, truncate: true, badge: true },
  { label: 'INVOICE', field: 'invoice_number', type: 'cn_check' },
  { label: 'FAKTUR PAJAK', field: 'no_faktur_pajak' },
  { label: 'TANGGAL FAKTUR PAJAK', field: 'tgl_fp' },
  { label: 'KETERANGAN APPROVAL', field: 'status_potong_purchase', badge: true },
  { label: 'KET TGL STATUS', field: 'msi_ket_tgl_status', editable: true },
  { label: 'PO / SJ', field: 'no_po_sj', editable: true },
  { label: 'NO TRANSAKSI', field: 'no_transaksi', editable: true },
  { label: 'PO (WO)', field: 'msi_po_wo', editable: true },
  { label: 'NO BILL (WO)', field: 'msi_no_bill_wo', editable: true },
  { label: 'LINK INVOICE', field: 'cn', type: 'link' },
  { label: 'LINK FAKTUR PAJAK', field: 'cek_fp', type: 'link' },
  { label: 'KTP', field: 'cek_evidance', type: 'link' },
  { label: 'BANK', field: 'bank', editable: true },
  { label: 'NO REKENING', field: 'norek', editable: true },
  { label: 'NAMA PEMILIK BANK', field: 'namrek', editable: true, truncate: true },
  { label: 'NO UID', field: 'no_uid', editable: true },
  { label: 'CEK PAJAK', field: 'cek_pajak_tarif' },
  { label: 'CEK', field: 'msi_cek_1', editable: true },
  { label: 'R-NOTE', field: 'noted', truncate: true },
  { label: 'PROGRAM HQ', field: 'program_name' },
  { label: 'PRIODE PROGRAM', field: 'periode' },
  { label: 'DAY', field: 'lama_pending' },
];

const normalizeStatus = (status) => String(status || '').trim().toUpperCase();

const cekDokumenBadgeClass = (value) => {
  const normalized = normalizeStatus(value);
  return normalized === 'LENGKAP' || normalized === 'OK'
    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
    : 'bg-amber-50 text-amber-700 border-amber-200';
};

const purchaseStatusBadgeClass = (value) => {
  const normalized = normalizeStatus(value);
  if (normalized === 'BISA DI POTONG') return 'bg-emerald-50 text-emerald-700 border-emerald-200';
  if (normalized === 'SUDAH POTONG') return 'bg-sky-50 text-sky-700 border-sky-200';
  if (normalized === 'DONE TRANSFER') return 'bg-violet-50 text-violet-700 border-violet-200';
  if (normalized === 'BELUM BISA POTONG') return 'bg-rose-50 text-rose-700 border-rose-200';
  return 'bg-gray-50 text-gray-600 border-gray-200';
};

const arStatusBadgeClass = (value) => {
  const normalized = normalizeStatus(value);
  if (normalized.includes('DEALER SETUJU')) return 'bg-sky-50 text-sky-700 border-sky-200';
  if (normalized === 'DONE') return 'bg-emerald-50 text-emerald-700 border-emerald-200';
  if (normalized === 'DONE TRANSFER') return 'bg-violet-50 text-violet-700 border-violet-200';
  if (normalized.includes('PENDING')) return 'bg-amber-50 text-amber-700 border-amber-200';
  return 'bg-gray-50 text-gray-600 border-gray-200';
};

const msiBadgeValue = (row, column) => {
  if (column.field === 'wajib_pajak') {
    if (row.msi_tax_status) {
      return normalizeStatus(row.msi_tax_status) === 'PKP PRIBADI' ? 'PRIBADI' : row.msi_tax_status;
    }
    const raw = normalizeStatus(row.wajib_pajak || row.trf_pph);
    if (raw === '') return null;
    if (raw.includes('REFUND')) return 'REFUND';
    if (raw.includes('BONUS')) return 'BONUS';
    if (raw.includes('PP.55') || raw.includes('PP 55') || raw.includes('PP55') || raw.includes('PPH FINAL')) return 'PKP PP.55';
    if (raw.includes('NON PKP BADAN') || raw.includes('BADAN NON')) return 'NON PKP BADAN';
    if (raw.includes('NON PKP') || raw.includes('NON-PKP')) return 'NON PKP';
    if (raw.includes('PKP PRIBADI') || raw.includes('PRIBADI PKP')) return 'PRIBADI';
    if (raw.includes('NON') || raw.includes('PRIBADI')) return 'NON PKP';
    if (raw.includes('PKP') || raw.includes('BADAN')) return 'PKP';
    return row.wajib_pajak;
  }

  if (column.field === 'msi_keterangan_potong_cn') {
    const manual = String(row.msi_keterangan_potong_cn || '').trim();
    if (manual !== '') return manual;

    const purchase = normalizeStatus(row.status_potong_purchase);
    const ar = normalizeStatus(row.status_potong_ar);
    if (
      purchase === 'SUDAH POTONG' ||
      purchase === 'DONE TRANSFER' ||
      ar === 'DONE' ||
      ar === 'DONE TRANSFER' ||
      ar === 'SUDAH POTONG'
    ) {
      return 'SUDAH POTONG';
    }

    return 'BELUM POTONG';
  }

  if (column.field === 'status_potong_purchase') {
    if (row.msi_approval_label) {
      return row.msi_approval_label;
    }
    const purchase = normalizeStatus(row.status_potong_purchase);
    const ar = normalizeStatus(row.status_potong_ar);
    if (purchase === 'REJECT / AJUKAN ULANG' || purchase === 'REJECT & AJUKAN ULANG') {
      return 'REJECT & AJUKAN ULANG';
    }
    if (
      isRowTaxChecked(row) ||
      ['SUDAH POTONG', 'DONE TRANSFER'].includes(purchase) ||
      ['DEALER SETUJU (PROSES AR)', 'DEALER SETUJU (PROSES TRANSFER)', 'PENDING DEALER', 'DONE', 'SUDAH POTONG', 'DONE TRANSFER'].includes(ar)
    ) {
      return 'APPROVED';
    }
    if (purchase === 'BISA DI POTONG' || Boolean(row.tax_notified_at)) {
      return 'DICEK PAJAK';
    }
  }

  return row[column.field];
};

const msiBadgeClass = (value, field) => {
  if (field === 'wajib_pajak') {
    const normalized = normalizeStatus(value);
    if (normalized === 'PKP' || normalized === 'PKP PRIBADI' || normalized === 'PRIBADI') return 'bg-sky-50 text-sky-700 border-sky-200';
    if (normalized === 'PKP PP.55') return 'bg-teal-50 text-teal-700 border-teal-200';
    if (normalized === 'BONUS') return 'bg-violet-50 text-violet-700 border-violet-200';
    if (normalized === 'REFUND') return 'bg-amber-50 text-amber-700 border-amber-200';
    return 'bg-gray-50 text-gray-600 border-gray-200';
  }
  if (field === 'cek_dokumen') return cekDokumenBadgeClass(value);
  if (field === 'msi_keterangan_potong_cn') {
    const normalized = normalizeStatus(value);
    if (normalized === 'SUDAH POTONG') return 'bg-emerald-50 text-emerald-700 border-emerald-200';
    if (normalized === 'BELUM POTONG') return 'bg-amber-50 text-amber-700 border-amber-200';
    return 'bg-gray-50 text-gray-600 border-gray-200';
  }
  if (field === 'status_potong_purchase') {
    const normalized = normalizeStatus(value);
    if (normalized === 'APPROVED') return 'bg-emerald-50 text-emerald-700 border-emerald-200';
    if (normalized === 'DICEK PAJAK') return 'bg-amber-50 text-amber-700 border-amber-200';
    if (normalized === 'REJECT & AJUKAN ULANG' || normalized === 'REJECT / AJUKAN ULANG') return 'bg-rose-50 text-rose-700 border-rose-200';
    return purchaseStatusBadgeClass(value);
  }
  if (field === 'status_potong_ar') return arStatusBadgeClass(value);
  return 'bg-gray-50 text-gray-600 border-gray-200';
};

const msiCellValue = (row, column) => {
  const displayFieldMap = {
    dpp: 'msi_dpp_display',
    dpp_lain: 'msi_dpp_lain_display',
    ppn: 'msi_ppn_display',
    pph23_2: 'msi_pph23_2',
    pph23_15: 'msi_pph23_15',
    pph21: 'msi_pph21',
    pph_final_05: 'msi_pph_final_05',
  };
  const mappedField = displayFieldMap[column.field];
  if (mappedField) {
    const val = row[mappedField];
    return val !== null && val !== undefined && Number(val) > 0 ? formatRupiah(val) : '-';
  }
  return column.type === 'amount' ? formatRupiah(row[column.field]) : (row[column.field] ?? '-');
};

const formatRupiah = (val) => {
  if (val === null || val === undefined || val === '') return '-';
  const num = Number(val);
  if (isNaN(num)) return val;
  return new Intl.NumberFormat('id-ID').format(num);
};

let debounceTimer = null;
const debounceFetch = () => {
  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => {
    fetchData(1);
  }, 350);
};

const resetFilters = () => {
  filters.search = '';
  filters.region = '';
  filters.program = '';
  filters.dealer = '';
  filters.status_purchase = '';
  filters.status_ar = '';
  fetchData(1);
};

const startDataRequest = createRequestTracker();

const fetchData = async (page = 1, { silent = false } = {}) => {
  const isLatest = startDataRequest();
  if (!silent) isLoading.value = true;
  try {
    const params = {
      page,
      per_page: pagination.per_page,
      search: filters.search || undefined,
      region: filters.region || undefined,
      program: filters.program || undefined,
      dealer: filters.dealer || undefined,
      status_purchase: filters.status_purchase || undefined,
      status_ar: filters.status_ar || undefined,
    };

    const res = await axios.get('/api/data-program', { params });
    if (!isLatest()) return;
    items.value = res.data.items || [];
    Object.assign(pagination, res.data.pagination);
    if (res.data.filter_options) {
      filterOptions.regions = res.data.filter_options.regions || [];
      filterOptions.programs = res.data.filter_options.programs || [];
      filterOptions.dealers = res.data.filter_options.dealers || [];
      filterOptions.status_purchase = res.data.filter_options.status_purchase || [];
      filterOptions.status_ar = res.data.filter_options.status_ar || [];
    }
  } catch (err) {
    console.error('Error fetching Data Program:', err);
  } finally {
    if (!silent && isLatest()) isLoading.value = false;
  }
};

const onPageInputEnter = (e) => {
  let page = parseInt(e.target.value, 10);
  if (isNaN(page) || page < 1) page = 1;
  if (page > pagination.last_page) page = pagination.last_page;
  fetchData(page);
};

const onPageInputBlur = (e) => {
  let page = parseInt(e.target.value, 10);
  if (isNaN(page) || page < 1) page = 1;
  if (page > pagination.last_page) page = pagination.last_page;
  if (page !== pagination.current_page) {
    fetchData(page);
  }
};

// Auto-Refresh: berhenti selama sel tabel dipilih/diisi, modal terbuka, atau proses (sinkron, uji ulang, kirim WA) berjalan
useAutoRefresh(() => fetchData(pagination.current_page, { silent: true }), {
  isPaused: () => isLoading.value || isSyncing.value
    || reconcilingRowId.value !== null || isSendingTelemarketing.value || sendingWaId.value !== null
    || activeCell.value !== null || cellEditor.open || fillBox.value !== null
    || editModal.isOpen || urlModal.isOpen || telemarketingModal.isOpen || showPoImportModal.value
    || showHistoryModal.value || showTestModal.value,
});

const triggerSync = async () => {
  if (!canEdit.value || isSyncing.value) return;
  isSyncing.value = true;
  syncMessage.value = '';
  syncError.value = false;

  try {
    const res = await axios.post('/api/data-program/sync');
    syncMessage.value = res.data.message || 'Sinkronisasi berhasil diselesaikan.';
    syncError.value = false;
    await fetchData(1);
  } catch (err) {
    syncMessage.value = 'Sinkronisasi gagal: ' + (err.response?.data?.message || err.message);
    syncError.value = true;
  } finally {
    isSyncing.value = false;
  }
};

const exportData = (format = 'excel') => {
  if (isExporting.value) return;
  isExporting.value = true;

  downloadExport('/api/data-program/export', {
    search: filters.search,
    region: filters.region,
    program: filters.program,
    dealer: filters.dealer,
    status_purchase: filters.status_purchase,
    status_ar: filters.status_ar,
    format: format === 'excel' ? 'xlsx' : 'csv',
  });

  setTimeout(() => {
    isExporting.value = false;
  }, 2000);
};

const exportExcel = () => exportData('excel');
const exportCsv = () => exportData('csv');

// State for Reconciliation History Modal
const showHistoryModal = ref(false);
const historyInitialRowId = ref(null);
const historyInitialBatchId = ref(null);
const historyFilteredRowName = ref(null);

const openHistoryModal = (row = null, batchId = null) => {
  historyInitialRowId.value = row ? row.id : null;
  historyFilteredRowName.value = row ? (row.dealer_name || row.kode_bt) : null;
  historyInitialBatchId.value = batchId || null;
  showHistoryModal.value = true;
};

// State for Single Row Reconciliation Test
const reconcilingRowId = ref(null);
const showTestModal = ref(false);
const testResult = ref(null);
const testRow = ref(null);

// Baris perbandingan Data Program vs Form Program di modal Hasil Uji Kecocokan
const testComparisonRows = computed(() => {
  const details = testResult.value?.details || {};
  const form = details.submission || null;
  const row = testRow.value || {};
  const criteria = details.criteria_match || {};
  const result = (matched) => (!form ? '-' : matched ? 'Cocok' : 'Beda');

  let amountResult = '-';
  if (form && (details.financial_match || criteria.financial)) amountResult = 'Cocok';
  else if (form && details.selisih) amountResult = `Selisih ${formatRupiah(details.selisih)}`;

  const rows = [
    { label: 'Region', dataProgram: row.region || row.big_region, form: form?.region, result: result(criteria.region) },
    {
      label: isMsi.value ? 'Kode Cust' : 'Kode BT / ID Realme',
      dataProgram: row.kode_bt,
      form: form?.id_real,
      result: !form ? '-' : criteria.kode_bt === true ? 'Cocok' : criteria.kode_bt === false ? 'Beda' : 'Opsional',
    },
    { label: 'Dealer', dataProgram: row.dealer_name, form: form?.dealer_name, result: result(criteria.dealer) },
    { label: 'Program', dataProgram: row.program_name, form: form?.program_name, result: result(criteria.program) },
    {
      label: 'Net Pay',
      dataProgram: formatRupiah(row.net_pay || row.dpp),
      form: form ? formatRupiah(form.net_pay || form.dpp) : null,
      result: amountResult,
    },
  ];

  const fakturComparisons = details.faktur_comparison?.comparisons;
  if (Array.isArray(fakturComparisons)) {
    for (const item of fakturComparisons) {
      rows.push({
        label: `Faktur ${item.label}`,
        dataProgram: formatRupiah(item.dp),
        form: formatRupiah(item.faktur),
        result: item.matches ? 'Cocok' : `Selisih ${formatRupiah(item.diff)}`,
      });
    }
  }

  return rows;
});

const testDocumentRows = computed(() => {
  const details = testResult.value?.details || {};
  const form = details.submission || {};
  const row = testRow.value || {};

  return [
    { label: 'Credit Note', dataProgram: row.cn, form: form.credit_note_url, required: true },
    { label: 'Agreement', dataProgram: row.agrement, form: form.agreement_url, required: details.requires_agreement ?? !isMsi.value },
    { label: 'Faktur Pajak', dataProgram: row.cek_fp, form: form.tax_invoice_url, required: !!details.is_pkp },
  ].map((doc) => ({
    ...doc,
    result: isValidUrl(doc.dataProgram) || isValidUrl(doc.form) ? 'Ada' : doc.required ? 'Kosong' : 'Tidak wajib',
  }));
});

const testResultClass = (result) => {
  if (result === 'Cocok' || result === 'Ada') return 'text-emerald-700';
  if (result === 'Beda' || result === 'Kosong' || String(result).startsWith('Selisih')) return 'text-rose-600';
  return 'text-gray-400';
};

const normalizePurchaseStatus = (status) => String(status || '').trim().toUpperCase();
const canSendWaRow = (row) => {
  const purchase = normalizePurchaseStatus(row?.status_potong_purchase);
  if (isMsi.value && purchase === 'REJECT / AJUKAN ULANG') return true;
  if (purchase !== 'BISA DI POTONG') return false;
  if (isMsi.value) {
    const ar = normalizePurchaseStatus(row?.status_potong_ar);
    if (['DEALER SETUJU (PROSES AR)', 'DEALER SETUJU (PROSES TRANSFER)', 'DONE', 'SUDAH POTONG', 'DONE TRANSFER'].includes(ar)) {
      return false;
    }
  }
  return true;
};
const isRowTaxChecked = (row) => Boolean(row?.tax_checked_at) || !['', '-'].includes(String(row?.cek_pajak_tarif || '').trim());
const testModalStatus = computed(() =>
  normalizePurchaseStatus(testRow.value?.status_potong_purchase || testResult.value?.details?.status_potong_purchase)
);

const testMatchSingleRow = async (row, force = false) => {
  if (!canEdit.value) return;
  reconcilingRowId.value = row.id;
  testRow.value = row;
  try {
    const res = await axios.post(`/api/data-program/${row.id}/reconcile`, {
      force: force,
      push_to_sheet: true,
    });
    testResult.value = res.data;
    if (res.data.data) {
      // update row in items array and always keep testRow synced with latest server status
      const idx = items.value.findIndex((item) => item.id === row.id);
      if (idx !== -1) {
        items.value[idx] = { ...items.value[idx], ...res.data.data };
        testRow.value = items.value[idx];
      } else {
        testRow.value = { ...row, ...res.data.data };
      }
    }
    showTestModal.value = true;
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal melakukan tes kecocokan data.', { title: 'Uji kecocokan gagal' });
  } finally {
    reconcilingRowId.value = null;
  }
};

// Uji kecocokan menyimpan hasilnya, jadi pengguna yang hanya melihat membuka rincian baris saja
const viewRow = (row) => (canEdit.value ? testMatchSingleRow(row) : openEditModal(row));

// Modal state for choosing Telemarketing recipient
const telemarketingModal = reactive({
  isOpen: false,
  target: null,
});
const isSendingTelemarketing = ref(false);
const sendingWaId = ref(null);

// Send WhatsApp notification: Tim Pajak first if not yet tax-checked, otherwise opens Telemarketing modal
const sendWaToTelemarketing = async (row) => {
  if (!canEdit.value || !row) return;
  if (!isRowTaxChecked(row)) {
    sendingWaId.value = row.id;
    try {
      const res = await axios.post(`/api/data-program/${row.id}/send-wa-tax`);
      notify.success(res.data.message || `Notifikasi cek pajak ${row.dealer_name || row.kode_bt} berhasil dikirim ke WhatsApp Tim Pajak.`, { title: 'WhatsApp terkirim ke Tim Pajak' });
      row.tax_notified_at = new Date().toISOString();
      if (isMsi.value) {
        row.status_potong_purchase = 'BISA DI POTONG';
        row.msi_approval_label = 'DICEK PAJAK';
      }
    } catch (err) {
      notify.error(err.response?.data?.message || err.message, { title: 'WhatsApp ke Tim Pajak gagal terkirim' });
    } finally {
      sendingWaId.value = null;
    }
    return;
  }
  telemarketingModal.target = row;
  telemarketingModal.isOpen = true;
};

// Handle confirmed send from TelemarketingSelectModal
const handleConfirmSendTelemarketing = async ({ phone, telemarketing_name, target }) => {
  if (!canEdit.value || !target) return;
  isSendingTelemarketing.value = true;
  sendingWaId.value = target.id;

  try {
    const res = await axios.post(`/api/data-program/${target.id}/send-wa-telemarketing`, {
      phone,
      telemarketing_name,
    });
    notify.success(res.data.message || `Notifikasi klaim ${target.dealer_name || target.kode_bt} berhasil dikirim ke WhatsApp Telemarketing.`, { title: 'WhatsApp terkirim ke Telemarketing' });
    telemarketingModal.isOpen = false;
    target.telemarketing_notified_at = res.data.telemarketing_notified_at || new Date().toISOString();
    if (telemarketing_name) {
      target.telemarketing = telemarketing_name;
    }
  } catch (err) {
    notify.error(err.response?.data?.message || err.message, { title: 'WhatsApp ke Telemarketing gagal terkirim' });
  } finally {
    isSendingTelemarketing.value = false;
    sendingWaId.value = null;
  }
};

onMounted(() => {
  fetchData(1);
  document.addEventListener('click', handleClickOutsideSpreadsheetDropdown);
});

onUnmounted(() => {
  document.removeEventListener('click', handleClickOutsideSpreadsheetDropdown);
});
</script>

<style scoped>
/* Menutup celah subpiksel (zoom / DPI scaling) di antara kolom sticky agar teks tabel tidak bocor saat di-scroll */
.sticky-th {
  --sticky-bg: #f9fafb;
}

.sticky-td {
  --sticky-bg: #ffffff;
}

tr:hover .sticky-td {
  --sticky-bg: #f9fafb;
}

:global(.dark) .sticky-th {
  --sticky-bg: #0e1626;
}

:global(.dark) .sticky-td {
  --sticky-bg: #131d2f;
}

:global(.dark) tr:hover .sticky-td {
  --sticky-bg: #1b273d;
}

.sticky-th.sticky-bridge {
  box-shadow: -4px 0 0 0 var(--sticky-bg), 0 1px 0 0 #e5e7eb;
}

.sticky-td.sticky-bridge {
  box-shadow: -4px 0 0 0 var(--sticky-bg);
}

.sticky-th.sticky-bridge-end {
  box-shadow: -4px 0 0 0 var(--sticky-bg), 3px 0 6px -2px rgba(0, 0, 0, 0.08), 0 1px 0 0 #e5e7eb;
}

.sticky-td.sticky-bridge-end {
  box-shadow: -4px 0 0 0 var(--sticky-bg), 3px 0 6px -2px rgba(0, 0, 0, 0.08);
}

:global(.dark) .sticky-th.sticky-bridge {
  box-shadow: -4px 0 0 0 var(--sticky-bg), 0 1px 0 0 #1f2e45;
}

:global(.dark) .sticky-th.sticky-bridge-end {
  box-shadow: -4px 0 0 0 var(--sticky-bg), 3px 0 8px -2px rgba(0, 0, 0, 0.45), 0 1px 0 0 #1f2e45;
}

:global(.dark) .sticky-td.sticky-bridge-end {
  box-shadow: -4px 0 0 0 var(--sticky-bg), 3px 0 8px -2px rgba(0, 0, 0, 0.45);
}
</style>

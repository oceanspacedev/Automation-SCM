<template>
  <div class="space-y-4">
    <!-- Breadcrumbs -->
    <div class="flex items-center gap-1.5 text-xs text-gray-500 font-medium">
      <span>Master Data</span>
      <ChevronRightIcon class="w-3.5 h-3.5 text-gray-400" />
      <span class="text-gray-800">Master AR</span>
    </div>

    <!-- Header Page -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-gray-950">Master AR</h1>
        <p class="text-xs text-gray-500 mt-0.5">
          {{ isMsi
            ? 'Penerima WhatsApp klaim yang disetujui. Bisa atur beberapa staff AR Nasional sesuai pembagian region.'
            : 'Penerima WhatsApp klaim yang disetujui dealer, satu per area.' }}
        </p>
      </div>

      <!-- Tombol aksi; di layar kecil dua tombol sama lebar dengan label pendek -->
      <div class="grid sm:flex sm:items-center gap-2" :class="canShowCreateButton ? 'grid-cols-2' : 'grid-cols-1'">
        <button
          type="button"
          @click="downloadExport('/api/ar-contacts/export', { search: searchQuery })"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span class="sm:hidden">Export</span><span class="hidden sm:inline">Export Excel</span>
        </button>
        <button
          v-if="canShowCreateButton"
          type="button"
          @click="openCreateModal"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span>Tambah AR</span>
        </button>
      </div>
    </div>

    <p v-if="!isLoading && areasWithoutAr.length" class="text-xs text-amber-700 dark:text-amber-400">
      Belum ada AR aktif: {{ areasWithoutAr.join(', ') }} (memakai nomor AR default).
    </p>

    <!-- Table Card -->
    <div class="rounded-xl border border-gray-200 bg-white shadow-xs overflow-hidden">
      <div class="p-3 sm:px-4 border-b border-gray-200 flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div class="text-xs text-gray-600 font-medium">
          <span>Total: {{ filteredContacts.length }} {{ isMsi ? 'staff AR' : 'data' }}</span>
        </div>

        <div class="relative w-full" :class="isMsi ? 'sm:w-72' : 'sm:w-64'">
          <SearchIcon class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
          <input
            type="text"
            v-model="searchQuery"
            :placeholder="isMsi ? 'Cari area, region, nama, no. WA...' : 'Cari area, nama, no. WA...'"
            class="h-9 w-full rounded-lg border border-gray-300 bg-white pl-8 pr-7 text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:ring-1 focus:ring-gray-900 shadow-2xs"
          />
          <button
            v-if="searchQuery"
            type="button"
            @click="searchQuery = ''"
            class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 cursor-pointer"
          >
            <XIcon class="w-3.5 h-3.5" />
          </button>
        </div>
      </div>

      <!-- Layar kecil: satu kartu per AR -->
      <div class="md:hidden">
        <p v-if="isLoading" class="py-8 text-center text-xs text-gray-500">Memuat data...</p>
        <p v-else-if="filteredContacts.length === 0" class="py-8 px-4 text-center text-xs text-gray-500">Tidak ada data AR.</p>
        <ul v-else class="divide-y divide-gray-100">
          <li v-for="c in filteredContacts" :key="c.id" class="p-4 space-y-2 text-xs text-gray-700">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <p class="text-sm font-medium text-gray-900 break-words">{{ isMsi ? c.name : areaLabel(c.area) }}</p>
                <p v-if="isMsi" class="text-[11px] text-gray-500">{{ areaLabel(c.area) }} · {{ formatPhone(c.whatsapp) }}</p>
              </div>
              <button
                v-if="canEdit"
                type="button"
                @click="toggleStatus(c)"
                class="inline-flex items-center gap-1.5 shrink-0 font-medium cursor-pointer"
                :class="c.is_active ? 'text-gray-900' : 'text-gray-500'"
                :title="c.is_active ? 'Klik untuk nonaktifkan' : 'Klik untuk aktifkan'"
              >
                <span class="w-1.5 h-1.5 rounded-full" :class="c.is_active ? 'bg-emerald-500' : 'bg-gray-400'"></span>
                {{ c.is_active ? 'Aktif' : 'Nonaktif' }}
              </button>
              <span v-else class="inline-flex items-center gap-1.5 shrink-0 font-medium" :class="c.is_active ? 'text-gray-900' : 'text-gray-500'">
                <span class="w-1.5 h-1.5 rounded-full" :class="c.is_active ? 'bg-emerald-500' : 'bg-gray-400'"></span>
                {{ c.is_active ? 'Aktif' : 'Nonaktif' }}
              </span>
            </div>

            <div v-if="isMsi" class="flex flex-wrap gap-1">
              <span
                v-if="!c.regions || c.regions.length === 0"
                class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-medium bg-gray-100 text-gray-700 dark:bg-[#1E2B3E] dark:text-slate-300"
              >
                {{ allRegionsBadgeLabel(c) }}
              </span>
              <span
                v-else
                v-for="reg in c.regions"
                :key="reg"
                class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-medium bg-blue-50 text-blue-700 border border-blue-200/80 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-500/30"
              >
                {{ reg }}
              </span>
            </div>

            <div class="flex items-end justify-between gap-3">
              <p v-if="!isMsi" class="min-w-0 text-gray-500 break-words">{{ c.name }} · {{ formatPhone(c.whatsapp) }}</p>
              <span v-else />
              <div v-if="canEdit || canDelete" class="flex items-center gap-1.5 shrink-0">
                <button
                  v-if="canEdit"
                  type="button"
                  @click="openEditModal(c)"
                  class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-gray-700 font-medium cursor-pointer"
                >
                  Edit
                </button>
                <button
                  v-if="canDelete"
                  type="button"
                  @click="contactToDelete = c"
                  class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-red-600 font-medium cursor-pointer"
                >
                  Hapus
                </button>
              </div>
            </div>
          </li>
        </ul>
      </div>

      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-xs text-gray-900 border-collapse">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
              <th scope="col" class="py-2.5 px-3 text-center w-12 border-r border-gray-200">No</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Area</th>
              <th v-if="isMsi" scope="col" class="py-2.5 px-3 border-r border-gray-200">Cakupan Region</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Nama AR</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">No. WhatsApp</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-gray-200">Status</th>
              <th v-if="canEdit || canDelete" scope="col" class="py-2.5 px-3 text-center w-28">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="isLoading" class="text-center">
              <td :colspan="tableColspan" class="py-10 text-gray-500">Memuat data...</td>
            </tr>
            <tr v-else-if="filteredContacts.length === 0" class="text-center">
              <td :colspan="tableColspan" class="py-10 text-gray-500">Tidak ada data AR.</td>
            </tr>
            <tr v-else v-for="(c, index) in filteredContacts" :key="c.id" class="hover:bg-gray-50/70 text-gray-800 align-top">
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-600">{{ index + 1 }}</td>
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap font-medium text-gray-950">{{ areaLabel(c.area) }}</td>
              <td v-if="isMsi" class="py-2.5 px-3 border-r border-gray-100 max-w-md">
                <div class="flex flex-wrap gap-1">
                  <span
                    v-if="!c.regions || c.regions.length === 0"
                    class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-medium bg-gray-100 text-gray-700 dark:bg-[#1E2B3E] dark:text-slate-300"
                  >
                    {{ allRegionsBadgeLabel(c) }}
                  </span>
                  <span
                    v-else
                    v-for="reg in c.regions"
                    :key="reg"
                    class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-medium bg-blue-50 text-blue-700 border border-blue-200/80 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-500/30"
                  >
                    {{ reg }}
                  </span>
                </div>
              </td>
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700" :class="isMsi && 'font-medium text-gray-800'">{{ c.name }}</td>
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700 tabular-nums">{{ formatPhone(c.whatsapp) }}</td>
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <button
                  v-if="canEdit"
                  type="button"
                  @click="toggleStatus(c)"
                  class="cursor-pointer text-xs font-medium transition hover:underline"
                  :class="c.is_active ? 'text-gray-900' : 'text-gray-500'"
                  :title="c.is_active ? 'Klik untuk nonaktifkan' : 'Klik untuk aktifkan'"
                >
                  {{ c.is_active ? 'Aktif' : 'Nonaktif' }}
                </button>
                <span v-else class="text-xs font-medium" :class="c.is_active ? 'text-gray-900' : 'text-gray-500'">
                  {{ c.is_active ? 'Aktif' : 'Nonaktif' }}
                </span>
              </td>
              <td v-if="canEdit || canDelete" class="py-2.5 px-3 text-center whitespace-nowrap">
                <div class="inline-flex items-center justify-center gap-1">
                  <button
                    v-if="canEdit"
                    type="button"
                    @click="openEditModal(c)"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-gray-500 hover:text-gray-900 hover:bg-gray-100 transition cursor-pointer"
                    title="Edit AR"
                  >
                    <PencilIcon class="w-3.5 h-3.5" />
                  </button>
                  <button
                    v-if="canDelete"
                    type="button"
                    @click="contactToDelete = c"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-gray-400 hover:text-red-600 hover:bg-red-50 transition cursor-pointer"
                    title="Hapus AR"
                  >
                    <Trash2Icon class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Modal Tambah / Edit -->
    <div
      v-if="isModalOpen"
      class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/60 backdrop-blur-xs"
      @click.self="isModalOpen = false"
    >
      <div
        class="bg-white dark:bg-[#131D2F] rounded-xl w-full max-h-[90vh] flex flex-col shadow-2xl border border-gray-200 dark:border-[#243046] overflow-hidden"
        :class="isMsi ? 'max-w-lg' : 'max-w-sm'"
      >
        <div class="px-5 py-3.5 flex items-center justify-between border-b border-gray-200 dark:border-[#243046] shrink-0">
          <div>
            <h3 class="text-sm font-bold text-gray-950 dark:text-slate-100">{{ formData.id ? 'Edit AR' : 'Tambah AR' }}</h3>
            <p v-if="isMsi" class="text-[11px] text-gray-500 dark:text-slate-400 mt-0.5">Atur area dan pembagian region yang ditangani staff AR ini.</p>
          </div>
          <button
            type="button"
            @click="isModalOpen = false"
            class="p-1 -m-1 text-gray-400 hover:text-gray-600 dark:text-slate-400 dark:hover:text-slate-100 rounded-md hover:bg-gray-100 dark:hover:bg-[#1E2B3E] cursor-pointer"
          >
            <XIcon class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="submitForm" class="flex flex-col flex-1 min-h-0">
          <div class="p-5 space-y-4 overflow-y-auto text-xs">
            <!-- MSI: Area + Cakupan Region -->
            <template v-if="isMsi">
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block font-medium text-gray-900 dark:text-slate-200 mb-1">Area <span class="text-rose-500">*</span></label>
                  <select
                    v-model="formData.area"
                    required
                    @change="onAreaChange"
                    class="w-full h-9 px-3 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#0F172A] text-xs text-gray-800 dark:text-slate-100 focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500 cursor-pointer"
                  >
                    <option value="" disabled>Pilih area</option>
                    <option v-for="option in AREAS" :key="option.value" :value="option.value">
                      {{ option.label }}
                    </option>
                  </select>
                </div>

                <div>
                  <label class="block font-medium text-gray-900 dark:text-slate-200 mb-1">Cakupan Region <span class="text-rose-500">*</span></label>
                  <div class="grid grid-cols-2 gap-1.5">
                    <button
                      type="button"
                      @click="setRegionScope('specific')"
                      :class="[
                        'h-9 px-2.5 rounded-lg border text-xs font-medium transition cursor-pointer',
                        formData.region_scope === 'specific'
                          ? 'bg-blue-50 text-blue-700 border-blue-400 dark:bg-blue-500/20 dark:text-blue-300 dark:border-blue-500/70'
                          : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50 dark:bg-[#0F172A] dark:text-slate-300 dark:border-[#2A3950] dark:hover:bg-[#1A2638]',
                      ]"
                    >
                      Region Tertentu
                    </button>
                    <button
                      type="button"
                      @click="setRegionScope('all')"
                      :disabled="Boolean(catchAllOwnerInSelectedArea)"
                      :title="catchAllOwnerInSelectedArea ? `Sudah dipakai oleh AR ${catchAllOwnerInSelectedArea.name}` : 'Tangani semua region yang belum punya AR khusus'"
                      :class="[
                        'h-9 px-2.5 rounded-lg border text-xs font-medium transition cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed',
                        formData.region_scope === 'all'
                          ? 'bg-blue-50 text-blue-700 border-blue-400 dark:bg-blue-500/20 dark:text-blue-300 dark:border-blue-500/70'
                          : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50 dark:bg-[#0F172A] dark:text-slate-300 dark:border-[#2A3950] dark:hover:bg-[#1A2638]',
                      ]"
                    >
                      Semua Region
                    </button>
                  </div>
                </div>
              </div>

              <!-- Multi-Region Picker (khusus MSI) -->
              <div
                v-if="formData.region_scope === 'specific'"
                class="rounded-lg border border-gray-200 dark:border-[#243046] bg-gray-50 dark:bg-[#0E1626] p-3 space-y-2.5"
              >
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <span class="font-medium text-gray-800 dark:text-slate-200">
                    Pilih Region ({{ formData.regions.length }} dipilih)
                  </span>
                  <div class="flex items-center gap-2 text-[11px]">
                    <button
                      v-if="selectableRegionsInArea.length > 0"
                      type="button"
                      @click="selectAllAvailableRegions"
                      class="font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300 hover:underline cursor-pointer"
                    >
                      Pilih Semua Tersedia
                    </button>
                    <button
                      v-if="formData.regions.length > 0"
                      type="button"
                      @click="formData.regions = []"
                      class="font-medium text-gray-500 hover:text-gray-700 dark:text-slate-400 dark:hover:text-slate-200 hover:underline cursor-pointer"
                    >
                      Bersihkan
                    </button>
                  </div>
                </div>

                <!-- Selected Chips -->
                <div v-if="formData.regions.length > 0" class="flex flex-wrap gap-1.5">
                  <span
                    v-for="reg in formData.regions"
                    :key="reg"
                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-medium bg-blue-50 text-blue-700 border border-blue-200 dark:bg-blue-500/20 dark:text-blue-300 dark:border-blue-500/40"
                  >
                    <span>{{ reg }}</span>
                    <button
                      type="button"
                      @click="toggleRegion(reg)"
                      class="hover:text-blue-900 dark:hover:text-white cursor-pointer"
                      title="Hapus region"
                    >
                      <XIcon class="w-3 h-3" />
                    </button>
                  </span>
                </div>

                <!-- Search / Custom Region Input -->
                <div class="flex items-center gap-1.5">
                  <div class="relative flex-1">
                    <SearchIcon class="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400 dark:text-slate-500" />
                    <input
                      v-model="regionSearch"
                      type="text"
                      placeholder="Cari region atau ketik nama region baru..."
                      @keydown.enter.prevent="addCustomRegionFromSearch"
                      class="w-full h-8 pl-8 pr-7 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#0F172A] text-xs text-gray-800 dark:text-slate-100 placeholder:text-gray-400 dark:placeholder:text-slate-500 focus:outline-none focus:ring-1 focus:ring-blue-500"
                    />
                    <button
                      v-if="regionSearch"
                      type="button"
                      @click="regionSearch = ''"
                      class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-slate-200 cursor-pointer"
                    >
                      <XIcon class="w-3.5 h-3.5" />
                    </button>
                  </div>
                  <button
                    v-if="canAddCustomRegion"
                    type="button"
                    @click="addCustomRegionFromSearch"
                    class="h-8 px-2.5 rounded-lg border border-blue-300 dark:border-blue-500/60 bg-blue-50 dark:bg-blue-500/20 text-blue-700 dark:text-blue-300 text-[11px] font-medium hover:bg-blue-100 dark:hover:bg-blue-500/30 cursor-pointer whitespace-nowrap"
                  >
                    + Tambah
                  </button>
                </div>

                <!-- Two-Column Region Checklist -->
                <div
                  v-if="filteredRegionEntries.length > 0"
                  class="grid grid-cols-1 sm:grid-cols-2 gap-1.5 max-h-48 overflow-y-auto pr-1"
                >
                  <label
                    v-for="entry in filteredRegionEntries"
                    :key="entry.name"
                    :class="[
                      'flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-lg border text-[11px] transition',
                      entry.owner
                        ? 'border-gray-200/80 dark:border-[#202C40] bg-gray-100/80 dark:bg-[#131D2F]/60 text-gray-400 dark:text-slate-500 cursor-not-allowed'
                        : isRegionSelected(entry.name)
                          ? 'border-blue-400 dark:border-blue-500/70 bg-blue-50/80 dark:bg-blue-500/15 text-blue-800 dark:text-blue-200 cursor-pointer'
                          : 'border-gray-200 dark:border-[#243046] bg-white dark:bg-[#131D2F] text-gray-700 dark:text-slate-200 hover:border-gray-300 dark:hover:border-[#334663] cursor-pointer',
                    ]"
                  >
                    <span class="flex items-center gap-2 min-w-0">
                      <input
                        type="checkbox"
                        :checked="isRegionSelected(entry.name)"
                        :disabled="Boolean(entry.owner)"
                        @change="toggleRegion(entry.name)"
                        class="w-3.5 h-3.5 rounded border-gray-300 text-blue-600 focus:ring-0 shrink-0 disabled:opacity-40"
                      />
                      <span class="truncate font-medium">{{ entry.name }}</span>
                    </span>
                    <span v-if="entry.owner" class="text-[10px] text-gray-400 dark:text-slate-500 shrink-0 truncate max-w-[85px]" :title="`Sudah ditangani oleh ${entry.owner}`">
                      {{ entry.owner }}
                    </span>
                  </label>
                </div>
                <p v-else class="text-[11px] text-gray-500 dark:text-slate-400 py-2 text-center">
                  Belum ada daftar region. Ketik nama region di kotak pencarian lalu klik <strong>+ Tambah</strong>.
                </p>
              </div>
              <p v-else class="text-[11px] text-gray-500 dark:text-slate-400">
                AR ini akan menerima klaim dari semua region di area <strong>{{ areaLabel(formData.area) }}</strong> yang belum ditangani AR region khusus.
              </p>
            </template>

            <!-- CV TOP: tetap satu AR per area (tidak berubah) -->
            <div v-else>
              <label class="block font-medium text-gray-900 dark:text-slate-200 mb-1">Area <span class="text-rose-500">*</span></label>
              <select
                v-model="formData.area"
                required
                class="w-full h-9 px-3 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#0F172A] text-xs text-gray-800 dark:text-slate-100 focus:outline-none focus:ring-1 focus:ring-blue-500 cursor-pointer"
              >
                <option value="" disabled>Pilih area</option>
                <option v-for="option in modalAreaOptions" :key="option.value" :value="option.value" :disabled="option.taken">
                  {{ option.label }}{{ option.taken ? ' (sudah ada AR)' : '' }}
                </option>
              </select>
            </div>

            <div :class="isMsi ? 'grid grid-cols-1 sm:grid-cols-2 gap-3' : 'space-y-3.5'">
              <div>
                <label class="block font-medium text-gray-900 dark:text-slate-200 mb-1">Nama AR <span class="text-rose-500">*</span></label>
                <input
                  type="text"
                  v-model="formData.name"
                  required
                  placeholder="cth: RINA"
                  class="w-full h-9 px-3 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#0F172A] text-xs text-gray-800 dark:text-slate-100 placeholder:text-gray-400 dark:placeholder:text-slate-500 focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                />
              </div>

              <div>
                <label class="block font-medium text-gray-900 dark:text-slate-200 mb-1">No WhatsApp <span class="text-rose-500">*</span></label>
                <input
                  type="tel"
                  v-model="formData.whatsapp"
                  required
                  placeholder="cth: 081234567890"
                  class="w-full h-9 px-3 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#0F172A] text-xs text-gray-800 dark:text-slate-100 placeholder:text-gray-400 dark:placeholder:text-slate-500 focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                />
              </div>
            </div>

            <div class="flex items-center gap-2">
              <input
                type="checkbox"
                id="ar_is_active"
                v-model="formData.is_active"
                class="w-4 h-4 rounded border-gray-300 text-blue-600 focus:ring-0 cursor-pointer"
              />
              <label for="ar_is_active" class="text-xs text-gray-800 dark:text-slate-200 cursor-pointer select-none">
                Aktif (menerima WhatsApp dari {{ isMsi ? 'telemarketing / tim pajak' : 'telemarketing' }})
              </label>
            </div>

            <p v-if="errorMessage" class="text-[11px] text-rose-600 dark:text-rose-400">{{ errorMessage }}</p>
          </div>

          <div class="px-5 py-3.5 flex items-center justify-end gap-2 border-t border-gray-100 dark:border-[#243046] bg-gray-50/70 dark:bg-[#0E1626] shrink-0">
            <button
              type="button"
              @click="isModalOpen = false"
              class="h-8.5 px-3.5 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#162032] hover:bg-gray-50 dark:hover:bg-[#1E2B3E] text-gray-700 dark:text-slate-200 text-xs font-medium cursor-pointer"
            >
              Batal
            </button>
            <button
              type="submit"
              :disabled="isSaving"
              class="h-8.5 px-4 rounded-lg bg-blue-600 hover:bg-blue-700 dark:bg-blue-600 dark:hover:bg-blue-500 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
            >
              {{ isSaving ? 'Menyimpan...' : 'Simpan AR' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Modal Hapus -->
    <div v-if="contactToDelete" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/60 backdrop-blur-xs">
      <div class="bg-white dark:bg-[#131D2F] rounded-xl max-w-sm w-full p-5 shadow-lg border border-gray-200 dark:border-[#243046] space-y-3">
        <h3 class="text-sm font-bold text-gray-950 dark:text-slate-100">Hapus AR</h3>
        <p class="text-xs text-gray-600 dark:text-slate-300">
          Hapus AR <strong class="text-gray-900 dark:text-slate-100">{{ contactToDelete.name }}</strong> untuk
          <strong class="text-gray-900 dark:text-slate-100">{{ areaLabel(contactToDelete.area) }}</strong>
          <template v-if="isMsi && contactToDelete.regions?.length"> ({{ contactToDelete.regions.join(', ') }})</template>?
          {{ isMsi
            ? 'WhatsApp klaim region tersebut akan kembali ke AR umum area atau nomor AR default.'
            : 'WhatsApp klaim area ini akan kembali ke nomor AR default.' }}
        </p>
        <div class="flex items-center justify-end gap-2 pt-2">
          <button
            v-if="canDelete"
            type="button"
            @click="contactToDelete = null"
            class="h-8 px-3 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#162032] hover:bg-gray-50 dark:hover:bg-[#1E2B3E] text-xs font-medium text-gray-700 dark:text-slate-200 cursor-pointer"
          >
            Batal
          </button>
          <button
            v-if="canDelete"
            type="button"
            @click="executeDelete"
            :disabled="isDeleting"
            class="h-8 px-3 rounded-lg bg-red-600 hover:bg-red-700 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
          >
            {{ isDeleting ? 'Menghapus...' : 'Hapus' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import axios from 'axios';
import { notify } from '@/composables/useNotify';
import { AREAS } from '@/composables/useArea';
import { companySlug } from '@/composables/useCompany';
import { useAuth } from '@/composables/useAuth';
import { useAutoRefresh } from '@/composables/useAutoRefresh';
import { downloadExport } from '@/lib/download';
import {
  ChevronRight as ChevronRightIcon,
  Search as SearchIcon,
  X as XIcon,
  Pencil as PencilIcon,
  Trash2 as Trash2Icon,
} from 'lucide-vue-next';

const isMsi = companySlug === 'msi';
const { canEdit, canCreate, canDelete } = useAuth();

const contacts = ref([]);
const regionOptionsByArea = ref({});
const isLoading = ref(false);
const searchQuery = ref('');

const isModalOpen = ref(false);
const isSaving = ref(false);
const errorMessage = ref('');
const contactToDelete = ref(null);
const isDeleting = ref(false);
const regionSearch = ref('');

const formData = reactive({
  id: null,
  area: '',
  region_scope: 'specific',
  regions: [],
  name: '',
  whatsapp: '',
  is_active: true,
});

const areaLabel = (value) => AREAS.find((area) => area.value === value)?.label || value;

const normalizeRegionName = (value) => String(value || '').trim().replace(/\s+/g, ' ').toUpperCase();

// Nomor WA ditulis seperti di Master User: 081224290502 → +6281224290502
const formatPhone = (phone) => {
  let digits = String(phone || '').replace(/\D/g, '');
  if (!digits) return '-';
  if (digits.startsWith('0')) digits = `62${digits.slice(1)}`;
  return `+${digits}`;
};

const tableColspan = computed(() => {
  const base = isMsi ? 6 : 5;
  return (canEdit.value || canDelete.value) ? base + 1 : base;
});

const allRegionsBadgeLabel = (contact) => {
  const hasSpecificSibling = contacts.value.some(
    (other) => other.id !== contact.id && other.area === contact.area && Array.isArray(other.regions) && other.regions.length > 0
  );
  return hasSpecificSibling ? 'Semua Region Lainnya' : 'Semua Region';
};

const filteredContacts = computed(() => {
  const q = searchQuery.value.trim().toLowerCase();
  if (!q) return contacts.value;
  return contacts.value.filter((c) => {
    const fields = [areaLabel(c.area), c.name, c.whatsapp];
    if (isMsi) {
      fields.push(Array.isArray(c.regions) && c.regions.length > 0 ? c.regions.join(' ') : 'semua region');
    }
    return fields.some((v) => (v || '').toLowerCase().includes(q));
  });
});

const areasWithoutAr = computed(() => {
  const covered = new Set(contacts.value.filter((c) => c.is_active).map((c) => c.area));
  return AREAS.filter((area) => !covered.has(area.value)).map((area) => area.label);
});

// CV TOP: satu AR per area
const modalAreaOptions = computed(() => {
  const taken = new Set(contacts.value.filter((c) => c.id !== formData.id).map((c) => c.area));
  return AREAS.map((area) => ({ ...area, taken: taken.has(area.value) }));
});
const freeAreas = computed(() => AREAS.filter((area) => !contacts.value.some((c) => c.area === area.value)));
const canShowCreateButton = computed(() => canCreate.value && (isMsi || freeAreas.value.length > 0));

// MSI: pembagian region antar beberapa staff AR di area Nasional
const catchAllOwnerInSelectedArea = computed(() => {
  if (!isMsi || !formData.area) return null;
  return contacts.value.find(
    (c) => c.id !== formData.id && c.area === formData.area && (!Array.isArray(c.regions) || c.regions.length === 0)
  ) || null;
});

const regionOwnerMapInArea = computed(() => {
  const map = new Map();
  if (!isMsi || !formData.area) return map;
  for (const contact of contacts.value) {
    if (contact.id === formData.id || contact.area !== formData.area) continue;
    for (const reg of contact.regions || []) {
      const key = normalizeRegionName(reg);
      if (key && !map.has(key)) {
        map.set(key, contact.name);
      }
    }
  }
  return map;
});

const allRegionsInSelectedArea = computed(() => {
  const set = new Set();
  for (const reg of regionOptionsByArea.value[formData.area] || []) {
    const norm = normalizeRegionName(reg);
    if (norm) set.add(norm);
  }
  for (const reg of formData.regions || []) {
    const norm = normalizeRegionName(reg);
    if (norm) set.add(norm);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b, 'id'));
});

const filteredRegionEntries = computed(() => {
  const q = regionSearch.value.trim().toLowerCase();
  return allRegionsInSelectedArea.value
    .filter((name) => !q || name.toLowerCase().includes(q))
    .map((name) => ({
      name,
      owner: regionOwnerMapInArea.value.get(name) || null,
    }));
});

const selectableRegionsInArea = computed(() => {
  return allRegionsInSelectedArea.value.filter((name) => !regionOwnerMapInArea.value.has(name));
});

const canAddCustomRegion = computed(() => {
  const candidate = normalizeRegionName(regionSearch.value);
  if (!candidate || candidate === '-') return false;
  if (allRegionsInSelectedArea.value.includes(candidate)) return false;
  return !regionOwnerMapInArea.value.has(candidate);
});

const isRegionSelected = (name) => formData.regions.includes(name);

const toggleRegion = (name) => {
  const norm = normalizeRegionName(name);
  if (!norm || regionOwnerMapInArea.value.has(norm)) return;
  if (formData.regions.includes(norm)) {
    formData.regions = formData.regions.filter((r) => r !== norm);
  } else {
    formData.regions = [...formData.regions, norm].sort((a, b) => a.localeCompare(b, 'id'));
  }
};

const selectAllAvailableRegions = () => {
  formData.regions = [...selectableRegionsInArea.value];
};

const addCustomRegionFromSearch = () => {
  const candidate = normalizeRegionName(regionSearch.value);
  if (!candidate || candidate === '-') return;
  if (regionOwnerMapInArea.value.has(candidate)) {
    errorMessage.value = `Region ${candidate} sudah ditangani oleh AR ${regionOwnerMapInArea.value.get(candidate)}.`;
    return;
  }
  if (!formData.regions.includes(candidate)) {
    formData.regions = [...formData.regions, candidate].sort((a, b) => a.localeCompare(b, 'id'));
  }
  regionSearch.value = '';
  errorMessage.value = '';
};

const setRegionScope = (scope) => {
  if (scope === 'all' && catchAllOwnerInSelectedArea.value) return;
  formData.region_scope = scope;
  errorMessage.value = '';
};

const onAreaChange = () => {
  formData.regions = [];
  regionSearch.value = '';
  if (formData.region_scope === 'all' && catchAllOwnerInSelectedArea.value) {
    formData.region_scope = 'specific';
  }
};

const fetchData = async () => {
  isLoading.value = true;
  try {
    const res = await axios.get('/api/ar-contacts');
    contacts.value = res.data?.data || [];
    if (isMsi) {
      regionOptionsByArea.value = res.data?.region_options || {};
    }
  } catch (err) {
    console.error('Failed to fetch AR contacts:', err);
  } finally {
    isLoading.value = false;
  }
};

// Muat ulang otomatis daftar AR
useAutoRefresh(async () => {
  const res = await axios.get('/api/ar-contacts');
  contacts.value = res.data?.data || [];
  if (isMsi) {
    regionOptionsByArea.value = res.data?.region_options || {};
  }
}, {
  isPaused: () => isLoading.value || isModalOpen.value || contactToDelete.value !== null || isSaving.value || isDeleting.value,
});

const openCreateModal = () => {
  if (!canCreate.value) return;
  const defaultArea = isMsi ? (AREAS[0]?.value || '') : (freeAreas.value[0]?.value || '');
  formData.id = null;
  formData.area = defaultArea;
  formData.regions = [];
  formData.region_scope = isMsi ? 'specific' : 'all';
  formData.name = '';
  formData.whatsapp = '';
  formData.is_active = true;
  regionSearch.value = '';
  errorMessage.value = '';
  isModalOpen.value = true;
};

const openEditModal = (c) => {
  if (!canEdit.value) return;
  formData.id = c.id;
  formData.area = c.area;
  formData.regions = isMsi && Array.isArray(c.regions) ? [...c.regions] : [];
  formData.region_scope = isMsi && formData.regions.length > 0 ? 'specific' : 'all';
  formData.name = c.name;
  formData.whatsapp = c.whatsapp;
  formData.is_active = c.is_active !== false;
  regionSearch.value = '';
  errorMessage.value = '';
  isModalOpen.value = true;
};

const submitForm = async () => {
  if (!(formData.id ? canEdit.value : canCreate.value)) return;
  if (isMsi && formData.region_scope === 'specific' && formData.regions.length === 0) {
    errorMessage.value = 'Pilih minimal satu region atau ubah cakupan ke Semua Region.';
    return;
  }
  isSaving.value = true;
  errorMessage.value = '';
  try {
    const payload = {
      area: formData.area,
      name: formData.name,
      whatsapp: formData.whatsapp,
      is_active: formData.is_active,
    };
    if (isMsi) {
      payload.regions = formData.region_scope === 'all' ? [] : formData.regions;
    }
    if (formData.id) {
      await axios.put(`/api/ar-contacts/${formData.id}`, payload);
    } else {
      await axios.post('/api/ar-contacts', payload);
    }
    isModalOpen.value = false;
    fetchData();
  } catch (err) {
    const firstValidationError = Object.values(err.response?.data?.errors || {})?.[0]?.[0];
    errorMessage.value = firstValidationError || err.response?.data?.message || 'Gagal menyimpan AR.';
  } finally {
    isSaving.value = false;
  }
};

const toggleStatus = async (c) => {
  if (!canEdit.value) return;
  try {
    const res = await axios.patch(`/api/ar-contacts/${c.id}/toggle-status`);
    c.is_active = res.data?.data?.is_active ?? !c.is_active;
  } catch (err) {
    notify.error('Gagal mengubah status AR.');
  }
};

const executeDelete = async () => {
  if (!canDelete.value) return;
  isDeleting.value = true;
  try {
    await axios.delete(`/api/ar-contacts/${contactToDelete.value.id}`);
    contactToDelete.value = null;
    fetchData();
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal menghapus AR.');
  } finally {
    isDeleting.value = false;
  }
};

onMounted(fetchData);
</script>

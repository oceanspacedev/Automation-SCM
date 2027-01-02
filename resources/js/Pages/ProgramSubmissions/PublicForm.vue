<template>
  <div class="min-h-screen bg-[#f0f4f9] py-6 sm:py-10 px-3 sm:px-6 font-sans text-gray-900 selection:bg-blue-100 selection:text-blue-900">
    <div class="max-w-2xl mx-auto space-y-4">
      <p class="text-sm font-medium text-gray-600">{{ displayCompanyName }}</p>
      
      <!-- ================= SUCCESS SCREEN (GOOGLE FORM STYLE) ================= -->
      <div v-if="isSubmitted" class="space-y-4 animate-in fade-in duration-200">
        <!-- Header Card -->
        <div class="bg-white rounded-xl shadow-xs border border-gray-200 overflow-hidden">
          <div class="h-2.5 bg-[#1a73e8]"></div>
          <div class="p-6 sm:p-8 space-y-4">
            <h1 class="text-2xl sm:text-3xl font-normal text-gray-950 tracking-tight">
              PROGRAM {{ brandLabel }}{{ headerAreaShort ? ` ${headerAreaShort}` : '' }}
            </h1>
            <p class="text-sm text-gray-800 font-normal">
              <template v-if="isMsiCompany && submittedSpreadSummary && submittedSpreadSummary.spreadCount > 1">
                Tanggapan Anda telah direkam untuk <strong>{{ submittedSpreadSummary.spreadCount }} program</strong> dalam satu unggahan ({{ submittedSpreadSummary.matchedCount }} langsung cocok ke Data Program).
              </template>
              <template v-else>
                Tanggapan Anda telah direkam.
              </template>
            </p>
            <p v-if="isMsiCompany && submittedSpreadSummary?.settlementMethod" class="text-xs text-gray-600">
              Metode pencairan: <strong>{{ submittedSpreadSummary.settlementMethod === 'transfer' ? 'Transfer' : 'Potong' }}</strong>
            </p>
            <ul
              v-if="isMsiCompany && submittedSpreadSummary && submittedSpreadSummary.submissions.length > 1"
              class="text-xs text-gray-700 bg-gray-50 border border-gray-200 rounded-lg divide-y divide-gray-200"
            >
              <li
                v-for="(item, idx) in submittedSpreadSummary.submissions"
                :key="item.id || idx"
                class="px-3 py-2 flex items-center justify-between gap-3"
              >
                <span class="font-medium text-gray-900">{{ item.program_name }}</span>
                <span class="text-gray-500 whitespace-nowrap">DPP Rp {{ formatNumber(item.dpp) }}</span>
              </li>
            </ul>
            <div class="pt-2">
              <a
                href="#"
                @click.prevent="resetFormToSubmitAnother"
                class="text-xs text-blue-600 hover:text-blue-800 underline cursor-pointer"
              >
                Kirim tanggapan lain
              </a>
            </div>
          </div>
        </div>
      </div>

      <!-- ================= FORM VIEW (GOOGLE FORM LAYOUT) ================= -->
      <form v-else @submit.prevent="handleSubmit" novalidate class="space-y-4">
        
        <!-- HEADER CARD -->
        <!-- HEADER CARD (GOOGLE FORM STYLE) -->
        <div class="bg-white rounded-xl shadow-xs border border-gray-200 overflow-hidden">
          <!-- Top Orange Bar -->
          <div class="h-2.5 bg-[#1a73e8]"></div>
          
          <div class="p-6 sm:p-8">
            <h1 class="text-2xl sm:text-3xl font-normal text-gray-950 tracking-tight">
              PROGRAM {{ brandLabel }}{{ headerAreaShort ? ` ${headerAreaShort}` : '' }}
            </h1>
          </div>
        </div>

        <!-- CARD 0 (KHUSUS MOTOPAD): Pilihan Badan Usaha (PT MSI atau CV TOP) -->
        <div
          v-if="isUnifiedCompanyBrand"
          class="bg-white rounded-xl shadow-xs border p-6 space-y-3 transition"
          :class="validationErrors.company ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200'"
        >
          <label class="block text-sm sm:text-base font-medium text-gray-900">
            BADAN USAHA <span class="text-rose-500">*</span>
          </label>
          <p class="text-xs text-gray-500">
            Pilih badan usaha tujuan klaim. Daftar Master Dealer, Region, dan Nama Program di bawah akan otomatis menyesuaikan pilihan ini.
          </p>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-1">
            <label
              v-for="opt in UNIFIED_COMPANY_OPTIONS"
              :key="opt.slug"
              @click="selectUnifiedCompany(opt.slug)"
              :class="[
                'flex items-start gap-3 p-3.5 rounded-lg border cursor-pointer transition',
                selectedCompanySlug === opt.slug
                  ? 'border-[#1a73e8] bg-[#e8f0fe]/60 ring-1 ring-[#1a73e8]'
                  : 'border-gray-200 hover:border-gray-300 hover:bg-gray-50/70'
              ]"
            >
              <span
                class="mt-0.5 w-4 h-4 rounded-full border-2 flex items-center justify-center shrink-0 transition"
                :class="selectedCompanySlug === opt.slug ? 'border-[#1a73e8]' : 'border-gray-400'"
              >
                <span v-if="selectedCompanySlug === opt.slug" class="w-2 h-2 rounded-full bg-[#1a73e8]"></span>
              </span>
              <span class="min-w-0">
                <span class="block text-xs sm:text-sm font-medium text-gray-900">{{ opt.shortLabel }}</span>
                <span class="block text-[11px] text-gray-500 mt-0.5">{{ opt.fullName }}</span>
              </span>
            </label>
          </div>

          <div v-if="validationErrors.company" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.company }}</span>
          </div>
        </div>

        <!-- CARD 1: ID toko (diisi pertama: toko yang dipilih mengisi nama dealer, region, WA & agreement) -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-3 transition relative"
          :class="[validationErrors.id_real ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200', isDealerDropdownOpen && 'z-40']"
        >
          <label class="block text-sm sm:text-base font-medium text-gray-900">
            {{ isMsiCompany ? 'KODE CUST' : 'ID REALME' }} <span class="text-rose-500">*</span>
          </label>

          <p class="text-xs text-gray-500">
            {{ isMsiCompany
              ? 'Pilih toko dari Master Dealer, cari pakai Kode Cust atau nama toko. Nama dealer dan region terisi otomatis.'
              : 'Pilih toko dari Master Dealer, cari pakai kode BT, ID dealer, atau nama toko. Nama dealer dan region terisi otomatis.' }}
          </p>

          <!-- Toko hanya bisa dipilih dari Master Dealer (tidak bisa diketik manual) -->
          <div class="pt-1 relative w-full" ref="dealerDropdownRef">
            <button
              type="button"
              @click="toggleDealerDropdown"
              :class="[pickerTriggerClass, validationErrors.id_real ? 'border-rose-500' : isDealerDropdownOpen ? 'border-[#1a73e8] ring-1 ring-[#1a73e8]' : 'border-gray-300 hover:border-gray-400']"
            >
              <span v-if="form.id_real" class="flex items-center gap-2 min-w-0 flex-1">
                <span class="text-gray-900 font-medium truncate">{{ form.dealer_name || form.id_real }}</span>
                <span
                  v-if="form.kode_bt || (form.dealer_name && form.dealer_name.toLowerCase() !== form.id_real.toLowerCase())"
                  class="px-1.5 py-0.5 rounded bg-gray-100 text-[11px] font-medium text-gray-600 tabular-nums shrink-0"
                >{{ form.kode_bt || form.id_real }}</span>
              </span>
              <span v-else class="text-gray-400 flex-1">
                {{ isUnifiedCompanyBrand && !selectedCompanySlug ? 'Pilih Badan Usaha terlebih dahulu' : 'Pilih toko' }}
              </span>

              <span class="flex items-center gap-1 shrink-0">
                <span
                  v-if="form.id_real"
                  role="button"
                  tabindex="0"
                  title="Hapus pilihan"
                  @click.stop="clearSelectedDealer"
                  @keydown.enter.stop.prevent="clearSelectedDealer"
                  class="p-1 rounded text-gray-400 hover:text-gray-700 hover:bg-gray-100"
                >
                  <XIcon class="w-3.5 h-3.5" />
                </span>
                <ChevronDownIcon
                  class="w-4 h-4 text-gray-400 transition-transform duration-200"
                  :class="isDealerDropdownOpen && 'rotate-180'"
                />
              </span>
            </button>

            <!-- Dropdown Menu -->
            <div v-if="isDealerDropdownOpen" :class="pickerPanelClass">
              <!-- Search -->
              <div class="relative border-b border-gray-100">
                <SearchIcon class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  ref="dealerSearchInputRef"
                  type="text"
                  v-model="dealerSearchQuery"
                  @input="handleDealerSearchQueryInput"
                  :placeholder="isMsiCompany ? 'Cari Kode Cust atau nama toko' : 'Cari kode BT, ID dealer, atau nama toko'"
                  :class="pickerSearchClass"
                />
                <button
                  v-if="dealerSearchQuery"
                  type="button"
                  @click="clearDealerSearch"
                  class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 cursor-pointer"
                >
                  <XIcon class="w-3.5 h-3.5" />
                </button>
              </div>

              <!-- Region filter -->
              <div class="flex items-center justify-between gap-2 px-3.5 py-2 bg-gray-50/80 border-b border-gray-100 text-[11px] sm:text-xs font-medium text-gray-500">
                <span class="truncate">
                  {{ filterDealersByRegion && form.region ? form.region : 'Semua wilayah' }}
                  · {{ dealerTotal.toLocaleString('id-ID') }} toko
                </span>
                <button
                  v-if="form.region"
                  type="button"
                  @click="toggleRegionFilter"
                  class="shrink-0 text-[#1a73e8] hover:underline cursor-pointer"
                >
                  {{ filterDealersByRegion ? 'Semua wilayah' : `Hanya ${form.region}` }}
                </button>
              </div>

              <!-- List of Dealers (toko berikutnya dimuat saat digulir ke bawah) -->
              <div :class="pickerListClass" @scroll.passive="handleDealerListScroll">
                <button
                  v-for="item in dealerSuggestions"
                  :key="item.id"
                  type="button"
                  @click="selectDealerSuggestion(item)"
                  :class="[pickerOptionClass, form.id_real === dealerOptionId(item) && 'bg-[#e8f0fe]']"
                >
                  <span class="min-w-0 flex-1 space-y-1">
                    <span class="block text-gray-900 font-medium truncate leading-snug">
                      {{ (item.dealer_name && item.dealer_name !== '.' && item.dealer_name !== '-') ? item.dealer_name : dealerOptionId(item) }}
                    </span>
                    <span class="flex flex-wrap items-center gap-1.5 text-[11px] text-gray-500">
                      <span v-if="item.kode_bt" class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-700 font-medium tabular-nums">
                        {{ item.kode_bt }}
                      </span>
                      <span v-if="!isMsiCompany && item.id_realme && item.id_realme !== item.kode_bt" class="tabular-nums">
                        {{ item.id_realme }}
                      </span>
                      <span v-if="!(filterDealersByRegion && form.region) && item.region" class="truncate">
                        <template v-if="!isMsiCompany && item.id_realme && item.id_realme !== item.kode_bt">· </template>{{ item.region }}
                      </span>
                    </span>
                  </span>
                  <CheckIcon v-if="form.id_real === dealerOptionId(item)" class="w-4 h-4 text-[#1a73e8] shrink-0" />
                </button>

                <p v-if="isLoadingDealers" class="px-3.5 py-3 text-center text-xs text-gray-400">Memuat toko...</p>
                <p v-else-if="dealerSuggestions.length === 0" class="px-3.5 py-6 text-center text-xs sm:text-sm text-gray-500">
                  Toko tidak ditemukan.
                </p>
              </div>

              <p class="px-3.5 py-2.5 bg-gray-50/80 border-t border-gray-200/80 text-[11px] sm:text-xs text-gray-500">
                Toko tidak ada di daftar? Minta admin menambahkannya ke Master Dealer.
              </p>
            </div>
          </div>

          <div v-if="validationErrors.id_real" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.id_real }}</span>
          </div>
        </div>

        <!-- CARD 2: NAMA DEALER -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-3 transition"
          :class="validationErrors.dealer_name ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200'"
        >
          <div class="flex items-center justify-between gap-2 flex-wrap">
            <label class="block text-sm sm:text-base font-medium text-gray-900">
              NAMA DEALER <span class="text-rose-500">*</span>
            </label>
            <span
              v-if="isAutoFilledFromMaster"
              class="text-xs text-gray-500 flex items-center gap-1 font-normal"
            >
              <CheckIcon class="w-3.5 h-3.5 text-gray-400" /> Terisi otomatis dari Master Dealer
            </span>
            <span
              v-else-if="isAutoFilledDealer"
              class="text-xs text-gray-500 flex items-center gap-1 font-normal"
            >
              <CheckIcon class="w-3.5 h-3.5 text-gray-400" /> Terisi otomatis
            </span>
          </div>

          <div class="pt-1">
            <input
              type="text"
              v-model="form.dealer_name"
              @input="isAutoFilledDealer = false; isAutoFilledFromMaster = false"
              @blur="validateField('dealer_name')"
              placeholder="Jawaban Anda"
              class="w-full text-xs sm:text-sm border-b pb-1.5 focus:outline-none transition bg-transparent placeholder:text-gray-400 text-gray-900 font-normal"
              :class="validationErrors.dealer_name ? 'border-rose-500' : 'border-gray-300 focus:border-[#1a73e8]'"
            />
          </div>

          <div v-if="validationErrors.dealer_name" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.dealer_name }}</span>
          </div>
        </div>

        <!-- CARD 3: REGION (terisi otomatis dari toko) -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-4 transition"
          :class="validationErrors.region ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200'"
        >
          <div class="space-y-1">
            <div class="flex items-center justify-between gap-2 flex-wrap">
              <label class="block text-sm sm:text-base font-medium text-gray-900">
                REGION <span class="text-rose-500">*</span>
              </label>
              <span
                v-if="isAutoFilledRegion"
                class="text-xs text-gray-500 flex items-center gap-1 font-normal"
              >
                <CheckIcon class="w-3.5 h-3.5 text-gray-400" /> Terisi otomatis dari Master Dealer
              </span>
            </div>
            <p class="text-xs text-gray-500">Pilih wilayah cabang operasional toko.</p>
          </div>

          <!-- Dua kolom di layar lebar (urut dari atas ke bawah), satu kolom di HP -->
          <div class="sm:columns-2 sm:gap-x-4 pt-1">
            <label
              v-for="reg in regionOptions"
              :key="reg"
              class="flex items-start gap-3 p-2 mb-1 rounded-lg hover:bg-gray-50 cursor-pointer transition group break-inside-avoid"
            >
              <input
                type="radio"
                name="region_radio"
                :value="reg"
                v-model="form.region"
                class="w-4 h-4 mt-0.5 shrink-0 accent-[#1a73e8] border-gray-300 cursor-pointer"
                @change="validationErrors.region = ''; isAutoFilledRegion = false"
              />
              <span
                class="text-xs sm:text-sm text-gray-800 leading-snug transition"
                :class="form.region === reg ? 'font-semibold text-gray-950' : 'font-normal'"
              >
                {{ reg }}
              </span>
            </label>
          </div>

          <div v-if="validationErrors.region" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.region }}</span>
          </div>
        </div>

        <!-- CARD 4: NAMA PROGRAM -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-4 transition"
          :class="validationErrors.program_name ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200'"
        >
          <div class="space-y-1">
            <div class="flex items-center justify-between gap-2 flex-wrap">
              <label class="block text-sm sm:text-base font-medium text-gray-900">
                NAMA PROGRAM <span class="text-rose-500">*</span>
              </label>
              <span
                v-if="isMsiCompany && !form.auto_detect_programs && form.program_names.length"
                class="text-xs font-medium text-[#1a73e8] bg-blue-50 px-2.5 py-0.5 rounded-full"
              >
                {{ form.program_names.length }} program dipilih
              </span>
            </div>
            <p class="text-xs text-gray-500">
              <template v-if="isMsiCompany">
                Pilih satu atau beberapa program {{ brand.name }} dalam 1 invoice, atau aktifkan deteksi otomatis dari dokumen Invoice/CN.
              </template>
              <template v-else>
                Pilih salah satu program {{ brand.name }} yang diajukan.
              </template>
            </p>
          </div>

          <!-- KHUSUS MSI: Hybrid Deteksi Otomatis AI + Multi-Select Checkbox -->
          <div v-if="isMsiCompany" class="space-y-3 pt-1">
            <label
              class="flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition"
              :class="form.auto_detect_programs ? 'bg-blue-50/70 border-[#1a73e8]' : 'bg-gray-50/70 border-gray-200 hover:bg-gray-50'"
            >
              <input
                type="checkbox"
                v-model="form.auto_detect_programs"
                @change="handleAutoDetectProgramsToggle"
                class="w-4 h-4 mt-0.5 shrink-0 accent-[#1a73e8] rounded border-gray-300 cursor-pointer"
              />
              <div class="space-y-0.5">
                <span class="block text-xs sm:text-sm font-medium text-gray-900">
                  Deteksi otomatis semua program dari dokumen Invoice / Credit Note
                </span>
                <span class="block text-[11px] text-gray-500">
                  Cocok jika 1 Invoice berisi banyak program sekaligus; AI akan membaca tiap baris program dan menyebarkannya ke Data Program.
                </span>
              </div>
            </label>

            <div v-if="defaultProgramsList.length > 0" class="sm:columns-2 sm:gap-x-4" :class="form.auto_detect_programs ? 'opacity-50' : ''">
              <label
                v-for="prog in defaultProgramsList"
                :key="prog"
                class="flex items-start gap-3 p-2 mb-1 rounded-lg hover:bg-gray-50 cursor-pointer transition group break-inside-avoid"
              >
                <input
                  type="checkbox"
                  :value="prog"
                  :checked="form.program_names.includes(prog)"
                  @change="toggleMsiProgram(prog)"
                  class="w-4 h-4 mt-0.5 shrink-0 accent-[#1a73e8] rounded border-gray-300 cursor-pointer"
                />
                <span
                  class="text-xs sm:text-sm text-gray-800 leading-snug transition"
                  :class="form.program_names.includes(prog) ? 'font-semibold text-gray-950' : 'font-normal'"
                >
                  {{ prog }}
                </span>
              </label>
            </div>
            <p
              v-else-if="!isUnifiedCompanyBrand || selectedCompanySlug"
              class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2"
            >
              Belum ada Master Program aktif untuk brand <strong>{{ brand.name }}</strong>. Tambahkan terlebih dahulu di menu Master Program (tab {{ brand.name }}), atau aktifkan deteksi otomatis di atas.
            </p>
          </div>

          <!-- CV TOP SELULAR (Legacy): Tetap radio pilihan tunggal seperti semula -->
          <div v-else class="space-y-2.5 pt-1">
            <!-- Dua kolom di layar lebar (urut dari atas ke bawah), satu kolom di HP -->
            <div class="sm:columns-2 sm:gap-x-4">
            <label
              v-for="prog in defaultProgramsList"
              :key="prog"
              class="flex items-start gap-3 p-2 mb-1 rounded-lg hover:bg-gray-50 cursor-pointer transition group break-inside-avoid"
            >
              <input
                type="radio"
                name="program_name_radio"
                :value="prog"
                v-model="form.program_name"
                class="w-4 h-4 mt-0.5 shrink-0 accent-[#1a73e8] border-gray-300 cursor-pointer"
                @change="handleProgramChange(prog)"
              />
              <span
                class="text-xs sm:text-sm text-gray-800 leading-snug transition"
                :class="form.program_name === prog ? 'font-semibold text-gray-950' : 'font-normal'"
              >
                {{ prog }}
              </span>
            </label>
            </div>
          </div>

          <div v-if="validationErrors.program_name" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.program_name }}</span>
          </div>
        </div>

        <!-- CARD 5: NAMA SALES (DM) -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-3 transition relative"
          :class="[validationErrors.sales_name ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200', isSalesDropdownOpen && 'z-40']"
        >
          <div class="flex items-center justify-between gap-2 flex-wrap">
            <label class="block text-sm sm:text-base font-medium text-gray-900">
              NAMA SALES (DM) <span class="text-rose-500">*</span>
            </label>
            <span v-if="isAutoFilledSales" class="text-xs text-gray-500 flex items-center gap-1 font-normal">
              <CheckIcon class="w-3.5 h-3.5 text-gray-400" /> Terisi otomatis dari Master Dealer
            </span>
          </div>

          <!-- Pemilih sales: gaya sama dengan pemilih toko -->
          <div class="pt-1 relative w-full" ref="salesDropdownRef">
            <button
              type="button"
              @click="isSalesDropdownOpen = !isSalesDropdownOpen"
              :class="[pickerTriggerClass, validationErrors.sales_name ? 'border-rose-500' : isSalesDropdownOpen ? 'border-[#1a73e8] ring-1 ring-[#1a73e8]' : 'border-gray-300 hover:border-gray-400']"
            >
              <span class="truncate flex-1" :class="form.sales_name ? 'text-gray-900' : 'text-gray-400'">
                {{ form.sales_name || 'Pilih sales' }}
              </span>
              <ChevronDownIcon class="w-4 h-4 text-gray-400 shrink-0 transition-transform duration-200" :class="isSalesDropdownOpen && 'rotate-180'" />
            </button>

            <div v-if="isSalesDropdownOpen" :class="pickerPanelClass">
              <div class="relative border-b border-gray-100">
                <SearchIcon class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  type="text"
                  v-model="salesSearchQuery"
                  placeholder="Cari nama sales"
                  :class="pickerSearchClass"
                />
              </div>

              <div :class="pickerListClass">
                <button
                  v-for="sales in filteredSalesList"
                  :key="sales"
                  type="button"
                  @click="selectSales(sales)"
                  :class="[pickerOptionClass, form.sales_name === sales && 'bg-[#e8f0fe]']"
                >
                  <span class="min-w-0 flex-1 truncate text-gray-900">{{ sales }}</span>
                  <CheckIcon v-if="form.sales_name === sales" class="w-4 h-4 text-[#1a73e8] shrink-0" />
                </button>

                <p v-if="filteredSalesList.length === 0" class="px-3.5 py-6 text-center text-xs sm:text-sm text-gray-500">
                  Sales tidak ditemukan. Ketik nama di bawah.
                </p>
              </div>

              <!-- Sales baru (belum ada di daftar) -->
              <div class="px-3.5 py-2.5 border-t border-gray-100 flex items-center gap-2">
                <input
                  type="text"
                  v-model="form.sales_custom"
                  placeholder="Atau ketik sales baru"
                  class="flex-1 min-w-0 h-8 px-2.5 text-xs sm:text-sm text-gray-900 placeholder:text-gray-400 border border-gray-300 rounded-md focus:outline-none focus:border-[#1a73e8]"
                />
                <button
                  type="button"
                  @click="applyCustomSales"
                  class="h-8 px-3 text-xs font-medium bg-gray-900 text-white rounded-md hover:bg-gray-800 transition cursor-pointer shrink-0"
                >
                  Gunakan
                </button>
              </div>
            </div>
          </div>

          <div v-if="validationErrors.sales_name" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.sales_name }}</span>
          </div>
        </div>

        <!-- CARD 6: NO. WHATSAPP (AKTIF) -->
        <div class="bg-white rounded-xl shadow-xs border border-gray-200 p-6 space-y-3">
          <div>
            <label class="block text-sm sm:text-base font-medium text-gray-900">
              NO. WHATSAPP SALES / TOKO (AKTIF)
            </label>
            <p class="text-xs text-gray-500 mt-0.5">
              Untuk pengiriman notifikasi otomatis konfirmasi status potong klaim dari sistem SCM.
            </p>
          </div>

          <div class="pt-1">
            <input
              type="tel"
              v-model="form.whatsapp"
              placeholder="Contoh: 081224290502"
              class="w-full text-xs sm:text-sm border-b pb-1.5 focus:outline-none border-gray-300 focus:border-[#1a73e8] transition bg-transparent placeholder:text-gray-400"
            />
          </div>
        </div>

        <!-- CARD 6B: EMAIL TOKO (wajib bila toko belum punya email di Master Dealer, lalu tersimpan ke sana) -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-3 transition"
          :class="validationErrors.email ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200'"
        >
          <div>
            <div class="flex items-center justify-between gap-2 flex-wrap">
              <label for="store-email" class="block text-sm sm:text-base font-medium text-gray-900">
                EMAIL TOKO <span v-if="emailRequired" class="text-rose-500">*</span>
              </label>
              <span v-if="usesMasterEmail" class="text-xs text-gray-500 flex items-center gap-1 font-normal">
                <CheckIcon class="w-3.5 h-3.5 text-gray-400" /> Terisi otomatis dari Master Dealer
              </span>
            </div>
            <p v-if="!usesMasterEmail" class="text-xs text-gray-500 mt-0.5">{{ emailHint }}</p>
          </div>

          <!-- Toko sudah punya email: dipakai otomatis (ditampilkan tersamar), bisa diganti untuk pengajuan ini -->
          <div v-if="usesMasterEmail" class="pt-1 flex items-center justify-between gap-3 border-b border-gray-300 pb-1.5">
            <span class="text-xs sm:text-sm text-gray-900 break-all">{{ dealerEmailMasked }}</span>
            <button type="button" @click="changeEmail" class="shrink-0 text-xs font-medium text-[#1a73e8] hover:underline cursor-pointer">Ganti</button>
          </div>

          <div v-else class="pt-1">
            <input
              id="store-email"
              type="email"
              inputmode="email"
              autocomplete="email"
              v-model="form.email"
              @input="validationErrors.email = ''"
              placeholder="Contoh: toko@gmail.com"
              class="w-full text-xs sm:text-sm border-b pb-1.5 focus:outline-none transition bg-transparent placeholder:text-gray-400"
              :class="validationErrors.email ? 'border-rose-400 focus:border-rose-500' : 'border-gray-300 focus:border-[#1a73e8]'"
            />
            <button
              v-if="dealerHasEmail === true"
              type="button"
              @click="useMasterEmail"
              class="mt-2 text-xs font-medium text-[#1a73e8] hover:underline cursor-pointer"
            >
              Pakai email dari Master Dealer
            </button>
          </div>

          <div v-if="validationErrors.email" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.email }}</span>
          </div>
        </div>

        <!-- CARD 6C: METODE PENCAIRAN KLAIM (KHUSUS MSI: langsung ke AR atau Tim SCM tanpa lewat Telemarketing) -->
        <div
          v-if="isMsiCompany"
          class="bg-white rounded-xl shadow-xs border p-6 space-y-4 transition relative"
          :class="[validationErrors.settlement_method ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200', isBankDropdownOpen && 'z-40']"
        >
          <div class="space-y-1">
            <label class="block text-sm sm:text-base font-medium text-gray-900">
              METODE PENCAIRAN KLAIM <span class="text-rose-500">*</span>
            </label>
            <p class="text-xs text-gray-500">
              Pilih metode pencairan klaim yang diinginkan.
            </p>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <label
              class="flex items-start gap-3 p-3.5 rounded-xl border cursor-pointer transition"
              :class="form.settlement_method === 'potong' ? 'border-[#1a73e8] bg-blue-50/40 ring-1 ring-[#1a73e8]' : 'border-gray-200 hover:border-gray-300'"
            >
              <input
                type="radio"
                name="settlement_method"
                value="potong"
                v-model="form.settlement_method"
                @change="onSettlementMethodChange"
                class="mt-0.5 text-[#1a73e8] focus:ring-[#1a73e8] cursor-pointer"
              />
              <div class="text-xs">
                <p class="font-medium text-gray-900">Potong</p>
                <p class="text-[11px] text-gray-500 mt-0.5">Dipotong langsung dari tagihan dealer</p>
              </div>
            </label>

            <label
              class="flex items-start gap-3 p-3.5 rounded-xl border cursor-pointer transition"
              :class="form.settlement_method === 'transfer' ? 'border-[#1a73e8] bg-blue-50/40 ring-1 ring-[#1a73e8]' : 'border-gray-200 hover:border-gray-300'"
            >
              <input
                type="radio"
                name="settlement_method"
                value="transfer"
                v-model="form.settlement_method"
                @change="onSettlementMethodChange"
                class="mt-0.5 text-[#1a73e8] focus:ring-[#1a73e8] cursor-pointer"
              />
              <div class="text-xs">
                <p class="font-medium text-gray-900">Transfer</p>
                <p class="text-[11px] text-gray-500 mt-0.5">Ditransfer ke rekening dealer</p>
              </div>
            </label>
          </div>

          <div v-if="validationErrors.settlement_method" class="flex items-center gap-1.5 text-xs text-rose-600">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.settlement_method }}</span>
          </div>

          <!-- Detail Rekening & KTP/NPWP saat memilih Transfer -->
          <div v-if="form.settlement_method === 'transfer'" class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-start">
              <div class="relative" ref="bankDropdownRef">
                <div class="flex items-center justify-between gap-2 mb-1.5">
                  <label for="settlement-bank" class="block text-xs font-medium text-gray-900">
                    Nama Bank <span class="text-rose-500">*</span>
                  </label>
                  <button
                    v-if="isCustomBank"
                    type="button"
                    @click="backToBankList"
                    class="text-[11px] font-medium text-[#1a73e8] hover:underline cursor-pointer shrink-0"
                  >
                    Pilih dari daftar
                  </button>
                </div>

                <!-- Dropdown Pilihan Bank -->
                <template v-if="!isCustomBank">
                  <button
                    id="settlement-bank"
                    type="button"
                    @click="toggleBankDropdown"
                    :class="[pickerTriggerClass, validationErrors.bank ? 'border-rose-500' : isBankDropdownOpen ? 'border-[#1a73e8] ring-1 ring-[#1a73e8]' : 'border-gray-300 hover:border-gray-400']"
                  >
                    <span class="truncate flex-1" :class="form.bank ? 'text-gray-900 font-medium' : 'text-gray-400'">
                      {{ form.bank || 'Pilih Nama Bank' }}
                    </span>
                    <ChevronDownIcon class="w-4 h-4 text-gray-400 shrink-0 transition-transform duration-200" :class="isBankDropdownOpen && 'rotate-180'" />
                  </button>

                  <div v-if="isBankDropdownOpen" :class="pickerPanelClass">
                    <div class="relative border-b border-gray-100">
                      <SearchIcon class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                      <input
                        ref="bankSearchInputRef"
                        type="text"
                        v-model="bankSearchQuery"
                        placeholder="Cari bank (mis. BCA, Mandiri, Sumsel)"
                        :class="pickerSearchClass"
                      />
                      <button
                        v-if="bankSearchQuery"
                        type="button"
                        @click="bankSearchQuery = ''"
                        class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 cursor-pointer"
                      >
                        <XIcon class="w-3.5 h-3.5" />
                      </button>
                    </div>

                    <div :class="pickerListClass">
                      <button
                        v-for="item in filteredBankOptions"
                        :key="item.name"
                        type="button"
                        @click="selectBank(item.name)"
                        :class="[pickerOptionClass, form.bank === item.name && 'bg-[#e8f0fe]']"
                      >
                        <span class="min-w-0 flex-1">
                          <span class="block text-gray-900 font-medium truncate">{{ item.name }}</span>
                          <span v-if="item.subtitle" class="block text-[11px] text-gray-500 truncate">{{ item.subtitle }}</span>
                        </span>
                        <CheckIcon v-if="form.bank === item.name" class="w-4 h-4 text-[#1a73e8] shrink-0" />
                      </button>

                      <div v-if="filteredBankOptions.length === 0" class="px-3.5 py-4 text-center space-y-2">
                        <p class="text-xs text-gray-500">Bank "{{ bankSearchQuery.trim() }}" tidak ada di daftar.</p>
                        <button
                          v-if="bankSearchQuery.trim()"
                          type="button"
                          @click="applyCustomBank(bankSearchQuery)"
                          class="inline-flex items-center px-3 py-1.5 rounded-md bg-gray-900 text-white text-xs font-medium hover:bg-gray-800 transition cursor-pointer"
                        >
                          Gunakan "{{ bankSearchQuery.trim().toUpperCase() }}"
                        </button>
                      </div>
                    </div>

                    <div class="border-t border-gray-100 p-1.5 bg-gray-50/70">
                      <button
                        type="button"
                        @click="enableCustomBank"
                        class="w-full px-3 py-2 rounded-md flex items-center justify-between text-left text-xs font-medium text-[#1a73e8] hover:bg-blue-50/80 transition cursor-pointer"
                      >
                        <span>Bank Lainnya (Tulis Manual)</span>
                      </button>
                    </div>
                  </div>
                </template>

                <!-- Input Manual Sejajar saat memilih Bank Lainnya -->
                <input
                  v-else
                  id="settlement-bank"
                  ref="customBankInputRef"
                  type="text"
                  v-model="bankCustomInput"
                  @input="onCustomBankInput"
                  placeholder="Contoh: Bank BPR Danamas"
                  class="w-full h-10 px-3.5 rounded-lg border bg-white text-xs sm:text-sm text-gray-900 placeholder:text-gray-400 placeholder:normal-case uppercase focus:outline-none transition"
                  :class="validationErrors.bank ? 'border-rose-500 focus:ring-1 focus:ring-rose-200' : 'border-gray-300 focus:border-[#1a73e8] focus:ring-1 focus:ring-[#1a73e8]'"
                />

                <p v-if="validationErrors.bank" class="text-[11px] text-rose-600 mt-1">{{ validationErrors.bank }}</p>
              </div>

              <div>
                <label for="settlement-norek" class="block text-xs font-medium text-gray-900 mb-1.5">
                  No. Rekening <span class="text-rose-500">*</span>
                </label>
                <input
                  id="settlement-norek"
                  type="text"
                  inputmode="numeric"
                  v-model="form.norek"
                  @input="validationErrors.norek = ''"
                  placeholder="Contoh: 0213245888"
                  class="w-full h-10 px-3.5 rounded-lg border bg-white text-xs sm:text-sm text-gray-900 placeholder:text-gray-400 tabular-nums focus:outline-none transition"
                  :class="validationErrors.norek ? 'border-rose-500 focus:ring-1 focus:ring-rose-200' : 'border-gray-300 focus:border-[#1a73e8] focus:ring-1 focus:ring-[#1a73e8]'"
                />
                <p v-if="validationErrors.norek" class="text-[11px] text-rose-600 mt-1">{{ validationErrors.norek }}</p>
              </div>
            </div>

            <div>
              <label for="settlement-namrek" class="block text-xs font-medium text-gray-900 mb-1.5">
                Nama Pemilik Rekening <span class="text-rose-500">*</span>
              </label>
              <input
                id="settlement-namrek"
                type="text"
                v-model="form.namrek"
                @input="validationErrors.namrek = ''"
                placeholder="Contoh: CV ATHENS CELULLAR"
                class="w-full h-10 px-3.5 rounded-lg border bg-white text-xs sm:text-sm text-gray-900 placeholder:text-gray-400 focus:outline-none transition"
                :class="validationErrors.namrek ? 'border-rose-500 focus:ring-1 focus:ring-rose-200' : 'border-gray-300 focus:border-[#1a73e8] focus:ring-1 focus:ring-[#1a73e8]'"
              />
              <p v-if="validationErrors.namrek" class="text-[11px] text-rose-600 mt-1">{{ validationErrors.namrek }}</p>
            </div>

            <div class="space-y-2">
              <div>
                <label class="block text-xs font-medium text-gray-900">
                  KTP / NPWP Pemilik Rekening
                  <span v-if="isKtpNpwpRequired" class="text-rose-500">*</span>
                  <span v-else class="text-[11px] font-normal text-gray-400">(Opsional untuk Dealer PKP)</span>
                </label>
                <p class="text-[11px] text-gray-500 mt-0.5">
                  {{ isKtpNpwpRequired
                    ? 'Upload PDF atau gambar (JPG, PNG, WEBP, maks 15 MB).'
                    : 'Opsional bagi Dealer PKP. Upload PDF atau gambar (JPG, PNG, WEBP, maks 15 MB) bila ingin melampirkan.' }}
                </p>
              </div>

              <input
                type="file"
                ref="ktpNpwpFileInputRef"
                @change="handleFileChange($event, 'ktp_npwp')"
                accept=".pdf,.jpg,.jpeg,.png,.webp"
                class="hidden"
              />

              <div
                v-if="filePreviews.ktp_npwp"
                class="flex items-center justify-between p-3 rounded-lg border border-gray-200 bg-white text-xs"
              >
                <div class="flex items-center gap-2.5 min-w-0 pr-2">
                  <FileTextIcon class="w-5 h-5 text-gray-500 shrink-0" />
                  <div class="min-w-0">
                    <p class="font-medium text-gray-900 truncate">{{ filePreviews.ktp_npwp.name }}</p>
                    <p class="text-[11px] text-gray-400">{{ formatFileSize(filePreviews.ktp_npwp.size) }}</p>
                  </div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                  <button
                    type="button"
                    @click="openFilePicker('ktp_npwp')"
                    class="text-xs text-gray-600 hover:text-gray-900 underline cursor-pointer"
                  >
                    Ganti
                  </button>
                  <button
                    type="button"
                    @click="removeFile('ktp_npwp')"
                    class="p-1 text-gray-400 hover:text-rose-600 rounded-md transition cursor-pointer"
                    title="Hapus file"
                  >
                    <XIcon class="w-4 h-4" />
                  </button>
                </div>
              </div>

              <button
                v-else
                type="button"
                @click="openFilePicker('ktp_npwp')"
                class="h-9 px-4 inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer"
              >
                <UploadCloudIcon class="w-4 h-4 text-gray-500" />
                <span>Upload KTP / NPWP</span>
              </button>

              <p v-if="validationErrors.ktp_npwp" class="text-[11px] text-rose-600">{{ validationErrors.ktp_npwp }}</p>
            </div>
          </div>
        </div>

        <!-- ================= DOKUMEN UPLOAD CARDS ================= -->

        <!-- CARD 7: DOKUMEN CREDIT NOTE/INVOICE * -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-4 transition"
          :class="validationErrors.credit_note ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200'"
        >
          <div class="space-y-2">
            <label class="block text-sm sm:text-base font-medium text-gray-900">
              DOKUMEN CREDIT NOTE/INVOICE <span class="text-rose-500">*</span>
            </label>
            <p class="text-xs text-gray-500">
              <template v-if="showMsiDealerNota">
                Upload Invoice / Credit Note dari MSI (1 file PDF/gambar, maks 15 MB). Dokumen ini yang akan dibaca oleh analisis AI.
              </template>
              <template v-else>
                Upload 1 file yang didukung: PDF, document, drawing, atau image. Maks 10 MB.
              </template>
            </p>
          </div>

          <!-- File Upload Trigger & Preview -->
          <div class="space-y-2">
            <input
              type="file"
              ref="cnFileInputRef"
              @change="handleFileChange($event, 'credit_note')"
              accept=".pdf,.jpg,.jpeg,.png,.webp"
              class="hidden"
            />

            <!-- Selected File Display Chip (Clean Google Form Style) -->
            <div
              v-if="filePreviews.credit_note"
              class="flex items-center justify-between p-3 rounded-lg border border-gray-200 bg-white text-xs"
            >
              <div class="flex items-center gap-2.5 min-w-0 pr-2">
                <FileTextIcon class="w-5 h-5 text-gray-500 shrink-0" />
                <div class="min-w-0">
                  <p class="font-medium text-gray-900 truncate">{{ filePreviews.credit_note.name }}</p>
                  <p class="text-[11px] text-gray-400">{{ formatFileSize(filePreviews.credit_note.size) }}</p>
                </div>
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <button
                  type="button"
                  @click="openFilePicker('cn')"
                  class="text-xs text-gray-600 hover:text-gray-900 underline cursor-pointer"
                >
                  Ganti
                </button>
                <button
                  type="button"
                  @click="removeFile('credit_note')"
                  class="p-1 text-gray-400 hover:text-rose-600 rounded-md transition cursor-pointer"
                  title="Hapus file"
                >
                  <XIcon class="w-4 h-4" />
                </button>
              </div>
            </div>

            <!-- Upload Button (Google Form Style) -->
            <button
              v-else
              type="button"
              @click="openFilePicker('cn')"
              class="h-9 px-4 inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer"
            >
              <UploadCloudIcon class="w-4 h-4 text-gray-500" />
              <span>Tambahkan file</span>
            </button>
          </div>

          <!-- Status pemeriksaan dokumen (detail ada di Hasil Pemeriksaan di atas tombol Kirim) -->
          <p v-if="docStatus('cn') === 'issue'" class="flex items-center gap-1.5 text-xs text-rose-600">
            <AlertCircleIcon class="w-3.5 h-3.5 shrink-0" />
            <span>Perlu diperbaiki ·</span>
            <a href="#hasil-pemeriksaan" @click.prevent="scrollToAnalysis" class="underline hover:text-rose-800">lihat hasil pemeriksaan</a>
          </p>
          <p v-else-if="docStatus('cn') === 'ok'" class="flex items-center gap-1.5 text-xs text-emerald-700">
            <CheckCircle2Icon class="w-3.5 h-3.5 shrink-0" />
            <span>Sesuai</span>
          </p>

          <div v-if="validationErrors.credit_note" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.credit_note }}</span>
          </div>

          <!-- Upload ke-2 KHUSUS MSI (PKP & Non-PKP): Dokumen Invoice Toko / Nota Dealer (digabung ke 1 PDF, AI tetap analisis CN MSI) -->
          <div
            v-if="showMsiDealerNota"
            class="mt-4 pt-4 border-t border-dashed border-gray-200 space-y-3"
          >
            <div class="space-y-1">
              <div class="flex items-center gap-2 flex-wrap">
                <label class="block text-xs sm:text-sm font-medium text-gray-900">
                  {{ dealerTaxStatus?.isPkp ? 'NOTA / INVOICE DARI DEALER (PKP)' : 'DOKUMEN INVOICE TOKO' }}
                </label>
                <span class="text-[11px] font-normal text-gray-500 bg-gray-100 px-2 py-0.5 rounded-full">
                  Opsional
                </span>
              </div>
              <p class="text-xs text-gray-500">
                {{ dealerTaxStatus?.isPkp
                  ? 'Upload PDF atau gambar nota dealer (bisa lebih dari 1 file).'
                  : 'Upload PDF atau gambar dokumen invoice dari toko (bisa lebih dari 1 file).' }}
              </p>
            </div>

            <input
              type="file"
              ref="dealerCnFileInputRef"
              multiple
              @change="handleDealerCnFilesChange"
              accept=".pdf,.jpg,.jpeg,.png,.webp"
              class="hidden"
            />

            <div v-if="files.dealer_credit_notes.length > 0" class="space-y-2">
              <div
                v-for="(notaFile, idx) in files.dealer_credit_notes"
                :key="`${notaFile.name}-${notaFile.size}-${idx}`"
                class="flex items-center justify-between p-3 rounded-lg border border-gray-200 bg-gray-50/50 text-xs"
              >
                <div class="flex items-center gap-2.5 min-w-0 pr-2">
                  <FileTextIcon class="w-4 h-4 text-gray-500 shrink-0" />
                  <div class="min-w-0">
                    <p class="font-medium text-gray-900 truncate">{{ notaFile.name }}</p>
                    <p class="text-[11px] text-gray-400">{{ formatFileSize(notaFile.size) }}</p>
                  </div>
                </div>
                <button
                  type="button"
                  @click="removeDealerCnFile(idx)"
                  class="p-1 text-gray-400 hover:text-rose-600 rounded-md transition cursor-pointer shrink-0"
                  title="Hapus file ini"
                >
                  <XIcon class="w-4 h-4" />
                </button>
              </div>
            </div>

            <button
              type="button"
              @click="openFilePicker('dealer_cn')"
              class="h-9 px-4 inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer"
            >
              <UploadCloudIcon class="w-4 h-4 text-gray-500" />
              <span>
                {{ dealerTaxStatus?.isPkp
                  ? (files.dealer_credit_notes.length > 0 ? 'Tambah file nota lain' : 'Tambahkan nota dealer')
                  : (files.dealer_credit_notes.length > 0 ? 'Tambah file invoice toko lain' : 'Tambahkan invoice toko') }}
              </span>
            </button>
          </div>
        </div>

        <!-- CARD 8: AGREEMENT * -->
        <div
          class="bg-white rounded-xl shadow-xs border p-6 space-y-4 transition"
          :class="validationErrors.agreement ? 'border-rose-300 ring-1 ring-rose-100' : 'border-gray-200'"
        >
          <div class="space-y-2">
            <label class="block text-sm sm:text-base font-medium text-gray-900">
              AGREEMENT
              <span v-if="!isMsiCompany && !usesMasterAgreement" class="text-rose-500">*</span>
              <span v-else-if="isMsiCompany" class="text-xs font-normal text-gray-400">(Opsional)</span>
            </label>
            <p class="text-xs text-gray-500">
              {{ isMsiCompany
                ? 'Opsional — upload 1 file PDF, drawing, atau image bila ada (Maks 10 GB).'
                : (usesMasterAgreement
                  ? 'Agreement toko ini sudah ada di data master, jadi tidak perlu diunggah. Unggah file hanya kalau agreement-nya mau diganti.'
                  : 'Upload 1 file yang didukung: PDF, drawing, atau image. Maks 10 GB.') }}
            </p>
          </div>

          <!-- Agreement dari data master (Master Dealer); link-nya tidak ditampilkan di form publik -->
          <p
            v-if="usesMasterAgreement && !filePreviews.agreement"
            class="px-3 py-2.5 rounded-lg border border-emerald-200 bg-emerald-50 text-xs text-emerald-800"
          >
            Memakai agreement {{ form.dealer_name || 'toko ini' }} dari data master.
          </p>

          <!-- File Upload Trigger & Preview -->
          <div class="space-y-2">
            <input
              type="file"
              ref="agrFileInputRef"
              @change="handleFileChange($event, 'agreement')"
              accept=".pdf,.jpg,.jpeg,.png,.webp"
              class="hidden"
            />

            <!-- Selected File Display Chip -->
            <div
              v-if="filePreviews.agreement"
              class="flex items-center justify-between p-3 rounded-lg border border-gray-200 bg-white text-xs"
            >
              <div class="flex items-center gap-2.5 min-w-0 pr-2">
                <FileTextIcon class="w-5 h-5 text-gray-500 shrink-0" />
                <div class="min-w-0">
                  <p class="font-medium text-gray-900 truncate">{{ filePreviews.agreement.name }}</p>
                  <p class="text-[11px] text-gray-400">{{ formatFileSize(filePreviews.agreement.size) }}</p>
                </div>
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <button
                  type="button"
                  @click="openFilePicker('agr')"
                  class="text-xs text-gray-600 hover:text-gray-900 underline cursor-pointer"
                >
                  Ganti
                </button>
                <button
                  type="button"
                  @click="removeFile('agreement')"
                  class="p-1 text-gray-400 hover:text-rose-600 rounded-md transition cursor-pointer"
                  title="Hapus file"
                >
                  <XIcon class="w-4 h-4" />
                </button>
              </div>
            </div>

            <!-- Upload Button -->
            <button
              v-else
              type="button"
              @click="openFilePicker('agr')"
              class="h-9 px-4 inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer"
            >
              <UploadCloudIcon class="w-4 h-4 text-gray-500" />
              <span>{{ usesMasterAgreement ? 'Ganti agreement' : 'Tambahkan file' }}</span>
            </button>
          </div>

          <div v-if="validationErrors.agreement" class="flex items-center gap-1.5 text-xs text-rose-600 pt-1">
            <AlertCircleIcon class="w-4 h-4 shrink-0" />
            <span>{{ validationErrors.agreement }}</span>
          </div>
        </div>

        <!-- CARD 9: FAKTUR PAJAK (OPTIONAL / PKP) -->
        <div
          class="bg-white rounded-xl shadow-xs border border-gray-200 p-6 space-y-4 transition"
        >
          <div class="space-y-2">
            <label class="block text-sm sm:text-base font-medium text-gray-900">
              FAKTUR PAJAK <span v-if="isFakturRequired" class="text-rose-500">*</span>
            </label>
            <p class="text-xs text-gray-500">
              Upload 1 file yang didukung: PDF, drawing, atau image. Maks 10 GB.
              <em v-if="!dealerTaxStatus">
                {{ isMsiCompany ? '(Opsional untuk toko Non-PKP dan invoice REFUND / PPN Rp 0; wajib bagi PKP ber-PPN).' : '(Opsional untuk toko Non-PKP, wajib bagi PKP).' }}
              </em>
            </p>
            <p v-if="dealerTaxStatus" class="text-xs text-gray-600">
              Jenis NPWP toko: <span class="font-medium text-gray-900">{{ dealerTaxStatus.npwpType }}</span>
              <template v-if="isMsiCompany && aiAnalysis.isRefundNoFaktur">
                · Invoice REFUND / PPN Rp 0, Faktur Pajak tidak wajib.
              </template>
              <template v-else-if="dealerTaxStatus.isPkp">
                · {{ isMsiCompany ? 'PKP, wajib upload Faktur Pajak (kecuali invoice REFUND / PPN Rp 0, tidak wajib).' : 'PKP, wajib upload Faktur Pajak.' }}
              </template>
              <template v-else>
                · Non-PKP, Faktur Pajak tidak wajib.
              </template>
            </p>
          </div>

          <!-- File Upload Trigger & Preview -->
          <div class="space-y-2">
            <input
              type="file"
              ref="taxFileInputRef"
              @change="handleFileChange($event, 'tax_invoice')"
              accept=".pdf,.jpg,.jpeg,.png,.webp"
              class="hidden"
            />

            <!-- Selected File Display Chip -->
            <div
              v-if="filePreviews.tax_invoice"
              class="flex items-center justify-between p-3 rounded-lg border border-gray-200 bg-white text-xs"
            >
              <div class="flex items-center gap-2.5 min-w-0 pr-2">
                <FileTextIcon class="w-5 h-5 text-gray-500 shrink-0" />
                <div class="min-w-0">
                  <p class="font-medium text-gray-900 truncate">{{ filePreviews.tax_invoice.name }}</p>
                  <p class="text-[11px] text-gray-400">{{ formatFileSize(filePreviews.tax_invoice.size) }}</p>
                </div>
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <button
                  type="button"
                  @click="openFilePicker('faktur')"
                  class="text-xs text-gray-600 hover:text-gray-900 underline cursor-pointer"
                >
                  Ganti
                </button>
                <button
                  type="button"
                  @click="removeFile('tax_invoice')"
                  class="p-1 text-gray-400 hover:text-rose-600 rounded-md transition cursor-pointer"
                  title="Hapus file"
                >
                  <XIcon class="w-4 h-4" />
                </button>
              </div>
            </div>

            <!-- Upload Button -->
            <button
              v-else
              type="button"
              @click="openFilePicker('faktur')"
              class="h-9 px-4 inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer"
            >
              <UploadCloudIcon class="w-4 h-4 text-gray-500" />
              <span>Tambahkan file</span>
            </button>
          </div>

          <!-- Status pemeriksaan dokumen (detail ada di Hasil Pemeriksaan di atas tombol Kirim) -->
          <p v-if="docStatus('faktur') === 'issue'" class="flex items-center gap-1.5 text-xs text-rose-600">
            <AlertCircleIcon class="w-3.5 h-3.5 shrink-0" />
            <span>Perlu diperbaiki ·</span>
            <a href="#hasil-pemeriksaan" @click.prevent="scrollToAnalysis" class="underline hover:text-rose-800">lihat hasil pemeriksaan</a>
          </p>
          <p v-else-if="docStatus('faktur') === 'ok'" class="flex items-center gap-1.5 text-xs text-emerald-700">
            <CheckCircle2Icon class="w-3.5 h-3.5 shrink-0" />
            <span>Sesuai</span>
          </p>
        </div>


        <!-- ================= HASIL PEMERIKSAAN DOKUMEN (muncul setelah klik Kirim) ================= -->
        <div
          v-if="analysisRows.length"
          id="hasil-pemeriksaan"
          class="bg-white rounded-xl shadow-xs border p-6 space-y-3 scroll-mt-6"
          :class="hasAnalysisIssues ? 'border-rose-300' : 'border-gray-200'"
        >
          <div>
            <h2 class="text-sm sm:text-base font-medium text-gray-900">Hasil Pemeriksaan Dokumen</h2>
            <p class="text-xs mt-0.5" :class="hasAnalysisIssues ? 'text-rose-600' : 'text-gray-500'">
              {{ hasAnalysisIssues ? `${analysisIssueCount} hal perlu diperbaiki sebelum formulir bisa dikirim.` : 'Semua dokumen sesuai dengan isian formulir.' }}
            </p>
          </div>

          <ul class="divide-y divide-gray-100 border-t border-gray-100">
            <li v-for="row in analysisRows" :key="row.key" class="py-3 flex items-start gap-3">
              <AlertCircleIcon v-if="!row.ok" class="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
              <CheckCircle2Icon v-else class="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" />

              <div class="min-w-0 flex-1">
                <p class="text-sm text-gray-900">{{ row.label }}</p>

                <dl v-if="!row.ok && row.isComparison" class="mt-1.5 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs">
                  <dt class="text-gray-500 whitespace-nowrap">{{ row.formLabel || 'Formulir' }}</dt>
                  <dd class="text-gray-700 break-words">{{ row.formValue || '—' }}</dd>
                  <dt class="text-gray-500 whitespace-nowrap">{{ row.sourceLabel || 'Dokumen' }}</dt>
                  <dd class="text-gray-900 font-medium break-words">{{ row.docValue || '—' }}</dd>
                </dl>
                <p v-else-if="!row.ok && row.message" class="mt-1 text-xs text-gray-600">{{ row.message }}</p>
                <ul
                  v-if="row.key === 'cn_program' && isMsiCompany && aiAnalysis.cnItems.length > 1"
                  class="mt-1.5 space-y-1 text-xs text-gray-700 bg-gray-50 border border-gray-200 rounded-lg px-3 py-2"
                >
                  <li v-for="(item, idx) in aiAnalysis.cnItems" :key="idx" class="flex items-center justify-between gap-2">
                    <span class="truncate">{{ idx + 1 }}. {{ item.program_name }}</span>
                    <span class="text-gray-500 whitespace-nowrap">DPP Rp {{ formatNumber(item.dpp) }}</span>
                  </li>
                </ul>
              </div>

              <button
                v-if="!row.ok && row.apply && row.docValue"
                type="button"
                @click="row.apply"
                class="shrink-0 text-xs text-gray-700 hover:text-gray-950 underline cursor-pointer"
              >
                {{ row.applyLabel || 'Pakai dari dokumen' }}
              </button>
            </li>
          </ul>
        </div>

        <!-- ================= FORM ACTIONS ================= -->
        <div class="pt-2 flex items-center justify-between gap-4">
          <button
            type="submit"
            :disabled="isSubmitting"
            class="h-10 px-8 rounded-lg bg-[#1a73e8] hover:bg-[#1765cc] text-white text-sm font-semibold shadow-xs transition cursor-pointer flex items-center gap-2 active:scale-98 disabled:opacity-50"
          >
            <RefreshCwIcon v-if="isSubmitting" class="w-4 h-4 animate-spin" />
            <span>{{ isSubmitting ? submitProgressText : 'Kirim' }}</span>
          </button>

          <button
            type="button"
            @click="handleClearForm"
            :disabled="isSubmitting"
            class="text-xs font-medium text-[#1a73e8] hover:text-[#1765cc] hover:underline cursor-pointer transition disabled:opacity-50"
          >
            Kosongkan formulir
          </button>
        </div>

        <!-- Google Form bottom footer notes -->
        <div class="pt-6 text-center space-y-1 text-xs text-gray-500">
          <p>Formulir Pengajuan Program {{ brandLabel }}{{ hasMultiArea ? ` ${area.label}` : '' }}</p>
          <p class="text-[11px] text-gray-400">Jangan pernah mengirimkan sandi melalui formulir ini.</p>
        </div>
      </form>
    </div>

    <!-- ================= CLEAN VALIDATION ALERT MODAL ================= -->
    <div
      v-if="validationModal.isOpen"
      class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs animate-in fade-in duration-150"
    >
      <div
        class="bg-white rounded-2xl shadow-xl border border-gray-200 max-w-md w-full p-6 space-y-4 animate-in zoom-in-95 duration-150"
        role="dialog"
        aria-modal="true"
      >
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0 mt-0.5 bg-rose-100 text-rose-600">
            <AlertCircleIcon class="w-5 h-5" />
          </div>

          <div class="space-y-1 min-w-0 flex-1">
            <h3 class="text-base font-semibold text-gray-950 leading-tight">
              {{ validationModal.title }}
            </h3>
            <p class="text-xs text-gray-600 leading-relaxed font-normal">
              {{ validationModal.message }}
            </p>
          </div>
        </div>

        <!-- Issue details list -->
        <div
          v-if="validationModal.details && validationModal.details.length"
          class="p-3 rounded-lg bg-gray-50 border border-gray-200 text-xs text-gray-700 space-y-1.5"
        >
          <div
            v-for="(item, idx) in validationModal.details"
            :key="idx"
            class="flex items-start gap-2"
          >
            <span class="text-gray-400 font-bold">&bull;</span>
            <span class="leading-relaxed">{{ item }}</span>
          </div>
        </div>

        <div class="pt-2 flex items-center justify-end">
          <button
            type="button"
            @click="validationModal.isOpen = false"
            class="px-4 py-2 text-xs font-medium rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 transition cursor-pointer"
          >
            Tutup & Periksa Kembali
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { useCompany } from '../../composables/useCompany';
import { ref, reactive, computed, onMounted, onUnmounted, nextTick } from 'vue';
import axios from 'axios';
import { notify, confirmAction } from '@/composables/useNotify';
import { mergeDocumentsToPdf } from '@/lib/mergePdf';
import { useArea } from '@/composables/useArea';
import { DEFAULT_BRAND, useBrands } from '@/composables/useBrands';

const { companyName, companySlug, getCompanyMeta } = useCompany();
const UNIFIED_COMPANY_OPTIONS = [
  { slug: 'msi', shortLabel: 'PT MSI', fullName: 'PT MEDIA SELULAR INDONESIA' },
  { slug: 'top', shortLabel: 'CV TOP', fullName: 'CV TOP SELULAR' },
];
const initialCompanyParam = new URLSearchParams(window.location.search).get('company');
const selectedCompanySlug = ref(initialCompanyParam === 'msi' || initialCompanyParam === 'top' ? initialCompanyParam : '');
import {
  UploadCloud as UploadCloudIcon,
  FileText as FileTextIcon,
  RefreshCw as RefreshCwIcon,
  ChevronDown as ChevronDownIcon,
  Check as CheckIcon,
  X as XIcon,
  Search as SearchIcon,
  AlertCircle as AlertCircleIcon,
  AlertTriangle as AlertTriangleIcon,
  CheckCircle2 as CheckCircle2Icon,
} from 'lucide-vue-next';

// ================= FORM STATE =================
const defaultProgramsList = ref([
  'PROGRAM DSA FEBRUARI 2026',
  'PROGRAM DSA MARET 2026',
  'PROGRAM SO R14T MARET 2026',
  'PROGRAM DSA MEI 2026',
  'PROGRAM FS PO C100 & C100X MEI 2026',
  'PROGRAM ST C100 & C100X MEI 2026',
  'PROGRAM DSA JUNI 2026',
  'PROGRAM PROMOTION NOTE 80 4+128 JUNI 2026',
  'PROGRAM PROMOTION C100X SERIES JUNI 2026',
  'PROGRAM DSA JULI 2026',
  'PROGRAM DSA AGUSTUS 2026',
]);


// Pemilih toko & sales memakai gaya yang sama (ukuran teks mengikuti isian lain: xs di HP, sm di layar lebar)
const pickerTriggerClass = 'w-full h-10 px-3.5 border rounded-lg flex items-center justify-between gap-2 bg-white text-left text-xs sm:text-sm transition cursor-pointer';
const pickerPanelClass = 'absolute left-0 top-full mt-1.5 w-full bg-white rounded-xl shadow-xl border border-gray-200 ring-1 ring-black/5 z-50 overflow-hidden';
const pickerSearchClass = 'w-full h-10 pl-10 pr-9 text-xs sm:text-sm bg-transparent focus:outline-none text-gray-900 placeholder:text-gray-400';
const pickerListClass = 'overflow-y-auto max-h-64 divide-y divide-gray-100 [scrollbar-width:thin]';
const pickerOptionClass = 'w-full px-3.5 py-2.5 flex items-center gap-3 text-left text-xs sm:text-sm hover:bg-gray-50/90 transition cursor-pointer';

// Area form diambil dari URL (/form/realme/jabar, /form/realme/jateng)
const { area, hasMultiArea } = useArea();

// Brand form diambil dari URL (/form/realme/jabar); nama tampilannya dari Master Brand
const { brand, loadBrands } = useBrands();
const brandLabel = computed(() => brand.value.name.toUpperCase());
const isUnifiedCompanyBrand = computed(() => brand.value.slug === 'motopad');
const activeCompanySlug = computed(() => (isUnifiedCompanyBrand.value ? selectedCompanySlug.value : companySlug));
const displayCompanyName = computed(() => {
  if (!isUnifiedCompanyBrand.value) return companyName.value;
  return selectedCompanySlug.value
    ? getCompanyMeta(selectedCompanySlug.value).name
    : 'PT MEDIA SELULAR INDONESIA / CV TOP SELULAR';
});
const isMsiCompany = computed(() => isUnifiedCompanyBrand.value || activeCompanySlug.value !== 'top');
const headerAreaShort = computed(() => (isMsiCompany.value ? '' : area.value.short));

function companyRequestHeaders() {
  return {
    'X-Company': activeCompanySlug.value || companySlug,
    'X-Brand': brand.value.slug,
    ...(isUnifiedCompanyBrand.value ? { 'X-Area': 'jabar' } : {}),
  };
}

loadBrands();

const regionOptions = ref(!isUnifiedCompanyBrand.value && hasMultiArea.value && area.value.value === 'jabar' ? [
  'BIG BANDUNG',
  'BIG KCPS',
  'BIG TASIK',
  'BIG CIREBON',
] : []);

const salesList = ref([]);
const isAutoFilledSales = ref(false);
const salesSearchQuery = ref('');
const isSalesDropdownOpen = ref(false);
const salesDropdownRef = ref(null);

const BANK_OPTIONS = [
  { name: 'BCA', subtitle: 'Bank Central Asia' },
  { name: 'MANDIRI', subtitle: 'Bank Mandiri' },
  { name: 'BRI', subtitle: 'Bank Rakyat Indonesia' },
  { name: 'BNI', subtitle: 'Bank Negara Indonesia' },
  { name: 'BSI', subtitle: 'Bank Syariah Indonesia' },
  { name: 'CIMB NIAGA', subtitle: 'Bank CIMB Niaga' },
  { name: 'PERMATA', subtitle: 'Bank Permata' },
  { name: 'DANAMON', subtitle: 'Bank Danamon' },
  { name: 'BTN', subtitle: 'Bank Tabungan Negara' },
  { name: 'PANIN BANK', subtitle: 'Bank Panin' },
  { name: 'OCBC', subtitle: 'Bank OCBC NISP' },
  { name: 'MAYBANK', subtitle: 'Bank Maybank Indonesia' },
  { name: 'BANK MEGA', subtitle: 'Bank Mega' },
  { name: 'MEGA SYARIAH', subtitle: 'Bank Mega Syariah' },
  { name: 'SINARMAS', subtitle: 'Bank Sinarmas' },
  { name: 'UOB', subtitle: 'Bank UOB Indonesia' },
  { name: 'HSBC', subtitle: 'HSBC Indonesia' },
  { name: 'SMBC / BTPN', subtitle: 'Bank SMBC Indonesia / BTPN / Jenius' },
  { name: 'MUAMALAT', subtitle: 'Bank Muamalat Indonesia' },
  { name: 'BCA SYARIAH', subtitle: 'Bank BCA Syariah' },
  { name: 'MANDIRI TASPEN', subtitle: 'Bank Mandiri Taspen' },
  { name: 'KB BANK', subtitle: 'KB Bank / Bukopin' },
  { name: 'MAYAPADA', subtitle: 'Bank Mayapada' },
  { name: 'HANA BANK', subtitle: 'KEB Hana / LINE Bank' },
  { name: 'WOORI SAUDARA', subtitle: 'Bank Woori Saudara' },
  { name: 'NOBU BANK', subtitle: 'Bank Nationalnobu' },
  { name: 'ARTHA GRAHA', subtitle: 'Bank Artha Graha' },
  { name: 'MESTIKA', subtitle: 'Bank Mestika Dharma' },
  { name: 'GANESHA', subtitle: 'Bank Ganesha' },
  { name: 'SEABANK', subtitle: 'SeaBank Indonesia' },
  { name: 'BANK JAGO', subtitle: 'Bank Jago' },
  { name: 'BANK NEO COMMERCE', subtitle: 'BNC / Neo' },
  { name: 'ALLO BANK', subtitle: 'Allo Bank Indonesia' },
  { name: 'SUPERBANK', subtitle: 'Superbank Indonesia' },
  { name: 'BANK SUMSEL BABEL', subtitle: 'Sumsel / Bangka Belitung / Palembang' },
  { name: 'BANK RIAU KEPRI SYARIAH', subtitle: 'BRK Syariah / Pekanbaru / Kepri' },
  { name: 'BANK JAMBI', subtitle: 'Bank Pembangunan Daerah Jambi' },
  { name: 'BANK LAMPUNG', subtitle: 'Bank Pembangunan Daerah Lampung' },
  { name: 'BANK BENGKULU', subtitle: 'Bank Pembangunan Daerah Bengkulu' },
  { name: 'BANK NAGARI', subtitle: 'BPD Sumatera Barat / Padang' },
  { name: 'BANK SUMUT', subtitle: 'BPD Sumatera Utara / Medan' },
  { name: 'BANK ACEH SYARIAH', subtitle: 'Bank Aceh Syariah' },
  { name: 'BANK DKI', subtitle: 'Bank DKI Jakarta' },
  { name: 'BANK BJB', subtitle: 'BPD Jawa Barat & Banten / Bandung' },
  { name: 'BANK BJB SYARIAH', subtitle: 'BJB Syariah' },
  { name: 'BANK BANTEN', subtitle: 'BPD Banten' },
  { name: 'BANK JATENG', subtitle: 'BPD Jawa Tengah / Semarang' },
  { name: 'BANK JATIM', subtitle: 'BPD Jawa Timur / Surabaya' },
  { name: 'BANK BPD DIY', subtitle: 'BPD Yogyakarta' },
  { name: 'BANK BPD BALI', subtitle: 'BPD Bali' },
  { name: 'BANK NTB SYARIAH', subtitle: 'BPD Nusa Tenggara Barat / Lombok' },
  { name: 'BANK NTT', subtitle: 'BPD Nusa Tenggara Timur / Kupang' },
  { name: 'BANK KALBAR', subtitle: 'BPD Kalimantan Barat / Pontianak' },
  { name: 'BANK KALSEL', subtitle: 'BPD Kalimantan Selatan / Banjarmasin' },
  { name: 'BANK KALTENG', subtitle: 'BPD Kalimantan Tengah / Palangkaraya' },
  { name: 'BANK KALTIMTARA', subtitle: 'BPD Kalimantan Timur & Utara' },
  { name: 'BANK SULSELBAR', subtitle: 'BPD Sulawesi Selatan & Barat / Makassar' },
  { name: 'BANK SULUTGO', subtitle: 'BPD Sulawesi Utara & Gorontalo / Manado' },
  { name: 'BANK SULTENG', subtitle: 'BPD Sulawesi Tengah / Palu' },
  { name: 'BANK SULTRA', subtitle: 'BPD Sulawesi Tenggara / Kendari' },
  { name: 'BANK MALUKU MALUT', subtitle: 'BPD Maluku & Maluku Utara' },
  { name: 'BANK PAPUA', subtitle: 'BPD Papua' },
];

const bankDropdownRef = ref(null);
const bankSearchInputRef = ref(null);
const customBankInputRef = ref(null);
const isBankDropdownOpen = ref(false);
const bankSearchQuery = ref('');
const isCustomBank = ref(false);
const bankCustomInput = ref('');

const form = reactive({
  program_name: '',
  program_names: [],
  auto_detect_programs: false,
  region: '',
  id_real: '',
  kode_bt: '',
  dealer_name: '',
  sales_name: '',
  sales_custom: '',
  whatsapp: '',
  email: '',
  is_pkp: false,
  settlement_method: '',
  bank: '',
  norek: '',
  namrek: '',
});

// Jenis NPWP toko dari Master Dealer: menentukan wajib/tidaknya Faktur Pajak (null bila toko/jenisnya tidak dikenali)
const dealerTaxStatus = ref(null);

// Toko yang dipilih sudah punya agreement di Master Dealer (satu per toko, dipakai di form Realme)
const dealerHasAgreement = ref(false);
const usesMasterAgreement = computed(() => brand.value.slug === DEFAULT_BRAND && dealerHasAgreement.value);

// Email toko di Master Dealer: form hanya menerima versi tersamar (email lengkap tidak dikirim ke form publik).
// Toko yang sudah punya email memakainya otomatis; email yang diketik menggantikannya untuk pengajuan ini.
// Wajib diisi selama toko belum punya email; email yang diisi lalu tersimpan ke Master Dealer.
const dealerHasEmail = ref(null);
const dealerEmailMasked = ref('');
const isChangingEmail = ref(false);
const usesMasterEmail = computed(() => dealerHasEmail.value === true && !isChangingEmail.value);
const emailRequired = computed(() => dealerHasEmail.value !== true);

const changeEmail = () => {
  isChangingEmail.value = true;
  setTimeout(() => document.getElementById('store-email')?.focus(), 0);
};

const useMasterEmail = () => {
  isChangingEmail.value = false;
  form.email = '';
  validationErrors.email = '';
};

const emailHint = computed(() => {
  if (dealerHasEmail.value === true) return 'Email ini dipakai untuk pengajuan ini saja; email di Master Dealer tidak berubah.';
  if (dealerHasEmail.value === false) return 'Toko ini belum punya email di Master Dealer, jadi wajib diisi. Email ini otomatis disimpan ke Master Dealer.';
  return 'Wajib diisi bila toko belum punya email di Master Dealer; email ini otomatis disimpan ke sana.';
});

function applyMasterDealerTax(dealer) {
  form.kode_bt = dealer?.kode_bt || '';
  form.is_pkp = dealer?.is_pkp === true;
  dealerHasAgreement.value = dealer?.has_agreement === true;
  dealerHasEmail.value = typeof dealer?.has_email === 'boolean' ? dealer.has_email : null;
  dealerEmailMasked.value = dealer?.email_masked || '';
  // Toko lain dipilih: kembali memakai email Master Dealer toko itu
  isChangingEmail.value = false;
  if (dealerHasEmail.value === true) {
    form.email = '';
    validationErrors.email = '';
  }
  if (usesMasterAgreement.value) validationErrors.agreement = '';
  dealerTaxStatus.value = typeof dealer?.is_pkp === 'boolean'
    ? { npwpType: dealer.npwp_type, isPkp: dealer.is_pkp }
    : null;
  if (!isKtpNpwpRequired.value) validationErrors.ktp_npwp = '';
}

const showMsiDealerNota = computed(() => isMsiCompany.value);
const isFakturRequired = computed(() => dealerTaxStatus.value?.isPkp === true && !(isMsiCompany.value && aiAnalysis.isRefundNoFaktur));
const isMsiPkpOptionalKtp = computed(() => activeCompanySlug.value === 'msi' && dealerTaxStatus.value?.isPkp === true);
const isKtpNpwpRequired = computed(() => !isMsiPkpOptionalKtp.value);

const files = reactive({
  credit_note: null,
  dealer_credit_notes: [],
  agreement: null,
  tax_invoice: null,
  ktp_npwp: null,
});

const filePreviews = reactive({
  credit_note: null,
  agreement: null,
  tax_invoice: null,
  ktp_npwp: null,
});

const isScanningDoc = reactive({
  credit_note: false,
  agreement: false,
  tax_invoice: false,
});

// Urut sesuai formulir: badan usaha (khusus MOTOPAD), toko dulu, lalu program
const validationErrors = reactive({
  company: '',
  id_real: '',
  dealer_name: '',
  region: '',
  program_name: '',
  sales_name: '',
  email: '',
  settlement_method: '',
  bank: '',
  norek: '',
  namrek: '',
  ktp_npwp: '',
  credit_note: '',
  agreement: '',
});

// Master Dealer Lookup State
const dealerDropdownRef = ref(null);
const dealerSearchInputRef = ref(null);
const isDealerDropdownOpen = ref(false);
const dealerSearchQuery = ref('');
const isAutoFilledFromMaster = ref(false);
const isAutoFilledRegion = ref(false);
const filterDealersByRegion = ref(true);
const dealerSuggestions = ref([]);
const dealerTotal = ref(0);
const isLoadingDealers = ref(false);
let suggestionsTimeout = null;

// AI Inspection State
const isAutoFilledDealer = ref(false);

const aiAnalysis = reactive({
  isScanning: false,
  hasScanned: false,
  isClean: false,
  hasSwapped: false,
  hasMerged: false,
  hasInvalid: false,
  swapDetails: {},
  cekDokumen: '',
  statusPurchase: '',
  keterangan: '',
  docValidation: null,
  financial: null,
  audit: null,
  extractedDealerName: '',
  dealerMismatch: false,
  extractedCnProgramName: '',
  cnProgramMismatch: false,
  cnItems: [],
  // CN tanpa nama program: program di Data Program yang nominalnya sama, bila berbeda dengan pilihan formulir
  dpProgramName: '',
  dpProgramMismatch: false,
  fakturMismatch: false,
  fakturComparison: null,
  isRefundNoFaktur: false,
  errorMsg: '',
});

function applyDealerFromCn() {
  if (aiAnalysis.extractedDealerName) {
    form.dealer_name = aiAnalysis.extractedDealerName;
    isAutoFilledDealer.value = true;
    aiAnalysis.dealerMismatch = false;
    validationErrors.dealer_name = '';
  }
}

function applyProgramFromCn() {
  if (aiAnalysis.extractedCnProgramName) {
    handleProgramChange(aiAnalysis.extractedCnProgramName);
    aiAnalysis.cnProgramMismatch = false;
  }
}

function applyProgramFromDataProgram() {
  if (aiAnalysis.dpProgramName) {
    handleProgramChange(aiAnalysis.dpProgramName);
    aiAnalysis.dpProgramMismatch = false;
  }
}

// ================= HASIL PEMERIKSAAN DOKUMEN =================
const DOCUMENT_SLOTS = [
  { docKey: 'cn', slot: 'credit_note', label: 'Credit Note' },
  { docKey: 'faktur', slot: 'tax_invoice', label: 'Faktur Pajak' },
];

// Masalah pada file itu sendiri (tertukar, digabung, tidak valid). Ketidaksesuaian nama dealer/program punya baris sendiri.
function documentProblem(docKey) {
  const result = aiAnalysis.docValidation?.[docKey];
  if (!result || result.status === 'valid') return '';
  if (result.actual_type === 'merged') return 'Dokumen digabung dengan dokumen lain. Unggah terpisah di kolom masing-masing.';
  if (result.status === 'swapped') {
    if (docKey === 'cn') return 'Terdeteksi sebagai Agreement, bukan Credit Note.';
  }
  const hasDedicatedRow =
    (docKey === 'cn' && (aiAnalysis.dealerMismatch || aiAnalysis.cnProgramMismatch)) ||
    (docKey === 'faktur' && aiAnalysis.fakturMismatch);
  return hasDedicatedRow ? '' : (result.message || 'File tidak sesuai.');
}

const analysisRows = computed(() => {
  if (!aiAnalysis.hasScanned) return [];

  const rows = [];
  const isDealerFilled = !!form.dealer_name.trim() && form.dealer_name.trim() !== '-';
  const compare = (key, doc, label, formValue, docValue, isMismatch, apply) => {
    if (!docValue && !isMismatch) return;
    rows.push({ key, doc, label, formValue, docValue, ok: !isMismatch, isComparison: true, apply });
  };

  if (isDealerFilled) {
    compare('cn_dealer', 'cn', 'Nama dealer di Credit Note', form.dealer_name, aiAnalysis.extractedDealerName, aiAnalysis.dealerMismatch, applyDealerFromCn);
  }
  const formProgramLabel = isMsiCompany.value
    ? (form.auto_detect_programs ? 'Deteksi Otomatis AI' : (form.program_names.length ? form.program_names.join(', ') : form.program_name))
    : form.program_name;
  const programLabel = (isMsiCompany.value && aiAnalysis.cnItems.length > 1)
    ? `Program di Credit Note (${aiAnalysis.cnItems.length} item)`
    : 'Program di Credit Note';
  compare('cn_program', 'cn', programLabel, formProgramLabel, aiAnalysis.extractedCnProgramName, aiAnalysis.cnProgramMismatch,
    (!isMsiCompany.value || aiAnalysis.cnItems.length <= 1) && defaultProgramsList.value.includes(aiAnalysis.extractedCnProgramName) ? applyProgramFromCn : null);

  if (aiAnalysis.dpProgramMismatch) {
    rows.push({
      key: 'dp_program',
      doc: 'cn',
      label: 'Program sesuai nominal di Data Program',
      formValue: form.program_name,
      docValue: aiAnalysis.dpProgramName,
      sourceLabel: 'Data Program',
      ok: false,
      isComparison: true,
      apply: defaultProgramsList.value.includes(aiAnalysis.dpProgramName) ? applyProgramFromDataProgram : null,
      applyLabel: 'Pakai dari Data Program',
    });
  }

  if (aiAnalysis.fakturMismatch && aiAnalysis.fakturComparison) {
    rows.push({
      key: 'faktur_nominal',
      doc: 'faktur',
      label: 'Nominal Faktur Pajak sesuai Data Program',
      formLabel: 'Faktur Pajak',
      formValue: aiAnalysis.fakturComparison.faktur_summary || '',
      docValue: aiAnalysis.fakturComparison.dp_summary || '',
      sourceLabel: 'Data Program',
      ok: false,
      isComparison: true,
    });
  }

  for (const { docKey, slot, label } of DOCUMENT_SLOTS) {
    if (!filePreviews[slot] || !aiAnalysis.docValidation?.[docKey]) continue;
    const problem = documentProblem(docKey);
    rows.push({ key: `file_${docKey}`, doc: docKey, label: `Jenis file ${label}`, ok: !problem, message: problem });
  }

  // Dokumen ditolak tanpa rincian di atas (mis. belum memenuhi syarat program)
  const isBlocked = aiAnalysis.hasSwapped || aiAnalysis.hasMerged || aiAnalysis.hasInvalid || aiAnalysis.statusPurchase === 'BELUM BISA POTONG';
  if (isBlocked && rows.every(row => row.ok)) {
    rows.push({
      key: 'eligibility',
      doc: null,
      label: 'Kelayakan dokumen',
      ok: false,
      message: aiAnalysis.keterangan || aiAnalysis.cekDokumen || 'Dokumen belum memenuhi syarat program.',
    });
  }

  // Yang perlu diperbaiki tampil paling atas
  return [...rows.filter(row => !row.ok), ...rows.filter(row => row.ok)];
});

const analysisIssueCount = computed(() => analysisRows.value.filter(row => !row.ok).length);
const hasAnalysisIssues = computed(() => analysisIssueCount.value > 0);

function docStatus(docKey) {
  const slot = DOCUMENT_SLOTS.find(item => item.docKey === docKey)?.slot;
  if (!aiAnalysis.hasScanned || !filePreviews[slot]) return null;
  if (analysisRows.value.some(row => !row.ok && row.doc === docKey)) return 'issue';
  return aiAnalysis.docValidation?.[docKey] ? 'ok' : null;
}

function scrollToAnalysis() {
  nextTick(() => {
    document.getElementById('hasil-pemeriksaan')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
}

// Hasil pemeriksaan lama untuk dokumen ini tidak berlaku lagi setelah file diganti/dihapus
function clearDocumentAnalysis(docKey) {
  if (!docKey) return;
  if (aiAnalysis.docValidation?.[docKey]) {
    delete aiAnalysis.docValidation[docKey];
  }
  if (docKey === 'cn') {
    aiAnalysis.extractedDealerName = '';
    aiAnalysis.extractedCnProgramName = '';
    aiAnalysis.cnItems = [];
    aiAnalysis.dealerMismatch = false;
    aiAnalysis.cnProgramMismatch = false;
    aiAnalysis.dpProgramName = '';
    aiAnalysis.dpProgramMismatch = false;
    aiAnalysis.isRefundNoFaktur = false;
  }
  if (docKey === 'faktur') {
    aiAnalysis.fakturMismatch = false;
    aiAnalysis.fakturComparison = null;
    aiAnalysis.isRefundNoFaktur = false;
  }
}

const isSubmitting = ref(false);
const submitProgressText = ref('Mengirim...');
const isSubmitted = ref(false);
const submittedData = ref(null);
const submittedSpreadSummary = ref(null);

const validationModal = reactive({
  isOpen: false,
  title: '',
  message: '',
  details: [],
});

function openValidationModal({ title, message, details = [] }) {
  validationModal.isOpen = true;
  validationModal.title = title;
  validationModal.message = message;
  validationModal.details = details;
}

const cnFileInputRef = ref(null);
const dealerCnFileInputRef = ref(null);
const agrFileInputRef = ref(null);
const taxFileInputRef = ref(null);
const ktpNpwpFileInputRef = ref(null);

// Computed list of sales filtered by search
const filteredSalesList = computed(() => {
  if (!salesSearchQuery.value) {
    return salesList.value;
  }
  const q = salesSearchQuery.value.toLowerCase();
  return salesList.value.filter(s => s.toLowerCase().includes(q));
});

const filteredBankOptions = computed(() => {
  const q = bankSearchQuery.value.trim().toLowerCase();
  if (!q) {
    return BANK_OPTIONS;
  }
  return BANK_OPTIONS.filter(
    (item) => item.name.toLowerCase().includes(q) || (item.subtitle && item.subtitle.toLowerCase().includes(q))
  );
});

// ================= LIFECYCLE & INITIALIZATION =================
onMounted(async () => {
  document.addEventListener('click', handleClickOutside);
  if (isUnifiedCompanyBrand.value && !selectedCompanySlug.value) {
    defaultProgramsList.value = [];
    regionOptions.value = [];
    salesList.value = [];
    return;
  }
  await fetchFormOptions();
});

onUnmounted(() => {
  document.removeEventListener('click', handleClickOutside);
});

function handleClickOutside(event) {
  if (salesDropdownRef.value && !salesDropdownRef.value.contains(event.target)) {
    isSalesDropdownOpen.value = false;
  }
  if (dealerDropdownRef.value && !dealerDropdownRef.value.contains(event.target)) {
    isDealerDropdownOpen.value = false;
  }
  if (bankDropdownRef.value && !bankDropdownRef.value.contains(event.target)) {
    isBankDropdownOpen.value = false;
  }
}

async function selectUnifiedCompany(slug) {
  if (selectedCompanySlug.value === slug) return;
  selectedCompanySlug.value = slug;
  validationErrors.company = '';

  // Reset seluruh isian yang bergantung pada Master Data badan usaha sebelumnya
  isDealerDropdownOpen.value = false;
  dealerSuggestions.value = [];
  dealerTotal.value = 0;
  dealerSearchQuery.value = '';
  form.id_real = '';
  form.kode_bt = '';
  form.dealer_name = '';
  form.region = '';
  form.program_name = '';
  form.program_names = [];
  form.auto_detect_programs = false;
  form.sales_name = '';
  form.sales_custom = '';
  form.whatsapp = '';
  form.email = '';
  applyMasterDealerTax(null);
  isAutoFilledFromMaster.value = false;
  isAutoFilledDealer.value = false;
  isAutoFilledRegion.value = false;
  isAutoFilledSales.value = false;
  aiAnalysis.hasScanned = false;
  defaultProgramsList.value = [];
  regionOptions.value = [];
  salesList.value = [];

  await fetchFormOptions();
}

async function fetchFormOptions() {
  if (isUnifiedCompanyBrand.value && !selectedCompanySlug.value) return;
  try {
    const res = await axios.get('/api/program-submissions/form-options', {
      headers: companyRequestHeaders(),
    });
    if (res.data) {
      // Program & region mengikuti Master Program / Master Region area form ini
      if (Array.isArray(res.data.programs)) {
        defaultProgramsList.value = res.data.programs;
      }
      if (Array.isArray(res.data.regions)) {
        regionOptions.value = res.data.regions;
      }
      salesList.value = Array.isArray(res.data.sales) ? res.data.sales : [];
    }
  } catch (e) {
    // Keep fallback defaults if fetch fails
  }
}

// ================= HANDLERS =================
// Program hanya bisa dipilih dari daftar Master Program
function handleProgramChange(prog) {
  if (!defaultProgramsList.value.includes(prog)) return;
  form.program_name = prog;
  if (isMsiCompany.value) {
    form.program_names = [prog];
    form.auto_detect_programs = false;
  }
  validationErrors.program_name = '';
}

function toggleMsiProgram(prog) {
  form.auto_detect_programs = false;
  const idx = form.program_names.indexOf(prog);
  if (idx >= 0) {
    form.program_names.splice(idx, 1);
  } else {
    form.program_names.push(prog);
  }
  form.program_name = form.program_names.join(', ');
  validationErrors.program_name = '';
}

function handleAutoDetectProgramsToggle() {
  if (form.auto_detect_programs) {
    form.program_names = [];
    form.program_name = '';
    validationErrors.program_name = '';
  }
}

function selectSales(sales) {
  form.sales_name = sales;
  isAutoFilledSales.value = false;
  validationErrors.sales_name = '';
  isSalesDropdownOpen.value = false;
  salesSearchQuery.value = '';
}

function applyCustomSales() {
  if (form.sales_custom.trim()) {
    form.sales_name = form.sales_custom.trim();
    isAutoFilledSales.value = false;
    validationErrors.sales_name = '';
    isSalesDropdownOpen.value = false;
  }
}

// Sales toko dari Master Dealer mengisi Nama Sales, kecuali sales sudah dipilih sendiri
function applyStoreSales(dealer) {
  const storeSales = String(dealer?.sales_person || '').trim().toUpperCase();
  if (!storeSales || (form.sales_name && !isAutoFilledSales.value)) return;

  if (!salesList.value.includes(storeSales)) {
    salesList.value = [...salesList.value, storeSales].sort();
  }
  form.sales_name = storeSales;
  isAutoFilledSales.value = true;
  validationErrors.sales_name = '';
}

// ================= MASTER DEALER LOOKUP & DROPDOWN =================
async function toggleDealerDropdown() {
  if (isUnifiedCompanyBrand.value && !selectedCompanySlug.value) {
    validationErrors.company = 'Pilih badan usaha (PT MSI atau CV TOP) terlebih dahulu';
    return;
  }
  isDealerDropdownOpen.value = !isDealerDropdownOpen.value;
  if (isDealerDropdownOpen.value) {
    dealerSearchQuery.value = '';
    nextTick(() => dealerSearchInputRef.value?.focus());
    await fetchDealerOptions();
  }
}

// Toko dimuat per halaman: halaman pertama saat daftar dibuka / dicari, berikutnya saat daftar digulir ke bawah
const DEALER_PAGE_SIZE = 50;
let dealerRequestId = 0;

async function fetchDealerOptions(query = '', append = false) {
  if (isUnifiedCompanyBrand.value && !selectedCompanySlug.value) return;
  const requestId = ++dealerRequestId;
  isLoadingDealers.value = true;
  try {
    const params = {
      query: query || undefined,
      region: (filterDealersByRegion.value && form.region) ? form.region : undefined,
      limit: DEALER_PAGE_SIZE,
      offset: append ? dealerSuggestions.value.length : 0,
    };
    const res = await axios.get('/api/dealers/suggestions', {
      params,
      headers: companyRequestHeaders(),
    });
    // Hasil pencarian lama yang datang terlambat diabaikan
    if (requestId !== dealerRequestId || !res.data?.success || !res.data.data) return;
    if (append) {
      // Toko yang sudah ada di daftar tidak ditambahkan dua kali (mis. data berubah di antara dua halaman)
      const loadedIds = new Set(dealerSuggestions.value.map((dealer) => dealer.id));
      dealerSuggestions.value = [...dealerSuggestions.value, ...res.data.data.filter((dealer) => !loadedIds.has(dealer.id))];
    } else {
      dealerSuggestions.value = res.data.data;
    }
    dealerTotal.value = res.data.total ?? dealerSuggestions.value.length;
  } catch (e) {
    // Ignore error
  } finally {
    if (requestId === dealerRequestId) isLoadingDealers.value = false;
  }
}

function handleDealerListScroll(event) {
  const list = event.target;
  const nearBottom = list.scrollTop + list.clientHeight >= list.scrollHeight - 48;
  if (nearBottom && !isLoadingDealers.value && dealerSuggestions.value.length < dealerTotal.value) {
    fetchDealerOptions(dealerSearchQuery.value.trim(), true);
  }
}

function handleDealerSearchQueryInput() {
  if (suggestionsTimeout) clearTimeout(suggestionsTimeout);
  suggestionsTimeout = setTimeout(() => {
    fetchDealerOptions(dealerSearchQuery.value.trim());
  }, 200);
}

function clearDealerSearch() {
  dealerSearchQuery.value = '';
  fetchDealerOptions('');
}

function toggleRegionFilter() {
  filterDealersByRegion.value = !filterDealersByRegion.value;
  fetchDealerOptions(dealerSearchQuery.value.trim());
}

function clearSelectedDealer() {
  form.id_real = '';
  form.dealer_name = '';
  applyMasterDealerTax(null);
  isAutoFilledFromMaster.value = false;
  isAutoFilledDealer.value = false;
  isAutoFilledRegion.value = false;
  // Sales yang terisi dari toko ikut dikosongkan; yang dipilih sendiri tetap
  if (isAutoFilledSales.value) {
    form.sales_name = '';
    isAutoFilledSales.value = false;
  }
  validationErrors.id_real = '';
  validationErrors.dealer_name = '';
}

const dealerOptionId = (dealer) =>
  isMsiCompany.value ? (dealer?.kode_bt || dealer?.id_realme || '') : (dealer?.id_realme || '');

function selectDealerSuggestion(dealer) {
  form.id_real = dealerOptionId(dealer);
  form.dealer_name = dealer.dealer_name;
  applyMasterDealerTax(dealer);
  if (dealer.region) {
    const regUpper = dealer.region.trim().toUpperCase();
    if (!regionOptions.value.includes(regUpper)) {
      regionOptions.value.push(regUpper);
    }
    form.region = regUpper;
    isAutoFilledRegion.value = true;
    validationErrors.region = '';
  }
  if (dealer.whatsapp && !form.whatsapp) {
    form.whatsapp = dealer.whatsapp;
  }
  applyStoreSales(dealer);
  isAutoFilledFromMaster.value = true;
  isAutoFilledDealer.value = false;
  isDealerDropdownOpen.value = false;
  validationErrors.id_real = '';
  validationErrors.dealer_name = '';
  aiAnalysis.dealerMismatch = false;
}

function backToBankList() {
  isCustomBank.value = false;
  bankCustomInput.value = '';
  form.bank = '';
  validationErrors.bank = '';
  bankSearchQuery.value = '';
  isBankDropdownOpen.value = true;
  nextTick(() => bankSearchInputRef.value?.focus());
}

function toggleBankDropdown() {
  isBankDropdownOpen.value = !isBankDropdownOpen.value;
  if (isBankDropdownOpen.value) {
    bankSearchQuery.value = '';
    nextTick(() => bankSearchInputRef.value?.focus());
  }
}

function selectBank(bankName) {
  isCustomBank.value = false;
  bankCustomInput.value = '';
  form.bank = bankName;
  validationErrors.bank = '';
  isBankDropdownOpen.value = false;
  bankSearchQuery.value = '';
}

function enableCustomBank() {
  isCustomBank.value = true;
  if (BANK_OPTIONS.some((item) => item.name === form.bank)) {
    bankCustomInput.value = '';
    form.bank = '';
  } else {
    bankCustomInput.value = form.bank;
  }
  validationErrors.bank = '';
  isBankDropdownOpen.value = false;
  bankSearchQuery.value = '';
  nextTick(() => customBankInputRef.value?.focus());
}

function applyCustomBank(rawValue) {
  const clean = String(rawValue || '').trim().toUpperCase();
  if (!clean) return;
  isCustomBank.value = true;
  bankCustomInput.value = clean;
  form.bank = clean;
  validationErrors.bank = '';
  isBankDropdownOpen.value = false;
  bankSearchQuery.value = '';
}

function onCustomBankInput() {
  form.bank = bankCustomInput.value.trim().toUpperCase();
  validationErrors.bank = '';
}

function onSettlementMethodChange() {
  validationErrors.settlement_method = '';
  isBankDropdownOpen.value = false;
  if (form.settlement_method !== 'transfer') {
    validationErrors.bank = '';
    validationErrors.norek = '';
    validationErrors.namrek = '';
    validationErrors.ktp_npwp = '';
  }
}

function openFilePicker(slot) {
  if (slot === 'cn' && cnFileInputRef.value) {
    cnFileInputRef.value.click();
  } else if (slot === 'dealer_cn' && dealerCnFileInputRef.value) {
    dealerCnFileInputRef.value.click();
  } else if (slot === 'agr' && agrFileInputRef.value) {
    agrFileInputRef.value.click();
  } else if (slot === 'faktur' && taxFileInputRef.value) {
    taxFileInputRef.value.click();
  } else if (slot === 'ktp_npwp' && ktpNpwpFileInputRef.value) {
    ktpNpwpFileInputRef.value.click();
  }
}

function handleDealerCnFilesChange(event) {
  const picked = Array.from(event.target.files || []);
  if (picked.length === 0) return;

  for (const file of picked) {
    if (file.size > 15 * 1024 * 1024) {
      notify.error(`${file.name} melebihi batas ukuran maksimal 15 MB.`, { title: 'File terlalu besar' });
      continue;
    }
    const alreadyAdded = files.dealer_credit_notes.some(
      existing => existing.name === file.name && existing.size === file.size
    );
    if (!alreadyAdded) {
      files.dealer_credit_notes.push(file);
    }
  }

  if (dealerCnFileInputRef.value) {
    dealerCnFileInputRef.value.value = '';
  }

  clearDocumentAnalysis('cn');
}

function removeDealerCnFile(index) {
  files.dealer_credit_notes.splice(index, 1);
  clearDocumentAnalysis('cn');
}

function handleFileChange(event, slot) {
  const file = event.target.files?.[0];
  if (!file) return;

  if (file.size > 15 * 1024 * 1024) {
    notify.error(`${file.name} melebihi batas ukuran maksimal 15 MB.`, { title: 'File terlalu besar' });
    return;
  }

  files[slot] = file;
  filePreviews[slot] = {
    name: file.name,
    size: file.size,
    type: file.type,
  };

  if (slot === 'credit_note') validationErrors.credit_note = '';
  if (slot === 'agreement') validationErrors.agreement = '';
  if (slot === 'ktp_npwp') validationErrors.ktp_npwp = '';

  clearDocumentAnalysis(DOCUMENT_SLOTS.find(item => item.slot === slot)?.docKey);
}

function removeFile(slot) {
  files[slot] = null;
  filePreviews[slot] = null;
  isScanningDoc[slot] = false;

  if (slot === 'credit_note' && cnFileInputRef.value) cnFileInputRef.value.value = '';
  if (slot === 'agreement' && agrFileInputRef.value) agrFileInputRef.value.value = '';
  if (slot === 'tax_invoice' && taxFileInputRef.value) taxFileInputRef.value.value = '';
  if (slot === 'ktp_npwp' && ktpNpwpFileInputRef.value) ktpNpwpFileInputRef.value.value = '';

  clearDocumentAnalysis(DOCUMENT_SLOTS.find(item => item.slot === slot)?.docKey);
}


function validateField(field) {
  if (field === 'id_real') {
    const val = form.id_real.trim();
    if (!val) {
      validationErrors.id_real = 'Pertanyaan ini wajib diisi';
    } else if (val === '-' || /^[-_\s]+$/.test(val)) {
      validationErrors.id_real = 'ID dealer wajib diisi dan tidak boleh hanya berisi tanda hubung (-)';
    } else {
      validationErrors.id_real = '';
    }
  }

  if (field === 'dealer_name') {
    if (!form.dealer_name.trim()) {
      validationErrors.dealer_name = 'Pertanyaan ini wajib diisi';
    } else {
      validationErrors.dealer_name = '';
    }
  }
}

function validateAllFields() {
  let isValid = true;

  if (isUnifiedCompanyBrand.value && !selectedCompanySlug.value) {
    validationErrors.company = 'Pilih badan usaha (PT MSI atau CV TOP) terlebih dahulu';
    isValid = false;
  } else {
    validationErrors.company = '';
  }

  const hasProgramSelected = isMsiCompany.value
    ? (form.auto_detect_programs || form.program_names.length > 0 || !!form.program_name.trim())
    : !!form.program_name.trim();

  if (!hasProgramSelected) {
    validationErrors.program_name = 'Pertanyaan ini wajib diisi';
    isValid = false;
  } else {
    validationErrors.program_name = '';
  }

  if (!form.region.trim()) {
    validationErrors.region = 'Pertanyaan ini wajib diisi';
    isValid = false;
  } else {
    validationErrors.region = '';
  }

  const idVal = form.id_real.trim();
  if (!idVal) {
    validationErrors.id_real = 'Pertanyaan ini wajib diisi';
    isValid = false;
  } else if (idVal === '-' || /^[-_\s]+$/.test(idVal)) {
    validationErrors.id_real = 'ID dealer wajib diisi dan tidak boleh hanya berisi tanda hubung (-)';
    isValid = false;
  } else {
    validationErrors.id_real = '';
  }

  if (!form.dealer_name.trim()) {
    validationErrors.dealer_name = 'Pertanyaan ini wajib diisi';
    isValid = false;
  } else {
    validationErrors.dealer_name = '';
  }

  if (!form.sales_name.trim()) {
    validationErrors.sales_name = 'Pertanyaan ini wajib diisi';
    isValid = false;
  } else {
    validationErrors.sales_name = '';
  }

  // Email wajib bila toko belum punya email di Master Dealer; bila diisi harus berformat email
  const emailVal = form.email.trim();
  if (!emailVal && emailRequired.value) {
    validationErrors.email = 'Pertanyaan ini wajib diisi';
    isValid = false;
  } else if (emailVal && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailVal)) {
    validationErrors.email = 'Format email tidak valid, contoh: toko@gmail.com';
    isValid = false;
  } else {
    validationErrors.email = '';
  }

  if (!files.credit_note) {
    validationErrors.credit_note = 'Dokumen Credit Note/Invoice wajib diunggah.';
    isValid = false;
  } else {
    validationErrors.credit_note = '';
  }

  if (!isMsiCompany.value && !files.agreement && !usesMasterAgreement.value) {
    validationErrors.agreement = 'Dokumen Agreement wajib diunggah.';
    isValid = false;
  } else {
    validationErrors.agreement = '';
  }

  if (isMsiCompany.value) {
    if (!['potong', 'transfer'].includes(form.settlement_method)) {
      validationErrors.settlement_method = 'Pilih metode pencairan klaim (Potong atau Transfer).';
      isValid = false;
    } else {
      validationErrors.settlement_method = '';
    }

    if (form.settlement_method === 'transfer') {
      if (!form.bank.trim()) {
        validationErrors.bank = 'Nama bank wajib diisi.';
        isValid = false;
      } else {
        validationErrors.bank = '';
      }

      const norekDigits = form.norek.replace(/\D/g, '');
      if (!form.norek.trim()) {
        validationErrors.norek = 'No. rekening wajib diisi.';
        isValid = false;
      } else if (!/^[\d\s.\-]+$/.test(form.norek.trim()) || norekDigits.length < 5) {
        validationErrors.norek = 'No. rekening minimal 5 angka.';
        isValid = false;
      } else {
        validationErrors.norek = '';
      }

      if (!form.namrek.trim()) {
        validationErrors.namrek = 'Nama pemilik rekening wajib diisi.';
        isValid = false;
      } else {
        validationErrors.namrek = '';
      }

      if (isKtpNpwpRequired.value && !files.ktp_npwp) {
        validationErrors.ktp_npwp = 'Foto KTP atau NPWP pemilik rekening wajib diunggah.';
        isValid = false;
      } else {
        validationErrors.ktp_npwp = '';
      }
    }
  }

  return isValid;
}

// Form Submission with Strict Pre-Validation & Error Alert Modal
async function handleSubmit() {
  if (!validateAllFields()) {
    const firstError = Object.values(validationErrors).find(e => !!e);
    if (firstError) {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }
    return;
  }

  // Cek file sama/digabung lebih dulu (tanpa AI)
  if (files.credit_note && files.agreement && files.credit_note.name === files.agreement.name && files.credit_note.size === files.agreement.size) {
    isSubmitting.value = false;
    openValidationModal({
      title: 'Dokumen Tidak Boleh Digabung',
      message: 'File yang diunggah untuk Credit Note dan Agreement sama persis. Dokumen tidak boleh digabung menjadi satu file!',
      details: [
        'File Credit Note dan Agreement harus terpisah.',
        'Slot Credit Note: Khusus dokumen Credit Note saja.',
        'Slot Agreement: Khusus dokumen Agreement saja.',
        'Silakan pisahkan file dan unggah dokumen yang sesuai pada masing-masing slot.',
      ],
    });
    return;
  }
  if (files.credit_note && files.tax_invoice && files.credit_note.name === files.tax_invoice.name && files.credit_note.size === files.tax_invoice.size) {
    isSubmitting.value = false;
    openValidationModal({
      title: 'Dokumen Tidak Boleh Digabung',
      message: 'File yang diunggah untuk Credit Note dan Faktur Pajak sama persis. Dokumen tidak boleh digabung!',
      details: [
        'Slot Credit Note: Khusus dokumen Credit Note saja.',
        'Slot Faktur Pajak: Khusus dokumen Faktur Pajak saja.',
        'Silakan pisahkan file dan unggah dokumen yang sesuai.',
      ],
    });
    return;
  }
  if (files.agreement && files.tax_invoice && files.agreement.name === files.tax_invoice.name && files.agreement.size === files.tax_invoice.size) {
    isSubmitting.value = false;
    openValidationModal({
      title: 'Dokumen Tidak Boleh Digabung',
      message: 'File yang diunggah untuk Agreement dan Faktur Pajak sama persis. Dokumen tidak boleh digabung!',
      details: [
        'Slot Agreement: Khusus dokumen Agreement saja.',
        'Slot Faktur Pajak: Khusus dokumen Faktur Pajak saja.',
        'Silakan pisahkan file dan unggah dokumen yang sesuai.',
      ],
    });
    return;
  }

  if (showMsiDealerNota.value && files.dealer_credit_notes.length > 0) {
    const duplicateWithOtherSlot = files.dealer_credit_notes.find(nota =>
      [files.credit_note, files.agreement, files.tax_invoice].some(
        other => other && nota.name === other.name && nota.size === other.size
      )
    );
    if (duplicateWithOtherSlot) {
      isSubmitting.value = false;
      openValidationModal({
        title: 'File Invoice Toko Sama',
        message: `File "${duplicateWithOtherSlot.name}" sama persis dengan dokumen di slot lain. Silakan unggah dokumen invoice toko yang berbeda.`,
        details: [],
      });
      return;
    }
  }

  isSubmitting.value = true;
  submitProgressText.value = 'Memeriksa kelayakan dokumen...';

  // Always pre-validate documents before final submit
  const preValData = new FormData();
  preValData.append('program_name', form.program_name.trim());
  if (isMsiCompany.value) {
    preValData.append('auto_detect_programs', form.auto_detect_programs ? '1' : '0');
    form.program_names.forEach(p => preValData.append('program_names[]', p));
  }
  preValData.append('region', form.region.trim());
  preValData.append('id_real', form.id_real.trim());
  if (form.kode_bt) preValData.append('kode_bt', form.kode_bt);
  preValData.append('dealer_name', form.dealer_name.trim());
  preValData.append('sales_name', form.sales_name.trim());
  if (form.whatsapp) preValData.append('whatsapp', form.whatsapp.trim());
  preValData.append('is_pkp', form.is_pkp ? '1' : '0');

  if (files.credit_note) preValData.append('credit_note_file', files.credit_note);
  if (showMsiDealerNota.value && files.dealer_credit_notes.length > 0) {
    files.dealer_credit_notes.forEach(notaFile => preValData.append('dealer_credit_note_files[]', notaFile));
  }
  if (files.agreement) preValData.append('agreement_file', files.agreement);
  if (files.tax_invoice) preValData.append('tax_invoice_file', files.tax_invoice);

  let preValResult = null;
  try {
    const checkRes = await axios.post('/api/program-submissions/pre-validate', preValData, {
      headers: { ...companyRequestHeaders(), 'Content-Type': 'multipart/form-data' },
    });
    if (checkRes.data?.success && checkRes.data.data) {
      preValResult = checkRes.data.data;
      aiAnalysis.hasScanned = true;
      aiAnalysis.isClean = !!preValResult.is_clean;
      aiAnalysis.hasSwapped = !!preValResult.has_swapped;
      aiAnalysis.hasMerged = !!preValResult.has_merged;
      aiAnalysis.hasInvalid = !!preValResult.has_invalid;
      aiAnalysis.swapDetails = preValResult.swap_details || {};
      aiAnalysis.cekDokumen = preValResult.cek_dokumen || '';
      aiAnalysis.statusPurchase = preValResult.status_potong_purchase || '';
      aiAnalysis.keterangan = preValResult.keterangan || '';
      aiAnalysis.docValidation = preValResult.doc_validation || {};
      aiAnalysis.financial = preValResult.financial || {};
      aiAnalysis.extractedDealerName = preValResult.dealer_name || '';
      aiAnalysis.dealerMismatch = !!preValResult.dealer_mismatch;
      aiAnalysis.extractedCnProgramName = preValResult.cn_program_name || '';
      aiAnalysis.cnProgramMismatch = !!preValResult.cn_program_mismatch;
      aiAnalysis.cnItems = Array.isArray(preValResult.cn_items) ? preValResult.cn_items : [];
      aiAnalysis.dpProgramName = preValResult.dp_program_name || '';
      aiAnalysis.dpProgramMismatch = !!preValResult.dp_program_mismatch;
      aiAnalysis.fakturMismatch = !!preValResult.faktur_mismatch;
      aiAnalysis.fakturComparison = preValResult.faktur_comparison || null;
      aiAnalysis.isRefundNoFaktur = !!preValResult.is_refund_no_faktur;

      // Auto-adopt dealer name if user entered '-'
      if (preValResult.dealer_name && (!form.dealer_name.trim() || form.dealer_name.trim() === '-')) {
        form.dealer_name = preValResult.dealer_name;
        isAutoFilledDealer.value = true;
        aiAnalysis.dealerMismatch = false;
        preValResult.dealer_mismatch = false;
      }

      // Sanitize minor typos in submit flow (e.g. NEWCOO CELL vs NEWCO CELL)
      if (preValResult.dealer_name && form.dealer_name.trim() && form.dealer_name.trim() !== '-') {
        if (isDealerNameSimilar(form.dealer_name, preValResult.dealer_name)) {
          aiAnalysis.dealerMismatch = false;
          preValResult.dealer_mismatch = false;
          if (aiAnalysis.docValidation?.cn?.status === 'invalid' && !aiAnalysis.cnProgramMismatch) {
            const cnMsg = (aiAnalysis.docValidation.cn.message || '').toLowerCase();
            const isSignatureOrStampError = cnMsg.includes('tanda tangan') || cnMsg.includes('ttd') || cnMsg.includes('cap') || cnMsg.includes('stempel');
            if (!isSignatureOrStampError && (cnMsg.includes('dealer') || cnMsg.includes('berbeda') || cnMsg.includes('nama'))) {
              aiAnalysis.docValidation.cn.status = 'valid';
              aiAnalysis.docValidation.cn.message = 'Dokumen Credit Note terverifikasi.';
            }
          }
        }
      }
    }
  } catch (err) {
    // If pre-validation endpoint failed network-wise, backend submitForm will still validate
  }

  // Ada yang perlu diperbaiki (dokumen tertukar/digabung/tidak sesuai, nama dealer/program berbeda): tampilkan di Hasil Pemeriksaan
  if (hasAnalysisIssues.value) {
    isSubmitting.value = false;
    scrollToAnalysis();
    return;
  }

  // 3. Documents are verified clean - Proceed to submit
  submitProgressText.value = 'Mengirim formulir...';
  const formData = new FormData();
  formData.append('program_name', form.program_name.trim());
  if (isMsiCompany.value) {
    formData.append('auto_detect_programs', form.auto_detect_programs ? '1' : '0');
    form.program_names.forEach(p => formData.append('program_names[]', p));
  }
  formData.append('region', form.region.trim());
  formData.append('id_real', form.id_real.trim());
  if (form.kode_bt) formData.append('kode_bt', form.kode_bt);
  formData.append('dealer_name', form.dealer_name.trim());
  formData.append('sales_name', form.sales_name.trim());
  if (form.whatsapp) formData.append('whatsapp', form.whatsapp.trim());
  if (form.email.trim()) formData.append('email', form.email.trim());
  formData.append('is_pkp', form.is_pkp ? '1' : '0');

  if (files.credit_note) formData.append('credit_note_file', files.credit_note);
  if (showMsiDealerNota.value && files.dealer_credit_notes.length > 0) {
    files.dealer_credit_notes.forEach(notaFile => formData.append('dealer_credit_note_files[]', notaFile));
  }
  if (files.agreement) formData.append('agreement_file', files.agreement);
  if (files.tax_invoice) formData.append('tax_invoice_file', files.tax_invoice);

  if (isMsiCompany.value && form.settlement_method) {
    formData.append('settlement_method', form.settlement_method);
    if (form.settlement_method === 'transfer') {
      formData.append('bank', form.bank.trim());
      formData.append('norek', form.norek.trim());
      formData.append('namrek', form.namrek.trim());
      if (files.ktp_npwp) formData.append('ktp_npwp_file', files.ktp_npwp);
    }
  }

  if (showMsiDealerNota.value && files.credit_note && files.dealer_credit_notes.length > 0) {
    try {
      submitProgressText.value = 'Menggabungkan Dokumen CN & Invoice Toko...';
      const safeDealer = (form.dealer_name || 'DEALER').replace(/[^a-zA-Z0-9]+/g, '_').replace(/^_+|_+$/g, '') || 'DEALER';
      const mergedPrefix = dealerTaxStatus.value?.isPkp ? 'CN_PKP' : 'CN_TOKO';
      const combinedPdf = await mergeDocumentsToPdf(
        [files.credit_note, ...files.dealer_credit_notes],
        `${mergedPrefix}_${safeDealer}.pdf`
      );
      if (combinedPdf.size > 30 * 1024 * 1024) {
        isSubmitting.value = false;
        openValidationModal({
          title: 'Ukuran File Gabungan Terlalu Besar',
          message: 'Total ukuran PDF gabungan Invoice MSI + Invoice Toko melebihi 30 MB. Harap perkecil ukuran gambar atau PDF terlebih dahulu.',
          details: [],
        });
        return;
      }
      formData.append('merged_credit_note_file', combinedPdf);
      formData.append('dealer_credit_notes_count', String(files.dealer_credit_notes.length));
      submitProgressText.value = 'Mengirim formulir...';
    } catch (mergeErr) {
      isSubmitting.value = false;
      openValidationModal({
        title: 'Gagal Menggabungkan Dokumen CN & Invoice Toko',
        message: mergeErr?.message || 'Tidak dapat menggabungkan Dokumen CN dengan Invoice Toko menjadi 1 PDF.',
        details: [],
      });
      return;
    }
  }

  try {
    const res = await axios.post('/api/program-submissions/submit-form', formData, {
      headers: { ...companyRequestHeaders(), 'Content-Type': 'multipart/form-data' },
    });

    if (res.data?.success) {
      submittedData.value = res.data.submission;
      submittedSpreadSummary.value = isMsiCompany.value ? {
        spreadCount: Number(res.data.spread_count || 1),
        matchedCount: Number(res.data.matched_count || 0),
        submissions: Array.isArray(res.data.submissions) ? res.data.submissions : [],
        settlementMethod: form.settlement_method,
      } : null;
      isSubmitted.value = true;
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } else {
      openValidationModal({
        title: 'Pengiriman Gagal',
        message: res.data?.message || 'Gagal mengirim formulir.',
        details: [],
      });
    }
  } catch (e) {
    const msg = e.response?.data?.message || 'Terjadi kesalahan saat mengirim formulir.';
    openValidationModal({
      title: 'Dokumen Belum Sesuai',
      message: msg,
      details: [],
    });
  } finally {
    isSubmitting.value = false;
  }
}

async function handleClearForm() {
  if (await confirmAction({ title: 'Kosongkan formulir?', message: 'Semua isian dan dokumen yang dipilih akan dihapus.', confirmText: 'Ya, Kosongkan' })) {
    form.program_name = '';
    form.program_names = [];
    form.auto_detect_programs = false;
    form.region = '';
    form.id_real = '';
    form.dealer_name = '';
    applyMasterDealerTax(null);
    form.sales_name = '';
    form.sales_custom = '';
    form.whatsapp = '';
    form.email = '';
    form.settlement_method = '';
    form.bank = '';
    bankCustomInput.value = '';
    bankSearchQuery.value = '';
    isCustomBank.value = false;
    isBankDropdownOpen.value = false;
    form.norek = '';
    form.namrek = '';

    files.credit_note = null;
    files.dealer_credit_notes = [];
    files.agreement = null;
    files.tax_invoice = null;
    files.ktp_npwp = null;
    if (dealerCnFileInputRef.value) dealerCnFileInputRef.value.value = '';
    if (ktpNpwpFileInputRef.value) ktpNpwpFileInputRef.value.value = '';

    filePreviews.credit_note = null;
    filePreviews.agreement = null;
    filePreviews.tax_invoice = null;
    filePreviews.ktp_npwp = null;

    Object.keys(validationErrors).forEach(k => validationErrors[k] = '');
    isAutoFilledDealer.value = false;
    isAutoFilledSales.value = false;
    aiAnalysis.hasScanned = false;
    aiAnalysis.docValidation = null;
    aiAnalysis.hasSwapped = false;
    aiAnalysis.hasInvalid = false;
    aiAnalysis.dealerMismatch = false;
    aiAnalysis.extractedDealerName = '';
    aiAnalysis.extractedCnProgramName = '';
    aiAnalysis.cnItems = [];
    aiAnalysis.dpProgramName = '';
    aiAnalysis.dpProgramMismatch = false;
    aiAnalysis.fakturMismatch = false;
    aiAnalysis.fakturComparison = null;
    aiAnalysis.isRefundNoFaktur = false;
    isScanningDoc.credit_note = false;
    isScanningDoc.agreement = false;
    isScanningDoc.tax_invoice = false;
  }
}

function resetFormToSubmitAnother() {
  handleClearForm();
  isSubmitted.value = false;
  submittedData.value = null;
  submittedSpreadSummary.value = null;
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Helpers
function formatFileSize(bytes) {
  if (!bytes) return '0 B';
  if (bytes < 1024) return bytes + ' B';
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
  return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
}

function formatNumber(num) {
  if (num === null || num === undefined) return '0';
  return new Intl.NumberFormat('id-ID').format(Math.round(num));
}

function isDealerNameSimilar(a, b) {
  if (!a || !b) return true;
  const cleanA = a.toLowerCase().replace(/[^a-z0-9]/g, '');
  const cleanB = b.toLowerCase().replace(/[^a-z0-9]/g, '');
  if (!cleanA || !cleanB || cleanA === '-' || cleanB === '-') return true;
  if (cleanA === cleanB || cleanA.includes(cleanB) || cleanB.includes(cleanA)) return true;

  // Collapse consecutive duplicate characters (e.g. newcoo -> newco)
  const collapseA = cleanA.replace(/(.)\1+/g, '$1');
  const collapseB = cleanB.replace(/(.)\1+/g, '$1');
  if (collapseA === collapseB || collapseA.includes(collapseB) || collapseB.includes(collapseA)) return true;

  // Strip generic corporate / store words
  const stripWords = (s) => s.toLowerCase().replace(/\b(pt|cv|ud|toko|cell|cellular|selular|store|phone|telemarketing|cirebon)\b/g, '').replace(/[^a-z0-9]/g, '');
  const coreA = stripWords(a);
  const coreB = stripWords(b);
  if (coreA && coreB) {
    if (coreA === coreB || coreA.includes(coreB) || coreB.includes(coreA)) return true;
    const collapseCoreA = coreA.replace(/(.)\1+/g, '$1');
    const collapseCoreB = coreB.replace(/(.)\1+/g, '$1');
    if (collapseCoreA === collapseCoreB || collapseCoreA.includes(collapseCoreB) || collapseCoreB.includes(collapseCoreA)) return true;
    if (Math.min(coreA.length, coreB.length) >= 3 && Math.abs(coreA.length - coreB.length) <= 2) {
      let diff = 0;
      for (let i = 0; i < Math.min(coreA.length, coreB.length); i++) {
        if (coreA[i] !== coreB[i]) diff++;
      }
      if (diff <= 2) return true;
    }
  }
  return false;
}

</script>

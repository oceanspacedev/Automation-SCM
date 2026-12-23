<template>
  <div class="space-y-4">
    <!-- Breadcrumbs -->
    <div class="flex items-center gap-1.5 text-xs text-gray-500 font-medium">
      <span>Master Data</span>
      <ChevronRightIcon class="w-3.5 h-3.5 text-gray-400" />
      <span class="text-gray-800">Master Telemarketing</span>
    </div>

    <BrandTabs v-if="isMsi" />

    <!-- Header Page -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-gray-950">Master Telemarketing{{ isMsi ? ` ${brand.name}` : '' }}</h1>
        <p class="text-xs text-gray-500 mt-0.5">
          {{ isMsi
            ? `Kontak WhatsApp telemarketing ${brand.name} per region. Perubahan otomatis menyinkronkan Master Dealer, Data Program aktif, dan akun User Telemarketing.`
            : 'Kontak WhatsApp telemarketing per region. Perubahan otomatis menyinkronkan Master Dealer, Data Program aktif, dan akun User Telemarketing.' }}
        </p>
      </div>

      <div class="grid sm:flex sm:items-center gap-2" :class="canCreate ? 'grid-cols-3' : 'grid-cols-1'">
        <button
          type="button"
          @click="downloadExport('/api/telemarketing-masters/export', { search: searchQuery })"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span class="sm:hidden">Export</span><span class="hidden sm:inline">Export Excel</span>
        </button>
        <button
          v-if="canCreate"
          type="button"
          @click="openImportModal"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span class="sm:hidden">Import</span><span class="hidden sm:inline">Import Excel</span>
        </button>
        <button
          v-if="canCreate && freeRegions.length"
          type="button"
          @click="openCreateModal"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-xs font-medium text-gray-700 shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span>Tambah Telemarketing</span>
        </button>
      </div>
    </div>

    <p v-if="!isLoading && regionsWithoutContact.length" class="text-xs text-amber-700">
      Region belum memiliki Telemarketing aktif ({{ regionsWithoutContact.length }}): {{ regionsWithoutContact.join(', ') }}.
    </p>

    <!-- Table Card -->
    <div class="rounded-xl border border-gray-200 bg-white shadow-xs overflow-hidden">
      <div class="p-3 sm:px-4 border-b border-gray-200 flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div class="text-xs text-gray-600 font-medium">
          <span>Total: {{ filteredContacts.length }} data</span>
        </div>

        <div class="relative w-full sm:w-64">
          <SearchIcon class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
          <input
            type="text"
            v-model="searchQuery"
            placeholder="Cari region, nama, no. WA..."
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

      <!-- Mobile cards -->
      <div class="md:hidden">
        <p v-if="isLoading" class="py-8 text-center text-xs text-gray-500">Memuat data...</p>
        <p v-else-if="filteredContacts.length === 0" class="py-8 px-4 text-center text-xs text-gray-500">Tidak ada data Telemarketing.</p>
        <ul v-else class="divide-y divide-gray-100">
          <li v-for="c in filteredContacts" :key="c.id" class="p-4 space-y-2 text-xs text-gray-700">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <p class="text-sm font-medium text-gray-900 break-words">{{ c.region }}</p>
                <p class="text-[11px] text-gray-500">{{ c.dealer_count ?? 0 }} dealer</p>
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
            <div class="flex items-end justify-between gap-3">
              <p class="min-w-0 text-gray-500 break-words">{{ c.name }} · {{ formatPhone(c.whatsapp) }}</p>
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

      <!-- Desktop table -->
      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-xs text-gray-900 border-collapse">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
              <th scope="col" class="py-2.5 px-3 text-center w-12 border-r border-gray-200">No</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Region</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Nama Telemarketing</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">No. WhatsApp</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-gray-200 w-24">Dealer</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-gray-200 w-24">Status</th>
              <th v-if="canEdit || canDelete" scope="col" class="py-2.5 px-3 text-center w-28">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="isLoading" class="text-center">
              <td :colspan="(canEdit || canDelete) ? 7 : 6" class="py-10 text-gray-500">Memuat data...</td>
            </tr>
            <tr v-else-if="filteredContacts.length === 0" class="text-center">
              <td :colspan="(canEdit || canDelete) ? 7 : 6" class="py-10 text-gray-500">Tidak ada data Telemarketing.</td>
            </tr>
            <tr v-else v-for="(c, index) in filteredContacts" :key="c.id" class="hover:bg-gray-50/70 text-gray-800">
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-600">{{ index + 1 }}</td>
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap font-medium text-gray-950">{{ c.region }}</td>
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">{{ c.name }}</td>
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700 tabular-nums">{{ formatPhone(c.whatsapp) }}</td>
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-600 tabular-nums">{{ c.dealer_count ?? 0 }}</td>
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
                    title="Edit Telemarketing"
                  >
                    <PencilIcon class="w-3.5 h-3.5" />
                  </button>
                  <button
                    v-if="canDelete"
                    type="button"
                    @click="contactToDelete = c"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-gray-400 hover:text-red-600 hover:bg-red-50 transition cursor-pointer"
                    title="Hapus Telemarketing"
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
    <div v-if="isModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs">
      <div class="bg-white rounded-xl max-w-sm w-full p-5 shadow-xl border border-gray-200 space-y-4">
        <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
          <h3 class="text-sm font-bold text-gray-950">{{ formData.id ? 'Edit Telemarketing' : 'Tambah Telemarketing' }}</h3>
          <button type="button" @click="isModalOpen = false" class="text-gray-400 hover:text-gray-600 cursor-pointer">
            <XIcon class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="submitForm" class="space-y-3.5 text-xs">
          <div>
            <label class="block font-medium text-gray-900 mb-1">Region <span class="text-rose-500">*</span></label>
            <select
              v-model="formData.region"
              required
              class="w-full h-9 px-3 rounded-lg border border-gray-300 bg-white text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer"
            >
              <option value="" disabled>Pilih region</option>
              <option v-for="option in modalRegionOptions" :key="option.name" :value="option.name" :disabled="option.taken">
                {{ option.name }}{{ option.taken ? ' (sudah ada)' : '' }}
              </option>
            </select>
          </div>

          <div>
            <label class="block font-medium text-gray-900 mb-1">Nama Telemarketing <span class="text-rose-500">*</span></label>
            <input
              type="text"
              v-model="formData.name"
              required
              placeholder="cth: TRIA LESTARI"
              class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
            />
          </div>

          <div>
            <label class="block font-medium text-gray-900 mb-1">No. WhatsApp <span class="text-rose-500">*</span></label>
            <input
              type="tel"
              v-model="formData.whatsapp"
              required
              placeholder="cth: 081234567890"
              class="w-full h-9 px-3 rounded-lg border border-gray-300 text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900"
            />
          </div>

          <div class="flex items-center gap-2">
            <input
              type="checkbox"
              id="tele_is_active"
              v-model="formData.is_active"
              class="w-4 h-4 rounded border-gray-300 text-gray-900 focus:ring-0 cursor-pointer"
            />
            <label for="tele_is_active" class="text-xs text-gray-800 cursor-pointer select-none">
              Aktif &amp; sinkronkan ke seluruh dealer region ini
            </label>
          </div>

          <p class="text-[11px] text-gray-500 leading-relaxed">
            Saat disimpan, nama &amp; nomor WA otomatis masuk ke semua Dealer dan Data Program aktif di region ini, serta membuat/memperbarui akun User Telemarketing.
          </p>

          <p v-if="errorMessage" class="text-[11px] text-red-600">{{ errorMessage }}</p>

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
              {{ isSaving ? 'Menyimpan...' : 'Simpan' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Modal Import Excel -->
    <div v-if="isImportModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs" @click.self="!isImporting && (isImportModalOpen = false)">
      <div class="bg-white rounded-xl max-w-md w-full p-5 shadow-xl border border-gray-200 space-y-4">
        <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
          <div>
            <h3 class="text-sm font-bold text-gray-950">Import Master Telemarketing</h3>
            <p class="text-[11px] text-gray-500 mt-0.5">Kolom: REGION, NAMA TELEMARKETING, NO WHATSAPP, STATUS (opsional).</p>
          </div>
          <button type="button" @click="isImportModalOpen = false" :disabled="isImporting" class="text-gray-400 hover:text-gray-600 cursor-pointer disabled:opacity-50">
            <XIcon class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="submitImport" class="space-y-3.5 text-xs">
          <input
            ref="importFileInput"
            type="file"
            accept=".xlsx,.xls,.csv"
            class="hidden"
            @change="onImportFilePicked($event.target.files)"
          />

          <div
            v-if="!importFile"
            @click="importFileInput?.click()"
            class="border-2 border-dashed border-gray-200 hover:border-gray-400 bg-gray-50/50 rounded-xl p-5 text-center cursor-pointer transition"
          >
            <p class="font-medium text-gray-800">Klik untuk memilih file Excel</p>
            <p class="text-[11px] text-gray-400 mt-0.5">.xlsx, .xls, atau .csv</p>
          </div>

          <div v-else class="flex items-center justify-between gap-2 p-3 rounded-lg border border-gray-200">
            <span class="font-medium text-gray-900 truncate">{{ importFile.name }}</span>
            <button type="button" @click="importFile = null" :disabled="isImporting" class="text-gray-400 hover:text-rose-600 cursor-pointer">
              <XIcon class="w-4 h-4" />
            </button>
          </div>

          <p class="text-[11px] text-gray-500 leading-relaxed">
            Setiap baris otomatis memperbarui Dealer &amp; Data Program aktif di region tersebut serta akun User Telemarketing.
          </p>

          <p v-if="importError" class="text-[11px] text-red-600">{{ importError }}</p>

          <div class="pt-3 flex items-center justify-end gap-2 border-t border-gray-100">
            <button
              type="button"
              @click="isImportModalOpen = false"
              :disabled="isImporting"
              class="h-8 px-3 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 text-xs font-medium cursor-pointer disabled:opacity-50"
            >
              Batal
            </button>
            <button
              type="submit"
              :disabled="!importFile || isImporting"
              class="h-8 px-4 rounded-lg bg-gray-900 hover:bg-gray-800 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
            >
              {{ isImporting ? 'Mengimport...' : 'Import Sekarang' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Modal Hapus -->
    <div v-if="contactToDelete" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs">
      <div class="bg-white rounded-xl max-w-sm w-full p-5 shadow-lg border border-gray-200 space-y-3">
        <h3 class="text-sm font-bold text-gray-950">Hapus Telemarketing</h3>
        <p class="text-xs text-gray-600">
          Hapus kontak Telemarketing <strong class="text-gray-900">{{ contactToDelete.name }}</strong> untuk region
          <strong class="text-gray-900">{{ contactToDelete.region }}</strong>?
        </p>
        <div class="flex items-center justify-end gap-2 pt-2">
          <button
            v-if="canDelete"
            type="button"
            @click="contactToDelete = null"
            class="h-8 px-3 rounded-lg border border-gray-300 hover:bg-gray-50 text-xs font-medium text-gray-700 cursor-pointer"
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
import { ref, reactive, computed, onMounted, watch } from 'vue';
import { useRoute } from 'vue-router';
import axios from 'axios';
import BrandTabs from '@/components/BrandTabs.vue';
import { notify } from '@/composables/useNotify';
import { useAuth } from '@/composables/useAuth';
import { useAutoRefresh } from '@/composables/useAutoRefresh';
import { useBrands } from '@/composables/useBrands';
import { companySlug } from '@/composables/useCompany';
import { downloadExport } from '@/lib/download';
import {
  ChevronRight as ChevronRightIcon,
  Search as SearchIcon,
  X as XIcon,
  Pencil as PencilIcon,
  Trash2 as Trash2Icon,
} from 'lucide-vue-next';

const isMsi = companySlug === 'msi';
const route = useRoute();
const { brand } = useBrands();
const { canEdit, canCreate, canDelete } = useAuth();

const contacts = ref([]);
const regions = ref([]);
const isLoading = ref(false);
const searchQuery = ref('');

const isModalOpen = ref(false);
const isSaving = ref(false);
const errorMessage = ref('');
const isImportModalOpen = ref(false);
const importFileInput = ref(null);
const importFile = ref(null);
const isImporting = ref(false);
const importError = ref('');
const contactToDelete = ref(null);
const isDeleting = ref(false);

const formData = reactive({
  id: null,
  region: '',
  name: '',
  whatsapp: '',
  is_active: true,
});

const formatPhone = (phone) => {
  let digits = String(phone || '').replace(/\D/g, '');
  if (!digits) return '-';
  if (digits.startsWith('0')) digits = `62${digits.slice(1)}`;
  return `+${digits}`;
};

const filteredContacts = computed(() => {
  const q = searchQuery.value.trim().toLowerCase();
  if (!q) return contacts.value;
  return contacts.value.filter((c) => [c.region, c.name, c.whatsapp].some((v) => (v || '').toLowerCase().includes(q)));
});

const regionsWithoutContact = computed(() => {
  const covered = new Set(contacts.value.filter((c) => c.is_active).map((c) => c.region));
  return regions.value.filter((region) => !covered.has(region));
});

const modalRegionOptions = computed(() => {
  const taken = new Set(contacts.value.filter((c) => c.id !== formData.id).map((c) => c.region));
  const list = [...new Set([...regions.value, ...(formData.region ? [formData.region] : [])])].sort();
  return list.map((name) => ({ name, taken: taken.has(name) }));
});

const freeRegions = computed(() => {
  const taken = new Set(contacts.value.map((c) => c.region));
  return regions.value.filter((name) => !taken.has(name));
});

const fetchData = async () => {
  isLoading.value = true;
  try {
    const res = await axios.get('/api/telemarketing-masters');
    contacts.value = res.data?.data || [];
    regions.value = res.data?.regions || [];
  } catch (err) {
    console.error('Failed to fetch telemarketing contacts:', err);
  } finally {
    isLoading.value = false;
  }
};

useAutoRefresh(async () => {
  const res = await axios.get('/api/telemarketing-masters');
  contacts.value = res.data?.data || [];
  regions.value = res.data?.regions || [];
}, {
  isPaused: () => isLoading.value || isModalOpen.value || isImportModalOpen.value || contactToDelete.value !== null || isSaving.value || isImporting.value || isDeleting.value,
});

const openImportModal = () => {
  if (!canCreate.value) return;
  importFile.value = null;
  importError.value = '';
  isImportModalOpen.value = true;
};

const onImportFilePicked = (files) => {
  if (files?.length) {
    importFile.value = files[0];
    importError.value = '';
  }
};

const submitImport = async () => {
  if (!canCreate.value || !importFile.value) return;
  isImporting.value = true;
  importError.value = '';
  try {
    const form = new FormData();
    form.append('file', importFile.value);
    const res = await axios.post('/api/telemarketing-masters/import', form, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    notify.success(res.data?.message || 'Import Master Telemarketing berhasil.');
    isImportModalOpen.value = false;
    fetchData();
  } catch (err) {
    importError.value = err.response?.data?.message || 'Gagal mengimport file.';
  } finally {
    isImporting.value = false;
  }
};

const openCreateModal = () => {
  if (!canCreate.value) return;
  formData.id = null;
  formData.region = freeRegions.value[0] || '';
  formData.name = '';
  formData.whatsapp = '';
  formData.is_active = true;
  errorMessage.value = '';
  isModalOpen.value = true;
};

const openEditModal = (c) => {
  if (!canEdit.value) return;
  formData.id = c.id;
  formData.region = c.region;
  formData.name = c.name;
  formData.whatsapp = c.whatsapp;
  formData.is_active = c.is_active !== false;
  errorMessage.value = '';
  isModalOpen.value = true;
};

const submitForm = async () => {
  const isEditing = Boolean(formData.id);
  if (!(isEditing ? canEdit.value : canCreate.value)) return;
  isSaving.value = true;
  errorMessage.value = '';
  try {
    const payload = {
      region: formData.region,
      name: formData.name,
      whatsapp: formData.whatsapp,
      is_active: formData.is_active,
    };
    const res = isEditing
      ? await axios.put(`/api/telemarketing-masters/${formData.id}`, payload)
      : await axios.post('/api/telemarketing-masters', payload);
    notify.success(res.data?.message || 'Telemarketing berhasil disimpan.');
    isModalOpen.value = false;
    fetchData();
  } catch (err) {
    errorMessage.value = err.response?.data?.message || 'Gagal menyimpan Telemarketing.';
  } finally {
    isSaving.value = false;
  }
};

const toggleStatus = async (c) => {
  if (!canEdit.value) return;
  try {
    const res = await axios.patch(`/api/telemarketing-masters/${c.id}/toggle-status`);
    c.is_active = res.data?.data?.is_active ?? !c.is_active;
    notify.success(res.data?.message || 'Status diperbarui.');
  } catch (err) {
    notify.error('Gagal mengubah status Telemarketing.');
  }
};

const executeDelete = async () => {
  if (!canDelete.value) return;
  isDeleting.value = true;
  try {
    await axios.delete(`/api/telemarketing-masters/${contactToDelete.value.id}`);
    contactToDelete.value = null;
    notify.success('Telemarketing berhasil dihapus.');
    fetchData();
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal menghapus Telemarketing.');
  } finally {
    isDeleting.value = false;
  }
};

watch(
  () => route.params.brand,
  (nextBrand, prevBrand) => {
    if (isMsi && nextBrand !== prevBrand) {
      isModalOpen.value = false;
      isImportModalOpen.value = false;
      contactToDelete.value = null;
      fetchData();
    }
  }
);

onMounted(fetchData);
</script>

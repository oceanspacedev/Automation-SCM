<template>
  <div class="space-y-4 font-sans">
    <!-- Breadcrumbs (Filament style) -->
    <div class="flex items-center gap-1.5 text-xs text-gray-500">
      <span>Riwayat</span>
      <ChevronRightIcon class="w-3.5 h-3.5 text-gray-400" />
      <span class="text-gray-800 font-medium">Riwayat WhatsApp</span>
    </div>

    <!-- Header & Page Actions -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-gray-950">Riwayat WhatsApp</h1>
        <p class="text-xs text-gray-500 mt-0.5">Tracking pengiriman WhatsApp ke dealer/telemarketing serta status masuk dari gateway.</p>
      </div>

      <div class="grid grid-cols-1 sm:flex sm:items-center gap-2">
        <button
          type="button"
          @click="checkStatusBatch"
          :disabled="checkingBatch || logs.length === 0"
          class="h-9 px-3 sm:px-3.5 border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50 text-xs font-medium rounded-lg shadow-2xs transition inline-flex items-center justify-center gap-2 cursor-pointer whitespace-nowrap"
        >
          <RefreshCwIcon class="w-3.5 h-3.5 text-gray-500" :class="checkingBatch && 'animate-spin'" />
          <span>{{ selectedIds.length > 0 ? `Cek Status (${selectedIds.length})` : 'Cek Status Terbaru' }}</span>
        </button>

        <router-link
          to="/invoices"
          class="h-9 px-2 sm:px-3.5 border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 text-xs font-medium rounded-lg shadow-2xs transition inline-flex items-center justify-center gap-2 cursor-pointer whitespace-nowrap"
        >
          <MessageCircleIcon class="hidden sm:block w-4 h-4 text-gray-500" />
          <span>Kirim Invoice Baru</span>
        </router-link>
      </div>
    </div>

    <!-- Feedback Alert -->
    <div
      v-if="alertMessage"
      :class="[
        'px-4 py-3 rounded-xl border text-xs flex items-center justify-between gap-3',
        alertSuccess ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800'
      ]"
    >
      <span>{{ alertMessage }}</span>
      <button type="button" @click="alertMessage = null" class="text-xs font-medium opacity-70 hover:opacity-100 cursor-pointer">Tutup</button>
    </div>

    <!-- Filament Table Container Card -->
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm overflow-hidden">
      <!-- Card Toolbar -->
      <div class="p-3 sm:px-4 sm:py-3.5 border-b border-gray-100 flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div class="flex items-center gap-2 text-xs text-gray-500" :class="selectedIds.length === 0 && 'hidden sm:flex'">
          <span v-if="selectedIds.length > 0" class="font-medium text-gray-900 bg-gray-100 px-2.5 py-0.5 rounded-md">
            {{ selectedIds.length }} terpilih
          </span>
          <span v-else class="text-gray-400 text-xs">
            Daftar log pengiriman WhatsApp (Invoice, Batch Region, & Pengingat Upload)
          </span>
        </div>

        <div class="flex items-center gap-2 self-end sm:self-auto w-full sm:w-auto">
          <div class="relative flex-1 sm:w-64">
            <SearchIcon class="w-4 h-4 text-gray-400 absolute left-3 top-2.5 pointer-events-none" />
            <input
              v-model="filters.search"
              @input="debounceFetch"
              type="text"
              placeholder="Cari invoice, dealer, nomor WA..."
              class="h-9 w-full pl-9 pr-3 text-xs text-gray-900 bg-white border border-gray-300 rounded-lg placeholder:text-gray-400 focus:outline-none focus:ring-1 focus:ring-gray-950 focus:border-gray-950 transition"
            />
          </div>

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
            <PopoverContent class="w-72 p-3 space-y-3" align="end">
              <div class="text-xs font-semibold text-gray-900 border-b border-gray-100 pb-2 flex items-center justify-between">
                <span>Filter Log WhatsApp</span>
                <button
                  v-if="activeFilterCount > 0"
                  @click="resetFilters"
                  class="text-xs font-normal text-rose-600 hover:underline cursor-pointer"
                >
                  Reset
                </button>
              </div>

              <div class="space-y-1">
                <label class="text-xs font-medium text-gray-700">Status</label>
                <select
                  v-model="filters.status"
                  @change="fetchLogs(1)"
                  class="w-full h-8 px-2.5 text-xs rounded-lg border border-gray-300 bg-white text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-950 cursor-pointer"
                >
                  <option value="">Semua Status</option>
                  <option value="sent">Diterima Gateway (Sent)</option>
                  <option value="queued">Antrian Gateway (Queued)</option>
                  <option value="delivered">Masuk WA (Delivered)</option>
                  <option value="read">Dibaca (Read)</option>
                  <option value="failed">Gagal (Failed)</option>
                </select>
              </div>

              <div class="space-y-1">
                <label class="text-xs font-medium text-gray-700">Tanggal Pengiriman</label>
                <input
                  v-model="filters.date"
                  @change="fetchLogs(1)"
                  type="date"
                  class="w-full h-8 px-2.5 text-xs rounded-lg border border-gray-300 bg-white text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-950 cursor-pointer"
                />
              </div>
            </PopoverContent>
          </Popover>
        </div>
      </div>

      <!-- Mobile Card View -->
      <div class="md:hidden">
        <div v-if="loading" class="py-8 text-center text-xs text-gray-500">Memuat data riwayat WhatsApp...</div>
        <div v-else-if="logs.length === 0" class="py-8 text-center text-xs text-gray-500">Belum ada riwayat pengiriman WhatsApp.</div>
        <ul v-else class="divide-y divide-gray-100">
          <li v-for="log in logs" :key="log.id" class="p-4 space-y-2 text-xs text-gray-700">
            <div class="flex items-start justify-between gap-3">
              <router-link :to="`/invoices/${log.invoice_id}`" class="min-w-0">
                <p class="text-sm font-medium text-gray-900 truncate">{{ log.invoice_number || '-' }}</p>
                <p class="mt-0.5 text-gray-500 truncate">{{ log.invoice?.dealer_name || '-' }}</p>
              </router-link>
              <span :class="['inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium border shrink-0', statusBadge(log).classes]">
                {{ statusBadge(log).label }}
              </span>
            </div>

            <p class="text-gray-700 font-mono break-all">Ke {{ log.recipient_phone || '-' }}</p>
            <p v-if="log.provider_error || log.error_message" class="text-[11px] text-rose-600 break-words">
              {{ log.provider_error || log.error_message }}
            </p>

            <div class="flex items-end justify-between gap-3">
              <p class="min-w-0 text-gray-500 break-words">{{ formatDateTimeFilament(log.created_at) }}</p>
              <div class="flex items-center gap-1.5 shrink-0">
                <button
                  type="button"
                  @click="checkSingleStatus(log)"
                  :disabled="checkingId === log.id || (!log.message_id && !log.provider_message_id)"
                  class="h-8 px-2.5 inline-flex items-center rounded-lg border border-gray-300 bg-white text-gray-700 font-medium disabled:opacity-40 cursor-pointer"
                >
                  {{ checkingId === log.id ? '...' : 'Cek' }}
                </button>
                <router-link
                  :to="`/invoices/${log.invoice_id}`"
                  class="h-8 px-2.5 inline-flex items-center rounded-lg border border-gray-300 bg-white text-gray-700 font-medium"
                >
                  View
                </router-link>
                <a
                  :href="companyUrl(`/invoices/${log.invoice_id}/pdf`)"
                  target="_blank"
                  class="h-8 px-2.5 inline-flex items-center rounded-lg border border-gray-300 bg-white text-gray-700 font-medium"
                >
                  PDF
                </a>
              </div>
            </div>
          </li>
        </ul>
      </div>

      <!-- Desktop Table -->
      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-xs text-gray-900 border-collapse">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
              <th scope="col" class="py-2.5 px-3 text-center w-[44px] border-r border-gray-200">
                <input
                  type="checkbox"
                  :checked="isAllSelected"
                  :indeterminate="isIndeterminate"
                  @change="toggleSelectAll"
                  :disabled="logs.length === 0"
                  class="rounded border-gray-300 text-gray-900 focus:ring-0 focus:ring-offset-0 w-4 h-4 cursor-pointer disabled:opacity-30"
                  title="Pilih semua log di halaman ini"
                />
              </th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Nomor Invoice</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Dealer Tujuan</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">No. WhatsApp Tujuan</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-gray-200">Status Pengiriman</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Tracking / Keterangan</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Waktu Kirim</th>
              <th scope="col" class="py-2.5 px-3 text-center">Action</th>
            </tr>
          </thead>

          <tbody class="divide-y divide-gray-200 bg-white">
            <tr v-if="loading">
              <td colspan="8" class="py-8 text-center text-gray-500">
                <div class="inline-flex items-center gap-2">
                  <span class="inline-block w-4 h-4 border-2 border-gray-300 border-t-gray-900 rounded-full animate-spin"></span>
                  <span>Memuat data riwayat WhatsApp...</span>
                </div>
              </td>
            </tr>

            <tr v-else-if="logs.length === 0">
              <td colspan="8" class="py-8 text-center text-gray-400 text-xs">
                Belum ada riwayat pengiriman WhatsApp.
              </td>
            </tr>

            <tr
              v-else
              v-for="log in logs"
              :key="log.id"
              :class="[selectedIds.includes(log.id) ? 'bg-gray-50' : 'hover:bg-gray-50/70', 'text-gray-700 font-normal transition']"
            >
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <input
                  type="checkbox"
                  :value="log.id"
                  v-model="selectedIds"
                  class="rounded border-gray-300 text-gray-900 focus:ring-0 focus:ring-offset-0 w-4 h-4 cursor-pointer"
                />
              </td>

              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap">
                <router-link
                  :to="`/invoices/${log.invoice_id}`"
                  class="font-semibold text-gray-900 text-xs hover:underline inline-flex items-center gap-1"
                >
                  {{ log.invoice_number || '-' }}
                </router-link>
              </td>

              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap max-w-[200px] truncate text-gray-800" :title="log.invoice?.dealer_name">
                {{ log.invoice?.dealer_name || '-' }}
              </td>

              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap font-mono text-gray-900">
                {{ log.recipient_phone || '-' }}
              </td>

              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap">
                <span :class="['inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium border', statusBadge(log).classes]">
                  {{ statusBadge(log).label }}
                </span>
                <div class="mt-0.5 text-[10px] text-gray-400">
                  {{ statusBadge(log).hint }}
                </div>
              </td>

              <td class="py-2.5 px-3 border-r border-gray-100 max-w-[260px]">
                <div v-if="log.provider_error || log.error_message" class="text-[11px] text-rose-600 break-words" :title="log.provider_error || log.error_message">
                  {{ log.provider_error || log.error_message }}
                </div>
                <div v-else class="text-[11px] text-gray-500 truncate" :title="log.provider_message_id || log.message_id || ''">
                  ID: <span class="font-mono text-gray-700">{{ log.provider_message_id || log.message_id || '-' }}</span>
                </div>
                <div v-if="log.delivered_at" class="text-[10px] text-emerald-600">
                  Masuk: {{ formatDateTimeFilament(log.delivered_at) }}
                </div>
                <div v-else-if="log.checked_at" class="text-[10px] text-gray-400">
                  Dicek: {{ formatDateTimeFilament(log.checked_at) }}
                </div>
              </td>

              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ formatDateTimeFilament(log.created_at) }}
              </td>

              <td class="py-2.5 px-3 text-center whitespace-nowrap">
                <div class="flex items-center justify-center gap-1.5">
                  <button
                    type="button"
                    @click="checkSingleStatus(log)"
                    :disabled="checkingId === log.id || (!log.message_id && !log.provider_message_id)"
                    class="h-7 px-2 inline-flex items-center gap-1 rounded-md border border-gray-200 bg-gray-50 hover:bg-gray-100 text-gray-700 text-xs font-medium transition cursor-pointer shadow-2xs disabled:opacity-40 disabled:cursor-not-allowed"
                    title="Cek Status Gateway"
                  >
                    <RefreshCwIcon class="w-3.5 h-3.5 text-gray-500" :class="checkingId === log.id && 'animate-spin'" />
                    <span>Cek</span>
                  </button>

                  <router-link
                    :to="`/invoices/${log.invoice_id}`"
                    class="h-7 px-2 inline-flex items-center gap-1 rounded-md border border-gray-200 bg-gray-50 hover:bg-gray-100 text-gray-700 text-xs font-medium transition cursor-pointer shadow-2xs"
                    title="Lihat Detail Invoice"
                  >
                    <EyeIcon class="w-3.5 h-3.5 text-gray-500" />
                    <span>View</span>
                  </router-link>

                  <a
                    :href="companyUrl(`/invoices/${log.invoice_id}/pdf`)"
                    target="_blank"
                    class="h-7 px-2 inline-flex items-center gap-1 rounded-md border border-gray-200 bg-gray-50 hover:bg-gray-100 text-gray-700 text-xs font-medium transition cursor-pointer shadow-2xs"
                    title="Unduh Dokumen PDF"
                  >
                    <FileTextIcon class="w-3.5 h-3.5 text-gray-500" />
                    <span>PDF</span>
                  </a>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <FilamentPagination
        :total="pagination.total"
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :per-page="pagination.per_page"
        @page-change="fetchLogs"
        @per-page-change="onPerPageChange"
      />
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import axios from 'axios';
import {
  ChevronRightIcon,
  SearchIcon,
  FilterIcon,
  EyeIcon,
  FileTextIcon,
  MessageCircleIcon,
  RefreshCwIcon,
} from 'lucide-vue-next';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import FilamentPagination from '@/components/ui/FilamentPagination.vue';
import { useAutoRefresh, createRequestTracker } from '@/composables/useAutoRefresh';
import { companyUrl } from '@/composables/useCompany';

const logs = ref([]);
const loading = ref(false);
const checkingId = ref(null);
const checkingBatch = ref(false);
const alertMessage = ref(null);
const alertSuccess = ref(true);
const isFilterOpen = ref(false);
const selectedIds = ref([]);

const filters = reactive({
  search: '',
  status: '',
  date: '',
});

const pagination = reactive({
  current_page: 1,
  last_page: 1,
  per_page: 10,
  total: 0,
});

const activeFilterCount = computed(() => {
  let count = 0;
  if (filters.status) count++;
  if (filters.date) count++;
  return count;
});

const isAllSelected = computed(() => {
  return logs.value.length > 0 && selectedIds.value.length === logs.value.length;
});

const isIndeterminate = computed(() => {
  return selectedIds.value.length > 0 && selectedIds.value.length < logs.value.length;
});

const toggleSelectAll = () => {
  if (isAllSelected.value) {
    selectedIds.value = [];
  } else {
    selectedIds.value = logs.value.map(l => l.id);
  }
};

const statusBadge = (log) => {
  const provider = String(log.provider_status || '').toLowerCase();
  if (log.status === 'failed' || provider === 'failed') {
    return {
      label: 'FAILED',
      hint: 'Gagal terkirim',
      classes: 'bg-rose-50 text-rose-700 border-rose-200',
    };
  }
  if (provider === 'read') {
    return {
      label: 'DIBACA',
      hint: 'Masuk & dibaca penerima',
      classes: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    };
  }
  if (provider === 'delivered') {
    return {
      label: 'MASUK WA',
      hint: 'Terkirim ke perangkat WA',
      classes: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    };
  }
  if (provider === 'sent') {
    return {
      label: 'TERKIRIM GATEWAY',
      hint: 'Diproses gateway, tunggu masuk HP',
      classes: 'bg-sky-50 text-sky-700 border-sky-200',
    };
  }
  return {
    label: 'ANTRIAN GATEWAY',
    hint: 'Baru diterima antrean gateway',
    classes: 'bg-amber-50 text-amber-700 border-amber-200',
  };
};

const formatDateTimeFilament = (dateTimeStr) => {
  if (!dateTimeStr) return '-';
  try {
    const d = new Date(dateTimeStr);
    const datePart = new Intl.DateTimeFormat('id-ID', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
    }).format(d);
    const timePart = new Intl.DateTimeFormat('id-ID', {
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).format(d);
    return `${datePart}, ${timePart}`;
  } catch {
    return dateTimeStr;
  }
};

let debounceTimeout = null;
const debounceFetch = () => {
  clearTimeout(debounceTimeout);
  debounceTimeout = setTimeout(() => fetchLogs(1), 300);
};

const onPerPageChange = (newPerPage) => {
  pagination.per_page = newPerPage;
  fetchLogs(1);
};

const startLogsRequest = createRequestTracker();

const fetchLogs = async (page = 1, { silent = false } = {}) => {
  const isLatest = startLogsRequest();
  if (!silent) loading.value = true;
  try {
    const res = await axios.get('/api/whatsapp-logs', {
      params: {
        page,
        per_page: pagination.per_page,
        ...filters,
      },
    });
    if (!isLatest()) return;
    logs.value = res.data.data || [];
    pagination.current_page = res.data.current_page || 1;
    pagination.last_page = res.data.last_page || 1;
    pagination.per_page = res.data.per_page || 10;
    pagination.total = res.data.total || 0;
    if (!silent) selectedIds.value = [];
  } catch (err) {
    console.error('Error fetching WhatsApp logs', err);
  } finally {
    if (!silent && isLatest()) loading.value = false;
  }
};

const checkSingleStatus = async (log) => {
  if (checkingId.value || (!log.message_id && !log.provider_message_id)) return;
  checkingId.value = log.id;
  alertMessage.value = null;
  try {
    const res = await axios.post(`/api/whatsapp-logs/${log.id}/check-status`);
    alertSuccess.value = true;
    alertMessage.value = res.data.message;
    const idx = logs.value.findIndex(item => item.id === log.id);
    if (idx !== -1 && res.data.data) {
      logs.value[idx] = res.data.data;
    }
  } catch (err) {
    alertSuccess.value = false;
    alertMessage.value = err.response?.data?.message || 'Status gateway belum dapat diambil.';
    await fetchLogs(pagination.current_page, { silent: true });
  } finally {
    checkingId.value = null;
  }
};

const checkStatusBatch = async () => {
  if (checkingBatch.value) return;
  checkingBatch.value = true;
  alertMessage.value = null;
  try {
    const res = await axios.post('/api/whatsapp-logs/check-status', {
      ids: selectedIds.value,
    });
    alertSuccess.value = true;
    alertMessage.value = res.data.message;
    await fetchLogs(pagination.current_page, { silent: true });
  } catch (err) {
    alertSuccess.value = false;
    alertMessage.value = err.response?.data?.message || 'Status gateway belum dapat diambil.';
  } finally {
    checkingBatch.value = false;
  }
};

useAutoRefresh(() => fetchLogs(pagination.current_page, { silent: true }), {
  isPaused: () => loading.value || checkingBatch.value || checkingId.value !== null,
});

const resetFilters = () => {
  filters.status = '';
  filters.date = '';
  filters.search = '';
  fetchLogs(1);
  isFilterOpen.value = false;
};

onMounted(() => fetchLogs(1));
</script>

<template>
  <div :class="['dashboard-viz space-y-4 font-sans', isMsi && 'dashboard-msi']">
    <!-- Header & filter brand / area / region (berlaku untuk semua kartu dan grafik di bawahnya) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-gray-950">Dashboard</h1>

      <div class="flex flex-wrap items-center gap-2">
        <!-- Filter Brand (Semua / Realme / Motopad di CV TOP, atau semua brand aktif di MSI) -->
        <div
          v-if="activeBrands.length > 1"
          class="inline-flex items-center rounded-lg border border-gray-200 bg-gray-50 p-0.5 text-xs overflow-x-auto max-w-full"
        >
          <button
            v-for="option in brandOptions"
            :key="option.value || 'all'"
            type="button"
            @click="selectBrand(option.value)"
            :class="[
              'h-8 px-3 rounded-md font-medium transition cursor-pointer whitespace-nowrap',
              selectedBrand === option.value ? 'bg-white text-gray-900 shadow-xs' : 'text-gray-500 hover:text-gray-800',
            ]"
          >
            {{ option.label }}
          </button>
        </div>

        <div v-if="!showMultiAreaFilter" class="relative flex-1 sm:flex-none sm:w-52">
          <select
            :value="selectedRegion"
            @change="selectRegion($event.target.value)"
            class="h-9 w-full rounded-lg border border-gray-300 bg-white px-3 pr-8 text-xs font-medium text-gray-700 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer shadow-2xs"
          >
            <option value="">Semua region</option>
            <option v-for="region in regionOptions" :key="region" :value="region">
              {{ region }}
            </option>
          </select>
        </div>
        <div v-else class="inline-flex flex-1 sm:flex-none rounded-lg border border-gray-200 bg-gray-50 p-0.5 text-xs">
          <button
            v-for="option in AREA_OPTIONS"
            :key="option.value"
            type="button"
            @click="selectArea(option.value)"
            :class="[
              'h-8 flex-1 sm:flex-none px-3 rounded-md font-medium transition cursor-pointer whitespace-nowrap',
              selectedArea === option.value ? 'bg-white text-gray-900 shadow-xs' : 'text-gray-500 hover:text-gray-800',
            ]"
          >
            {{ option.label }}
          </button>
        </div>
        <button
          @click="fetchMetrics()"
          :disabled="loading"
          class="h-9 w-9 shrink-0 border border-gray-300 bg-white text-gray-600 hover:bg-gray-50 rounded-lg transition cursor-pointer shadow-2xs flex items-center justify-center disabled:opacity-50"
          title="Muat ulang"
        >
          <RefreshCwIcon :class="['w-3.5 h-3.5', loading && 'animate-spin']" />
        </button>
      </div>
    </div>

    <div v-if="loading && !metrics.program" class="py-8 text-center text-xs text-gray-500">Memuat data...</div>

    <!-- Saat memuat ulang, tampilan lama tetap terlihat (redup) supaya tidak berkedip -->
    <div v-else class="viz space-y-4 transition-opacity" :class="loading && 'opacity-60'">
      <!-- Kartu ringkasan -->
      <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-3">
        <div
          v-for="card in cards"
          :key="card.label"
          :class="[cardSurfaceClass, 'p-4']"
        >
          <div class="flex items-center gap-1.5 text-xs text-gray-500">
            <span v-if="card.color" class="w-2.5 h-2.5 rounded-sm shrink-0" :style="{ background: card.color }"></span>
            <span>{{ card.label }}</span>
          </div>
          <p class="mt-1.5 flex items-baseline gap-2">
            <span class="text-2xl font-semibold tracking-tight text-gray-950">{{ formatNumber(card.value) }}</span>
            <span v-if="card.share !== undefined" class="text-xs text-gray-400 tabular-nums">{{ card.share }}%</span>
          </p>
        </div>
      </div>

      <!-- Per region: bar = Data Program per status potong, kolom kanan = Form Program -->
      <div :class="cardSurfaceClass">
        <div class="px-4 pt-4 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
          <h2 class="text-sm font-semibold text-gray-950">Per region</h2>
          <div class="flex flex-wrap items-center gap-3">
            <ul v-if="viewMode === 'bar'" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600">
              <li v-for="status in STATUSES" :key="status.key" class="flex items-center gap-1.5">
                <span class="w-2.5 h-2.5 rounded-sm" :style="{ background: status.color }"></span>
                {{ status.label }}
              </li>
            </ul>
            <div class="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-0.5 text-xs">
              <button
                v-for="option in VIEW_OPTIONS"
                :key="option.value"
                type="button"
                @click="selectView(option.value)"
                :class="[
                  'h-7 px-2.5 rounded-md font-medium transition cursor-pointer',
                  viewMode === option.value ? 'bg-white text-gray-900 shadow-xs' : 'text-gray-500 hover:text-gray-800',
                ]"
              >
                {{ option.label }}
              </button>
            </div>
          </div>
        </div>

        <Transition name="chart-swap" mode="out-in">
          <p v-if="rows.length === 0" key="empty" class="px-4 py-10 text-center text-xs text-gray-500">Belum ada data.</p>

          <!-- Tabel (pengganti grafik untuk membaca semua angka) -->
          <div v-else-if="viewMode === 'table'" key="table" class="mt-3 overflow-x-auto border-t border-gray-100">
            <table class="w-full text-left text-xs text-gray-900">
              <thead>
                <tr class="bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
                  <th class="py-2 px-4">Region</th>
                  <th class="py-2 px-3 text-right">Data Program</th>
                  <th class="py-2 px-3 text-right">Form Program</th>
                  <th v-for="status in STATUSES" :key="status.key" class="py-2 px-3 text-right">{{ status.label }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 tabular-nums">
                <tr v-for="row in rows" :key="row.key">
                  <td class="py-2 px-4 whitespace-nowrap font-medium text-gray-950">
                    {{ row.region }}<span v-if="row.areaShort" class="ml-1.5 font-normal text-gray-400">{{ row.areaShort }}</span>
                  </td>
                  <td class="py-2 px-3 text-right">{{ row.data_program }}</td>
                  <td class="py-2 px-3 text-right">{{ row.form_program }}</td>
                  <td v-for="status in STATUSES" :key="status.key" class="py-2 px-3 text-right">{{ row[status.key] }}</td>
                </tr>
                <tr class="bg-gray-50/70 font-semibold text-gray-950">
                  <td class="py-2 px-4">Total</td>
                  <td class="py-2 px-3 text-right">{{ totals.data_program }}</td>
                  <td class="py-2 px-3 text-right">{{ totals.form_program }}</td>
                  <td v-for="status in STATUSES" :key="status.key" class="py-2 px-3 text-right">{{ totals[status.key] }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else-if="viewMode === '3d'" :key="`pie-${loadedArea}`" class="px-4 pt-2 pb-4">
            <p v-if="pieSlices.length === 0" class="py-10 text-center text-xs text-gray-500">Belum ada Data Program.</p>
            <PieChart3D
              v-else
              :slices="pieSlices"
              @slice-enter="(event, slice) => showTip(event, slice.title, slice.lines)"
              @slice-move="moveTip"
              @slice-leave="hideTip"
            />
          </div>

          <!-- Diagram vertikal (ke atas) khusus MSI -->
          <div v-else-if="isMsi" key="msi-vertical-chart" class="px-4 pt-4 pb-4">
            <div class="relative flex gap-3">
              <!-- Skala sumbu Y -->
              <div class="hidden sm:flex flex-col justify-between items-end h-64 pt-6 pb-0 text-[10px] text-gray-400 tabular-nums select-none shrink-0 pr-1">
                <span v-for="tick in yAxisTicks" :key="tick">{{ formatNumber(tick) }}</span>
              </div>

              <!-- Area plot & scroll horizontal untuk banyak region -->
              <div class="flex-1 min-w-0 overflow-x-auto pb-1">
                <div class="relative min-w-full w-max">
                  <!-- Garis bantu horizontal + bar tumbuh ke atas -->
                  <div class="relative h-64 pt-6 border-b border-gray-200 dark:border-slate-700">
                    <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-6 bottom-0 flex flex-col justify-between">
                      <div
                        v-for="tick in yAxisTicks"
                        :key="tick"
                        class="w-full border-t border-dashed border-gray-100 dark:border-slate-800/80"
                      ></div>
                    </div>

                    <div class="relative z-10 h-full flex items-end justify-between gap-3 px-2">
                      <div
                        v-for="(row, rowIndex) in rows"
                        :key="row.key"
                        class="col-item flex-1 min-w-[3.75rem] h-full flex flex-col items-center justify-end"
                        :style="{ '--bar-delay': barDelay(rowIndex) }"
                      >
                        <div class="flex-1 w-full min-h-0 flex flex-col items-center justify-end">
                          <div
                            class="relative w-7 sm:w-9 col-stack flex flex-col-reverse gap-[1.5px] col-chart"
                            :style="{ height: `${barHeight(row.data_program, maxDataProgram)}%` }"
                          >
                            <span class="col-value absolute -top-5 left-1/2 -translate-x-1/2 text-[11px] font-semibold text-gray-700 dark:text-slate-200 tabular-nums whitespace-nowrap">
                              {{ row.data_program }}
                            </span>
                            <span
                              v-for="segment in segmentsOf(row)"
                              :key="segment.key"
                              tabindex="0"
                              class="col-mark w-full outline-none focus-visible:ring-2 focus-visible:ring-gray-900/30 cursor-default"
                              :style="{ flex: `${segment.value} 1 0`, background: segment.color }"
                              @mouseenter="showTip($event, regionTitle(row), [segment])"
                              @mousemove="moveTip($event)"
                              @mouseleave="hideTip"
                              @focus="showTip($event, regionTitle(row), [segment])"
                              @blur="hideTip"
                            ></span>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>

                  <!-- Label region + jumlah Form Program di sumbu X -->
                  <div class="flex items-start justify-between gap-3 px-2 pt-2">
                    <div
                      v-for="row in rows"
                      :key="`${row.key}-label`"
                      class="flex-1 min-w-[3.75rem] text-center"
                    >
                      <p
                        class="text-[11px] font-medium leading-tight text-gray-700 dark:text-slate-300 line-clamp-2 break-words"
                        :title="regionTitle(row)"
                      >
                        {{ row.region }}
                      </p>
                      <p class="mt-0.5 text-[10px] tabular-nums" :class="row.form_program > 0 ? 'text-gray-500 dark:text-slate-400 font-medium' : 'text-gray-300 dark:text-slate-600'">
                        Form: {{ row.form_program }}
                      </p>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div v-else key="chart" class="px-4 pt-3 pb-4">
            <!-- Judul kolom -->
            <div class="flex items-center gap-3 pb-2 text-xs text-gray-400">
              <span class="w-28 sm:w-44 shrink-0"></span>
              <span class="flex-1 min-w-0">Data Program</span>
              <span class="w-12 sm:w-24 shrink-0 text-right">Form<span class="hidden sm:inline"> Program</span></span>
            </div>

            <!-- Bar bertumpuk: satu baris per region, panjang = jumlah Data Program -->
            <TransitionGroup tag="ul" name="bar-row" class="bar-chart relative space-y-2.5">
              <li v-for="(row, rowIndex) in rows" :key="row.key" class="flex items-center gap-3" :style="{ '--bar-delay': barDelay(rowIndex) }">
                <span class="w-28 sm:w-44 shrink-0 truncate text-xs text-gray-600" :title="regionTitle(row)">{{ row.region }}</span>
                <div class="flex-1 min-w-0 flex items-center gap-2">
                  <div class="bar flex h-3 gap-[2px]" :style="{ width: `${barWidth(row.data_program, maxDataProgram)}%` }">
                    <span
                      v-for="(segment, index) in segmentsOf(row)"
                      :key="segment.key"
                      tabindex="0"
                      class="bar-mark h-full outline-none focus-visible:ring-2 focus-visible:ring-gray-900/30 cursor-default"
                      :class="index === segmentsOf(row).length - 1 && 'rounded-r'"
                      :style="{ flex: `${segment.value} 1 0`, background: segment.color }"
                      @mouseenter="showTip($event, regionTitle(row), [segment])"
                      @mousemove="moveTip($event)"
                      @mouseleave="hideTip"
                      @focus="showTip($event, regionTitle(row), [segment])"
                      @blur="hideTip"
                    ></span>
                  </div>
                  <span class="bar-value shrink-0 text-xs text-gray-700 tabular-nums">{{ row.data_program }}</span>
                </div>
                <span :class="['w-12 sm:w-24 shrink-0 text-right text-xs tabular-nums', row.form_program > 0 ? 'font-semibold text-gray-950' : 'text-gray-400']">
                  {{ row.form_program }}
                </span>
              </li>
            </TransitionGroup>
          </div>
        </Transition>
      </div>
      <!-- Draft & Invoice -->
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div v-for="item in invoiceItems" :key="item.label" :class="[cardSurfaceClass, 'p-4']">
          <p class="text-xs text-gray-500">{{ item.label }}</p>
          <p v-if="item.parts" class="mt-1 flex flex-wrap gap-x-3 text-sm">
            <span v-for="part in item.parts" :key="part.label">
              <span class="font-semibold text-gray-950">{{ part.value }}</span>
              <span class="ml-1 text-xs text-gray-500">{{ part.label }}</span>
            </span>
          </p>
          <p v-else class="mt-1 text-base font-semibold text-gray-950">{{ item.value }}</p>
        </div>
      </div>
    </div>

    <!-- Tooltip grafik: angka dulu, lalu keterangannya -->
    <Transition name="tip">
      <div
        v-if="tip"
        class="fixed z-50 pointer-events-none rounded-lg border border-gray-200 bg-white px-3 py-2 shadow-lg text-xs"
        :style="{ left: `${tip.x + 12}px`, top: `${tip.y + 12}px` }"
      >
        <p class="text-gray-500">{{ tip.title }}</p>
        <p v-for="line in tip.lines" :key="line.label" class="mt-1 flex items-center gap-2">
          <span v-if="line.color" class="w-3 h-0.5 rounded-full" :style="{ background: line.color }"></span>
          <span class="font-semibold text-gray-950 tabular-nums">{{ formatNumber(line.value) }}</span>
          <span class="text-gray-600">{{ line.label }}</span>
        </p>
      </div>
    </Transition>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import axios from 'axios';
import { RefreshCw as RefreshCwIcon } from 'lucide-vue-next';
import { useAutoRefresh } from '@/composables/useAutoRefresh';
import { AREAS, HAS_MULTI_AREA } from '@/composables/useArea';
import { useBrands } from '@/composables/useBrands';
import { companySlug } from '@/composables/useCompany';
import PieChart3D from '@/components/PieChart3D.vue';

const { activeBrands, loadBrands } = useBrands();
const isMsi = companySlug === 'msi';
const cardSurfaceClass = isMsi
  ? 'rounded-none border border-gray-200 bg-white shadow-2xs'
  : 'rounded-xl border border-gray-200 bg-white shadow-xs';

const AREA_OPTIONS = [
  { value: '', label: 'Semua area' },
  ...AREAS.map((area) => ({ value: area.value, label: area.label })),
];

const VIEW_OPTIONS = [
  { value: 'bar', label: 'Bar' },
  { value: '3d', label: '3D' },
  { value: 'table', label: 'Tabel' },
];
const VIEW_STORAGE_KEY = 'scm_dashboard_view';
// Pie paling banyak 8 irisan; sisanya digabung jadi "Lainnya"
const PIE_MAX_SLICES = 8;

// Tahap potong berurutan, jadi satu warna biru: makin maju makin kontras dengan latar (warna di <style>)
const STATUSES = [
  { key: 'sudah_potong', label: 'Sudah dipotong', color: 'var(--stage-sudah)' },
  { key: 'done_transfer', label: 'Done transfer', color: 'var(--stage-transfer)' },
  { key: 'bisa_potong', label: 'Bisa dipotong', color: 'var(--stage-bisa)' },
  { key: 'belum_potong', label: 'Belum bisa dipotong', color: 'var(--stage-belum)' },
];

const metrics = ref({});
const loading = ref(true);
const selectedBrand = ref('');
const selectedArea = ref('');
const selectedRegion = ref('');
const regionOptions = ref([]);
// Area & brand dari data yang sedang tampil (berganti setelah data selesai dimuat)
const loadedArea = ref('');
const loadedBrand = ref('');
const tip = ref(null);

const brandOptions = computed(() => [
  { value: '', label: 'Semua' },
  ...activeBrands.value.map((brand) => ({ value: brand.slug, label: brand.name })),
]);
const showMultiAreaFilter = computed(() => HAS_MULTI_AREA && selectedBrand.value !== 'motopad');

const readSavedView = () => {
  try {
    const saved = localStorage.getItem(VIEW_STORAGE_KEY);
    return VIEW_OPTIONS.some((option) => option.value === saved) ? saved : 'bar';
  } catch {
    return 'bar';
  }
};
const viewMode = ref(readSavedView());

const selectView = (value) => {
  viewMode.value = value;
  hideTip();
  try {
    localStorage.setItem(VIEW_STORAGE_KEY, value);
  } catch {
    // Penyimpanan browser tidak tersedia: pilihan hanya berlaku sampai halaman ditutup
  }
};

const totals = computed(() => metrics.value.program?.totals || {});

// Region dengan Data Program terbanyak di atas; area hanya disebut saat semua area ditampilkan
const rows = computed(() => (metrics.value.program?.regions || [])
  .map((row) => ({
    ...row,
    key: `${row.area}-${row.region}`,
    areaShort: (loadedArea.value || loadedBrand.value === 'motopad') ? '' : (AREAS.find((area) => area.label === row.area)?.short || ''),
  }))
  .sort((a, b) => b.data_program - a.data_program || b.form_program - a.form_program || a.region.localeCompare(b.region)));

const maxDataProgram = computed(() => Math.max(1, ...rows.value.map((row) => row.data_program)));

const barWidth = (value, max) => (value > 0 ? Math.max(2, (value / max) * 100) : 0);
const barHeight = (value, max) => (value > 0 ? Math.max(3, (value / max) * 100) : 0);
const yAxisTicks = computed(() => {
  const max = maxDataProgram.value;

  return [max, Math.round(max * 0.75), Math.round(max * 0.5), Math.round(max * 0.25), 0];
});
// Bar muncul berurutan dari atas; jeda dibatasi supaya baris bawah tidak menunggu lama
const barDelay = (rowIndex) => `${Math.min(rowIndex, 10) * 40}ms`;
const segmentsOf = (row) => STATUSES.filter((status) => row[status.key] > 0).map((status) => ({ ...status, value: row[status.key] }));
const regionTitle = (row) => (row.areaShort ? `${row.region} · ${row.areaShort}` : row.region);

// Irisan pie: region dengan Data Program, terbesar dulu; tooltip berisi rincian status potongnya
const pieSlices = computed(() => {
  const withData = rows.value.filter((row) => row.data_program > 0);
  const shown = withData.length > PIE_MAX_SLICES ? withData.slice(0, PIE_MAX_SLICES - 1) : withData;
  const rest = withData.slice(shown.length);

  const slices = shown.map((row) => ({
    key: row.key,
    label: row.region,
    value: row.data_program,
    title: regionTitle(row),
    lines: segmentsOf(row),
  }));

  if (rest.length) {
    slices.push({
      key: 'lainnya',
      label: `Lainnya (${rest.length} region)`,
      value: rest.reduce((sum, row) => sum + row.data_program, 0),
      other: true,
      title: 'Lainnya',
      lines: rest.map((row) => ({ key: row.key, label: regionTitle(row), value: row.data_program })),
    });
  }

  return slices;
});

const formatNumber = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);
const share = (value) => (totals.value.data_program ? Math.round((value / totals.value.data_program) * 100) : 0);

const cards = computed(() => [
  { label: 'Data Program', value: totals.value.data_program },
  { label: 'Form Program', value: totals.value.form_program },
  ...STATUSES.map((status) => ({ label: status.label, value: totals.value[status.key], color: status.color, share: share(totals.value[status.key]) })),
]);

const invoiceItems = computed(() => [
  { label: 'Draft', value: formatNumber(metrics.value.total_draft) },
  { label: 'Invoice terbit', value: formatNumber(metrics.value.total_invoice) },
  {
    label: 'Invoice per jenis',
    parts: [
      { label: 'DSA', value: formatNumber(metrics.value.invoice_dsa) },
      { label: 'NPS FL', value: formatNumber(metrics.value.invoice_nps_fl) },
      { label: 'Regular', value: formatNumber(metrics.value.invoice_regular) },
    ],
  },
  { label: 'Total Net Pay', value: `Rp ${formatNumber(metrics.value.total_netpay)}` },
]);

const showTip = (event, title, lines) => {
  const rect = event.target.getBoundingClientRect();
  tip.value = {
    title,
    lines,
    x: event.clientX || rect.right,
    y: event.clientY || rect.top,
  };
};

const moveTip = (event) => {
  if (tip.value) tip.value = { ...tip.value, x: event.clientX, y: event.clientY };
};

const hideTip = () => {
  tip.value = null;
};

const fetchMetrics = async ({ silent = false } = {}) => {
  if (!silent) loading.value = true;
  const brand = selectedBrand.value;
  const area = selectedArea.value;
  const region = selectedRegion.value;
  try {
    const params = {};
    if (brand) params.brand = brand;
    if (area) params.area = area;
    if (region) params.region = region;
    const res = await axios.get('/api/dashboard', { params });
    if (brand !== selectedBrand.value || area !== selectedArea.value || region !== selectedRegion.value) {
      return;
    }
    metrics.value = res.data;
    loadedArea.value = area;
    loadedBrand.value = brand;
    if (Array.isArray(res.data?.available_regions) && res.data.available_regions.length > 0) {
      regionOptions.value = res.data.available_regions;
    }
  } catch (err) {
    console.error('Error fetching dashboard metrics', err);
  } finally {
    if (!silent && brand === selectedBrand.value && area === selectedArea.value && region === selectedRegion.value) loading.value = false;
  }
};

const selectBrand = (value) => {
  if (selectedBrand.value === value) return;
  selectedBrand.value = value;
  if (value === 'motopad') {
    selectedArea.value = '';
  } else if (HAS_MULTI_AREA) {
    selectedRegion.value = '';
  }
  fetchMetrics();
};

const selectArea = (value) => {
  if (selectedArea.value === value) return;
  selectedArea.value = value;
  fetchMetrics();
};

const selectRegion = (value) => {
  if (selectedRegion.value === value) return;
  selectedRegion.value = value;
  fetchMetrics();
};

const fetchRegionOptions = async () => {
  if (HAS_MULTI_AREA) return;
  try {
    const res = await axios.get('/api/regions/options');
    regionOptions.value = res.data?.data || [];
  } catch {
    // Ignore error
  }
};

useAutoRefresh(() => fetchMetrics({ silent: true }), {
  isPaused: () => loading.value || tip.value !== null,
});

onMounted(() => {
  loadBrands();
  fetchRegionOptions();
  fetchMetrics();
});
</script>

<style scoped>
/* Biru bertingkat untuk tahap potong, sudah dicek kontrasnya terhadap kartu terang (#ffffff) dan gelap (#131D2F);
   Done transfer (selesai lewat transfer, bukan dipotong) memakai toska supaya beda dari biru */
.dashboard-viz {
  --stage-sudah: #104281;
  --stage-transfer: #1baf7a;
  --stage-bisa: #2a78d6;
  --stage-belum: #86b6ef;
  --ease-smooth: cubic-bezier(0.22, 1, 0.36, 1);
}

/* Mode gelap: tahap yang lebih maju lebih terang supaya tetap paling menonjol */
.dashboard-viz:is(.dark *) {
  --stage-sudah: #9ec5f4;
  --stage-transfer: #199e70;
  --stage-bisa: #3987e5;
  --stage-belum: #184f95;
}

/* Palet warna khusus MSI: gradasi Amber/Oranye khas MSI + Teal untuk Done transfer (harmonis seperti CV TOP namun berbeda hue) */
.dashboard-viz.dashboard-msi {
  --stage-sudah: #b45309;
  --stage-transfer: #0d9488;
  --stage-bisa: #ea580c;
  --stage-belum: #fdba74;
}

.dashboard-viz.dashboard-msi:is(.dark *) {
  --stage-sudah: #fed7aa;
  --stage-transfer: #2dd4bf;
  --stage-bisa: #fb923c;
  --stage-belum: #9a3412;
}

/* Bar tumbuh dari kiri saat muncul (angkanya ikut di ujung bar), lalu bergeser halus saat datanya berubah */
.bar {
  animation: bar-grow 800ms var(--ease-smooth) var(--bar-delay, 0ms) backwards;
}

.bar,
.bar-mark {
  transition: width 600ms var(--ease-smooth), flex-grow 600ms var(--ease-smooth), opacity 200ms ease;
}

.bar-value {
  animation: bar-value-in 500ms ease var(--bar-delay, 0ms) backwards;
}

/* Diagram kolom vertikal (MSI) tumbuh ke atas dari sumbu X */
.col-stack {
  transform-origin: bottom center;
  animation: col-grow 750ms var(--ease-smooth) var(--bar-delay, 0ms) backwards;
}

.col-mark {
  transition: flex-grow 600ms var(--ease-smooth), opacity 200ms ease;
}

.col-value {
  animation: bar-value-in 500ms ease var(--bar-delay, 0ms) backwards;
}

.dashboard-viz:has(.col-mark:hover, .col-mark:focus-visible) .col-mark:not(:hover, :focus-visible) {
  opacity: 0.35;
}

@keyframes col-grow {
  from {
    transform: scaleY(0);
    opacity: 0.4;
  }
  to {
    transform: scaleY(1);
    opacity: 1;
  }
}

/* Arahkan kursor ke satu bagian bar: bagian lain meredup */
.bar-chart:has(.bar-mark:hover, .bar-mark:focus-visible) .bar-mark:not(:hover, :focus-visible) {
  opacity: 0.35;
}

@keyframes bar-grow {
  from {
    width: 0;
  }
}

@keyframes bar-value-in {
  from {
    opacity: 0;
  }
}

/* Urutan region berubah (ganti area / data baru): baris bergeser ke posisi barunya */
.bar-row-move {
  transition: transform 500ms var(--ease-smooth);
}

.bar-row-enter-active {
  transition: opacity 300ms ease;
}

.bar-row-enter-from,
.bar-row-leave-to {
  opacity: 0;
}

/* Baris yang hilang keluar dari alur supaya baris lain langsung bergeser ke tempatnya */
.bar-row-leave-active {
  position: absolute;
  inset-inline: 1rem;
  transition: opacity 200ms ease;
}

.chart-swap-enter-active,
.chart-swap-leave-active {
  transition: opacity 150ms ease;
}

.chart-swap-enter-from,
.chart-swap-leave-to {
  opacity: 0;
}

.tip-enter-active,
.tip-leave-active {
  transition: opacity 120ms ease, transform 120ms ease;
}

.tip-enter-from,
.tip-leave-to {
  opacity: 0;
  transform: translateY(4px);
}

@media (prefers-reduced-motion: reduce) {
  .bar,
  .bar-mark,
  .bar-value,
  .col-stack,
  .col-mark,
  .col-value,
  .bar-row-move,
  .bar-row-enter-active,
  .bar-row-leave-active,
  .chart-swap-enter-active,
  .chart-swap-leave-active,
  .tip-enter-active,
  .tip-leave-active {
    animation: none;
    transition: none;
  }
}
</style>

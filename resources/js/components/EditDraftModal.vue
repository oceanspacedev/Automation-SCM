<template>
  <Teleport to="body">
    <Transition name="modal-fade">
      <div
        v-if="modelValue && draft"
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        @click.self="close"
      >
        <div class="absolute inset-0 bg-slate-950/60 backdrop-blur-xs" @click="close" />

        <div
          class="relative z-10 w-full max-w-2xl flex flex-col max-h-[90vh] bg-white dark:bg-[#131D2F] rounded-xl shadow-2xl border border-gray-200 dark:border-[#243046] overflow-hidden"
          role="dialog"
          aria-modal="true"
        >
          <!-- Header -->
          <div class="px-6 py-4 border-b border-gray-100 dark:border-[#243046] flex items-start justify-between gap-4 shrink-0">
            <div class="min-w-0">
              <h3 class="text-sm font-semibold text-gray-900 dark:text-slate-100">Edit Draft Invoice</h3>
              <p class="mt-0.5 text-xs text-gray-500 dark:text-slate-400 truncate">
                {{ draft.cn_number ? `CN ${draft.cn_number}` : `Draft #${draft.no || draft.id}` }} · {{ draft.dealer_name }}
              </p>
            </div>
            <button
              type="button"
              @click="close"
              class="p-1 -m-1 text-gray-400 hover:text-gray-600 dark:text-slate-400 dark:hover:text-slate-100 rounded-md hover:bg-gray-100 dark:hover:bg-[#1E2B3E] transition cursor-pointer shrink-0"
              title="Tutup"
            >
              <XIcon class="w-4 h-4" />
            </button>
          </div>

          <!-- Form -->
          <form @submit.prevent="submit" class="flex flex-col flex-1 min-h-0">
            <div class="px-6 py-5 space-y-5 overflow-y-auto text-xs">
              <div v-if="errorMessage" class="p-3 rounded-lg bg-rose-50 dark:bg-rose-950/50 text-rose-700 dark:text-rose-200 border border-rose-200 dark:border-rose-800/60 flex items-center gap-2">
                <AlertCircleIcon class="w-4 h-4 shrink-0" />
                <span>{{ errorMessage }}</span>
              </div>

              <!-- Section 1: Pajak & Nominal -->
              <div class="space-y-3">
                <div class="flex items-center justify-between gap-2">
                  <span class="font-semibold text-gray-800 dark:text-slate-100">Nilai Support &amp; Pajak</span>
                  <button
                    type="button"
                    @click="recalculateTaxes"
                    class="text-[11px] font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300 hover:underline cursor-pointer"
                  >
                    Hitung Otomatis dari Support
                  </button>
                </div>

                <!-- 5 Pilihan Kategori Pajak CV TOP (clean, nyaman di light & dark mode) -->
                <div class="flex flex-wrap gap-1.5">
                  <button
                    v-for="preset in taxPresets"
                    :key="preset.value"
                    type="button"
                    @click="applyTaxPreset(preset)"
                    :class="[
                      'h-7 px-2.5 rounded-lg border text-[11px] font-medium transition cursor-pointer',
                      isActivePreset(preset)
                        ? 'bg-blue-50 text-blue-700 border-blue-400 dark:bg-blue-500/20 dark:text-blue-300 dark:border-blue-500/70 shadow-2xs'
                        : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50 hover:text-gray-900 dark:bg-[#162032] dark:text-slate-300 dark:border-[#29384F] dark:hover:bg-[#1E2B3E] dark:hover:text-white',
                    ]"
                    :title="preset.hint"
                  >
                    {{ preset.label }}
                  </button>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <div>
                    <label for="edit-draft-npwp-type" :class="labelClass">Jenis NPWP</label>
                    <div class="relative">
                      <select
                        id="edit-draft-npwp-type"
                        v-model="form.npwp_type"
                        :class="selectClass"
                        @change="onNpwpTypeChange"
                      >
                        <option v-for="opt in npwpTypeOptions" :key="opt" :value="opt">{{ opt }}</option>
                      </select>
                      <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
                    </div>
                  </div>

                  <div>
                    <label for="edit-draft-pph-type" :class="labelClass">Jenis PPh</label>
                    <div class="relative">
                      <select
                        id="edit-draft-pph-type"
                        v-model="form.pph_type"
                        :class="selectClass"
                        @change="recalculateTaxes"
                      >
                        <option v-for="opt in pphTypeOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                      </select>
                      <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
                    </div>
                  </div>

                  <div>
                    <label for="edit-draft-support" :class="labelClass">Nilai Support (Rp) <span class="text-rose-500">*</span></label>
                    <input
                      id="edit-draft-support"
                      v-model.number="form.support_amount"
                      type="number"
                      step="any"
                      min="0"
                      required
                      :class="[inputClass, 'tabular-nums']"
                      @input="recalculateTaxes"
                    />
                  </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2.5 rounded-lg bg-gray-50 dark:bg-[#0E1626] border border-gray-200 dark:border-[#243046] p-3">
                  <div>
                    <label for="edit-draft-dpp" :class="labelClass">DPP</label>
                    <input id="edit-draft-dpp" v-model.number="form.dpp" type="number" step="any" min="0" :class="[inputClass, 'tabular-nums']" @input="updateNetpayFromTaxFields" />
                  </div>
                  <div>
                    <label for="edit-draft-dpp-lain" :class="labelClass">DPP Lain</label>
                    <input id="edit-draft-dpp-lain" v-model.number="form.dpp_lain" type="number" step="any" min="0" :class="[inputClass, 'tabular-nums']" />
                  </div>
                  <div>
                    <label for="edit-draft-ppn" :class="labelClass">PPN 12%</label>
                    <input id="edit-draft-ppn" v-model.number="form.ppn" type="number" step="any" min="0" :class="[inputClass, 'tabular-nums']" @input="updateNetpayFromTaxFields" />
                  </div>
                  <div>
                    <label for="edit-draft-pph" :class="labelClass">PPh</label>
                    <input id="edit-draft-pph" v-model.number="form.pph" type="number" step="any" min="0" :class="[inputClass, 'tabular-nums']" @input="updateNetpayFromTaxFields" />
                  </div>
                  <div class="col-span-2 sm:col-span-1">
                    <label for="edit-draft-netpay" :class="labelClass">Total Netpay</label>
                    <input id="edit-draft-netpay" v-model.number="form.netpay" type="number" step="any" min="0" :class="[inputClass, 'font-semibold text-blue-700 dark:text-blue-400 tabular-nums']" />
                  </div>
                </div>
              </div>

              <hr class="border-gray-100 dark:border-[#243046]" />

              <!-- Section 2: Informasi Dealer & Dokumen -->
              <div class="space-y-3">
                <span class="block font-semibold text-gray-800 dark:text-slate-100">Informasi Dealer &amp; Dokumen</span>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label for="edit-draft-cn" :class="labelClass">No. Credit Note (CN)</label>
                    <input id="edit-draft-cn" v-model="form.cn_number" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-draft-date" :class="labelClass">Tanggal Invoice</label>
                    <input id="edit-draft-date" v-model="form.invoice_date" type="text" placeholder="YYYY-MM-DD" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-draft-dealer" :class="labelClass">Nama Dealer <span class="text-rose-500">*</span></label>
                    <input id="edit-draft-dealer" v-model="form.dealer_name" type="text" required :class="inputClass" />
                  </div>
                  <div class="grid grid-cols-2 gap-2.5">
                    <div>
                      <label for="edit-draft-kode-bt" :class="labelClass">Kode BT</label>
                      <input id="edit-draft-kode-bt" v-model="form.kode_bt" type="text" :class="inputClass" />
                    </div>
                    <div>
                      <label for="edit-draft-code" :class="labelClass">Kode Dealer</label>
                      <input id="edit-draft-code" v-model="form.dealer_code" type="text" :class="inputClass" />
                    </div>
                  </div>
                  <div>
                    <label for="edit-draft-customer" :class="labelClass">Customer / Bill To</label>
                    <input id="edit-draft-customer" v-model="form.customer_name" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-draft-type" :class="labelClass">Tipe Invoice</label>
                    <div class="relative">
                      <select id="edit-draft-type" v-model="form.invoice_type" :class="selectClass">
                        <option value="REGULAR">REGULAR</option>
                        <option value="DSA">DSA</option>
                        <option value="NPS FL">NPS FL</option>
                      </select>
                      <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
                    </div>
                  </div>
                  <div>
                    <label for="edit-draft-region" :class="labelClass">Region</label>
                    <input id="edit-draft-region" v-model="form.region" type="text" :class="inputClass" />
                  </div>
                  <div class="grid grid-cols-2 gap-2.5">
                    <div>
                      <label for="edit-draft-dsa" :class="labelClass">Sales</label>
                      <input id="edit-draft-dsa" v-model="form.dsa" type="text" :class="inputClass" />
                    </div>
                    <div>
                      <label for="edit-draft-rsm" :class="labelClass">RSM</label>
                      <input id="edit-draft-rsm" v-model="form.rsm" type="text" :class="inputClass" />
                    </div>
                  </div>
                  <div>
                    <label for="edit-draft-npwp" :class="labelClass">NPWP</label>
                    <input id="edit-draft-npwp" v-model="form.npwp" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-draft-npwp-name" :class="labelClass">Nama NPWP</label>
                    <input id="edit-draft-npwp-name" v-model="form.npwp_name" type="text" :class="inputClass" />
                  </div>
                </div>
              </div>

              <hr class="border-gray-100 dark:border-[#243046]" />

              <!-- Section 3: Program & Kontak -->
              <div class="space-y-3">
                <span class="block font-semibold text-gray-800 dark:text-slate-100">Program &amp; Kontak</span>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label for="edit-draft-program" :class="labelClass">Nama Program</label>
                    <input id="edit-draft-program" v-model="form.program_name" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-draft-period" :class="labelClass">Periode Program</label>
                    <input id="edit-draft-period" v-model="form.program_period" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-draft-email" :class="labelClass">Email</label>
                    <input id="edit-draft-email" v-model="form.email" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-draft-whatsapp" :class="labelClass">No. WhatsApp</label>
                    <input id="edit-draft-whatsapp" v-model="form.whatsapp" type="text" :class="inputClass" />
                  </div>
                  <div class="sm:col-span-2">
                    <label for="edit-draft-address" :class="labelClass">Alamat</label>
                    <input id="edit-draft-address" v-model="form.address" type="text" :class="inputClass" />
                  </div>
                  <div class="sm:col-span-2">
                    <label for="edit-draft-ref-note" :class="labelClass">Ref Note</label>
                    <input id="edit-draft-ref-note" v-model="form.ref_note" type="text" :class="inputClass" />
                  </div>
                </div>
              </div>
            </div>

            <!-- Footer -->
            <div class="px-6 py-3.5 border-t border-gray-100 dark:border-[#243046] flex items-center justify-end gap-2 shrink-0 bg-gray-50/70 dark:bg-[#0E1626]">
              <button
                type="button"
                @click="close"
                :disabled="saving"
                class="h-8.5 px-3.5 rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#162032] hover:bg-gray-50 dark:hover:bg-[#1E2B3E] text-xs font-medium text-gray-700 dark:text-slate-200 cursor-pointer transition disabled:opacity-50"
              >
                Batal
              </button>
              <button
                type="submit"
                :disabled="saving"
                class="h-8.5 px-4 rounded-lg bg-blue-600 hover:bg-blue-700 dark:bg-blue-600 dark:hover:bg-blue-500 text-white text-xs font-medium cursor-pointer transition shadow-2xs disabled:opacity-50 inline-flex items-center gap-1.5"
              >
                <span v-if="saving" class="inline-block w-3.5 h-3.5 border-2 border-white/40 border-t-white rounded-full animate-spin"></span>
                <span>{{ saving ? 'Menyimpan...' : 'Simpan Perubahan' }}</span>
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue';
import axios from 'axios';
import { AlertCircle as AlertCircleIcon, ChevronDown as ChevronDownIcon, X as XIcon } from '@lucide/vue';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  draft: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'updated']);

const labelClass = 'block text-[11px] font-medium text-gray-600 dark:text-slate-300 mb-1';
const inputClass = 'h-8.5 w-full rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#0F172A] px-2.5 text-xs text-gray-800 dark:text-slate-100 placeholder:text-gray-400 dark:placeholder:text-slate-500 focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500 transition';
const selectClass = 'h-8.5 w-full rounded-lg border border-gray-300 dark:border-[#2A3950] bg-white dark:bg-[#0F172A] px-2.5 pr-7 text-xs text-gray-800 dark:text-slate-100 focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500 appearance-none cursor-pointer transition';

const saving = ref(false);
const errorMessage = ref('');

const form = reactive({
  cn_number: '',
  invoice_date: '',
  invoice_type: 'REGULAR',
  dealer_name: '',
  dealer_code: '',
  kode_bt: '',
  customer_name: '',
  region: '',
  dsa: '',
  rsm: '',
  npwp: '',
  npwp_name: '',
  npwp_type: 'BADAN',
  pph_type: 'BADAN',
  support_amount: 0,
  dpp: 0,
  dpp_lain: 0,
  ppn: 0,
  pph: 0,
  netpay: 0,
  program_name: '',
  program_period: '',
  address: '',
  email: '',
  whatsapp: '',
  ref_note: '',
});

const taxPresets = [
  { value: 'BADAN', label: 'Badan (2%)', npwp_type: 'BADAN', pph_type: 'BADAN', hint: 'DPP = Gross / 1.11, DPP Lain = 11/12, PPN 12%, PPh 2%' },
  { value: 'PRIBADI', label: 'Pribadi (2,5%)', npwp_type: 'PRIBADI', pph_type: 'PRIBADI', hint: 'DPP = Gross / 1.11, tanpa PPN, PPh 2,5%' },
  { value: 'PRIBADI PKP', label: 'Pribadi PKP (2,5%)', npwp_type: 'PRIBADI PKP', pph_type: 'PRIBADI', hint: 'DPP = Gross / 1.11, DPP Lain = 11/12, PPN 12%, PPh 2,5%' },
  { value: 'BONUS', label: 'Bonus (15%)', npwp_type: 'BONUS', pph_type: 'BONUS', hint: 'DPP = Gross, tanpa PPN, PPh 15%' },
  { value: 'BADAN NON', label: 'Badan Non (2%)', npwp_type: 'BADAN NON', pph_type: 'BADAN NON', hint: 'DPP = Gross / 1.11, tanpa PPN, PPh 2%' },
  { value: 'BADAN PP.55', label: 'Badan PP.55 (0,5%)', npwp_type: 'BADAN PP.55', pph_type: 'BADAN PP.55', hint: 'DPP = Gross / 1.11, tanpa PPN, PPh Final 0,5%' },
];

const npwpTypeOptions = computed(() => {
  const base = ['BADAN', 'PRIBADI', 'PRIBADI PKP', 'BONUS', 'BADAN NON', 'BADAN PP.55'];
  const current = String(form.npwp_type || '').trim().toUpperCase();
  return current && !base.includes(current) ? [...base, current] : base;
});

const pphTypeOptions = computed(() => {
  const base = [
    { value: 'BADAN', label: 'BADAN (2%)' },
    { value: 'PRIBADI', label: 'PRIBADI (2,5%)' },
    { value: 'BONUS', label: 'BONUS (15%)' },
    { value: 'BADAN NON', label: 'BADAN NON (2%)' },
    { value: 'BADAN PP.55', label: 'BADAN PP.55 (0,5%)' },
  ];
  const current = String(form.pph_type || '').trim().toUpperCase();
  return current && !base.some((o) => o.value === current) ? [...base, { value: current, label: current }] : base;
});

watch(
  () => [props.modelValue, props.draft],
  ([open, d]) => {
    if (!open || !d) return;
    errorMessage.value = '';
    form.cn_number = d.cn_number || '';
    form.invoice_date = d.invoice_date || '';
    form.invoice_type = d.invoice_type || 'REGULAR';
    form.dealer_name = d.dealer_name || '';
    form.dealer_code = d.dealer_code || '';
    form.kode_bt = d.kode_bt || '';
    form.customer_name = d.customer_name || '';
    form.region = d.region || '';
    form.dsa = d.dsa || '';
    form.rsm = d.rsm || '';
    form.npwp = d.npwp || '';
    form.npwp_name = d.npwp_name || '';
    form.npwp_type = String(d.npwp_type || 'BADAN').trim().toUpperCase();
    form.pph_type = String(d.pph_type || (form.npwp_type === 'PRIBADI' ? 'PRIBADI' : 'BADAN')).trim().toUpperCase();
    form.support_amount = Number(d.support_amount) || 0;
    form.dpp = Number(d.dpp) || 0;
    form.dpp_lain = Number(d.dpp_lain) || 0;
    form.ppn = Number(d.ppn) || 0;
    form.pph = Number(d.pph) || 0;
    form.netpay = Number(d.netpay) || 0;
    form.program_name = d.program_name || '';
    form.program_period = d.program_period || '';
    form.address = d.address || '';
    form.email = d.email || '';
    form.whatsapp = d.whatsapp || '';
    form.ref_note = d.ref_note || '';
  },
  { immediate: true }
);

const isPp55Tax = (npwpType, pphType = '') => {
  const combined = `${String(npwpType || '').trim().toUpperCase()} ${String(pphType || '').trim().toUpperCase()}`;
  return combined.includes('PP.55') || combined.includes('PP 55') || combined.includes('PP55') || combined.includes('PPH FINAL');
};

const determinePphRate = (pphType) => {
  const t = String(pphType || '').trim().toUpperCase();
  if (['BADAN PP.55', 'BADAN PP 55', 'BADAN PP55', 'PP.55', 'PP 55', 'PP55', 'PKP PP.55', '0.5%', '0,5%', '0.005', '0,005'].includes(t)) return 0.005;
  if (['BADAN', 'BADAN NON', '2%', '2', '0.02', '0,02'].includes(t)) return 0.02;
  if (['BONUS', '15%', '15', '0.15', '0,15'].includes(t)) return 0.15;
  return 0.025;
};

const isDppLainEligible = (npwpType, pphType) => {
  const npwp = String(npwpType || '').trim().toUpperCase();
  const pph = String(pphType || '').trim().toUpperCase();
  if (['BONUS', 'REFUND'].includes(npwp) || ['BONUS', 'REFUND'].includes(pph)) return false;
  if (isPp55Tax(npwp, pph)) return false;
  if (npwp.includes('NON PKP') || npwp.includes('NON-PKP') || npwp.includes('NON NPWP') || npwp.includes('BADAN NON') || npwp === 'NON') return false;
  const isPphNonPkp = pph.includes('NON PKP') || pph.includes('NON-PKP') || pph.includes('NON NPWP') || pph.includes('BADAN NON') || pph === 'NON';
  if (npwp.includes('BADAN') || npwp.includes('PKP')) return true;
  if (!isPphNonPkp && (pph.includes('BADAN') || pph.includes('PKP'))) return true;
  return false;
};

// Ikuti rumus persis InvoiceCalculator::calculateFromValues() CV TOP
const recalculateTaxes = () => {
  const support = Number(form.support_amount) || 0;
  const npwp = String(form.npwp_type || '').trim().toUpperCase();
  const pphType = String(form.pph_type || '').trim().toUpperCase();
  const pphRate = (npwp === 'BONUS' || pphType === 'BONUS')
    ? 0.15
    : (isPp55Tax(npwp, pphType) ? 0.005 : determinePphRate(pphType));

  const dpp = (npwp === 'BONUS' || pphType === 'BONUS') ? support : Math.round(support / 1.11);
  const dppLain = isDppLainEligible(npwp, pphType) ? Math.round((dpp * 11) / 12) : 0;
  const ppn = Math.round(dppLain * 0.12);
  const pph = Math.round(dpp * pphRate);
  const netpay = Math.round(dpp + ppn - pph);

  form.dpp = dpp;
  form.dpp_lain = dppLain;
  form.ppn = ppn;
  form.pph = pph;
  form.netpay = netpay;
};

const isActivePreset = (preset) => {
  const npwp = String(form.npwp_type || '').trim().toUpperCase();
  const pph = String(form.pph_type || '').trim().toUpperCase();
  if (preset.value === 'BONUS') {
    return npwp === 'BONUS' || pph === 'BONUS';
  }
  if (preset.value === 'BADAN PP.55') {
    return isPp55Tax(npwp, pph);
  }
  return npwp === preset.value;
};

const applyTaxPreset = (preset) => {
  form.npwp_type = preset.npwp_type;
  form.pph_type = preset.pph_type;
  recalculateTaxes();
};

const onNpwpTypeChange = () => {
  const matched = taxPresets.find((p) => p.value === String(form.npwp_type || '').trim().toUpperCase());
  if (matched) {
    form.pph_type = matched.pph_type;
  }
  recalculateTaxes();
};

const updateNetpayFromTaxFields = () => {
  form.netpay = Math.round((Number(form.dpp) || 0) + (Number(form.ppn) || 0) - (Number(form.pph) || 0));
};

const close = () => {
  if (!saving.value) {
    emit('update:modelValue', false);
  }
};

const submit = async () => {
  if (!props.draft?.id || saving.value) return;
  saving.value = true;
  errorMessage.value = '';
  try {
    const res = await axios.put(`/api/drafts/${props.draft.id}`, {
      cn_number: form.cn_number,
      invoice_date: form.invoice_date,
      invoice_type: form.invoice_type,
      dealer_name: form.dealer_name,
      dealer_code: form.dealer_code,
      kode_bt: form.kode_bt,
      customer_name: form.customer_name,
      region: form.region,
      dsa: form.dsa,
      rsm: form.rsm,
      npwp: form.npwp,
      npwp_name: form.npwp_name,
      npwp_type: form.npwp_type,
      pph_type: form.pph_type,
      support_amount: Number(form.support_amount) || 0,
      dpp: Number(form.dpp) || 0,
      dpp_lain: Number(form.dpp_lain) || 0,
      ppn: Number(form.ppn) || 0,
      pph: Number(form.pph) || 0,
      netpay: Number(form.netpay) || 0,
      program_name: form.program_name,
      program_period: form.program_period,
      address: form.address,
      email: form.email,
      whatsapp: form.whatsapp,
      ref_note: form.ref_note,
    });
    emit('updated', res.data?.draft || res.data?.data || res.data);
    emit('update:modelValue', false);
  } catch (err) {
    const errors = err.response?.data?.errors;
    errorMessage.value = errors ? Object.values(errors).flat().join(' ') : (err.response?.data?.message || 'Gagal memperbarui draft.');
  } finally {
    saving.value = false;
  }
};
</script>

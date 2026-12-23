<template>
  <Teleport to="body">
    <Transition name="modal-fade">
      <div
        v-if="modelValue && invoice"
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        @click.self="close"
      >
        <div class="absolute inset-0 bg-black/40 backdrop-blur-xs" @click="close" />

        <div class="relative z-10 w-full max-w-2xl flex flex-col max-h-[90vh] bg-white rounded-xl shadow-xl border border-gray-200" role="dialog" aria-modal="true">
          <!-- Header -->
          <div class="px-6 pt-5 pb-4 border-b border-gray-100 flex items-start justify-between gap-4 shrink-0">
            <div class="min-w-0">
              <h3 class="text-base font-semibold text-gray-950">{{ isDraft ? 'Edit Draft Invoice' : 'Edit Invoice' }}</h3>
              <p class="mt-0.5 text-xs text-gray-500 truncate">{{ isDraft ? (invoice.cn_number ? `CN ${invoice.cn_number}` : `Draft #${invoice.id}`) : invoice.invoice_number }} · {{ invoice.dealer_name }}</p>
            </div>
            <button type="button" @click="close" class="p-1 -m-1 text-gray-400 hover:text-gray-700 cursor-pointer shrink-0" title="Tutup">
              <XIcon class="w-4 h-4" />
            </button>
          </div>

          <!-- Body -->
          <form @submit.prevent="submit" class="flex flex-col flex-1 min-h-0">
            <div class="px-6 py-4 space-y-4 overflow-y-auto text-xs">
              <div v-if="errorMessage" class="p-3 rounded-lg bg-rose-50 text-rose-700 border border-rose-200 flex items-center gap-2">
                <AlertCircleIcon class="w-4 h-4 shrink-0" />
                <span>{{ errorMessage }}</span>
              </div>

              <!-- Kategori Pajak Cepat (misal PKP -> BONUS) -->
              <div class="p-3.5 rounded-lg bg-gray-50 border border-gray-200 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <p class="font-semibold text-gray-900">Kategori Pajak & Perhitungan Otomatis</p>
                    <p class="text-[11px] text-gray-500">Pilih kategori (mis. ganti PKP ke BONUS) untuk hitung ulang DPP, PPN, PPh, dan Net Pay otomatis.</p>
                  </div>
                  <button
                    type="button"
                    @click="recalculateTaxes"
                    class="h-7 px-2.5 inline-flex items-center gap-1 rounded-md border border-gray-300 bg-white hover:bg-gray-100 text-[11px] font-medium text-gray-700 cursor-pointer"
                  >
                    <RefreshCwIcon class="w-3 h-3" />
                    <span>Hitung Ulang</span>
                  </button>
                </div>

                <div class="flex flex-wrap gap-1.5">
                  <button
                    v-for="preset in taxPresets"
                    :key="preset.value"
                    type="button"
                    @click="applyTaxPreset(preset)"
                    :class="[
                      'h-7 px-2.5 rounded-md border text-[11px] font-semibold transition cursor-pointer',
                      isActivePreset(preset)
                        ? 'bg-gray-900 text-white border-gray-900 dark:bg-slate-100 dark:text-slate-900 dark:border-slate-100'
                        : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100',
                    ]"
                    :title="preset.hint"
                  >
                    {{ preset.label }}
                  </button>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <div>
                    <label for="edit-inv-npwp-type" :class="labelClass">Jenis NPWP</label>
                    <input
                      id="edit-inv-npwp-type"
                      v-model="form.npwp_type"
                      type="text"
                      list="edit-inv-npwp-options"
                      :class="[inputClass, 'uppercase']"
                      @change="onTaxInputChange"
                    />
                    <datalist id="edit-inv-npwp-options">
                      <option value="PKP" />
                      <option value="NON PKP" />
                      <option value="PKP PRIBADI" />
                      <option value="NON PKP BADAN" />
                      <option value="PKP PP.55" />
                      <option value="BONUS" />
                      <option value="REFUND" />
                      <option value="BADAN" />
                      <option value="PRIBADI" />
                    </datalist>
                  </div>
                  <div>
                    <label for="edit-inv-pph-type" :class="labelClass">Jenis PPh / Tarif</label>
                    <input
                      id="edit-inv-pph-type"
                      v-model="form.pph_type"
                      type="text"
                      list="edit-inv-pph-options"
                      :class="[inputClass, 'uppercase']"
                      @change="onTaxInputChange"
                    />
                    <datalist id="edit-inv-pph-options">
                      <option value="BADAN" />
                      <option value="PRIBADI" />
                      <option value="BADAN NON" />
                      <option value="PP.55" />
                      <option value="BONUS" />
                      <option value="REFUND" />
                    </datalist>
                  </div>
                  <div>
                    <label for="edit-inv-support" :class="labelClass">Support Amount (Gross)</label>
                    <input
                      id="edit-inv-support"
                      v-model.number="form.support_amount"
                      type="number"
                      step="any"
                      min="0"
                      :class="inputClass"
                      @input="recalculateTaxes"
                    />
                  </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2.5 pt-1">
                  <div>
                    <label for="edit-inv-dpp" :class="labelClass">DPP</label>
                    <input id="edit-inv-dpp" v-model.number="form.dpp" type="number" step="any" min="0" :class="inputClass" @input="updateNetpayFromTaxFields" />
                  </div>
                  <div>
                    <label for="edit-inv-dpp-lain" :class="labelClass">DPP Lain</label>
                    <input id="edit-inv-dpp-lain" v-model.number="form.dpp_lain" type="number" step="any" min="0" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-inv-ppn" :class="labelClass">PPN 12%</label>
                    <input id="edit-inv-ppn" v-model.number="form.ppn" type="number" step="any" min="0" :class="inputClass" @input="updateNetpayFromTaxFields" />
                  </div>
                  <div>
                    <label for="edit-inv-pph" :class="labelClass">PPh</label>
                    <input id="edit-inv-pph" v-model.number="form.pph" type="number" step="any" min="0" :class="inputClass" @input="updateNetpayFromTaxFields" />
                  </div>
                  <div class="col-span-2 sm:col-span-1">
                    <label for="edit-inv-netpay" :class="labelClass">Total Net Pay</label>
                    <input id="edit-inv-netpay" v-model.number="form.netpay" type="number" step="any" min="0" :class="[inputClass, 'font-bold text-gray-950']" />
                  </div>
                </div>
              </div>

              <!-- Identitas & Detail -->
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label for="edit-inv-number" :class="labelClass">{{ isDraft ? 'No. CN *' : 'Nomor Invoice *' }}</label>
                  <input id="edit-inv-number" v-model="form.invoice_number" type="text" required :class="inputClass" />
                </div>
                <div v-if="isDraft && isMsi">
                  <label for="edit-inv-no-ref" :class="labelClass">No. ref</label>
                  <input id="edit-inv-no-ref" v-model="form.no_ref" type="text" placeholder="Contoh: 2612000090" :class="inputClass" />
                </div>
                <div>
                  <label for="edit-inv-date" :class="labelClass">Tanggal Invoice</label>
                  <input id="edit-inv-date" v-model="form.invoice_date" type="text" placeholder="YYYY-MM-DD / dd/mm/yyyy" :class="inputClass" />
                </div>
                <div>
                  <label for="edit-inv-dealer" :class="labelClass">Nama Dealer *</label>
                  <input id="edit-inv-dealer" v-model="form.dealer_name" type="text" required :class="inputClass" />
                </div>
                <div v-if="isDraft" class="grid grid-cols-2 gap-2">
                  <div>
                    <label for="edit-inv-kode-bt" :class="labelClass">Shop Code / BT</label>
                    <input id="edit-inv-kode-bt" v-model="form.kode_bt" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-inv-code" :class="labelClass">Kode Dealer</label>
                    <input id="edit-inv-code" v-model="form.dealer_code" type="text" :class="inputClass" />
                  </div>
                </div>
                <div v-else>
                  <label for="edit-inv-code" :class="labelClass">Kode Dealer / BT</label>
                  <input id="edit-inv-code" v-model="form.dealer_code" type="text" :class="inputClass" />
                </div>
                <template v-if="isDraft">
                  <div>
                    <label for="edit-inv-region" :class="labelClass">Region Code</label>
                    <input id="edit-inv-region" v-model="form.region" type="text" :class="inputClass" />
                  </div>
                  <div class="grid grid-cols-2 gap-2">
                    <div>
                      <label for="edit-inv-dsa" :class="labelClass">Sales</label>
                      <input id="edit-inv-dsa" v-model="form.dsa" type="text" :class="inputClass" />
                    </div>
                    <div>
                      <label for="edit-inv-rsm" :class="labelClass">ASM</label>
                      <input id="edit-inv-rsm" v-model="form.rsm" type="text" :class="inputClass" />
                    </div>
                  </div>
                </template>
                <div>
                  <label for="edit-inv-npwp" :class="labelClass">NPWP</label>
                  <input id="edit-inv-npwp" v-model="form.npwp" type="text" :class="inputClass" />
                </div>
                <div>
                  <label for="edit-inv-npwp-name" :class="labelClass">Nama NPWP</label>
                  <input id="edit-inv-npwp-name" v-model="form.npwp_name" type="text" :class="inputClass" />
                </div>
                <div>
                  <label for="edit-inv-program" :class="labelClass">Nama Program (Remark I)</label>
                  <input id="edit-inv-program" v-model="form.program_name" type="text" :class="inputClass" />
                </div>
                <div>
                  <label for="edit-inv-period" :class="labelClass">Periode Program</label>
                  <input id="edit-inv-period" v-model="form.program_period" type="text" :class="inputClass" />
                </div>
                <template v-if="isDraft">
                  <div>
                    <label for="edit-inv-item-name" :class="labelClass">Remark / Item</label>
                    <input id="edit-inv-item-name" v-model="form.item_name" type="text" :class="inputClass" />
                  </div>
                  <div>
                    <label for="edit-inv-address" :class="labelClass">Alamat</label>
                    <input id="edit-inv-address" v-model="form.address" type="text" :class="inputClass" />
                  </div>
                </template>
                <div>
                  <label for="edit-inv-email" :class="labelClass">Email</label>
                  <input id="edit-inv-email" v-model="form.email" type="text" :class="inputClass" />
                </div>
                <div>
                  <label for="edit-inv-wa" :class="labelClass">WhatsApp</label>
                  <input id="edit-inv-wa" v-model="form.whatsapp" type="text" :class="inputClass" />
                </div>
                <div>
                  <label for="edit-inv-type" :class="labelClass">Tipe Invoice</label>
                  <select id="edit-inv-type" v-model="form.invoice_type" :class="[inputClass, 'cursor-pointer']">
                    <option value="REGULAR">REGULAR</option>
                    <option value="DSA">DSA</option>
                    <option value="NPS FL">NPS FL</option>
                  </select>
                </div>
                <div>
                  <label for="edit-inv-ref" :class="labelClass">Ref Note / PO No.</label>
                  <input id="edit-inv-ref" v-model="form.ref_note" type="text" :class="inputClass" />
                </div>
              </div>
            </div>

            <!-- Footer -->
            <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex items-center justify-end gap-2.5 shrink-0">
              <button
                type="button"
                @click="close"
                :disabled="saving"
                class="h-9 px-4 text-xs font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition cursor-pointer disabled:opacity-50"
              >
                Batal
              </button>
              <button
                type="submit"
                :disabled="saving"
                class="h-9 px-4 text-xs font-medium text-white bg-gray-900 rounded-lg hover:bg-gray-800 dark:bg-slate-100 dark:text-slate-900 dark:hover:bg-white transition inline-flex items-center gap-2 cursor-pointer disabled:opacity-50"
              >
                <span v-if="saving" class="w-3.5 h-3.5 border-2 border-current border-t-transparent rounded-full animate-spin" />
                <span>{{ saving ? 'Menyimpan...' : submitLabel }}</span>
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
import { useRoute } from 'vue-router';
import axios from 'axios';
import { X as XIcon, AlertCircle as AlertCircleIcon, RefreshCw as RefreshCwIcon } from '@lucide/vue';
import { companySlug } from '@/composables/useCompany';

const route = useRoute();

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  invoice: { type: Object, default: null },
  resourceType: { type: String, default: 'invoice' },
});

const isMsi = computed(() => companySlug === 'msi' || props.invoice?.brand === 'motopad' || route.params.brand === 'motopad');

const emit = defineEmits(['update:modelValue', 'updated']);
const isDraft = computed(() => props.resourceType === 'draft');
const submitLabel = computed(() => {
  if (!isDraft.value) return 'Simpan & Generate Ulang PDF';
  return props.invoice?.status === 'invoiced' ? 'Simpan & Perbarui Invoice' : 'Simpan Perubahan Draft';
});

const inputClass = 'w-full h-9 px-3 text-xs bg-white text-gray-900 placeholder:text-gray-400 border border-gray-300 rounded-lg focus:outline-none focus:ring-1 focus:ring-gray-900 focus:border-gray-900 transition-colors';
const labelClass = 'block text-[11px] font-medium text-gray-700 mb-1';

const taxPresets = [
  { value: 'PKP', label: 'PKP (2%)', npwp_type: 'PKP', pph_type: 'BADAN', hint: 'DPP + PPN 12% (DPP Lain) - PPh 23 2%' },
  { value: 'NON PKP', label: 'NON PKP (2,5%)', npwp_type: 'NON PKP', pph_type: 'PRIBADI', hint: 'DPP tanpa PPN - PPh 21 2,5%' },
  { value: 'PKP PRIBADI', label: 'PKP PRIBADI (2,5%)', npwp_type: 'PKP PRIBADI', pph_type: 'PRIBADI', hint: 'DPP + PPN 12% - PPh 21 2,5%' },
  { value: 'NON PKP BADAN', label: 'NON PKP BADAN (2%)', npwp_type: 'NON PKP BADAN', pph_type: 'BADAN NON', hint: 'DPP tanpa PPN - PPh 23 2%' },
  { value: 'PKP PP.55', label: 'PKP PP.55 (0,5%)', npwp_type: 'PKP PP.55', pph_type: 'PP.55', hint: 'DPP tanpa PPN - PPh Final 0,5%' },
  { value: 'BONUS', label: 'BONUS (15%)', npwp_type: 'BONUS', pph_type: 'BONUS', hint: 'DPP = Gross tanpa PPN - PPh 23 15%' },
  { value: 'REFUND', label: 'REFUND (0%)', npwp_type: 'REFUND', pph_type: 'REFUND', hint: 'Bebas pajak (0%)' },
];

const form = reactive({
  invoice_number: '',
  cn_number: '',
  no_ref: '',
  invoice_date: '',
  invoice_type: 'REGULAR',
  dealer_name: '',
  dealer_code: '',
  kode_bt: '',
  region: '',
  dsa: '',
  rsm: '',
  item_name: '',
  address: '',
  npwp: '',
  npwp_name: '',
  npwp_type: '',
  pph_type: '',
  support_amount: 0,
  dpp: 0,
  dpp_lain: 0,
  ppn: 0,
  pph: 0,
  netpay: 0,
  program_name: '',
  program_period: '',
  email: '',
  whatsapp: '',
  ref_note: '',
});

const saving = ref(false);
const errorMessage = ref('');

watch(
  () => [props.modelValue, props.invoice],
  ([open, inv]) => {
    if (!open || !inv) return;
    errorMessage.value = '';
    const dpp = Number(inv.dpp || 0);
    const ppn = Number(inv.ppn || 0);
    const support = Number(inv.support_amount || 0);
    form.invoice_number = isDraft.value ? (inv.cn_number || '') : (inv.invoice_number || '');
    form.cn_number = inv.cn_number || inv.invoice_number || '';
    form.no_ref = inv.no_ref || '';
    form.invoice_date = inv.invoice_date || '';
    form.invoice_type = (inv.invoice_type || 'REGULAR').toUpperCase() === 'REGULER' ? 'REGULAR' : (inv.invoice_type || 'REGULAR');
    form.dealer_name = inv.dealer_name || '';
    form.dealer_code = inv.dealer_code || '';
    form.kode_bt = inv.kode_bt || '';
    form.region = inv.region || '';
    form.dsa = inv.dsa || '';
    form.rsm = inv.rsm || '';
    form.item_name = inv.item_name || '';
    form.address = inv.address || '';
    form.npwp = inv.npwp || '';
    form.npwp_name = inv.npwp_name || '';
    form.npwp_type = inv.npwp_type || '';
    form.pph_type = inv.pph_type || '';
    form.support_amount = support > 0 ? support : Math.round(dpp + ppn);
    form.dpp = dpp;
    form.dpp_lain = Number(inv.dpp_lain || 0);
    form.ppn = ppn;
    form.pph = Number(inv.pph || 0);
    form.netpay = Number(inv.netpay || 0);
    form.program_name = inv.program_name || '';
    form.program_period = inv.program_period || '';
    form.email = inv.email || inv.recipient_email || '';
    form.whatsapp = inv.whatsapp || inv.draft?.whatsapp || '';
    form.ref_note = inv.ref_note || '';
  },
  { immediate: true }
);

const isPp55Tax = (npwpType, pphType = '') => {
  const combined = `${String(npwpType || '').trim().toUpperCase()} ${String(pphType || '').trim().toUpperCase()}`;
  return combined.includes('PP.55') || combined.includes('PP 55') || combined.includes('PP55') || combined.includes('PPH FINAL');
};

const isActivePreset = (preset) => {
  const npwp = String(form.npwp_type || '').trim().toUpperCase();
  if (preset.value === 'PKP PP.55') return isPp55Tax(npwp, form.pph_type);
  return npwp === preset.value;
};

const resolvePphRate = (pphType) => {
  const t = String(pphType || '').trim().toUpperCase();
  if (['REFUND', '0%', '0'].includes(t)) return 0;
  if (['PP.55', 'PP 55', 'PP55', 'PKP PP.55', 'PKP PP 55', 'PKP PP55', 'BADAN PP.55', 'BADAN PP 55', 'BADAN PP55', 'PPH FINAL', 'PPH FINAL 0,5%', 'PPH FINAL 0.5%', '0.5%', '0,5%', '0.005', '0,005'].includes(t)) return 0.005;
  if (['BADAN', 'BADAN NON', 'NON PKP BADAN', 'BADAN NON PKP', 'PPH 23 2%', '2%', '2', '0.02', '0,02'].includes(t)) return 0.02;
  if (['BONUS', 'PPH 23 15%', '15%', '15', '0.15', '0,15'].includes(t)) return 0.15;
  return 0.025;
};

const isDppLainEligible = (npwpType, pphType) => {
  const npwp = String(npwpType || '').trim().toUpperCase();
  const pph = String(pphType || '').trim().toUpperCase();
  if (['BONUS', 'REFUND'].includes(npwp) || ['BONUS', 'REFUND'].includes(pph)) return false;
  if (isPp55Tax(npwp, pph)) return false;
  if (npwp.includes('NON PKP') || npwp.includes('NON-PKP') || npwp.includes('NON NPWP') || npwp.includes('BADAN NON') || npwp === 'NON') return false;
  const pphNonPkp = pph.includes('NON PKP') || pph.includes('NON-PKP') || pph.includes('NON NPWP') || pph.includes('BADAN NON') || pph === 'NON';
  if (npwp.includes('BADAN') || npwp.includes('PKP')) return true;
  return !pphNonPkp && (pph.includes('BADAN') || pph.includes('PKP'));
};

// Ikuti rumus persis InvoiceCalculator::calculateFromValues()
const recalculateTaxes = () => {
  const support = Number(form.support_amount) || 0;
  const npwp = String(form.npwp_type || '').trim().toUpperCase();
  const pphType = String(form.pph_type || '').trim().toUpperCase();

  if (npwp === 'REFUND' || pphType === 'REFUND') {
    form.dpp = 0;
    form.dpp_lain = 0;
    form.ppn = 0;
    form.pph = 0;
    form.netpay = Math.round(support);
    return;
  }

  let pphRate = resolvePphRate(pphType);
  let dpp = 0;
  if (npwp === 'BONUS' || pphType === 'BONUS') {
    pphRate = 0.15;
    dpp = support;
  } else {
    if (isPp55Tax(npwp, pphType)) pphRate = 0.005;
    dpp = Math.round(support / 1.11);
  }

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

const applyTaxPreset = (preset) => {
  form.npwp_type = preset.npwp_type;
  form.pph_type = preset.pph_type;
  recalculateTaxes();
};

const onTaxInputChange = () => {
  const npwp = String(form.npwp_type || '').trim().toUpperCase();
  const matched = taxPresets.find((p) => p.value === npwp);
  if (matched) {
    form.npwp_type = matched.npwp_type;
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
  if (!props.invoice?.id || saving.value) return;
  saving.value = true;
  errorMessage.value = '';
  try {
    const payload = {
      cn_number: isDraft.value ? form.invoice_number : (form.invoice_number !== (props.invoice?.invoice_number || '') ? form.invoice_number : form.cn_number),
      invoice_date: form.invoice_date,
      invoice_type: form.invoice_type,
      dealer_name: form.dealer_name,
      dealer_code: form.dealer_code,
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
      email: form.email,
      whatsapp: form.whatsapp,
      ref_note: form.ref_note,
    };

    if (isDraft.value) {
      Object.assign(payload, {
        no_ref: form.no_ref,
        kode_bt: form.kode_bt,
        region: form.region,
        dsa: form.dsa,
        rsm: form.rsm,
        item_name: form.item_name,
        address: form.address,
      });
    } else {
      payload.invoice_number = form.invoice_number;
    }

    const endpoint = isDraft.value ? `/api/drafts/${props.invoice.id}` : `/api/invoices/${props.invoice.id}`;
    const res = await axios.put(endpoint, payload);
    emit('updated', res.data?.draft || res.data?.data || res.data);
    emit('update:modelValue', false);
  } catch (err) {
    const errors = err.response?.data?.errors;
    errorMessage.value = errors ? Object.values(errors).flat().join(' ') : (err.response?.data?.message || (isDraft.value ? 'Gagal memperbarui draft.' : 'Gagal memperbarui invoice.'));
  } finally {
    saving.value = false;
  }
};
</script>

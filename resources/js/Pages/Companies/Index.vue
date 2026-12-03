<template>
  <section class="mx-auto max-w-4xl px-4 py-8 sm:px-6">
    <h1 class="text-xl sm:text-2xl font-semibold tracking-tight text-gray-950 dark:text-white">Perusahaan</h1>
    <p class="mt-1.5 text-sm text-gray-500 dark:text-slate-400">Pilih badan usaha untuk mengelola master dan transaksi.</p>
    <p v-if="error" class="mt-6 text-sm text-red-600">{{ error }}</p>

    <div class="mt-6 grid gap-4 sm:grid-cols-2">
      <button
        v-for="(company, index) in companies"
        :key="company.id"
        type="button"
        :disabled="Boolean(switchingSlug)"
        class="company-card group rounded-xl border bg-white dark:bg-slate-900 p-5 text-left transition-all duration-200 ease-out cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#1769e0]/30"
        :class="[
          company.slug === companySlug || switchingSlug === company.slug
            ? 'border-gray-900 dark:border-slate-300 bg-gray-50/70 dark:bg-slate-800/70'
            : 'border-gray-200 dark:border-slate-800 hover:border-gray-400 dark:hover:border-slate-600 hover:bg-gray-50/50 dark:hover:bg-slate-800/40',
          switchingSlug && switchingSlug !== company.slug && 'opacity-45',
        ]"
        :style="{ '--item-delay': `${index * 60}ms` }"
        @click="handleSwitch(company.slug)"
      >
        <div class="flex items-center justify-between gap-4">
          <span class="h-11 flex items-center dark:bg-white/95 dark:rounded-lg dark:px-2.5 dark:py-1">
            <img
              :src="getCompanyMeta(company.slug).logo"
              :alt="company.name"
              class="max-h-9 max-w-[130px] w-auto object-contain transition-transform duration-200 ease-out group-hover:scale-[1.03]"
            />
          </span>
          <span
            v-if="switchingSlug === company.slug"
            class="h-4 w-4 border-2 border-gray-300 border-t-gray-900 dark:border-slate-600 dark:border-t-white rounded-full animate-spin shrink-0"
          ></span>
          <span
            v-else-if="company.slug === companySlug"
            class="rounded-full bg-gray-900 dark:bg-white px-2.5 py-0.5 text-[11px] font-medium text-white dark:text-gray-900 shrink-0"
          >
            Aktif
          </span>
          <ChevronRight
            v-else
            class="w-4 h-4 text-gray-400 group-hover:text-gray-900 dark:group-hover:text-white transition-transform duration-200 group-hover:translate-x-0.5 shrink-0"
          />
        </div>

        <p class="mt-4 text-sm font-semibold text-gray-950 dark:text-white">{{ company.name }}</p>
        <p class="mt-1 text-xs text-gray-500 dark:text-slate-400">Dealer, brand, program, dan invoice dikelola terpisah.</p>
      </button>
    </div>

    <p class="mt-5 text-xs text-gray-500 dark:text-slate-400">
      PT MEDIA SELULAR INDONESIA memakai layout invoice CV TOP SELULAR. Isi badan usaha di Master Badan Usaha sebelum membuat invoice PT MEDIA SELULAR INDONESIA.
    </p>
  </section>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import axios from 'axios';
import { ChevronRight } from 'lucide-vue-next';
import { useCompany } from '../../composables/useCompany';

const { companySlug, getCompanyMeta, switchCompany } = useCompany();
const companies = ref([]);
const error = ref('');
const switchingSlug = ref(null);

function handleSwitch(slug) {
  if (switchingSlug.value) return;
  switchingSlug.value = slug;
  setTimeout(() => {
    switchCompany(slug);
  }, 200);
}

onMounted(async () => {
  try {
    companies.value = (await axios.get('/api/companies')).data.data;
  } catch {
    error.value = 'Daftar perusahaan belum berhasil dimuat. Silakan muat ulang halaman.';
  }
});
</script>

<style scoped>
.company-card {
  animation: company-fade-up 320ms cubic-bezier(0.22, 1, 0.36, 1) var(--item-delay, 0ms) backwards;
}

@keyframes company-fade-up {
  from {
    opacity: 0;
    transform: translateY(8px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

@media (prefers-reduced-motion: reduce) {
  .company-card {
    animation: none;
  }
}
</style>

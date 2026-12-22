import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { companySlug } from './useCompany';

const CV_TOP_AREAS = [
  { value: 'jabar', label: 'Jawa Barat', short: 'JABAR' },
  { value: 'jateng', label: 'Jawa Tengah', short: 'JATENG' },
];

const CV_TOP_MASTER_AREAS = [
  ...CV_TOP_AREAS,
  { value: 'nasional', label: 'Nasional', short: 'NASIONAL' },
];

const MSI_AREAS = [
  { value: 'jabar', label: 'Nasional', short: '' },
];

// CV TOP memakai 2 area (Jabar/Jateng); MSI memakai 1 area nasional dengan filter 12 region
export const HAS_MULTI_AREA = companySlug !== 'msi';

export const AREAS = HAS_MULTI_AREA ? CV_TOP_AREAS : MSI_AREAS;

// Master Region & Master AR CV TOP juga mendukung area Nasional (khusus Motopad)
export const MASTER_AREAS = HAS_MULTI_AREA ? CV_TOP_MASTER_AREAS : MSI_AREAS;

export const DEFAULT_AREA = 'jabar';

export const AREA_ROUTE_PATTERN = CV_TOP_AREAS.map((a) => a.value).join('|');
export const MASTER_AREA_ROUTE_PATTERN = CV_TOP_MASTER_AREAS.map((a) => a.value).join('|');

export function findArea(value) {
  return AREAS.find((a) => a.value === value) || AREAS[0];
}

export function findMasterArea(value) {
  return MASTER_AREAS.find((a) => a.value === value) || MASTER_AREAS[0];
}

/**
 * Area aktif berdasarkan parameter :area di URL.
 */
export function useArea() {
  const route = useRoute();
  const area = computed(() => findArea(route.params.area));
  const hasMultiArea = computed(() => HAS_MULTI_AREA && route.params.brand !== 'motopad');

  return { area, areas: AREAS, hasMultiArea };
}

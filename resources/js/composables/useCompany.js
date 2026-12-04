import { computed } from 'vue';

export const COMPANY_META = {
  top: {
    slug: 'top',
    name: 'CV TOP SELULAR',
    shortName: 'CV TOP Selular',
    logo: '/images/logos/cv-top-selular.png',
  },
  msi: {
    slug: 'msi',
    name: 'PT MEDIA SELULAR INDONESIA',
    shortName: 'PT Media Selular Indonesia',
    logo: '/images/logos/msi.png',
  },
};

export function getCompanyMeta(slug) {
  return COMPANY_META[slug] || {
    slug,
    name: String(slug || '').toUpperCase(),
    shortName: String(slug || '').toUpperCase(),
    logo: '/images/logos/cv-top-selular.png',
  };
}

const params = new URLSearchParams(window.location.search);
const isPublic = /^\/(form(?:\/|-)|form-submission)/.test(window.location.pathname);
export const companySlug = params.get('company') || (isPublic ? 'top' : sessionStorage.getItem('scm-company') || 'top');
if (!isPublic) sessionStorage.setItem('scm-company', companySlug);

export function companyUrl(path) {
  const url = new URL(path, window.location.origin);
  url.searchParams.set('company', companySlug);
  return url.pathname + url.search + url.hash;
}

export function switchCompany(slug, targetPath = '/dashboard') {
  sessionStorage.setItem('scm-company', slug);
  const url = new URL(targetPath, window.location.origin);
  url.searchParams.set('company', slug);
  window.location.assign(url.pathname + url.search + url.hash);
}

export function useCompany() {
  const company = computed(() => getCompanyMeta(companySlug));

  return {
    companySlug,
    company,
    companyName: computed(() => company.value.name),
    companyLogo: computed(() => company.value.logo),
    getCompanyMeta,
    switchCompany,
  };
}

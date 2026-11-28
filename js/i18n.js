export function createI18n({
  locales,
  fallbackLocale = 'it',
  storageKey,
  storageGet,
  storageSet,
  withTimeout,
  timeoutMs = 7000,
}) {
  const supportedLocales = Array.isArray(locales) ? locales : [];
  const state = {
    locale: fallbackLocale,
    messages: {},
    fallback: {},
  };

  function getByPath(source, key) {
    return String(key || '')
      .split('.')
      .reduce((value, part) => (
        value && Object.prototype.hasOwnProperty.call(value, part) ? value[part] : undefined
      ), source);
  }

  function interpolate(template, params = {}) {
    return String(template).replace(/\{(\w+)\}/g, (match, key) => (
      Object.prototype.hasOwnProperty.call(params, key) ? String(params[key]) : match
    ));
  }

  function lookup(key) {
    return getByPath(state.messages, key) ?? getByPath(state.fallback, key);
  }

  function t(key, params = {}, fallback = '') {
    return interpolate(lookup(key) ?? (fallback || key), params);
  }

  function supportedLocaleCode(code) {
    return supportedLocales.some((locale) => locale.code === code) ? code : fallbackLocale;
  }

  function localeInfo(code = state.locale) {
    return supportedLocales.find((locale) => locale.code === code) || supportedLocales[0] || {
      code: fallbackLocale,
      label: fallbackLocale,
      file: '',
      format: 'it-IT',
    };
  }

  function formatLocale() {
    return localeInfo().format || 'it-IT';
  }

  function detectInitialLocale() {
    const saved = storageGet(storageKey);
    if (saved) return supportedLocaleCode(saved);
    const browser = (navigator.language || fallbackLocale).slice(0, 2).toLowerCase();
    return supportedLocaleCode(browser);
  }

  async function fetchLocale(localeCode) {
    const info = localeInfo(localeCode);
    const response = await withTimeout(
      fetch(info.file, { cache: 'no-store', headers: { Accept: 'application/json' } }),
      timeoutMs,
      `Timeout locale ${localeCode}`,
    );
    if (!response.ok) throw new Error(`Locale ${localeCode} not available`);
    return response.json();
  }

  function orderedLocales(activeCode = state.locale) {
    const selectedCode = supportedLocaleCode(activeCode);
    const collator = new Intl.Collator(formatLocale(), { sensitivity: 'base' });
    const selected = supportedLocales.filter((locale) => locale.code === selectedCode);
    const others = supportedLocales
      .filter((locale) => locale.code !== selectedCode)
      .sort((a, b) => collator.compare(a.label, b.label));
    return [...selected, ...others];
  }

  function renderLanguageOptions(select) {
    if (!select) return;
    const currentValue = supportedLocaleCode(state.locale || select.value || fallbackLocale);
    select.innerHTML = '';
    orderedLocales(currentValue).forEach((locale) => {
      const option = document.createElement('option');
      option.value = locale.code;
      option.textContent = locale.label;
      select.append(option);
    });
    select.value = currentValue;
  }

  function applyStaticTranslations() {
    document.documentElement.lang = state.locale;
    document.title = t('meta.title', {}, 'ThomLive');

    document.querySelectorAll('[data-i18n]').forEach((element) => {
      element.textContent = t(element.dataset.i18n, {}, element.textContent);
    });

    document.querySelectorAll('[data-i18n-attr]').forEach((element) => {
      element.dataset.i18nAttr.split(';').forEach((item) => {
        const [attribute, key] = item.split(':').map((part) => part.trim());
        if (!attribute || !key) return;
        element.setAttribute(attribute, t(key, {}, element.getAttribute(attribute) || ''));
      });
    });
  }

  async function setLocale(code, { languageSelect } = {}) {
    const nextLocale = supportedLocaleCode(code);
    state.locale = nextLocale;

    if (!Object.keys(state.fallback).length) {
      try {
        state.fallback = await fetchLocale(fallbackLocale);
      } catch {
        state.fallback = {};
      }
    }

    try {
      state.messages = nextLocale === fallbackLocale ? state.fallback : await fetchLocale(nextLocale);
    } catch {
      state.locale = fallbackLocale;
      state.messages = state.fallback;
    }

    storageSet(storageKey, state.locale);
    renderLanguageOptions(languageSelect);
    applyStaticTranslations();
    return state.locale;
  }

  function setupLanguageSelector(select, onChange) {
    if (!select) return;
    renderLanguageOptions(select);
    select.addEventListener('change', () => onChange(select.value));
  }

  function useFallback() {
    state.locale = fallbackLocale;
    state.messages = state.fallback;
  }

  return {
    applyStaticTranslations,
    detectInitialLocale,
    formatLocale,
    get locale() { return state.locale; },
    interpolate,
    lookup,
    renderLanguageOptions,
    setLocale,
    setupLanguageSelector,
    t,
    useFallback,
  };
}

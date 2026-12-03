const CACHE_VERSION = 'ai-prof-pwa-20261203-portfolio-maiusculas-1';
const STATIC_CACHE = `${CACHE_VERSION}-static`;
const STATIC_ASSETS = [
  './offline.html',
  './manifest.json?v=20260908-mobile-image-editor-1',
  './pwa.js?v=20261103-10-fotos-bloco-1',
  './login.css?v=20260908-mobile-image-editor-1',
  './style.css?v=20261102-bloco-paragrafo-1',
  './mobile-menu.css?v=20260809-mobile-menu-readable-1',
  './activity-pagination.css',
  './report-type-badge.css?v=20261107-tipo-cor-2',
  './report-groups.css?v=20261108-abas-tipo-1',
  './experience-fields.css',
  './brand-logo.css',
  './user-profile.css?v=20260716-ai-provider-select-1',
  './billing-lock.css?v=20260703-billing-lock-3',
  './marketing-notice.css?v=20260702-marketing-notice-list-1',
  './terms-consent.css?v=20260716-terms-before-onboarding-1',
  './google-drive-integration.css?v=20260717-drive-document-type-1',
  './master-users.css?v=20260705-billing-cycles-1',
  './finance-admin.css?v=20260703-finance-due-filter-1',
  './ai-usage-admin.css?v=20260716-ai-usage-1',
  './image-editors.css?v=20260908-mobile-image-editor-1',
  './document-style.css?v=20261102-bloco-paragrafo-1',
  './tutorial-videos.css?v=20260706-video-before-onboarding-2',
  './document-image-zoom.css?v=20260702-document-image-zoom-front-1',
  './onboarding.css?v=20260826-onboarding-mobile-layout-1',
  './save-feedback.css?v=20260717-save-feedback-front-1',
  './pwa-admin.css?v=20260908-mobile-image-editor-1',
  './pwa-install.css?v=20260908-mobile-image-editor-1',
  './save-feedback.js?v=20260717-save-feedback-front-1',
  './onboarding.js?v=20260908-mobile-image-editor-1',
  './activity-upload.js?v=20261102-fotos-editar-1',
  './activities-edit.js?v=20261102-blocos-1',
  './experience-fields.js?v=20261102-blocos-1',
  './modal-controls.js?v=20260715-onboarding-draft-1',
  './report-groups.js?v=20261108-abas-tipo-1',
  './photo-sync.js?v=20261113-baixar-leve-2',
  './app.js?v=20261203-titulo-bloco-1',
  './document-type.js?v=20261203-titulo-bloco-1',
  './report-editor.js?v=20261203-portfolio-maiusculas-1',
  './document-style-settings.js?v=20261203-titulo-bloco-1',
  './text-ai-review.js?v=20260908-mobile-image-editor-1',
  './document-button-fix.js?v=20260717-require-student-1',
  './director-email.js?v=20261203-titulo-bloco-1',
  './report-duplicate.js?v=20261203-titulo-bloco-1',
  './final-text-editor.js?v=20261203-titulo-bloco-1',
  './final-text-editor.css?v=20261203-portfolio-maiusculas-1',
  './terms-consent.js?v=20260716-terms-before-onboarding-1',
  './auth-profile.js?v=20260911-per-user-cache-fix-1',
  './marketing-notice.js?v=20260717-menu-permissions-1',
  './google-drive-integration.js?v=20261203-titulo-bloco-1',
  './tutorial-videos.js?v=20260717-menu-permissions-1',
  './manual-image-editor.js?v=20260908-mobile-image-editor-1',
  './image-editor-flow.js?v=20261109-fotos-leves-1',
  './master-users.js?v=20260911-billing-exempt-1',
  './finance-admin.js?v=20260911-billing-exempt-1',
  './ai-usage-admin.js?v=20260908-mobile-image-editor-1',
  './pwa-admin.js?v=20260908-mobile-image-editor-1',
  './pwa-install.js?v=20260908-mobile-image-editor-1',
  './assets/ai-prof-logo-transparent.png',
  './assets/pwa/icon-192.png',
  './assets/pwa/icon-512.png',
  './assets/pwa/icon-maskable-512.png',
  './assets/pwa/icon-android-192.png',
  './assets/pwa/icon-android-512.png',
  './assets/pwa/icon-android-maskable-512.png'
];

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(STATIC_CACHE)
      .then(cache => cache.addAll(STATIC_ASSETS))
  );
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys()
      .then(keys => Promise.all(keys.filter(key => key.startsWith('ai-prof-pwa-') && key !== STATIC_CACHE).map(key => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('message', event => {
  if (event.data && event.data.type === 'AIPROF_SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== location.origin) return;
  if (url.pathname.endsWith('/api.php') || url.pathname.endsWith('/download_pdf.php') || url.pathname.endsWith('/download_parecer.php')) return;

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .catch(() => caches.match('./offline.html'))
    );
    return;
  }

  event.respondWith(
    caches.match(request).then(cached => {
      if (cached) return cached;
      return fetch(request).then(response => {
        if (!response || response.status !== 200 || response.type !== 'basic') return response;
        const copy = response.clone();
        caches.open(STATIC_CACHE).then(cache => cache.put(request, copy));
        return response;
      });
    })
  );
});

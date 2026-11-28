export function setupInstallPrompt({ button, onPromptChange } = {}) {
  if (!button) return () => {};

  let deferredPrompt = null;
  const setPrompt = (prompt) => {
    deferredPrompt = prompt;
    button.hidden = !prompt;
    onPromptChange?.(prompt);
  };

  const beforeInstall = (event) => {
    event.preventDefault();
    setPrompt(event);
  };

  const click = async () => {
    if (!deferredPrompt) return;
    deferredPrompt.prompt();
    try {
      await deferredPrompt.userChoice;
    } finally {
      setPrompt(null);
    }
  };

  window.addEventListener('beforeinstallprompt', beforeInstall);
  window.addEventListener('appinstalled', () => setPrompt(null));
  button.addEventListener('click', click);

  return () => {
    window.removeEventListener('beforeinstallprompt', beforeInstall);
    button.removeEventListener('click', click);
  };
}

export function activateWaitingWorker(worker) {
  if (!worker) return false;
  worker.postMessage({ type: 'SKIP_WAITING' });
  return true;
}

export function setupServiceWorker({
  scriptUrl = 'sw.js',
  updateIntervalMs = 30 * 60 * 1000,
  onUpdateReady,
  onControllerChange,
  onError,
} = {}) {
  if (!('serviceWorker' in navigator)) return;

  let reloading = false;
  navigator.serviceWorker.addEventListener('controllerchange', () => {
    if (reloading) return;
    reloading = true;
    onControllerChange?.();
  });

  window.addEventListener('load', async () => {
    try {
      const registration = await navigator.serviceWorker.register(scriptUrl, { updateViaCache: 'none' });
      registration.update().catch(() => {});
      window.setInterval(() => registration.update().catch(() => {}), updateIntervalMs);

      if (registration.waiting && navigator.serviceWorker.controller) {
        onUpdateReady?.(registration.waiting);
      }

      registration.addEventListener('updatefound', () => {
        const worker = registration.installing;
        if (!worker) return;
        worker.addEventListener('statechange', () => {
          if (worker.state === 'installed' && navigator.serviceWorker.controller) {
            onUpdateReady?.(worker);
          }
        });
      });
    } catch (error) {
      onError?.(error);
    }
  });
}

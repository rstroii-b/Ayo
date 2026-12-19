import { IS_NATIVE } from './config.js';

// En natif Capacitor, pas de service worker : les assets sont embarqués dans l'app,
// un cache SW servirait des fichiers périmés après une mise à jour, et le Web Push
// ne fonctionne pas dans les WebViews. On désinscrit aussi un éventuel SW hérité
// d'une version précédente de l'app. Les notifications natives (FCM/APNs) sont un
// lot séparé.
if (IS_NATIVE) {
  navigator.serviceWorker?.getRegistrations?.()
    .then((registrations) => registrations.forEach((r) => r.unregister()))
    .catch(() => {});
} else if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    // updateViaCache:'none' — sinon le fichier sw.js lui-même reste soumis au cache HTTP du
    // navigateur (comportement par défaut 'imports'), et un déploiement peut rester invisible
    // pour un visiteur revenant sur le site.
    navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' }).catch(() => {
      // Installation impossible (hors-ligne, navigateur non compatible) — l'app continue de
      // fonctionner normalement en ligne, simplement sans mise en cache.
    });
  });
}

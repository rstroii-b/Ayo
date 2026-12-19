import { apiFetch } from './api.js';
import { IS_NATIVE } from './config.js';

// Deux canaux, une seule API pour les pages :
// - web : Web Push / VAPID via le service worker ;
// - natif Capacitor : FCM (Android) / APNs (iOS) via @capacitor/push-notifications,
//   accédé par le bridge (pas de bundler dans ce front).
// Sans google-services.json (Android) ou capability APNs (iOS), l'enregistrement
// échoue proprement et subscribeToPush() renvoie false, sans casser l'app.

function nativePlugin() {
  return IS_NATIVE ? window.Capacitor?.Plugins?.PushNotifications ?? null : null;
}

function nativePlatform() {
  return window.Capacitor?.getPlatform?.() === 'ios' ? 'ios' : 'android';
}

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(base64);

  return Uint8Array.from([...raw].map((char) => char.charCodeAt(0)));
}

export function pushSupported() {
  if (IS_NATIVE) return nativePlugin() !== null;

  return 'serviceWorker' in navigator && 'PushManager' in window;
}

/** true si l'utilisateur a déjà activé les notifications sur cet appareil. */
export async function isSubscribed() {
  if (!pushSupported()) return false;

  if (IS_NATIVE) {
    const { receive } = await nativePlugin().checkPermissions();
    return receive === 'granted' && localStorage.getItem('ayo_device_token') !== null;
  }

  const registration = await navigator.serviceWorker.ready;
  const subscription = await registration.pushManager.getSubscription();

  return subscription !== null;
}

let nativeListenersReady = false;

function initNativeListeners(plugin) {
  if (nativeListenersReady) return;
  nativeListenersReady = true;

  // Réception au premier plan : le système n'affiche pas la bannière, on
  // laisse l'UI temps réel (Pusher) faire le travail ; rien à forcer ici.
  plugin.addListener('pushNotificationReceived', () => {});

  // Tap sur la notification : naviguer vers l'écran porté par le payload
  // (suivi de commande pour le client, courses pour le livreur).
  plugin.addListener('pushNotificationActionPerformed', (action) => {
    const url = action?.notification?.data?.url;
    if (typeof url === 'string' && url.startsWith('/')) {
      window.location.href = url;
    }
  });
}

async function subscribeNative() {
  const plugin = nativePlugin();
  if (!plugin) return false;

  let permission = await plugin.checkPermissions();
  if (permission.receive === 'prompt' || permission.receive === 'prompt-with-rationale') {
    permission = await plugin.requestPermissions();
  }
  if (permission.receive !== 'granted') return false;

  initNativeListeners(plugin);

  const token = await new Promise((resolve) => {
    const timeout = setTimeout(() => resolve(null), 10000);
    plugin.addListener('registration', ({ value }) => {
      clearTimeout(timeout);
      resolve(value);
    });
    plugin.addListener('registrationError', () => {
      clearTimeout(timeout);
      resolve(null);
    });
    plugin.register();
  });
  if (!token) return false;

  await apiFetch('/push/device', {
    method: 'POST',
    body: { platform: nativePlatform(), token },
  });
  localStorage.setItem('ayo_device_token', token);

  return true;
}

async function subscribeWeb() {
  const permission = await Notification.requestPermission();
  if (permission !== 'granted') return false;

  const registration = await navigator.serviceWorker.ready;
  let subscription = await registration.pushManager.getSubscription();

  if (!subscription) {
    const { publicKey } = await apiFetch('/push/vapid-key');
    subscription = await registration.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: urlBase64ToUint8Array(publicKey),
    });
  }

  await apiFetch('/push/subscribe', { method: 'POST', body: subscription.toJSON() });

  return true;
}

/**
 * Demande la permission puis abonne l'appareil — no-op silencieux si refusé,
 * déjà abonné, ou canal non configuré (Firebase/APNs pas encore en place).
 * À appeler après connexion : le token est rattaché au compte.
 */
export async function subscribeToPush() {
  if (!pushSupported()) return false;

  try {
    return IS_NATIVE ? await subscribeNative() : await subscribeWeb();
  } catch {
    return false;
  }
}

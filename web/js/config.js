// Configuration partagée du front (web + app native Capacitor).
//
// Le piège historique : décider de l'API sur le seul hostname. Capacitor sert l'app
// native depuis https://localhost (Android) et capacitor://localhost (iOS), donc un
// test « hostname === localhost → API locale » envoyait l'app mobile vers
// http://localhost:8000, c'est-à-dire elle-même. On distingue donc trois contextes :
//
//   1. natif Capacitor          → API de production (HTTPS)
//   2. web local (dev, http)    → API locale sur le port 8000
//   3. web de production        → API de production (HTTPS)
//
// En production, l'API vit sur le sous-domaine dédié api-ayo.jobivoire.com, dont la
// racine web pointe précisément sur api/public/ — vendor/, src/ et .env restent hors
// de portée du web. Le site ayo.jobivoire.com appelle donc la même API qu'avant.

export const PROD_API_BASE_URL = 'https://api-ayo.jobivoire.com/api/v1';
export const LOCAL_API_BASE_URL = 'http://localhost:8000/api/v1';

/** true dans l'app native Capacitor (Android/iOS), false dans un navigateur. */
export function isNativePlatform(env = typeof window !== 'undefined' ? window : {}) {
  if (env.Capacitor?.isNativePlatform?.() === true) return true;

  const { protocol, hostname, port } = env.location ?? {};

  // iOS sert l'app en capacitor://localhost, Android en https://localhost (sans port).
  // Un web local de dev est en http://localhost:<port> : pas de confusion possible.
  return protocol === 'capacitor:'
    || (protocol === 'https:' && hostname === 'localhost' && !port);
}

/**
 * Résout l'URL de base de l'API pour un contexte donné.
 * `env` est injectable pour les tests (voir scripts/check-api-config.mjs).
 * Un override de build/test peut être posé avant le chargement des modules via
 * `window.AYO_API_BASE_URL` (ex. API de staging) ; il n'est jamais lu depuis le
 * stockage local ni l'URL, pour ne pas offrir de redirection d'API à un tiers.
 */
export function resolveApiBaseUrl(env = typeof window !== 'undefined' ? window : {}) {
  const override = env.AYO_API_BASE_URL;
  if (typeof override === 'string' && /^https?:\/\//.test(override)) {
    return override.replace(/\/$/, '');
  }

  if (isNativePlatform(env)) return PROD_API_BASE_URL;

  const { protocol, hostname } = env.location ?? {};
  const isLocalWeb = protocol === 'http:' && ['localhost', '127.0.0.1'].includes(hostname);

  return isLocalWeb ? LOCAL_API_BASE_URL : PROD_API_BASE_URL;
}

export const API_BASE_URL = resolveApiBaseUrl();
export const IS_NATIVE = isNativePlatform();

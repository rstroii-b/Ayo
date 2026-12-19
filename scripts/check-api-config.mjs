// Vérifie la résolution de l'URL d'API dans les contextes web et natif.
// Lancé localement et en CI : node scripts/check-api-config.mjs
import assert from 'node:assert/strict';
import { resolveApiBaseUrl, isNativePlatform, PROD_API_BASE_URL, LOCAL_API_BASE_URL } from '../web/js/config.js';

const cases = [
  // [description, contexte simulé, API attendue, natif attendu]
  ['Android Capacitor (https://localhost, bridge présent)',
    { location: { protocol: 'https:', hostname: 'localhost', port: '' }, Capacitor: { isNativePlatform: () => true } },
    PROD_API_BASE_URL, true],
  ['Android Capacitor sans bridge détecté (https://localhost sans port)',
    { location: { protocol: 'https:', hostname: 'localhost', port: '' } },
    PROD_API_BASE_URL, true],
  ['iOS Capacitor (capacitor://localhost)',
    { location: { protocol: 'capacitor:', hostname: 'localhost', port: '' }, Capacitor: { isNativePlatform: () => true } },
    PROD_API_BASE_URL, true],
  ['Web local de dev (http://localhost:5500)',
    { location: { protocol: 'http:', hostname: 'localhost', port: '5500' } },
    LOCAL_API_BASE_URL, false],
  ['Web local de dev (http://127.0.0.1:5500)',
    { location: { protocol: 'http:', hostname: '127.0.0.1', port: '5500' } },
    LOCAL_API_BASE_URL, false],
  ['Web de production (https://ayo.jobivoire.com)',
    { location: { protocol: 'https:', hostname: 'ayo.jobivoire.com', port: '' } },
    PROD_API_BASE_URL, false],
  ['Override de build/staging explicite',
    { location: { protocol: 'https:', hostname: 'ayo.jobivoire.com', port: '' }, AYO_API_BASE_URL: 'https://staging.example.com/api/v1/' },
    'https://staging.example.com/api/v1', false],
];

for (const [label, env, expectedApi, expectedNative] of cases) {
  assert.equal(resolveApiBaseUrl(env), expectedApi, `${label} : API`);
  assert.equal(isNativePlatform(env), expectedNative, `${label} : natif`);
  console.log(`OK  ${label} -> ${expectedApi}`);
}

console.log(`Config API : ${cases.length} contextes vérifiés.`);

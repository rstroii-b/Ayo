// Vérifie la logique pure du récapitulatif panier et de la clé d'idempotence.
// Lancé localement et en CI : node scripts/check-quote.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { summaryLines, cartFingerprint, orderIdempotencyKey, clearOrderIdempotencyKey } from '../web/js/quote.js';

// Devis serveur complet : toutes les lignes, remise négative.
const lines = summaryLines({
  subtotal_cents: 200000, delivery_fee_cents: 100000, discount_cents: 20000,
  tva_cents: 20000, total_cents: 300000,
});
assert.deepEqual(lines.map((l) => l.id),
  ['sum-subtotal', 'sum-delivery', 'sum-discount', 'sum-tva', 'sum-total']);
assert.equal(lines[2].cents, -20000);
assert.equal(
  lines[0].cents + lines[1].cents + lines[2].cents + lines[3].cents,
  lines[4].cents,
  'le total affiché doit être la somme des lignes affichées',
);

// Sans remise : pas de ligne remise. Sans devis : rien à afficher (pas de total inventé).
assert.equal(summaryLines({ subtotal_cents: 1, delivery_fee_cents: 1, discount_cents: 0, tva_cents: 0, total_cents: 2 }).length, 4);
assert.equal(summaryLines(null), null);
assert.equal(summaryLines({}), null);

// Clé d'idempotence : stable pour le même panier, régénérée si le panier change.
const storage = new Map();
const fakeStorage = {
  getItem: (k) => storage.get(k) ?? null,
  setItem: (k, v) => storage.set(k, v),
  removeItem: (k) => storage.delete(k),
};
let counter = 0;
const generate = () => `key-${++counter}`;
const cart = { restaurantId: 1, items: [{ menuItemId: 10, quantity: 2, options: [{ id: 3 }] }] };
const fp1 = cartFingerprint(cart, 'standard', 'AYO10');
assert.equal(orderIdempotencyKey(fp1, fakeStorage, generate), 'key-1');
assert.equal(orderIdempotencyKey(fp1, fakeStorage, generate), 'key-1', 'retry : même clé');
const fp2 = cartFingerprint({ ...cart, items: [{ menuItemId: 10, quantity: 3, options: [{ id: 3 }] }] }, 'standard', 'AYO10');
assert.notEqual(fp1, fp2);
assert.equal(orderIdempotencyKey(fp2, fakeStorage, generate), 'key-2', 'panier modifié : nouvelle clé');
clearOrderIdempotencyKey(fakeStorage);
assert.equal(orderIdempotencyKey(fp2, fakeStorage, generate), 'key-3', 'après succès : nouvelle clé');

// Garde-fous : plus aucune promo ni note codée en dur côté front.
const panier = readFileSync(new URL('../web/js/pages/panier.js', import.meta.url), 'utf8');
assert.ok(!/PROMO_CODES|DELIVERY_FEES/.test(panier), 'panier.js ne doit contenir ni promo ni frais codés en dur');
const restaurant = readFileSync(new URL('../web/js/pages/restaurant.js', import.meta.url), 'utf8');
assert.ok(!/4\.8|1200/.test(restaurant), 'restaurant.js ne doit contenir aucune note par défaut');

console.log('Devis panier : récapitulatif, idempotence et garde-fous vérifiés.');

// Logique pure du récapitulatif panier — testable hors navigateur
// (scripts/check-quote.mjs). Aucun montant n'est calculé ici : les chiffres
// viennent du devis serveur (POST /orders/quote), seule source des totaux.

/**
 * Lignes du récapitulatif à afficher pour un devis serveur.
 * Retourne null si le devis est absent/incomplet : l'UI affiche alors un
 * état d'attente ou d'erreur, jamais un total inventé.
 */
export function summaryLines(quote) {
  if (!quote || typeof quote.total_cents !== 'number') return null;

  const lines = [
    { id: 'sum-subtotal', cents: quote.subtotal_cents },
    { id: 'sum-delivery', cents: quote.delivery_fee_cents },
  ];
  if (quote.discount_cents > 0) {
    lines.push({ id: 'sum-discount', cents: -quote.discount_cents });
  }
  lines.push({ id: 'sum-tva', cents: quote.tva_cents });
  lines.push({ id: 'sum-total', cents: quote.total_cents });

  return lines;
}

/** Empreinte du panier : tout changement régénère la clé d'idempotence. */
export function cartFingerprint(cart, deliveryMode, promoCode) {
  const items = cart.items
    .map((line) => `${line.menuItemId}x${line.quantity}:${(line.options ?? []).map((o) => o.id).sort().join(',')}`)
    .join('|');

  return `${cart.restaurantId}#${items}#${deliveryMode}#${promoCode ?? ''}`;
}

const ORDER_KEY_STORAGE = 'ayo_pending_order_key';
const ORDER_FINGERPRINT_STORAGE = 'ayo_pending_order_fingerprint';

/**
 * Clé d'idempotence stable pour une tentative de commande : réutilisée en
 * cas de retry ou double-clic sur le même panier, régénérée dès que le
 * panier, le mode ou le code promo change. `storage` est injectable (tests).
 */
export function orderIdempotencyKey(fingerprint, storage = sessionStorage, generate = () => crypto.randomUUID()) {
  if (storage.getItem(ORDER_FINGERPRINT_STORAGE) === fingerprint) {
    const existing = storage.getItem(ORDER_KEY_STORAGE);
    if (existing) return existing;
  }
  const key = generate();
  storage.setItem(ORDER_KEY_STORAGE, key);
  storage.setItem(ORDER_FINGERPRINT_STORAGE, fingerprint);

  return key;
}

export function clearOrderIdempotencyKey(storage = sessionStorage) {
  storage.removeItem(ORDER_KEY_STORAGE);
  storage.removeItem(ORDER_FINGERPRINT_STORAGE);
}

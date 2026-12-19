import { apiFetch } from '../api.js';
import { requireLogin, isLoggedIn } from '../auth.js';
import { getAddress } from '../address.js';
import { getCart, setQuantity, clearCart, removeItemById } from '../cart.js';
import { formatMoney, escapeHtml } from '../format.js';
import { getCurrentPosition } from '../geolocation.js';
import { summaryLines, cartFingerprint, orderIdempotencyKey, clearOrderIdempotencyKey } from '../quote.js';

const FALLBACK_POSITION = { lat: 5.3600, lng: -4.0083 };

// Le serveur est la seule source des totaux (POST /orders/quote, même calcul
// que la commande). Aucun frais, aucune promo, aucun total calculé ici.
let currentQuote = null;
let quoteRequestSeq = 0;
let appliedPromoCode = '';

function getDeliveryMode() {
  return document.querySelector('input[name="delivery-mode"]:checked')?.value || 'standard';
}

function cartPayload(cart, position) {
  return {
    restaurant_id: cart.restaurantId,
    items: cart.items.map((line) => ({
      menu_item_id: line.menuItemId,
      quantity: line.quantity,
      option_ids: line.options?.map((o) => o.id) ?? [],
    })),
    delivery_address: { lat: position.lat, lng: position.lng, label: document.getElementById('address').value.trim() },
    delivery_mode: getDeliveryMode(),
    promo_code: appliedPromoCode || null,
  };
}

function renderQuoteState(message) {
  currentQuote = null;
  for (const id of ['sum-subtotal', 'sum-delivery', 'sum-tva', 'sum-total']) {
    document.getElementById(id).textContent = '—';
  }
  document.getElementById('sum-discount-row').hidden = true;
  const el = document.getElementById('quote-message');
  el.textContent = message;
  el.hidden = !message;
  document.getElementById('checkout-btn').disabled = true;
}

function renderQuote(quote) {
  currentQuote = quote;
  const lines = summaryLines(quote);
  document.getElementById('sum-discount-row').hidden = !(quote.discount_cents > 0);
  for (const line of lines ?? []) {
    document.getElementById(line.id).textContent = formatMoney(line.cents);
  }
  document.getElementById('quote-message').hidden = true;
  document.getElementById('checkout-btn').disabled = false;
}

async function refreshQuote() {
  const cart = getCart();
  if (cart.items.length === 0) return;

  if (!isLoggedIn()) {
    renderQuoteState('Connecte-toi pour voir le total exact de ta commande.');
    document.getElementById('checkout-btn').disabled = false;
    return;
  }

  const seq = ++quoteRequestSeq;
  renderQuoteState('Calcul du total…');
  try {
    const position = await getCurrentPosition({ fallback: FALLBACK_POSITION });
    const quote = await apiFetch('/orders/quote', { method: 'POST', body: cartPayload(cart, position) });
    if (seq !== quoteRequestSeq) return; // réponse périmée, un devis plus récent est en cours
    renderQuote(quote);
    if (appliedPromoCode) {
      const message = document.getElementById('promo-message');
      message.hidden = false;
      message.textContent = `Code appliqué : ${appliedPromoCode} (-${formatMoney(quote.discount_cents)})`;
      message.style.color = 'var(--accent)';
    }
  } catch (error) {
    if (seq !== quoteRequestSeq) return;
    if (appliedPromoCode && error.status === 422) {
      // Code refusé par le serveur : on le retire et on recalcule sans lui,
      // plutôt que d'afficher un total qui ne sera pas facturé.
      const message = document.getElementById('promo-message');
      message.hidden = false;
      message.textContent = error.detail ?? 'Ce code promo est invalide ou expiré.';
      message.style.color = 'var(--chili)';
      appliedPromoCode = '';
      refreshQuote();
      return;
    }
    renderQuoteState('Impossible de calculer le total pour le moment — vérifie ta connexion puis réessaie.');
  }
}

function renderCart() {
  const cart = getCart();
  if (cart.items.length === 0) {
    document.getElementById('empty-state').hidden = false;
    document.getElementById('cart-view').hidden = true;
    return;
  }

  document.getElementById('empty-state').hidden = true;
  document.getElementById('cart-view').hidden = false;
  document.getElementById('restaurant-name').textContent = cart.restaurantName ?? '';
  document.getElementById('cart-lines').innerHTML = cart.items.map((line, i) => `
    <div class="cart-line">
      <div class="qty" data-line-index="${i}">
        <button type="button" data-delta="-1" aria-label="Diminuer la quantité de ${escapeHtml(line.name)}">−</button>
        <span class="n">${line.quantity}</span>
        <button type="button" data-delta="1" aria-label="Augmenter la quantité de ${escapeHtml(line.name)}">+</button>
      </div>
      <div class="cline-info">
        <div class="cline-name">${escapeHtml(line.name)}</div>
        ${line.options?.length ? `<span class="state-msg">${escapeHtml(line.options.map((o) => o.name).join(', '))}</span>` : ''}
        <span class="price">${formatMoney((line.priceCents || 0) * (line.quantity || 0))}</span>
      </div>
    </div>`).join('');
  refreshQuote();
}

document.getElementById('cart-lines').addEventListener('click', (event) => {
  const btn = event.target.closest('button[data-delta]');
  if (!btn) return;
  const lineIndex = Number(btn.closest('.qty').dataset.lineIndex);
  const cart = getCart();
  const line = cart.items[lineIndex];
  if (!line) return;
  setQuantity(lineIndex, line.quantity + Number(btn.dataset.delta));
  renderCart();
});

document.querySelectorAll('input[name="delivery-mode"]').forEach((radio) => radio.addEventListener('change', refreshQuote));

document.getElementById('promo-btn').addEventListener('click', () => {
  appliedPromoCode = document.getElementById('promo-code').value.trim().toUpperCase();
  refreshQuote();
});

async function startCheckout() {
  const errorEl = document.getElementById('checkout-error');
  const btn = document.getElementById('checkout-btn');
  errorEl.hidden = true;
  const address = document.getElementById('address').value.trim();
  if (!address) {
    errorEl.textContent = 'Renseigne une adresse de livraison.';
    errorEl.hidden = false;
    return;
  }
  if (!requireLogin('/panier.html')) return;
  if (!currentQuote) {
    errorEl.textContent = 'Le total n’a pas encore été calculé — patiente un instant puis réessaie.';
    errorEl.hidden = false;
    refreshQuote();
    return;
  }

  const cart = getCart();
  btn.disabled = true;
  btn.textContent = 'Création de la commande…';

  try {
    const position = await getCurrentPosition({ fallback: FALLBACK_POSITION });
    const fingerprint = cartFingerprint(cart, getDeliveryMode(), appliedPromoCode);
    const order = await apiFetch('/orders', {
      method: 'POST',
      idempotencyKey: orderIdempotencyKey(fingerprint),
      body: cartPayload(cart, position),
    });

    const intent = await apiFetch('/payments/intent', { method: 'POST', body: { order_id: order.order_id } });
    clearCart();
    clearOrderIdempotencyKey();
    window.location.href = intent.payment_url;
  } catch (error) {
    if (error.status === 401) {
      errorEl.textContent = 'Ta session a expiré — reconnecte-toi pour continuer.';
      errorEl.hidden = false;
      setTimeout(() => { window.location.href = `/login.html?next=${encodeURIComponent('/panier.html')}`; }, 1800);
      return;
    }
    // "Article indisponible" (422) : un plat a été retiré/mis en rupture par le restaurateur
    // pendant que le client composait son panier — on identifie l'article par son nom depuis
    // le panier local, on le retire, et on laisse le client réessayer avec le reste.
    if (error.message === 'Article indisponible' && error.detail) {
      const menuItemId = Number(error.detail);
      const { removed } = removeItemById(menuItemId);
      const name = removed[0]?.name ?? 'Un article';
      errorEl.textContent = `${name} n'est plus disponible et a été retiré de ton panier — vérifie ta commande et réessaie.`;
      errorEl.hidden = false;
      btn.disabled = false;
      btn.textContent = 'Commander';
      renderCart();
      return;
    }

    errorEl.textContent = error.detail ?? error.message;
    errorEl.hidden = false;
    btn.disabled = false;
    btn.textContent = 'Continuer vers le paiement';
    refreshQuote();
  }
}

document.getElementById('checkout-btn').addEventListener('click', startCheckout);
if (getAddress()) document.getElementById('address').value = getAddress();
renderCart();

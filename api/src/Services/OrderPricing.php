<?php

declare(strict_types=1);

namespace Saveurs\Services;

/**
 * Source unique du calcul des montants d'une commande.
 *
 * Le devis (POST /orders/quote) et la création de commande (POST /orders)
 * passent tous les deux par quote() : le total affiché au client est donc,
 * par construction, celui qui sera facturé. Ne jamais recalculer un total
 * ailleurs (front compris).
 *
 * Règles actuelles, inchangées par rapport à la facturation historique :
 * - prix et TVA relus en base, jamais ceux envoyés par le client ;
 * - frais de livraison = max(minimum de zone, base + distance × prix/km) × surge ;
 * - delivery_mode 'express' est enregistré et prioritaire côté dispatch, mais
 *   ne change pas les frais tant qu'aucune règle commerciale de surcoût n'est
 *   décidée (le devis l'annonce donc au même prix que 'standard') ;
 * - coupon : remise sur le sous-total, plafonnée le cas échéant ; la TVA reste
 *   calculée sur le sous-total avant remise, comme avant l'arrivée des coupons.
 */
final class OrderPricing
{
    /**
     * @param list<array{menu_item_id:int, quantity:int, option_ids?:list<int>}> $items
     * @return array{
     *   restaurant_id:int, delivery_mode:string, distance_km:float,
     *   subtotal_cents:int, delivery_fee_cents:int, discount_cents:int,
     *   tva_cents:int, total_cents:int, promo_code:?string, coupon_id:?int,
     *   order_items:list<array{0:int,1:int,2:int,3:string}>,
     *   stock_decrements:array<int,int>
     * }
     * @throws PricingException
     */
    public function quote(
        \PDO $db,
        int $restaurantId,
        array $items,
        float $lat,
        float $lng,
        string $deliveryMode = 'standard',
        ?string $promoCode = null,
        bool $lockCoupon = false,
    ): array {
        if (!in_array($deliveryMode, ['standard', 'express'], true)) {
            throw new PricingException(422, 'Mode de livraison invalide');
        }
        if (!$this->withinServiceArea($lat, $lng)) {
            throw new PricingException(422, 'Adresse hors zone de livraison');
        }

        $restaurantStmt = $db->prepare(
            'SELECT r.lat, r.lng, z.base_fee_cents, z.price_per_km_cents, z.min_fee_cents, z.surge_multiplier
             FROM restaurants r LEFT JOIN delivery_zones z ON z.id = r.zone_id
             WHERE r.id = ? AND r.is_active = 1'
        );
        $restaurantStmt->execute([$restaurantId]);
        $restaurant = $restaurantStmt->fetch();
        if ($restaurant === false) {
            throw new PricingException(404, 'Restaurant introuvable');
        }

        $itemIds = array_map(static fn (array $line): int => (int) $line['menu_item_id'], $items);
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));

        $priceStmt = $db->prepare(
            "SELECT id, price_cents, vat_rate FROM menu_items WHERE id IN ({$placeholders}) AND restaurant_id = ? AND is_available = 1"
        );
        $priceStmt->execute([...$itemIds, $restaurantId]);
        $menuItems = [];
        foreach ($priceStmt->fetchAll() as $row) {
            $menuItems[(int) $row['id']] = $row;
        }

        $optionsStmt = $db->prepare(
            "SELECT id, menu_item_id, name, price_delta_cents, stock_quantity FROM item_options WHERE menu_item_id IN ({$placeholders})"
        );
        $optionsStmt->execute($itemIds);
        $optionsById = [];
        foreach ($optionsStmt->fetchAll() as $option) {
            $optionsById[(int) $option['id']] = $option;
        }

        $subtotalCents = 0;
        $tvaCents = 0;
        $orderItems = [];
        $stockDecrements = [];

        foreach ($items as $line) {
            $menuItemId = (int) $line['menu_item_id'];
            if (!isset($menuItems[$menuItemId])) {
                throw new PricingException(422, 'Article indisponible', (string) $menuItemId);
            }
            $quantity = (int) $line['quantity'];

            $unitPriceCents = (int) $menuItems[$menuItemId]['price_cents'];
            $selectedOptions = [];
            foreach ((array) ($line['option_ids'] ?? []) as $optionId) {
                $optionId = (int) $optionId;
                $option = $optionsById[$optionId] ?? null;
                if ($option === null || (int) $option['menu_item_id'] !== $menuItemId) {
                    throw new PricingException(422, 'Variante invalide', (string) $optionId);
                }
                $unitPriceCents += (int) $option['price_delta_cents'];
                $selectedOptions[] = ['id' => $optionId, 'name' => $option['name'], 'price_delta_cents' => (int) $option['price_delta_cents']];
                if ($option['stock_quantity'] !== null) {
                    $stockDecrements[$optionId] = ($stockDecrements[$optionId] ?? 0) + $quantity;
                    if ($stockDecrements[$optionId] > (int) $option['stock_quantity']) {
                        throw new PricingException(422, 'Stock insuffisant', (string) $option['name']);
                    }
                }
            }

            $lineTotal = $unitPriceCents * $quantity;
            $subtotalCents += $lineTotal;
            $tvaCents += (int) round($lineTotal * ((float) $menuItems[$menuItemId]['vat_rate'] / 100));
            $orderItems[] = [$menuItemId, $quantity, $unitPriceCents, json_encode($selectedOptions)];
        }

        $distanceKm = $this->haversineKm((float) $restaurant['lat'], (float) $restaurant['lng'], $lat, $lng);
        $maxKm = (float) ($_ENV['MAX_DELIVERY_KM'] ?? 40);
        if ($distanceKm > $maxKm) {
            throw new PricingException(422, 'Adresse trop éloignée', "La livraison ne dépasse pas {$maxKm} km.");
        }

        // Repli si le restaurant n'a pas de zone_id — mêmes valeurs que le seed Abidjan.
        $baseFee = (int) ($restaurant['base_fee_cents'] ?? 50000);
        $perKm = (int) ($restaurant['price_per_km_cents'] ?? 15000);
        $minFee = (int) ($restaurant['min_fee_cents'] ?? 100000);
        $surge = (float) ($restaurant['surge_multiplier'] ?? 1.0);
        $deliveryFeeCents = (int) round(max($minFee, $baseFee + $distanceKm * $perKm) * $surge);

        [$couponId, $discountCents, $appliedCode] = $this->couponDiscount($db, $promoCode, $subtotalCents, $lockCoupon);

        return [
            'restaurant_id' => $restaurantId,
            'delivery_mode' => $deliveryMode,
            'distance_km' => round($distanceKm, 2),
            'subtotal_cents' => $subtotalCents,
            'delivery_fee_cents' => $deliveryFeeCents,
            'discount_cents' => $discountCents,
            'tva_cents' => $tvaCents,
            'total_cents' => max(0, $subtotalCents - $discountCents + $deliveryFeeCents + $tvaCents),
            'promo_code' => $appliedCode,
            'coupon_id' => $couponId,
            'order_items' => $orderItems,
            'stock_decrements' => $stockDecrements,
        ];
    }

    /**
     * Valide un coupon et calcule la remise. Les coupons sont globaux (pas de
     * colonne restaurant dans le modèle de la migration 001).
     *
     * @return array{0:?int, 1:int, 2:?string} [coupon_id, remise, code normalisé]
     * @throws PricingException si le code est fourni mais invalide — jamais de
     *         remise silencieusement ignorée : le client doit savoir que son
     *         code n'a pas été appliqué.
     */
    private function couponDiscount(\PDO $db, ?string $promoCode, int $subtotalCents, bool $lock): array
    {
        $code = strtoupper(trim((string) $promoCode));
        if ($code === '') {
            return [null, 0, null];
        }
        if (strlen($code) > 40) {
            throw new PricingException(422, 'Code promo invalide', 'Ce code promo est invalide ou expiré.');
        }

        // À la création de commande, verrouiller la ligne coupon dans la
        // transaction pour que usage_limit tienne sous commandes concurrentes.
        $sql = 'SELECT * FROM coupons WHERE code = ?' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $db->prepare($sql);
        $stmt->execute([$code]);
        $coupon = $stmt->fetch();

        $now = time();
        $valid = $coupon !== false
            && (int) $coupon['is_active'] === 1
            && ($coupon['starts_at'] === null || strtotime((string) $coupon['starts_at']) <= $now)
            && ($coupon['expires_at'] === null || strtotime((string) $coupon['expires_at']) >= $now)
            && ($coupon['usage_limit'] === null || (int) $coupon['usage_count'] < (int) $coupon['usage_limit']);
        if (!$valid) {
            throw new PricingException(422, 'Code promo invalide', 'Ce code promo est invalide ou expiré.');
        }
        if ($subtotalCents < (int) $coupon['min_order_cents']) {
            throw new PricingException(422, 'Code promo inapplicable', 'Le montant minimum pour ce code promo n’est pas atteint.');
        }

        $discount = $coupon['discount_type'] === 'percentage'
            ? (int) round($subtotalCents * (int) $coupon['discount_value'] / 100)
            : (int) $coupon['discount_value'];
        if ($coupon['max_discount_cents'] !== null) {
            $discount = min($discount, (int) $coupon['max_discount_cents']);
        }

        return [(int) $coupon['id'], min($discount, $subtotalCents), $code];
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** Bounding box de la zone de service (Côte d'Ivoire par défaut, surchargeable en .env). */
    private function withinServiceArea(float $lat, float $lng): bool
    {
        $minLat = (float) ($_ENV['SERVICE_MIN_LAT'] ?? 4.0);
        $maxLat = (float) ($_ENV['SERVICE_MAX_LAT'] ?? 11.0);
        $minLng = (float) ($_ENV['SERVICE_MIN_LNG'] ?? -9.0);
        $maxLng = (float) ($_ENV['SERVICE_MAX_LNG'] ?? -2.0);

        return $lat >= $minLat && $lat <= $maxLat && $lng >= $minLng && $lng <= $maxLng;
    }
}

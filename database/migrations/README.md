# Migrations Ayo

Les migrations de ce dossier sont **non destructives** : elles ajoutent les tables et colonnes nécessaires sans supprimer les comptes, restaurants ou commandes existants.

## Installation neuve

Ne pas appliquer les migrations : `database/schema.sql` contient déjà l'état final de
toutes les migrations ci-dessous (tables, colonnes, index et contraintes).

```bash
mysql -u <user> -p <database> < database/schema.sql
```

## Base existante : ordre d'application

Appliquer, **une seule fois chacune** et dans cet ordre, les migrations que la base n'a
pas encore reçues. Faire une sauvegarde avant (`mysqldump`) : les migrations sont à
passage unique, les rejouer échoue sur « Duplicate column name » / « Duplicate key name »,
c'est le comportement attendu et le signe qu'elles sont déjà appliquées.

| Ordre | Fichier | Ajoute |
|---|---|---|
| 1 | `001_marketplace_features.sql` | coupons, utilisations de coupons, avis, favoris, colonnes promo/mode de livraison sur `orders`, agrégats de note sur `restaurants` |
| 2 | `2026_09_16_transaction_monitoring.sql` | `orders.payment_status` + `paid_at` (avec rattrapage depuis `order_events`), index de supervision paiements/virements |
| 3 | `2026_09_17_fraud_detection.sql` | tables `security_events` et `fraud_alerts` |
| 4 | `2026_09_17_security_hardening.sql` | `users.is_active`, unicité des virements par commande/bénéficiaire (après purge des doublons), unicité d'idempotence par client |
| 5 | `2026_12_19_device_tokens.sql` | table `device_tokens` (push natif FCM/APNs) |

```bash
mysql -u <user> -p <database> < database/migrations/001_marketplace_features.sql
mysql -u <user> -p <database> < database/migrations/2026_09_16_transaction_monitoring.sql
mysql -u <user> -p <database> < database/migrations/2026_09_17_fraud_detection.sql
mysql -u <user> -p <database> < database/migrations/2026_09_17_security_hardening.sql
mysql -u <user> -p <database> < database/migrations/2026_12_19_device_tokens.sql
```

En cas de doute sur ce qui est déjà appliqué, vérifier avant de rejouer quoi que ce soit :

```sql
SHOW TABLES LIKE 'coupons';
SHOW COLUMNS FROM orders LIKE 'payment_status';
SHOW COLUMNS FROM orders LIKE 'promo_code';
SHOW COLUMNS FROM users LIKE 'is_active';
SHOW INDEX FROM payouts WHERE Key_name = 'uq_payouts_order_recipient';
SHOW TABLES LIKE 'device_tokens';
```

Notes :

- La migration 001 insère aussi deux coupons de démonstration (`AYO10`, `SAVEURS`) :
  les désactiver ou les supprimer avant l'ouverture réelle si besoin.
- Les routes coupons sont branchées depuis le lot P1 (devis + commande) : la
  migration 001 doit donc être appliquée avant de déployer cette version de l'API
  sur une base existante.
- La migration de durcissement (ordre 4) suppose l'ancien index
  `uq_orders_idempotency` (global) encore présent : ne pas l'appliquer sur une base
  créée par le `schema.sql` actuel, qui a déjà l'index composite par client.

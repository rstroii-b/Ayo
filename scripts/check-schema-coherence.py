#!/usr/bin/env python3
"""Vérifie que database/schema.sql contient l'état final de toutes les migrations.

Installation neuve = schema.sql seul ; base existante = migrations. Les deux chemins
doivent converger : chaque table, colonne et index ajouté par une migration doit
exister dans schema.sql. Contrôle statique (regex), sans base de données : il attrape
les oublis d'intégration, il ne remplace pas un import MySQL réel.
"""
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
schema = (ROOT / "database" / "schema.sql").read_text(encoding="utf-8")
migrations = sorted((ROOT / "database" / "migrations").glob("*.sql"))

errors = []

def schema_has_table(name):
    return re.search(rf"CREATE TABLE (?:IF NOT EXISTS )?{re.escape(name)}\b", schema) is not None

def schema_table_block(name):
    m = re.search(rf"CREATE TABLE (?:IF NOT EXISTS )?{re.escape(name)}\s*\((.*?)\) ENGINE=", schema, re.S)
    return m.group(1) if m else ""

for path in migrations:
    sql = path.read_text(encoding="utf-8")

    for table in re.findall(r"CREATE TABLE (?:IF NOT EXISTS )?(\w+)", sql):
        if not schema_has_table(table):
            errors.append(f"{path.name}: table {table} absente de schema.sql")

    for table, body in re.findall(r"ALTER TABLE (\w+)\s+(.*?);", sql, re.S):
        block = schema_table_block(table)
        if not block:
            errors.append(f"{path.name}: ALTER TABLE {table} mais table absente de schema.sql")
            continue
        for column in re.findall(r"ADD COLUMN (\w+)", body):
            if not re.search(rf"^\s*{re.escape(column)}\b", block, re.M):
                errors.append(f"{path.name}: colonne {table}.{column} absente de schema.sql")
        for index in re.findall(r"ADD (?:UNIQUE )?KEY (\w+)", body):
            if index not in block:
                errors.append(f"{path.name}: index {index} sur {table} absent de schema.sql")

# Contraintes critiques du lot P0, à ne jamais perdre dans schema.sql
for needle, label in [
    ("payment_status", "orders.payment_status"),
    ("uq_payouts_order_recipient", "unicité des virements par commande/bénéficiaire"),
    ("uq_orders_idempotency (client_id, idempotency_key)", "idempotence par client"),
    ("is_active", "users.is_active"),
]:
    if needle not in schema:
        errors.append(f"schema.sql: {label} introuvable ({needle})")

if errors:
    print("Cohérence schéma/migrations : ÉCHEC")
    for e in errors:
        print(" -", e)
    sys.exit(1)

print(f"Cohérence schéma/migrations : OK ({len(migrations)} migrations intégrées à schema.sql)")

#!/usr/bin/env python3
"""Valida data/catalogo.json y genera su proyección estática para el sitio."""

from __future__ import annotations

import argparse
import hashlib
import html
import json
import os
import re
from pathlib import Path
from textwrap import indent

from store_cards import SEO_CARD_PRODUCTS, render_card_grid, update_seo_cards


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "data" / "catalogo.json"
TARGET = ROOT / "catalogo.js"
PROMO_TARGET = ROOT / "promo.js"
HOME = ROOT / "index.html"
ORDER = ROOT / "orden" / "index.html"
EXPECTED_PRODUCT_KEYS = {"dos", "anfitriona", "quesos", "fiesta", "celebracion", "almuerzo"}
EXPECTED_EXTRA_KEYS = {"pan", "mermelada", "fresas"}
PUBLIC_SOURCE_SUFFIXES = {".html", ".php", ".md", ".js"}
PRIVATE_OR_GENERATED_DIRS = {
    ".git",
    "data",
    "secrets",
    "orders",
    "pedidos",
    "storage",
    "uploads",
    "img",
    "vendor",
    # Las landing SEO conservan precios como fallback indexable. Se validan
    # con validate.mjs y se actualizan junto con cada campaña comercial.
    "blog",
    # Canastas navideñas (2026-12-15): precios propios fuera del catálogo de tablas.
    "canastas",
    "empresas",
    "eventos",
    "regalos",
    "reuniones",
    "tablas",
}
# A diferencia de la auditoría de precios, el versionado también recorre las
# páginas públicas de catálogo, ocasiones, blog y vinos. Home y orden ya se
# versionan al renderizar sus bloques comerciales.
CATALOG_SCRIPT_EXCLUDED_DIRS = {
    ".git", ".github", "data", "secrets", "orders", "pedidos", "storage",
    "uploads", "img", "vendor", "node_modules", "__pycache__", "comanda",
    "pago", "newsletter", "tools", "orden", "work", "outputs",
}
CATALOG_SCRIPT_PATTERN = re.compile(
    r'(<script\b[^>]*\bsrc="(?:/|\.\./)?catalogo\.js)(?:\?v=[a-f0-9]+)?("[^>]*>\s*</script>)'
)
QUOTE_FROM_PRICE = re.compile(r"(<[^>]*\bdata-rd-desde-pp\b[^>]*>)[^<]*(</)")
PRICE_LITERAL = re.compile(
    r"(?:\$\s*([0-9][0-9.,]*)|\b([0-9][0-9.,]*)\s*(?:MXN|pesos?)\b)",
    re.IGNORECASE,
)


def fail(message: str) -> None:
    raise ValueError(f"catalogo.json: {message}")


def require_unique(items: list[dict], field: str, label: str) -> None:
    values = [item.get(field) for item in items]
    if any(not value for value in values):
        fail(f"cada {label} necesita {field}")
    if len(values) != len(set(values)):
        fail(f"{field} duplicado en {label}")


def require_price(value: object, field: str) -> None:
    if isinstance(value, bool) or not isinstance(value, int) or value < 0:
        fail(f"{field} debe ser un entero MXN no negativo")


def load_and_validate() -> dict:
    with SOURCE.open(encoding="utf-8") as handle:
        catalog = json.load(handle)

    if catalog.get("schema_version") != "pond.catalog.v1":
        fail("schema_version debe ser pond.catalog.v1")
    if catalog.get("business_id") != "picandotabla":
        fail("business_id debe ser picandotabla")
    if catalog.get("currency") != "MXN" or catalog.get("price_unit") != "major":
        fail("los importes deben declararse como unidades mayores MXN")

    products = catalog.get("products")
    extras = catalog.get("extras")
    modifiers = catalog.get("modifiers")
    if not isinstance(products, list) or not isinstance(extras, list) or not isinstance(modifiers, list):
        fail("products, extras y modifiers deben ser listas")

    require_unique(products, "id", "producto")
    require_unique(products, "key", "producto")
    require_unique(extras, "id", "extra")
    require_unique(extras, "key", "extra")
    require_unique(modifiers, "id", "modificador")
    require_unique(modifiers, "key", "modificador")

    product_keys = {product["key"] for product in products}
    extra_keys = {extra["key"] for extra in extras}
    if product_keys != EXPECTED_PRODUCT_KEYS:
        fail(f"productos esperados: {sorted(EXPECTED_PRODUCT_KEYS)}")
    if extra_keys != EXPECTED_EXTRA_KEYS:
        fail(f"extras esperados: {sorted(EXPECTED_EXTRA_KEYS)}")

    promotions = catalog.get("promotions")
    if not isinstance(promotions, list) or len(promotions) > 1:
        fail("promotions debe ser una lista con cero o una promoción")
    for gift in promotions:
        if gift.get("id") != "picandotabla:promotion:caja-tapas-regalo":
            fail("promotions[0].id debe identificar la caja de tapas")
        if gift.get("type") != "gift" or gift.get("price_mxn") != 0:
            fail("la caja de tapas debe declararse como regalo sin costo")
        if set(gift.get("eligible_product_keys", [])) != {
            "anfitriona",
            "fiesta",
            "celebracion",
        }:
            fail("la caja de tapas debe aplicar a Anfitriona, Fiesta y Celebración")
        # La regla pública es por gramaje (David, 2026-09-22): tablas de 850 g o más,
        # una caja por pedido y sin extenderse a propuestas de evento a medida.
        if not isinstance(gift.get("min_weight_g"), int) or gift["min_weight_g"] < 100:
            fail("la caja de tapas necesita min_weight_g en gramos enteros")
        if gift.get("limit_per_order") != 1:
            fail("la caja de tapas se entrega una vez por pedido (limit_per_order=1)")
        if gift.get("applies_to_custom_events") is not False:
            fail("la caja de tapas no aplica automáticamente a eventos a medida")
        by_weight = {
            product["key"]
            for product in products
            if isinstance(product.get("weight_g"), int) and product["weight_g"] >= gift["min_weight_g"]
        }
        if by_weight != set(gift["eligible_product_keys"]):
            fail("eligible_product_keys debe coincidir con las tablas de min_weight_g o más")

    for product in products:
        if not product["id"].startswith("picandotabla:offer:"):
            fail(f"id global inválido: {product['id']}")
        require_price(product.get("price_mxn"), f"products[{product['key']}].price_mxn")
        if "regular_price_mxn" in product:
            require_price(
                product.get("regular_price_mxn"),
                f"products[{product['key']}].regular_price_mxn",
            )
            if product["regular_price_mxn"] <= product["price_mxn"]:
                fail(f"regular_price_mxn debe ser mayor que price_mxn en {product['key']}")
            promotion = product.get("promotion", {})
            if not isinstance(promotion.get("valid_for_paid_orders_before"), str):
                fail(f"promotion.valid_for_paid_orders_before inválido en {product['key']}")
            if not isinstance(promotion.get("display_deadline"), str):
                fail(f"promotion.display_deadline inválido en {product['key']}")
        # Gramaje y personas son opcionales (Tabla de Quesos y el almuerzo no los publican);
        # si vienen, deben ser coherentes. Las personas nunca se muestran: son dato interno.
        if "weight_g" in product and (not isinstance(product["weight_g"], int) or product["weight_g"] < 100):
            fail(f"products[{product['key']}].weight_g requiere gramos enteros")
        if "people" in product:
            people = product["people"]
            if not isinstance(people.get("min"), int) or not isinstance(people.get("max"), int):
                fail(f"products[{product['key']}].people requiere min y max enteros")
            if people["min"] < 1 or people["min"] > people["max"]:
                fail(f"rango de personas inválido en {product['key']}")
        per_person = product.get("per_person")
        if per_person is not None:
            if not isinstance(per_person.get("min_people"), int) or per_person["min_people"] < 1:
                fail(f"products[{product['key']}].per_person.min_people requiere un entero")
            if product.get("package") or product.get("quote"):
                fail(f"{product['key']}: un producto por persona no lleva paquete ni cotización")
        if "composition_text" in product and (
            not isinstance(product["composition_text"], str) or not product["composition_text"].strip()
        ):
            fail(f"products[{product['key']}].composition_text debe ser texto")
        composition = product.get("composition", {})
        for field in ("cheeses", "meats", "accompaniments"):
            if not isinstance(composition.get(field), int) or composition[field] < 0:
                fail(f"composición inválida en {product['key']}.{field}")
        presentation = product.get("presentation", {})
        for field in ("tag", "card_description", "order_subtitle"):
            if not isinstance(presentation.get(field), str) or not presentation[field].strip():
                fail(f"presentation.{field} inválido en {product['key']}")
        if not isinstance(presentation.get("featured"), bool):
            fail(f"presentation.featured debe ser booleano en {product['key']}")
        if not isinstance(presentation.get("home_float", False), bool):
            fail(f"presentation.home_float debe ser booleano en {product['key']}")
        if not isinstance(presentation.get("scale_3d"), (int, float)) or presentation["scale_3d"] <= 0:
            fail(f"presentation.scale_3d inválido en {product['key']}")
        if not isinstance(product.get("media", {}).get("image"), str):
            fail(f"media.image inválido en {product['key']}")
    if sum(bool(product["presentation"]["featured"]) for product in products) != 1:
        fail("exactamente un producto debe tener presentation.featured=true")

    for product in products:
        quote = product.get("quote")
        if quote is not None:
            require_price(quote.get("price_per_person_from_mxn"), f"{product['key']}.quote.price_per_person_from_mxn")
            if not isinstance(quote.get("url"), str) or not quote["url"].startswith("/eventos/"):
                fail(f"{product['key']}.quote.url debe llevar a /eventos/")
            if product.get("package"):
                fail(f"{product['key']}: una tabla que se cotiza no puede tener paquete")
    for product in products:
        # bundle = paquete cerrado con precio fijo (Celebración): lo incluido ya está en price_mxn,
        # no admite Premium ni extras (pago/lib.php los rechaza).
        bundle = product.get("bundle")
        if bundle is None:
            continue
        for field in ("card_label", "card_title", "card_note"):
            if not isinstance(bundle.get(field), str) or not bundle[field].strip():
                fail(f"bundle.{field} de {product['key']} es obligatorio")
        items = bundle.get("card_items")
        if not isinstance(items, list) or not items or not all(isinstance(i, str) and i.strip() for i in items):
            fail(f"bundle.card_items de {product['key']} debe listar lo incluido")
        if product.get("package") or product.get("quote") or product.get("modifier_ids"):
            fail(f"{product['key']}: un paquete cerrado no lleva paquete, cotización ni Premium")
    for product in products:
        # addons=false: el producto ya incluye todo y no ofrece complementos (Tabla de Quesos).
        if "addons" in product and product["addons"] is not False:
            fail(f"{product['key']}.addons solo admite false")
        premium_text = product.get("premium_text")
        if premium_text is not None and not all(
            isinstance(premium_text.get(f), str) and premium_text[f].strip() for f in ("title", "description", "line")
        ):
            fail(f"premium_text de {product['key']} necesita title, description y line")
        people_text = product["presentation"].get("people_text")
        if people_text is not None and (not isinstance(people_text, str) or not people_text.strip()):
            fail(f"presentation.people_text de {product['key']} debe ser texto")
    for product in products:
        package = product.get("package")
        if package is None:
            continue
        for field in ("card_label", "card_title", "card_note"):
            if not isinstance(package.get(field), str) or not package[field].strip():
                fail(f"package.{field} de {product['key']} es obligatorio")
        items = package.get("card_items")
        if not isinstance(items, list) or not items or not all(isinstance(i, str) and i.strip() for i in items):
            fail(f"package.card_items de {product['key']} debe listar los extras del paquete")
        if not set(package.get("extra_keys", [])) <= extra_keys:
            fail(f"package.extra_keys de {product['key']} debe usar extras existentes")
        if package.get("premium") and product["key"] not in next(
            (m.get("confirmed_product_keys", []) for m in modifiers if m["key"] == "premium"), []
        ):
            fail(f"package de {product['key']} incluye un Premium sin confirmar")

    for extra in extras:
        if not extra["id"].startswith("picandotabla:addon:"):
            fail(f"id global inválido: {extra['id']}")
        require_price(extra.get("price_mxn"), f"extras[{extra['key']}].price_mxn")
        choice = extra.get("choice")
        if choice is not None:
            options = choice.get("options") if isinstance(choice, dict) else None
            if (
                not isinstance(choice.get("label"), str)
                or not isinstance(options, list)
                or len(options) < 2
                or not all(isinstance(o, str) and o.strip() for o in options)
                or len(set(options)) != len(options)
            ):
                fail(f"extras[{extra['key']}].choice necesita label y al menos dos opciones distintas")

    premium = next((item for item in modifiers if item["key"] == "premium"), None)
    if not premium or premium["id"] != "picandotabla:modifier:premium":
        fail("falta el modificador global Premium")
    premium_prices = premium.get("prices_mxn_by_product_key", {})
    premium_keys = {product["key"] for product in products if premium["id"] in product.get("modifier_ids", [])}
    if set(premium_prices) != premium_keys:
        fail("Premium necesita un precio para cada producto que lo ofrece (modifier_ids)")
    for product in products:
        if product.get("premium_included") and product["key"] in premium_keys:
            fail(f"{product['key']} ya es Premium: no puede ofrecer el modificador")
    for key, value in premium_prices.items():
        require_price(value, f"modifiers[premium].prices_mxn_by_product_key[{key}]")
    if not set(premium.get("confirmed_product_keys", [])) <= premium_keys:
        fail("confirmed_product_keys de Premium debe usar llaves de producto existentes")
    plus = premium.get("plus")
    if plus is not None:
        if not all(isinstance(plus.get(f), str) and plus[f].strip() for f in ("title", "line", "description")):
            fail("premium.plus necesita title, line y description")
        plus_keys = plus.get("product_keys", [])
        if not plus_keys or not set(plus_keys) <= set(premium.get("confirmed_product_keys", [])):
            fail("premium.plus.product_keys debe ser un subconjunto de los productos Premium confirmados (mismo costo que el Premium)")

    delivery = catalog.get("delivery", {})
    if delivery.get("id") != "picandotabla:delivery:cdmx":
        fail("delivery.id debe ser picandotabla:delivery:cdmx")
    require_price(delivery.get("price_mxn"), "delivery.price_mxn")

    logistics = catalog.get("logistics", {})
    days_iso = logistics.get("delivery_days_iso")
    if (not isinstance(days_iso, list) or not days_iso or days_iso != sorted(set(days_iso))
            or any(d not in range(1, 8) for d in days_iso)):
        fail("delivery_days_iso debe ser una lista ordenada de días ISO (1=lunes … 7=domingo)")
    if len(logistics.get("delivery_days_labels", [])) != len(days_iso):
        fail("delivery_days_labels debe nombrar cada día de delivery_days_iso")
    hours = logistics.get("standard_lead_time_hours")
    if not isinstance(hours, int) or hours < 24 or hours % 24:
        fail("standard_lead_time_hours debe ser un múltiplo entero de 24 h")
    if not isinstance(logistics.get("event_lead_time_days"), int) or logistics["event_lead_time_days"] < hours // 24:
        fail("event_lead_time_days no puede ser menor que la anticipación estándar")
    # El cliente elige al pagar: completo (con meses con intereses) o anticipo (pago/lib.php lee estas reglas).
    payment = logistics.get("payment", {})
    if not payment.get("method"):
        fail("payment.method debe describir el medio de pago")
    installments = payment.get("full", {}).get("installments_max")
    if not isinstance(installments, int) or not 1 <= installments <= 24:
        fail("payment.full.installments_max debe ser un entero de 1 a 24")
    deposit = payment.get("deposit", {})
    if not isinstance(deposit.get("pct"), int) or not 0 < deposit["pct"] < 100:
        fail("payment.deposit.pct debe ser un porcentaje entero")
    balance_days = deposit.get("balance_due_days_before_delivery")
    if not isinstance(balance_days, int) or not 0 <= balance_days <= hours // 24:
        fail("payment.deposit.balance_due_days_before_delivery debe caber dentro de la anticipación mínima")

    return catalog


def render_js(catalog: dict) -> str:
    payload = json.dumps(catalog, ensure_ascii=False, separators=(",", ":"))
    return (
        "/* Generado por tools/build_catalog.py desde data/catalogo.json. No editar. */\n"
        "(function(root){\n"
        f"  var catalog={payload};\n"
        "  root.PICANDO_CATALOGO_V1=catalog;\n"
        "  document.documentElement.dataset.pondCatalog='picandotabla:'"
        "+catalog.schema_version;\n"
        "})(window);\n"
    )


def render_promo_js(catalog: dict) -> str:
    """Banner de la extensión temporal de la caja de tapas: el HTML conserva la regla base y este script
    muestra la extensión solo mientras esté vigente (al vencer, el sitio vuelve solo a la regla base)."""
    ext = (catalog["promotions"][0] if catalog["promotions"] else {}).get("extension") or {}
    config = json.dumps({"hasta": ext.get("all_orders_until", ""), "banner": ext.get("banner", "")}, ensure_ascii=False)
    return (
        "/* Generado por tools/build_catalog.py desde data/catalogo.json. No editar. */\n"
        "(function(){\n"
        f"  var P={config};\n"
        "  function vigente(){ if(!P.hasta) return false; var d=new Date(), h=P.hasta.split('-');"
        " return d<=new Date(+h[0],+h[1]-1,+h[2],23,59,59); }\n"
        "  window.PT_PROMO_EXTENDIDA=vigente();\n"
        "  if(!window.PT_PROMO_EXTENDIDA) return;\n"
        "  function aplicar(){\n"
        "    document.querySelectorAll('.promo').forEach(function(el){ if(/Caja de tapas GRATIS/.test(el.textContent)) el.textContent=P.banner; });\n"
        "    document.querySelectorAll('[data-promo-ext]').forEach(function(el){ el.textContent=el.getAttribute('data-promo-ext'); });\n"
        "  }\n"
        "  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',aplicar); else aplicar();\n"
        "})();\n"
    )


def escaped(value: object) -> str:
    return html.escape(str(value), quote=True)


def money(value: int) -> str:
    return f"${value:,}"


def render_home_products(catalog: dict) -> str:
    # presentation.home_float saca el producto de la cuadrícula de la portada
    # (Pop-up de Almuerzo: se cotiza desde /eventos/, decisión 2026-10-21).
    keys = tuple(
        product["key"] for product in catalog["products"] if not product["presentation"].get("home_float")
    )
    return indent(render_card_grid(catalog, keys, home=True), "      ")


def render_home_extras(catalog: dict) -> str:
    promotional = next((product for product in catalog["products"] if product.get("promotion")), None)
    promotion = promotional["promotion"] if promotional else None
    cards = []
    for extra in catalog["extras"]:
        key = extra["key"]
        cards.extend(
            [
                f'        <div data-catalog-extra="{escaped(key)}" style="display:flex;align-items:center;justify-content:space-between;gap:14px;background:#fff;border:1px solid #d3d5d4;border-radius:12px;padding:16px 20px">',
                f'          <div><div data-catalog-extra-title style="font-weight:600;font-size:15px;color:#26282a;margin-bottom:2px">{escaped(extra["title"])}</div><div data-catalog-extra-description style="font-size:13px;color:#75797a">{escaped(extra["description"])}</div></div>',
                f'          <span data-catalog-extra-price style="font-family:Lora,serif;font-size:17px;color:#26282a;flex:none">{money(extra["price_mxn"])}</span>',
                "        </div>",
            ]
        )
    if promotional:
        cards.extend(
            [
                '        <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;background:#faf5f6;border:2px solid #7c2d3e;border-radius:12px;padding:16px 20px">',
                f'          <div><div style="font-weight:700;font-size:15px;color:#7c2d3e;margin-bottom:2px">{escaped(promotional["title"])} en promoción</div><div style="font-size:13px;color:#55585a">{money(promotional["price_mxn"])} en lugar de {money(promotional["regular_price_mxn"])} para pedidos pagados antes del {escaped(promotion["display_deadline"])}.</div></div>',
                f'          <span style="font-family:Lora,serif;font-size:20px;font-weight:700;color:#7c2d3e;flex:none">{money(promotional["price_mxn"])}</span>',
                "        </div>",
            ]
        )
    return "\n".join(
        [
            '      <div style="display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:18px">',
            *cards,
            "      </div>",
        ]
    )


def gift_rule_text(catalog: dict) -> str:
    gift = catalog["promotions"][0] if catalog["promotions"] else {}
    names = [
        product["title"].replace("Tabla de la ", "").replace("Tabla de ", "")
        for product in catalog["products"]
        if product["key"] in gift["eligible_product_keys"]
    ]
    listed = ", ".join(names[:-1]) + " o " + names[-1] if len(names) > 1 else names[0]
    return f"Una caja por pedido con una tabla de {gift['min_weight_g']:,} g o más: {listed}."


def payment_rule_text(catalog: dict) -> str:
    payment = catalog["logistics"]["payment"]
    deposit = payment["deposit"]
    days = deposit["balance_due_days_before_delivery"]
    return (
        f"Pagas en línea con {payment['method']} y tú eliges: completo, con tarjeta de crédito hasta "
        f"{payment['full']['installments_max']} meses con intereses, o un anticipo del {deposit['pct']} % "
        "para apartar tu fecha y el resto "
        + (f"a más tardar {days} día{'s' if days != 1 else ''} antes de la entrega." if days else "al recibir tu tabla.")
    )


def render_order_extras(catalog: dict) -> str:
    featured = next(product for product in catalog["products"] if product["presentation"]["featured"])
    promotional = next((product for product in catalog["products"] if product.get("promotion")), None)
    promotion = promotional["promotion"] if promotional else None
    premium = next(modifier for modifier in catalog["modifiers"] if modifier["key"] == "premium")
    gift = catalog["promotions"][0] if catalog["promotions"] else {}
    lines = [
        f'          <div class="ficha"><div class="t">{escaped(gift.get("title", ""))}</div><div class="d">Incluida sin costo</div><ul><li>{escaped(gift_rule_text(catalog))}</li></ul></div>' if gift else "",
        f'          <button class="card wide" data-q="premium" data-v="si" id="cardPrem">{escaped(premium["title"])}<span class="m" id="premM">+ {money(premium["prices_mxn_by_product_key"][featured["key"]])}</span></button>'
    ]
    if promotional:
        lines.insert(
            0,
            f'          <div class="ficha"><div class="t">Promoción {escaped(promotional["title"])}</div><div class="d">{money(promotional["price_mxn"])} en lugar de {money(promotional["regular_price_mxn"])}</div><ul><li>Aplica a pedidos pagados antes del {escaped(promotion["display_deadline"])}.</li></ul></div>',
        )
    for extra in catalog["extras"]:
        lines.append(
            f'          <button class="card" data-q="extras" data-v="{escaped(extra["key"])}" data-multi="1">{escaped(extra["title"])}<span class="m" data-extra-price="{escaped(extra["key"])}">+ {money(extra["price_mxn"])}</span></button>'
        )
    return "\n".join(lines)


def render_html_blocks(catalog: dict) -> dict[Path, dict[str, str]]:
    products = catalog["products"]
    featured = next(product for product in products if product["presentation"]["featured"])
    promotional = next((product for product in products if product.get("promotion")), None)
    promotion = promotional["promotion"] if promotional else None
    premium = next(modifier for modifier in catalog["modifiers"] if modifier["key"] == "premium")
    delivery = catalog["delivery"]
    logistics = catalog["logistics"]
    days = " y ".join(logistics["delivery_days_labels"])
    min_price = min(product["price_mxn"] for product in products if not product.get("per_person"))
    total = featured["price_mxn"] + delivery["price_mxn"]
    composition = featured["composition"]

    return {
        HOME: {
            "HOME_META": (
                '<meta name="description" content="Tablas de quesos y charcutería a domicilio en CDMX. '
                + (
                    f'{escaped(promotional["title"])} en promoción por {money(promotional["price_mxn"])} MXN para pedidos pagados antes del {escaped(promotion["display_deadline"])}.">'
                    if promotional
                    else f'Armadas a mano y listas para servir. Pídela en línea con Mercado Pago — desde {money(min_price)} MXN.">'
                )
            ),
            "HOME_HERO_FACTS": "\n".join(
                [
                    '      <div style="display:flex;gap:22px;font-size:13px;color:#75797a;flex-wrap:wrap">',
                    (
                        f"        <span>✓ Lista para servir</span><span>✓ Precio anterior {money(promotional['regular_price_mxn'])}</span><span>✓ Promoción {money(promotional['price_mxn'])}</span><span>✓ Pago antes del 20 de septiembre</span>"
                        if promotional
                        else f"        <span>✓ Lista para servir</span><span>✓ Entrega en CDMX</span><span>✓ Desde {money(min_price)}</span>"
                    ),
                    "      </div>",
                ]
            ),
            "HOME_PRODUCTS": render_home_products(catalog),
            "HOME_PRODUCTS_NOTE": (
                '      <p style="font-size:12.5px;color:#75797a;margin:16px 0 0;text-align:center">'
                f'Precios en MXN · Mensajería {money(delivery["price_mxn"])} a toda la CDMX y la zona oriente (se suma a tu pedido)</p>'
            ),
            "HOME_EXTRAS": render_home_extras(catalog),
            "HOME_PAYMENT_STEP": (
                '          <div style="font-size:13.5px;color:#55585a;line-height:1.5">'
                f"{escaped(payment_rule_text(catalog))}</div>"
            ),
            "HOME_DELIVERY_SUMMARY": (
                '      <p style="font-size:13px;color:#75797a;margin:16px 0 0">'
                f'Pide con al menos {logistics["standard_lead_time_hours"]} horas de anticipación. '
                f'Entregamos todos los días. Mensajería {money(delivery["price_mxn"])} a toda la CDMX y la zona oriente.</p>'
            ),
            "HOME_QUOTE_NOTE": (
                '        <p style="text-align:center;font-size:12.5px;color:#75797a;margin:14px 0 0">'
                f'Te respondemos por WhatsApp con el precio y la disponibilidad. Mensajería {money(delivery["price_mxn"])} a toda la CDMX y la zona oriente.</p>'
            ),
            "HOME_FOOTER_NOTE": (
                '    <div style="border-top:1px solid #3a3d40;text-align:center;padding:18px;font-size:12.5px;color:#75797a">'
                f'Picando Tabla · CDMX · Tablas de evento bajo agenda · '
                f'Mensajería {money(delivery["price_mxn"])} a toda la CDMX y la zona oriente</div>'
            ),
        },
        ORDER: {
            "ORDER_META": (
                '<meta name="description" content="Arma tu tabla de quesos y charcutería y mírala tomar '
                + (
                    f'forma en vivo. {escaped(promotional["title"])} en promoción por {money(promotional["price_mxn"])} para pedidos pagados antes del {escaped(promotion["display_deadline"])}.">'
                    if promotional
                    else f'forma en vivo. Curaduría a tu medida y entrega en CDMX. Desde {money(min_price)}.">'
                )
            ),
            "ORDER_HERO": "\n".join(
                [
                    f'    <h1 id="hName">{escaped(featured["title"])}</h1>',
                    f'    <div class="sub" id="hSub">{escaped(featured["presentation"]["order_subtitle"])} · {money(featured["price_mxn"])}</div>',
                    f'    <div class="comp" id="hComp">{composition["cheeses"]} quesos · {composition["meats"]} carnes</div>',
                ]
            ),
            "ORDER_STEP_DEFAULT": (
                '        <button data-sec="tamano" class="on"><span class="k">Tamaño</span>'
                f'<span class="v" id="vTamano">{escaped(featured["title"])}</span></button>'
            ),
            "ORDER_EXTRAS": render_order_extras(catalog),
            "ORDER_DELIVERY_NOTE": (
                f'          <div class="note" id="noteEntrega">Confirma disponibilidad. Mensajería {money(delivery["price_mxn"])} en CDMX.</div>'
            ),
            "ORDER_TOTAL": "\n".join(
                [
                    '          <span class="k">Total con envío</span>',
                    f'          <span class="val" id="total">{money(total)}</span>',
                    f'          <span class="brk" id="brk">Tabla {money(featured["price_mxn"])} · mensajería {money(delivery["price_mxn"])}</span>',
                ]
            ),
        },
    }


def replace_generated_block(text: str, name: str, body: str, path: Path) -> str:
    start_marker = f"<!-- POND_CATALOG:{name}:START -->"
    end_marker = f"<!-- POND_CATALOG:{name}:END -->"
    if text.count(start_marker) != 1 or text.count(end_marker) != 1:
        fail(f"{path.relative_to(ROOT)} necesita exactamente un bloque {name}")
    start = text.index(start_marker)
    end = text.index(end_marker, start)
    line_start = text.rfind("\n", 0, start) + 1
    indent = text[line_start:start]
    replacement = f"{start_marker}\n{body.rstrip()}\n{indent}{end_marker}"
    return text[:start] + replacement + text[end + len(end_marker) :]


def expected_html(
    catalog: dict,
    path: Path,
    blocks: dict[str, str],
    catalog_version: str,
) -> str:
    text = path.read_text(encoding="utf-8")
    for name, body in blocks.items():
        text = replace_generated_block(text, name, body, path)
    return version_catalog_script(text, path, catalog_version)


def version_catalog_script(text: str, path: Path, version: str) -> str:
    updated, count = CATALOG_SCRIPT_PATTERN.subn(rf"\1?v={version}\2", text)
    if count != 1:
        fail(
            f"{path.relative_to(ROOT)} necesita exactamente un script catalogo.js"
        )
    return updated


def public_catalog_script_files() -> list[Path]:
    """HTML públicos que ya cargan el catálogo; nunca añade nuevos scripts."""
    paths = []
    for current, directories, filenames in os.walk(ROOT):
        directories[:] = [
            name for name in directories
            if name.lower() not in CATALOG_SCRIPT_EXCLUDED_DIRS
        ]
        for filename in filenames:
            path = Path(current) / filename
            if path == HOME or path.suffix.lower() != ".html":
                continue
            if CATALOG_SCRIPT_PATTERN.search(path.read_text(encoding="utf-8")):
                paths.append(path)
    return sorted(paths)


def update_public_catalog_versions(version: str, *, check: bool = False) -> list[str]:
    """Comparte la versión del catálogo entre todas las superficies de compra."""
    updated = []
    for path in public_catalog_script_files():
        current = path.read_text(encoding="utf-8")
        rendered = version_catalog_script(current, path, version)
        if current == rendered:
            continue
        relative = path.relative_to(ROOT).as_posix()
        if check:
            fail(f"{relative} carga una versión desactualizada de catalogo.js; ejecuta tools/build_catalog.py")
        path.write_text(rendered, encoding="utf-8", newline="\n")
        updated.append(relative)
    return updated


def public_source_files() -> list[Path]:
    sources = []
    for current, directories, filenames in os.walk(ROOT):
        directories[:] = [
            name
            for name in directories
            if name.lower() not in PRIVATE_OR_GENERATED_DIRS
        ]
        base = Path(current)
        for filename in filenames:
            lowered = filename.lower()
            if lowered.startswith(".env") or lowered.endswith(".min.js"):
                continue
            path = base / filename
            if path.suffix.lower() in PUBLIC_SOURCE_SUFFIXES:
                sources.append(path)
    return sorted(sources)


def catalog_price_values(catalog: dict) -> set[int]:
    values = {product["price_mxn"] for product in catalog["products"]}
    values.update(extra["price_mxn"] for extra in catalog["extras"])
    values.add(catalog["delivery"]["price_mxn"])
    for modifier in catalog["modifiers"]:
        values.update(modifier.get("prices_mxn_by_product_key", {}).values())
    return values


def promotional_price_values(catalog: dict) -> set[int]:
    values = set()
    for product in catalog["products"]:
        if product.get("promotion"):
            values.add(product["price_mxn"])
            values.add(product["regular_price_mxn"])
    return values


def validate_no_unmanaged_catalog_prices(
    catalog: dict, blocks_by_path: dict[Path, dict[str, str]]
) -> None:
    catalog_prices = catalog_price_values(catalog)
    promotion_prices = promotional_price_values(catalog)
    findings = []
    for path in public_source_files():
        text = path.read_text(encoding="utf-8")
        if path in blocks_by_path:
            for name in blocks_by_path[path]:
                text = replace_generated_block(text, name, "", path)
        # «desde $X por persona» del catering: el literal es el fallback sin JS; la cifra
        # vive en event_quote.tiers del catálogo y la rellena el script de la página.
        text = QUOTE_FROM_PRICE.sub(r"\1\2", text)
        for match in PRICE_LITERAL.finditer(text):
            raw = match.group(1) or match.group(2)
            value = int(re.sub(r"[^0-9]", "", raw))
            if value in promotion_prices:
                continue
            if value not in catalog_prices:
                continue
            line = text.count("\n", 0, match.start()) + 1
            findings.append(f"{path.relative_to(ROOT)}:{line} ({match.group(0)})")
    if findings:
        fail(
            "precios del catálogo fuera de fuentes o bloques generados: "
            + ", ".join(findings)
        )


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "--check",
        action="store_true",
        help="valida que la proyección JS y los fallbacks HTML estén actualizados sin escribir",
    )
    args = parser.parse_args()
    catalog = load_and_validate()
    generated = render_js(catalog)
    catalog_version = hashlib.sha256(
        generated.encode("utf-8")
    ).hexdigest()[:12]
    blocks_by_path = render_html_blocks(catalog)
    validate_no_unmanaged_catalog_prices(catalog, blocks_by_path)
    if args.check:
        if not TARGET.exists() or TARGET.read_text(encoding="utf-8") != generated:
            fail("catalogo.js está desactualizado; ejecuta tools/build_catalog.py")
        if not PROMO_TARGET.exists() or PROMO_TARGET.read_text(encoding="utf-8") != render_promo_js(catalog):
            fail("promo.js está desactualizado; ejecuta tools/build_catalog.py")
        for path, blocks in blocks_by_path.items():
            current = path.read_text(encoding="utf-8")
            if current != expected_html(
                catalog,
                path,
                blocks,
                catalog_version,
            ):
                fail(f"{path.relative_to(ROOT)} contiene un fallback comercial desactualizado")
        for relative, keys in SEO_CARD_PRODUCTS.items():
            path = ROOT / relative
            current = path.read_text(encoding="utf-8")
            if current != update_seo_cards(current, catalog, keys):
                fail(f"{relative} contiene tarjetas desactualizadas; ejecuta tools/build_catalog.py")
        update_public_catalog_versions(catalog_version, check=True)
        print("Catálogo válido; proyección JS y fallbacks HTML actualizados.")
        return 0
    TARGET.write_text(generated, encoding="utf-8", newline="\n")
    PROMO_TARGET.write_text(render_promo_js(catalog), encoding="utf-8", newline="\n")
    updated = [str(TARGET.relative_to(ROOT)), str(PROMO_TARGET.relative_to(ROOT))]
    for path, blocks in blocks_by_path.items():
        rendered = expected_html(
            catalog,
            path,
            blocks,
            catalog_version,
        )
        if path.read_text(encoding="utf-8") != rendered:
            path.write_text(rendered, encoding="utf-8", newline="\n")
        updated.append(str(path.relative_to(ROOT)))
    for relative, keys in SEO_CARD_PRODUCTS.items():
        path = ROOT / relative
        current = path.read_text(encoding="utf-8")
        rendered = update_seo_cards(current, catalog, keys)
        if current != rendered:
            path.write_text(rendered, encoding="utf-8", newline="\n")
        updated.append(relative)
    updated.extend(update_public_catalog_versions(catalog_version))
    print("Generado: " + ", ".join(updated))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())

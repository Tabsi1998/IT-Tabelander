"""The cost estimator "Was kostet meine Website?" (#200).

A visitor picks the kind of website, the number of pages, features and
maintenance and sees a non-binding price range. The ranges live in the
settings collection (document ``website_estimator``) and are maintained in
the admin. The shipped values are placeholders: until the owner confirms real
prices, the estimator cannot be switched on and the website shows nothing.

The options are fixed (keys below); the admin changes labels and prices.
The website computes the range live with the same rule as ``estimate()``;
for an inquiry the server computes it again, so the ticket never carries a
range the browser made up.
"""
from __future__ import annotations

from typing import List

from pydantic import BaseModel, Field, field_validator, model_validator

from .db import get_db, now_utc

DOC_ID = "website_estimator"
MAX_PRICE = 1_000_000
MAX_PAGES = 50
LABEL_MAX = 80
HINT_MAX = 200

# Placeholder values (#200): clearly marked in the admin, never public. The
# real ranges come from the owner.
DEFAULTS = {
    "kinds": [
        {"key": "onepager", "label": "Onepager", "hint": "Eine Seite, alles Wichtige auf einen Blick.",
         "min": 500, "max": 900},
        {"key": "business", "label": "Firmenwebsite", "hint": "Mehrere Seiten für Leistungen, Über uns und Kontakt.",
         "min": 1200, "max": 2500},
        {"key": "shop", "label": "Online-Shop", "hint": "Produkte, Warenkorb und Bezahlung.",
         "min": 2500, "max": 5000},
    ],
    "included_pages": 1,
    "page": {"min": 80, "max": 150},
    "features": [
        {"key": "contact_form", "label": "Kontaktformular", "hint": "", "min": 50, "max": 120},
        {"key": "multilingual", "label": "Mehrsprachig", "hint": "Zum Beispiel Deutsch und Englisch.", "min": 300, "max": 700},
        {"key": "blog", "label": "Blog oder News", "hint": "", "min": 200, "max": 500},
        {"key": "booking", "label": "Terminbuchung", "hint": "", "min": 300, "max": 800},
        {"key": "newsletter", "label": "Newsletter-Anmeldung", "hint": "", "min": 150, "max": 300},
        {"key": "seo", "label": "Suchmaschinen-Grundpaket", "hint": "Titel, Beschreibungen, Sitemap.", "min": 200, "max": 500},
    ],
    "maintenance": [
        {"key": "none", "label": "Keine Wartung", "hint": "Du kümmerst dich selbst um Updates.", "min": 0, "max": 0},
        {"key": "basic", "label": "Updates und Sicherung", "hint": "", "min": 20, "max": 40},
        {"key": "full", "label": "Rundum betreut", "hint": "Updates, Sicherung und kleine Änderungen.", "min": 50, "max": 100},
    ],
}
LIST_FIELDS = ("kinds", "features", "maintenance")


class PriceRange(BaseModel):
    min: int = Field(ge=0, le=MAX_PRICE)
    max: int = Field(ge=0, le=MAX_PRICE)

    @model_validator(mode="after")
    def ordered(self):
        if self.min > self.max:
            raise ValueError("„von“ darf nicht größer sein als „bis“")
        return self


class PricedOption(PriceRange):
    key: str = Field(min_length=1, max_length=40)
    label: str = Field(min_length=1, max_length=LABEL_MAX)
    hint: str = Field(default="", max_length=HINT_MAX)

    @field_validator("label", "hint", mode="before")
    @classmethod
    def strip(cls, value):
        return value.strip() if isinstance(value, str) else value


class EstimatorConfig(BaseModel):
    """What the admin saves: every option of the defaults, nothing else."""
    enabled: bool = False
    # Yes only when the owner checked the prices; until then they are placeholders.
    confirmed: bool = False
    kinds: List[PricedOption]
    included_pages: int = Field(ge=1, le=MAX_PAGES)
    page: PriceRange
    features: List[PricedOption]
    maintenance: List[PricedOption]

    @model_validator(mode="after")
    def known_options(self):
        for field in LIST_FIELDS:
            wanted = [item["key"] for item in DEFAULTS[field]]
            got = [item.key for item in getattr(self, field)]
            if sorted(got) != sorted(wanted):
                raise ValueError(f"{field}: genau diese Optionen erwartet: {', '.join(wanted)}")
        if self.enabled and not self.confirmed:
            raise ValueError("Erst die Preise prüfen und bestätigen, dann einschalten: "
                             "Platzhalter erscheinen nie auf der Website.")
        return self


class WebsiteAnswers(BaseModel):
    """What the visitor picked; part of an inquiry of type "website"."""
    kind: str = Field(min_length=1, max_length=40)
    pages: int = Field(ge=1, le=MAX_PAGES)
    features: List[str] = Field(default_factory=list, max_length=len(DEFAULTS["features"]))
    maintenance: str = Field(min_length=1, max_length=40)

    @field_validator("features")
    @classmethod
    def unique(cls, values):
        cleaned = []
        for value in values:
            text = str(value).strip()
            if text and text not in cleaned:
                cleaned.append(text)
        return cleaned


def default_config() -> dict:
    return {"enabled": False, "confirmed": False, **{key: _copy(value) for key, value in DEFAULTS.items()}}


def _copy(value):
    if isinstance(value, list):
        return [dict(item) for item in value]
    if isinstance(value, dict):
        return dict(value)
    return value


def merge(stored: dict | None) -> dict:
    """The stored config over the defaults; options always in default order,
    an option added later starts with its placeholder."""
    config = default_config()
    stored = stored or {}
    config["enabled"] = bool(stored.get("enabled"))
    config["confirmed"] = bool(stored.get("confirmed"))
    if isinstance(stored.get("included_pages"), int):
        config["included_pages"] = stored["included_pages"]
    if isinstance(stored.get("page"), dict):
        config["page"] = {"min": stored["page"].get("min", 0), "max": stored["page"].get("max", 0)}
    for field in LIST_FIELDS:
        by_key = {item.get("key"): item for item in stored.get(field) or [] if isinstance(item, dict)}
        config[field] = [
            {**item, **{k: by_key[item["key"]][k] for k in ("label", "hint", "min", "max") if k in by_key[item["key"]]}}
            if item["key"] in by_key else item
            for item in config[field]
        ]
    if not config["confirmed"]:
        config["enabled"] = False
    return config


async def load() -> dict:
    doc = await get_db().settings.find_one({"_id": DOC_ID})
    config = merge(doc)
    if doc and doc.get("updated_at"):
        config["updated_at"] = doc["updated_at"]
    return config


async def save(payload: EstimatorConfig, admin_email: str = "") -> dict:
    data = payload.model_dump()
    await get_db().settings.update_one(
        {"_id": DOC_ID},
        {"$set": {**data, "updated_at": now_utc(), "updated_by": admin_email}},
        upsert=True,
    )
    return await load()


def public(config: dict) -> dict:
    """What the website gets: nothing unless switched on with confirmed prices."""
    if not (config.get("enabled") and config.get("confirmed")):
        return {"enabled": False}
    return {
        "enabled": True,
        "max_pages": MAX_PAGES,
        "included_pages": config["included_pages"],
        "page": config["page"],
        **{field: [{k: item[k] for k in ("key", "label", "hint", "min", "max")} for item in config[field]]
           for field in LIST_FIELDS},
    }


def estimate(config: dict, answers: WebsiteAnswers) -> dict:
    """The range for these answers: one-off (kind + extra pages + features)
    and monthly (maintenance). ValueError for an unknown option."""
    kinds = {item["key"]: item for item in config["kinds"]}
    features = {item["key"]: item for item in config["features"]}
    plans = {item["key"]: item for item in config["maintenance"]}
    kind = kinds.get(answers.kind)
    plan = plans.get(answers.maintenance)
    if not kind:
        raise ValueError("Diese Art von Website gibt es im Schätzer nicht.")
    if not plan:
        raise ValueError("Diese Wartung gibt es im Schätzer nicht.")
    unknown = [key for key in answers.features if key not in features]
    if unknown:
        raise ValueError("Mindestens eine Funktion gibt es im Schätzer nicht.")
    picked = [features[key] for key in answers.features]
    extra_pages = max(0, answers.pages - config["included_pages"])
    once_min = kind["min"] + extra_pages * config["page"]["min"] + sum(item["min"] for item in picked)
    once_max = kind["max"] + extra_pages * config["page"]["max"] + sum(item["max"] for item in picked)
    return {
        "kind": kind["label"],
        "pages": answers.pages,
        "features": [item["label"] for item in picked],
        "maintenance": plan["label"],
        "once": {"min": once_min, "max": once_max},
        "monthly": {"min": plan["min"], "max": plan["max"]},
    }


def euro(value: int) -> str:
    return f"{value:,}".replace(",", ".") + " €"


def range_text(price: dict, suffix: str = "") -> str:
    if price["min"] == price["max"]:
        return euro(price["min"]) + suffix
    return f"{euro(price['min'])} bis {euro(price['max'])}{suffix}"


def ticket_lines(result: dict) -> list[tuple[str, str]]:
    """The estimate as label/value lines for the ticket (#200)."""
    monthly = result["monthly"]
    return [
        ("Art der Website", result["kind"]),
        ("Seiten", str(result["pages"])),
        ("Funktionen", ", ".join(result["features"]) or "keine zusätzlichen"),
        ("Wartung", result["maintenance"]),
        ("Unverbindliche Schätzung einmalig", range_text(result["once"])),
        ("Unverbindliche Schätzung Wartung",
         range_text(monthly, " im Monat") if monthly["max"] else "keine"),
    ]

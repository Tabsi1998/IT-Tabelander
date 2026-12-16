"""The cost estimator "Was kostet meine Website?" (#200)."""
import asyncio

import pytest
from bson import ObjectId
from fastapi import HTTPException
from pydantic import ValidationError

from app import dolibarr, website_estimate
from app.models import InquiryInput
from app.routers import repairs
from app.routers import website_estimate as estimate_router
from app.website_estimate import EstimatorConfig, WebsiteAnswers

CONTACT = {"name": "Max Muster", "email": "max@example.com", "phone": "", "preferred_contact": "email"}


def confirmed(**changes):
    return {**website_estimate.default_config(), "enabled": True, "confirmed": True, **changes}


class Settings:
    def __init__(self, doc=None):
        self.doc = doc

    async def find_one(self, query):
        return self.doc if self.doc and query == {"_id": website_estimate.DOC_ID} else None

    async def update_one(self, query, update, upsert=False):
        self.doc = {**(self.doc or {"_id": query["_id"]}), **update["$set"]}


class InsertResult:
    def __init__(self, inserted_id):
        self.inserted_id = inserted_id


class RepairRequests:
    def __init__(self):
        self.docs = []

    async def find_one(self, query):
        return next((doc for doc in self.docs if all(doc.get(k) == v for k, v in query.items())), None)

    async def insert_one(self, data):
        doc = {**data, "_id": ObjectId()}
        self.docs.append(doc)
        return InsertResult(doc["_id"])

    async def update_one(self, query, update):
        doc = await self.find_one(query)
        if doc:
            doc.update(update["$set"])


class Database:
    def __init__(self, doc=None):
        self.settings = Settings(doc)
        self.repair_requests = RepairRequests()


def use_db(monkeypatch, doc=None):
    database = Database(doc)
    monkeypatch.setattr(website_estimate, "get_db", lambda: database)
    monkeypatch.setattr(repairs, "get_db", lambda: database)
    return database


def test_defaults_are_placeholders_and_never_public(monkeypatch):
    use_db(monkeypatch)
    config = asyncio.run(website_estimate.load())
    assert config["confirmed"] is False and config["enabled"] is False
    assert asyncio.run(estimate_router.public_estimator()) == {"enabled": False}


def test_stored_enabled_without_confirmation_stays_off(monkeypatch):
    # Even a document written by hand cannot put placeholders on the website.
    use_db(monkeypatch, {"_id": website_estimate.DOC_ID, "enabled": True, "confirmed": False})
    assert asyncio.run(estimate_router.public_estimator()) == {"enabled": False}


def test_switching_on_needs_confirmed_prices():
    with pytest.raises(ValidationError, match="Platzhalter"):
        EstimatorConfig(**{**website_estimate.default_config(), "enabled": True})
    assert EstimatorConfig(**confirmed()).enabled is True


def test_options_are_fixed_and_ranges_ordered():
    config = confirmed()
    with pytest.raises(ValidationError, match="genau diese Optionen"):
        EstimatorConfig(**{**config, "kinds": config["kinds"][:2]})
    extra = [*config["features"], {"key": "chat", "label": "Chat", "min": 1, "max": 2}]
    with pytest.raises(ValidationError, match="genau diese Optionen"):
        EstimatorConfig(**{**config, "features": extra})
    swapped = [{**config["kinds"][0], "min": 900, "max": 500}, *config["kinds"][1:]]
    with pytest.raises(ValidationError, match="größer"):
        EstimatorConfig(**{**config, "kinds": swapped})
    with pytest.raises(ValidationError):
        EstimatorConfig(**{**config, "page": {"min": -1, "max": 10}})


def test_save_and_public_view(monkeypatch):
    database = use_db(monkeypatch)
    config = confirmed()
    config["kinds"][0] = {**config["kinds"][0], "label": "  Eine Seite  ", "min": 700, "max": 1000}
    saved = asyncio.run(website_estimate.save(EstimatorConfig(**config), "owner@example.com"))
    assert saved["kinds"][0]["label"] == "Eine Seite"
    assert database.settings.doc["updated_by"] == "owner@example.com"
    public = asyncio.run(estimate_router.public_estimator())
    assert public["enabled"] is True
    assert public["kinds"][0] == {"key": "onepager", "label": "Eine Seite", "hint": "Eine Seite, alles Wichtige auf einen Blick.",
                                  "min": 700, "max": 1000}
    assert "confirmed" not in public and "updated_by" not in public


def test_merge_keeps_default_order_and_fills_missing_options():
    stored = {"confirmed": True, "enabled": True, "kinds": [{"key": "shop", "label": "Shop", "min": 1, "max": 2}],
              "features": [{"key": "unknown", "label": "Alt", "min": 1, "max": 1}]}
    config = website_estimate.merge(stored)
    assert [item["key"] for item in config["kinds"]] == ["onepager", "business", "shop"]
    assert config["kinds"][2]["label"] == "Shop"
    assert [item["key"] for item in config["features"]] == [item["key"] for item in website_estimate.DEFAULTS["features"]]


def test_estimate_adds_kind_extra_pages_and_features():
    config = confirmed()
    result = website_estimate.estimate(config, WebsiteAnswers(
        kind="business", pages=5, features=["blog", "seo", "blog"], maintenance="basic"))
    # 1200-2500 + 4 extra pages x 80-150 + blog 200-500 + seo 200-500
    assert result["once"] == {"min": 1200 + 320 + 400, "max": 2500 + 600 + 1000}
    assert result["monthly"] == {"min": 20, "max": 40}
    assert result["features"] == ["Blog oder News", "Suchmaschinen-Grundpaket"]
    single = website_estimate.estimate(config, WebsiteAnswers(kind="onepager", pages=1, maintenance="none"))
    assert single["once"] == {"min": 500, "max": 900}


def test_estimate_rejects_unknown_options():
    config = confirmed()
    for answers in (
        WebsiteAnswers(kind="castle", pages=1, maintenance="none"),
        WebsiteAnswers(kind="shop", pages=1, maintenance="forever"),
        WebsiteAnswers(kind="shop", pages=1, maintenance="none", features=["teleport"]),
    ):
        with pytest.raises(ValueError):
            website_estimate.estimate(config, answers)
    with pytest.raises(ValidationError):
        WebsiteAnswers(kind="shop", pages=51, maintenance="none")


def test_ticket_text_names_answers_and_range():
    result = website_estimate.estimate(confirmed(), WebsiteAnswers(
        kind="shop", pages=3, features=[], maintenance="none"))
    message = dolibarr.format_inquiry_message({
        "request_type": "website", "website_estimate": result, "description": "Ein kleiner Shop für Kerzen."})
    assert "Anfrageart: Website" in message
    assert "Art der Website: Online-Shop" in message
    assert "Funktionen: keine zusätzlichen" in message
    assert "Unverbindliche Schätzung einmalig: 2.660 € bis 5.300 €" in message
    assert "Unverbindliche Schätzung Wartung: keine" in message
    assert "unverbindlich" in message.split("Beschreibung:")[0].lower()
    assert website_estimate.range_text({"min": 30, "max": 30}, " im Monat") == "30 € im Monat"


def website_payload(**changes):
    data = {"contact": CONTACT, "consent": True, "request_id": "kosten-schaetzer-0001", "request_type": "website",
            "description": "Anfrage aus dem Kosten-Schätzer.",
            "website": {"kind": "business", "pages": 1, "features": ["seo"], "maintenance": "full"}}
    return InquiryInput(**{**data, **changes})


def test_inquiry_model_ties_answers_to_the_website_type():
    with pytest.raises(ValidationError, match="Website-Anfrage"):
        website_payload(website=None)
    with pytest.raises(ValidationError, match="Website-Anfrage"):
        website_payload(request_type="consulting")
    assert website_payload().website.kind == "business"


def test_inquiry_carries_the_server_side_estimate(monkeypatch):
    database = use_db(monkeypatch, {"_id": website_estimate.DOC_ID, **confirmed()})
    synced = []

    async def sync(inquiry):
        synced.append(inquiry)
        return {"synced": True, "stage": "complete", "ticket_id": "7"}

    monkeypatch.setattr(repairs.dolibarr, "create_ticket_for_inquiry", sync)
    answer = asyncio.run(repairs.create_inquiry(website_payload()))
    assert answer["ok"] is True
    stored = database.repair_requests.docs[0]
    assert stored["website_estimate"]["once"] == {"min": 1400, "max": 3000}
    assert stored["website_estimate"]["monthly"] == {"min": 50, "max": 100}
    assert stored["topic"] == "Firmenwebsite, 1 Seite"
    assert dolibarr.inquiry_subject(stored).startswith("Website: Firmenwebsite, 1 Seite (ANF-")
    assert synced and synced[0]["website_estimate"] == stored["website_estimate"]


def test_inquiry_refused_while_estimator_is_off(monkeypatch):
    database = use_db(monkeypatch)
    with pytest.raises(HTTPException) as refused:
        asyncio.run(repairs.create_inquiry(website_payload()))
    assert refused.value.status_code == 400
    assert database.repair_requests.docs == []


def test_inquiry_with_unknown_option_is_refused(monkeypatch):
    use_db(monkeypatch, {"_id": website_estimate.DOC_ID, **confirmed()})
    payload = website_payload(website={"kind": "castle", "pages": 1, "features": [], "maintenance": "none"})
    with pytest.raises(HTTPException) as refused:
        asyncio.run(repairs.create_inquiry(payload))
    assert refused.value.status_code == 400

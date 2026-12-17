"""Google reviews fetched by themselves (#86): nothing without the values in .env."""
import asyncio

import httpx
import pytest
from pymongo.errors import DuplicateKeyError

from app import google_reviews

VALUES = {
    "GOOGLE_BUSINESS_CLIENT_ID": "beispiel-client",
    "GOOGLE_BUSINESS_CLIENT_SECRET": "beispiel-geheim",
    "GOOGLE_BUSINESS_REFRESH_TOKEN": "beispiel-erneuerung",
    "GOOGLE_BUSINESS_LOCATION_ID": "accounts/111/locations/222",
}


def _item(review_id="r1", stars=5, comment="Sehr schnell geholfen, danke!", name="Anna B.", **extra):
    return {"reviewId": review_id, "starRating": stars, "comment": comment,
            "reviewer": {"displayName": name}, "createTime": "2026-12-01T09:30:00Z", **extra}


class Collection:
    def __init__(self, unique=False):
        self.docs = {}
        self.unique = unique
        self.fail = False

    async def insert_one(self, doc):
        if self.fail:
            raise RuntimeError("database down")
        key = doc.get("_id", len(self.docs))
        if self.unique and key in self.docs:
            raise DuplicateKeyError("duplicate")
        self.docs[key] = doc

    async def delete_one(self, query):
        self.docs.pop(query["_id"], None)


class Database:
    def __init__(self):
        self.reviews = Collection()
        self.google_reviews_seen = Collection(unique=True)


@pytest.fixture
def db(monkeypatch):
    database = Database()
    monkeypatch.setattr(google_reviews, "get_db", lambda: database)
    monkeypatch.setattr(google_reviews, "_last_run", None)
    return database


@pytest.fixture
def configured(monkeypatch):
    for name, value in VALUES.items():
        monkeypatch.setenv(name, value)


def _google(monkeypatch, pages, *, token_status=200, review_status=200):
    calls = []

    def handler(request):
        calls.append(request)
        if request.url.host == "oauth2.googleapis.com":
            return httpx.Response(token_status, json={"access_token": "kurzzeit-zugang"})
        page = request.url.params.get("pageToken") or "0"
        body = {"reviews": pages[int(page)]}
        if int(page) + 1 < len(pages):
            body["nextPageToken"] = str(int(page) + 1)
        return httpx.Response(review_status, json=body)

    monkeypatch.setattr(google_reviews, "_client",
                        lambda: httpx.AsyncClient(transport=httpx.MockTransport(handler)))
    return calls


def test_without_values_nothing_happens(monkeypatch, db):
    for name in VALUES:
        monkeypatch.delenv(name, raising=False)
    monkeypatch.setenv("GOOGLE_BUSINESS_CLIENT_ID", "beispiel-client")  # one value alone is not enough
    calls = _google(monkeypatch, [[_item()]])
    assert asyncio.run(google_reviews.run(force=True)) == {"enabled": False, "added": 0, "failed": False}
    assert calls == [] and db.reviews.docs == {}


def test_new_review_waits_hidden_for_release(monkeypatch, db, configured):
    calls = _google(monkeypatch, [[_item()]])
    assert asyncio.run(google_reviews.run()) == {"enabled": True, "added": 1, "failed": False}
    (review,) = db.reviews.docs.values()
    assert review["visible"] is False and review["pending"] is True
    assert review["source"] == "Google" and review["rating"] == 5
    assert review["author"] == "Anna B." and review["review_date"] == "2026-12-01"
    assert review["google_review_id"] == "r1"
    assert str(calls[1].url).startswith("https://businessprofilereviews.googleapis.com/v1alpha/locations/222/reviews")
    assert calls[1].headers["Authorization"] == "Bearer kurzzeit-zugang"


def test_review_is_taken_once_even_after_delete(monkeypatch, db, configured):
    _google(monkeypatch, [[_item()]])
    asyncio.run(google_reviews.run(force=True))
    db.reviews.docs.clear()  # the owner deleted it in the admin
    assert asyncio.run(google_reviews.run(force=True))["added"] == 0
    assert db.reviews.docs == {}


def test_every_page_is_read(monkeypatch, db, configured):
    _google(monkeypatch, [[_item("r1")], [_item("r2"), _item("r3")]])
    assert asyncio.run(google_reviews.run(force=True))["added"] == 3


def test_stars_only_and_odd_entries_are_left_out(monkeypatch, db, configured):
    _google(monkeypatch, [[_item("r1", comment=""), _item("r2", stars=0), _item("r5", stars=True), _item("r6", stars="7"),
                           _item("", comment="ohne Kennung"), _item("r4")]])
    assert asyncio.run(google_reviews.run(force=True))["added"] == 1


def test_translation_dropped_and_anonymous_named(db):
    review = google_reviews.to_review(_item(
        comment="(Translated by Google) Great\n\n(Original)\nSuper Arbeit", stars="FOUR",  # old API
        reviewer={"isAnonymous": True, "displayName": "Jemand"}, createTime="kaputt"))
    assert review["text"] == "Super Arbeit" and review["rating"] == 4
    assert review["author"] == "Google-Nutzer" and review["review_date"] == ""


def test_long_values_are_cut(db):
    review = google_reviews.to_review(_item(comment="x" * 5000, name="N" * 200))
    assert len(review["text"]) == google_reviews.TEXT_MAX and len(review["author"]) == google_reviews.AUTHOR_MAX


def test_waits_six_hours_between_fetches(monkeypatch, db, configured):
    calls = _google(monkeypatch, [[_item()]])
    asyncio.run(google_reviews.run())
    asyncio.run(google_reviews.run())
    assert len(calls) == 2  # one token, one page - the second run waited


@pytest.mark.parametrize("token_status,review_status", [(400, 200), (200, 403)])
def test_google_error_is_reported_not_raised(monkeypatch, db, configured, caplog, token_status, review_status):
    _google(monkeypatch, [[_item()]], token_status=token_status, review_status=review_status)
    assert asyncio.run(google_reviews.run(force=True)) == {"enabled": True, "added": 0, "failed": True}
    assert db.reviews.docs == {}
    assert "beispiel-geheim" not in caplog.text and "beispiel-erneuerung" not in caplog.text


def test_failed_insert_forgets_the_marker(monkeypatch, db, configured):
    _google(monkeypatch, [[_item()]])
    db.reviews.fail = True
    with pytest.raises(RuntimeError):
        asyncio.run(google_reviews.run(force=True))
    assert db.google_reviews_seen.docs == {}  # the next run tries again

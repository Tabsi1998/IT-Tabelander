"""Google reviews fetched by themselves (#86).

The free way: the Google Business Profile API for the owner's own profile. It
needs a one-time access request at Google and a sign-in with the owner's
Google account; the steps are in docs/google-bewertungen.md. Until the four
values below are in backend/.env, this module does nothing at all: no request,
no log line, nothing in the admin or on the website.

Every six hours the maintenance loop fetches the newest reviews. A review not
seen before lands hidden in the admin under Bewertungen with "Wartet auf deine
Freigabe", like a review from the link in the mail (#71); only the owner's
release puts it on the website. A review is taken once: what the owner edits
or deletes afterwards stays that way, a later fetch never brings it back.
Reviews with stars only and no text are left out - the website shows texts.
"""
import logging
import os
import time

import httpx
from pymongo.errors import DuplicateKeyError

from .db import get_db, now_utc

logger = logging.getLogger("it-tabelander.google-reviews")

ENV_NAMES = {
    "client_id": "GOOGLE_BUSINESS_CLIENT_ID",
    "client_secret": "GOOGLE_BUSINESS_CLIENT_SECRET",
    "refresh_token": "GOOGLE_BUSINESS_REFRESH_TOKEN",
    "location_id": "GOOGLE_BUSINESS_LOCATION_ID",
}
TOKEN_URL = "https://oauth2.googleapis.com/token"
# The Business Profile Reviews API (checked 2026-12-17); the old
# mybusiness.googleapis.com/v4 reviews method is on its way out.
REVIEWS_URL = "https://businessprofilereviews.googleapis.com/v1alpha/locations/{location}/reviews"
CHECK_EVERY_SECONDS = 6 * 60 * 60
PAGE_SIZE = 50
MAX_PAGES = 10
TIMEOUT_SECONDS = 20
# starRating is a number; the old API sent words, both are understood.
STARS = {"ONE": 1, "TWO": 2, "THREE": 3, "FOUR": 4, "FIVE": 5, **{value: value for value in range(1, 6)}}
AUTHOR_MAX = 60
TEXT_MAX = 2000

_last_run = None


def config():
    """The four values from backend/.env, or None while any one is missing."""
    values = {key: os.environ.get(name, "").strip() for key, name in ENV_NAMES.items()}
    if not all(values.values()):
        return None
    # Google shows the id as "locations/456" or "accounts/123/locations/456"; all forms work.
    values["location_id"] = values["location_id"].rsplit("locations/", 1)[-1]
    return values


def _client() -> httpx.AsyncClient:
    return httpx.AsyncClient(timeout=TIMEOUT_SECONDS)


def _original_text(comment: str) -> str:
    """Google puts its own translation in front: keep what the customer wrote."""
    marker = "(Original)"
    if marker in comment:
        comment = comment.split(marker, 1)[1]
    elif comment.startswith("(Translated by Google)"):
        comment = comment.removeprefix("(Translated by Google)")
    return comment.strip()


def to_review(item: dict):
    """One Google review as a hidden, pending review - or None to leave it out."""
    review_id = str(item.get("reviewId") or item.get("name") or "").strip()
    star = item.get("starRating")
    rating = None if isinstance(star, bool) else STARS.get(star)
    text = _original_text(str(item.get("comment") or ""))[:TEXT_MAX].strip()
    if not review_id or not rating or not text:
        return None
    reviewer = item.get("reviewer") or {}
    author = "" if reviewer.get("isAnonymous") else str(reviewer.get("displayName") or "").strip()
    created = str(item.get("createTime") or "")[:10]
    if len(created) != 10 or created[4] != "-" or created[7] != "-" or not created.replace("-", "").isdigit():
        created = ""
    return {
        "author": (author or "Google-Nutzer")[:AUTHOR_MAX].strip(), "rating": rating, "text": text,
        "source": "Google", "source_url": "", "review_date": created,
        "is_demo": False, "featured": False, "sort": 0, "visible": False, "pending": True,
        "google_review_id": review_id,
    }


async def _access_token(client: httpx.AsyncClient, cfg: dict) -> str:
    response = await client.post(TOKEN_URL, data={
        "client_id": cfg["client_id"], "client_secret": cfg["client_secret"],
        "refresh_token": cfg["refresh_token"], "grant_type": "refresh_token",
    })
    response.raise_for_status()
    value = response.json().get("access_token")
    if not value:
        raise ValueError("Google gab keinen Zugang zurück")
    return value


async def fetch(cfg: dict) -> list:
    """The newest reviews of the profile, at most MAX_PAGES pages."""
    url = REVIEWS_URL.format(location=cfg["location_id"])
    items = []
    async with _client() as client:
        headers = {"Authorization": f"Bearer {await _access_token(client, cfg)}"}
        page = ""
        for _page in range(MAX_PAGES):
            params = {"pageSize": PAGE_SIZE, "orderBy": "updateTime desc"}
            if page:
                params["pageToken"] = page
            response = await client.get(url, params=params, headers=headers)
            response.raise_for_status()
            body = response.json()
            items.extend(body.get("reviews") or [])
            page = body.get("nextPageToken") or ""
            if not page:
                break
    return items


async def store(items: list) -> int:
    """Take each review once; a marker remembers it even after a delete."""
    db = get_db()
    added = 0
    for item in items:
        review = to_review(item)
        if not review:
            continue
        now = now_utc()
        try:
            await db.google_reviews_seen.insert_one({"_id": review["google_review_id"], "seen_at": now})
        except DuplicateKeyError:
            continue
        review["created_at"] = now
        try:
            await db.reviews.insert_one(review)
        except Exception:
            await db.google_reviews_seen.delete_one({"_id": review["google_review_id"]})
            raise
        added += 1
    return added


async def run(*, force: bool = False) -> dict:
    """Called by the maintenance loop; without the four values it does nothing."""
    global _last_run
    cfg = config()
    if not cfg:
        return {"enabled": False, "added": 0, "failed": False}
    if not force and _last_run is not None and time.monotonic() - _last_run < CHECK_EVERY_SECONDS:
        return {"enabled": True, "added": 0, "failed": False}
    _last_run = time.monotonic()
    try:
        added = await store(await fetch(cfg))
    except (httpx.HTTPError, ValueError) as exc:
        # Never the response body: it can echo what was sent.
        status = getattr(getattr(exc, "response", None), "status_code", None)
        logger.warning("Google reviews could not be fetched (%s%s)", type(exc).__name__,
                       f", HTTP {status}" if status else "")
        return {"enabled": True, "added": 0, "failed": True}
    return {"enabled": True, "added": added, "failed": False}

"""The cost estimator "Was kostet meine Website?" (#200)."""
from fastapi import APIRouter, Depends

from .. import website_estimate
from ..db import serialize
from ..security import require_admin

router = APIRouter(prefix="/api", tags=["website-estimate"])


@router.get("/website-estimate")
async def public_estimator():
    """Options and ranges for the website; {"enabled": false} until the owner
    switched it on with confirmed prices."""
    return website_estimate.public(await website_estimate.load())


@router.get("/admin/website-estimate")
async def admin_estimator(_: dict = Depends(require_admin)):
    return serialize(await website_estimate.load())


@router.put("/admin/website-estimate")
async def update_estimator(payload: website_estimate.EstimatorConfig, admin: dict = Depends(require_admin)):
    return serialize(await website_estimate.save(payload, str(admin.get("email") or "")))

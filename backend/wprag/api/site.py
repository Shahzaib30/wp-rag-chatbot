"""Endpoints a site calls about itself with its API key."""

from typing import Annotated

from fastapi import APIRouter, Depends, Response
from pydantic import BaseModel, ConfigDict, model_validator
from sqlalchemy import delete, update

from wprag.api.admin import DontKnowText, Language
from wprag.api.body import SMALL_BODY, body_of
from wprag.auth import SiteContext, require_api_key
from wprag.db import system_session, tenant_session
from wprag.models import Conversation, Document, IngestJob, Site

router = APIRouter(prefix="/v1")

Caller = Annotated[SiteContext, Depends(require_api_key)]


class SiteSettings(BaseModel):
    model_config = ConfigDict(extra="forbid")

    dont_know_text: DontKnowText | None = None
    language: Language | None = None

    @model_validator(mode="after")
    def at_least_one(self):
        if self.dont_know_text is None and self.language is None:
            raise ValueError("send dont_know_text, language or both")
        return self


@router.get("/ping")
async def ping(caller: Caller):
    return {"site": caller.site.name}


@router.put("/site/settings")
async def put_settings(
    body: Annotated[SiteSettings, body_of(SiteSettings, require_api_key, SMALL_BODY)],
    caller: Caller,
):
    async with system_session() as s:
        saved = await s.execute(
            update(Site)
            .where(Site.id == caller.site.id)
            .values(**body.model_dump(exclude_none=True))
            .returning(Site.dont_know_text, Site.language)
        )
    return dict(saved.mappings().one())


@router.delete("/site-data", status_code=204, response_class=Response)
async def delete_site_data(caller: Caller):
    """Removes what the site has stored here, as when the plugin is uninstalled.

    The site, its keys and its usage counts stay. So do its used passes, until the worker purges
    them as expired: without them, a pass spent just before could be used again.
    """
    async with tenant_session(caller.site.id) as s:
        # Jobs go first. The worker writes nothing for a job that is gone, also one it is already
        # running, and this waits for one it is committing, whose document is then deleted below.
        # Chunks and messages cascade.
        for model in (IngestJob, Document, Conversation):
            await s.execute(delete(model).where(model.site_id == caller.site.id))

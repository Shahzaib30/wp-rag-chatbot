"""Endpoints a site calls about itself with its API key."""

from typing import Annotated

from fastapi import APIRouter, Depends
from pydantic import BaseModel, ConfigDict, model_validator
from sqlalchemy import update

from wprag.api.admin import DontKnowText, Language
from wprag.auth import SiteContext, require_api_key
from wprag.db import system_session
from wprag.models import Site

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
async def put_settings(body: SiteSettings, caller: Caller):
    async with system_session() as s:
        saved = await s.execute(
            update(Site)
            .where(Site.id == caller.site.id)
            .values(**body.model_dump(exclude_none=True))
            .returning(Site.dont_know_text, Site.language)
        )
    return dict(saved.mappings().one())

"""Synchronous embeddings for search queries and result ranking (spec 7, F21)."""

from __future__ import annotations

from fastapi import APIRouter, Request

from app.schemas.embed import EmbedRequest, EmbedResponse
from app.security import SIGNED
from app.services import Services

router = APIRouter(prefix="/v1", tags=["embed"], dependencies=SIGNED)


@router.post("/embed")
def embed(body: EmbedRequest, request: Request) -> EmbedResponse:
    services: Services = request.app.state.services
    return EmbedResponse(vectors=services.embedder.embed(body.texts))

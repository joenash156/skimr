"""Upload a file Python fetched to Cloudinary, with parameters PHP signed (contract 6.1).

When a link turns out to be a PDF, or a web page is kept as a text snapshot, only Python
has the bytes, so Python uploads them. PHP signs the upload in advance; Python sends a
multipart POST with every signed field plus ``file`` and never sees the Cloudinary
secret. Only ``https://api.cloudinary.com`` is accepted as the target.

A failed upload fails the job (``upload_failed``): it is not the source's fault, and
PHP resubmits.
"""

from __future__ import annotations

import httpx
from pydantic import BaseModel, ConfigDict, Field

UPLOAD_HOST = "api.cloudinary.com"
UPLOAD_TIMEOUT_SECONDS = 60.0


class UploadParams(BaseModel):
    model_config = ConfigDict(extra="forbid")

    url: str = Field(min_length=10, max_length=500)
    fields: dict[str, str] = Field(max_length=30)


class UploadError(Exception):
    def __init__(self, message: str) -> None:
        super().__init__(message)
        self.code = "upload_failed"
        self.message = message


def upload(
    client: httpx.Client,
    params: UploadParams,
    data: bytes,
    filename: str,
    content_type: str,
) -> str:
    """Upload ``data`` and return Cloudinary's ``public_id``."""
    target = httpx.URL(params.url)
    if target.scheme != "https" or target.host != UPLOAD_HOST:
        raise UploadError("The upload URL must be on https://api.cloudinary.com")
    try:
        response = client.post(
            target,
            data=params.fields,
            files={"file": (filename, data, content_type)},
            timeout=UPLOAD_TIMEOUT_SECONDS,
            follow_redirects=False,
        )
    except httpx.HTTPError as exc:
        raise UploadError("The upload to Cloudinary failed") from exc
    if response.status_code != 200:
        raise UploadError(f"Cloudinary answered HTTP {response.status_code}")
    try:
        public_id = response.json().get("public_id")
    except (ValueError, AttributeError) as exc:
        raise UploadError("Cloudinary's answer was not JSON") from exc
    if not isinstance(public_id, str) or not public_id:
        raise UploadError("Cloudinary's answer had no public_id")
    return public_id

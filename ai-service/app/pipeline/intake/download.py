"""Download a PHP-signed file URL (spec 6.2): streamed, size-capped, time-limited.

The URL comes from PHP in a signed request (a Cloudinary URL valid 15 minutes), so it is
not user input; open web links go through the SSRF guard instead (B4). Still, only
http(s) is accepted, at most 3 redirects are followed, and the URL never reaches logs or
error messages (it carries a signature).
"""

from __future__ import annotations

import time
from collections.abc import Callable
from urllib.parse import urlsplit

import httpx

MAX_PDF_BYTES = 10 * 1024 * 1024
DOWNLOAD_TIMEOUT_SECONDS = 30.0


class DownloadError(Exception):
    """``code`` is ``file_too_large`` (the source's fault) or ``download_failed`` (ours)."""

    def __init__(self, code: str, message: str) -> None:
        super().__init__(message)
        self.code = code
        self.message = message


def download(
    client: httpx.Client,
    url: str,
    *,
    max_bytes: int = MAX_PDF_BYTES,
    timeout: float = DOWNLOAD_TIMEOUT_SECONDS,
    monotonic: Callable[[], float] = time.monotonic,
) -> bytes:
    """The response body, or ``DownloadError``. Stops reading as soon as ``max_bytes`` is passed."""
    if urlsplit(url).scheme not in {"http", "https"}:
        raise DownloadError("download_failed", "The file URL must be http or https")
    deadline = monotonic() + timeout
    try:
        with client.stream("GET", url, timeout=timeout, follow_redirects=True) as response:
            if response.status_code != 200:
                raise DownloadError(
                    "download_failed", f"The file download returned HTTP {response.status_code}"
                )
            declared = response.headers.get("content-length", "")
            if declared.isdigit() and int(declared) > max_bytes:
                raise DownloadError("file_too_large", "The file is larger than 10 MB")
            body = bytearray()
            for part in response.iter_bytes():  # as received: limits checked every chunk
                body.extend(part)
                if len(body) > max_bytes:
                    raise DownloadError("file_too_large", "The file is larger than 10 MB")
                if monotonic() > deadline:
                    raise DownloadError("download_failed", "The file download timed out")
            return bytes(body)
    except httpx.TooManyRedirects as exc:
        raise DownloadError("download_failed", "The file URL redirected too many times") from exc
    except httpx.TimeoutException as exc:
        raise DownloadError("download_failed", "The file download timed out") from exc
    except httpx.HTTPError as exc:
        raise DownloadError("download_failed", "The file could not be downloaded") from exc

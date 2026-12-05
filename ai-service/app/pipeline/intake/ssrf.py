"""Fetch a user-supplied URL safely (spec 11.2 "SSRF", brief B4).

- only ``http``/``https``, on ports 80 and 443, without user:password in the URL
- the host name is resolved here and **every** address must be public: private,
  loopback, link-local (169.254.169.254, the cloud metadata service), multicast,
  reserved and IPv4-in-IPv6 forms of those are refused
- the connection goes to the address that was checked (the Host header and TLS name
  stay the original name), so DNS can't answer differently between check and connect
- redirects are followed by hand, at most 3, and each one is checked again
- 20 seconds in total; at most 2 MB of HTML or 10 MB of PDF
- an honest User-Agent naming Skimr (``app.services.USER_AGENT``, set on the client)

Errors carry a ``code`` that becomes the source's ``error_code``.
"""

from __future__ import annotations

import ipaddress
import socket
import time
from collections.abc import Callable
from dataclasses import dataclass
from urllib.parse import urljoin

import httpx

FETCH_TIMEOUT_SECONDS = 20.0
MAX_REDIRECTS = 3
MAX_HTML_BYTES = 2 * 1024 * 1024
MAX_PDF_BYTES = 10 * 1024 * 1024
ALLOWED_PORTS = {"http": 80, "https": 443}
REDIRECT_STATUSES = {301, 302, 303, 307, 308}
PDF_TYPES = {"application/pdf", "application/x-pdf", "application/octet-stream"}
ACCEPT = "text/html,application/xhtml+xml,application/pdf;q=0.9,*/*;q=0.5"
_NAT64 = ipaddress.ip_network("64:ff9b::/96")

Resolver = Callable[[str, int], list[str]]


class FetchError(Exception):
    """``code``: ``unsafe_url``, ``fetch_failed`` or ``file_too_large``."""

    def __init__(self, code: str, message: str) -> None:
        super().__init__(message)
        self.code = code
        self.message = message


@dataclass(frozen=True)
class Fetched:
    url: str  # after redirects
    status: int
    content_type: str  # lower case, without parameters
    body: bytes

    @property
    def is_pdf(self) -> bool:
        return self.body.startswith(b"%PDF-")


def system_resolver(host: str, port: int) -> list[str]:
    infos = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    return list(dict.fromkeys(str(info[4][0]) for info in infos))


def is_public(address: str) -> bool:
    """True only for a globally routable unicast address."""
    try:
        ip = ipaddress.ip_address(address.split("%", 1)[0])
    except ValueError:
        return False
    if isinstance(ip, ipaddress.IPv6Address):
        embedded = ip.ipv4_mapped or ip.sixtofour or (ip.teredo[1] if ip.teredo else None)
        if embedded is None and ip in _NAT64:
            embedded = ipaddress.IPv4Address(int(ip) & 0xFFFFFFFF)
        if embedded is not None and not is_public(str(embedded)):
            return False
    return ip.is_global and not ip.is_multicast


@dataclass(frozen=True)
class _Target:
    url: httpx.URL
    host: str  # ASCII (IDNA) host name, for the Host header and TLS
    address: str


def check_url(url: str, resolve: Resolver = system_resolver) -> _Target:
    """Parse, check and resolve ``url``. Raises ``FetchError('unsafe_url')``."""
    try:
        parsed = httpx.URL(url)
    except (httpx.InvalidURL, TypeError, ValueError) as exc:
        raise FetchError("unsafe_url", "The link is not a valid web address") from exc
    if parsed.scheme not in ALLOWED_PORTS:
        raise FetchError("unsafe_url", "Only http and https links can be added")
    if parsed.userinfo:
        raise FetchError("unsafe_url", "Links with a user name or password can't be added")
    host = parsed.raw_host.decode("ascii").strip("[]").lower()
    if not host:
        raise FetchError("unsafe_url", "The link has no host name")
    port = parsed.port or ALLOWED_PORTS[parsed.scheme]
    if port != ALLOWED_PORTS[parsed.scheme]:
        raise FetchError("unsafe_url", "Only the standard ports 80 and 443 are allowed")
    try:
        addresses = resolve(host, port)
    except (OSError, UnicodeError) as exc:
        raise FetchError("fetch_failed", "The site's address could not be found") from exc
    if not addresses:
        raise FetchError("fetch_failed", "The site's address could not be found")
    if not all(is_public(a) for a in addresses):
        raise FetchError("unsafe_url", "The link points to a private or local address")
    return _Target(parsed, host, addresses[0])


def _request(client: httpx.Client, target: _Target, timeout: float) -> httpx.Request:
    extensions = {}
    if target.url.scheme == "https":
        extensions["sni_hostname"] = target.host  # TLS checks the certificate for this name
    return client.build_request(
        "GET",
        target.url.copy_with(host=target.address),  # httpx adds [] around IPv6
        headers={"Host": target.host, "Accept": ACCEPT},
        timeout=timeout,
        extensions=extensions,
    )


def _media_type(response: httpx.Response) -> str:
    return str(response.headers.get("content-type", "")).split(";", 1)[0].strip().lower()


def _read(response: httpx.Response, deadline: float, monotonic: Callable[[], float]) -> bytes:
    # The declared length is checked against the PDF cap: whether the body is a PDF is
    # only known from its first bytes. HTML gets the smaller cap once that is known.
    declared = response.headers.get("content-length", "")
    if declared.isdigit() and int(declared) > MAX_PDF_BYTES:
        raise FetchError("file_too_large", "The page or file is too large to add")
    pdf_type = _media_type(response) in PDF_TYPES
    body = bytearray()
    for part in response.iter_bytes():
        body.extend(part)
        is_pdf = len(body) >= 5 and body.startswith(b"%PDF-")
        limit = MAX_PDF_BYTES if is_pdf or (pdf_type and len(body) < 5) else MAX_HTML_BYTES
        if len(body) > limit:
            raise FetchError("file_too_large", "The page or file is too large to add")
        if monotonic() > deadline:
            raise FetchError("fetch_failed", "The site took too long to answer")
    return bytes(body)


def fetch(
    client: httpx.Client,
    url: str,
    *,
    resolve: Resolver = system_resolver,
    timeout: float = FETCH_TIMEOUT_SECONDS,
    monotonic: Callable[[], float] = time.monotonic,
) -> Fetched:
    """GET ``url`` through the guard. Any HTTP status is returned; the caller decides."""
    deadline = monotonic() + timeout
    current = url
    for _ in range(MAX_REDIRECTS + 1):
        target = check_url(current, resolve)
        remaining = deadline - monotonic()
        if remaining <= 0:
            raise FetchError("fetch_failed", "The site took too long to answer")
        try:
            response = client.send(
                _request(client, target, remaining), stream=True, follow_redirects=False
            )
        except httpx.TimeoutException as exc:
            raise FetchError("fetch_failed", "The site took too long to answer") from exc
        except httpx.HTTPError as exc:
            raise FetchError("fetch_failed", "The site could not be reached") from exc
        try:
            location = response.headers.get("location")
            if response.status_code in REDIRECT_STATUSES and location:
                current = urljoin(str(target.url), location)
                continue
            try:
                body = _read(response, deadline, monotonic)
            except httpx.TimeoutException as exc:
                raise FetchError("fetch_failed", "The site took too long to answer") from exc
            except httpx.HTTPError as exc:
                raise FetchError("fetch_failed", "The site could not be reached") from exc
            return Fetched(str(target.url), response.status_code, _media_type(response), body)
        finally:
            response.close()
    raise FetchError("fetch_failed", "The link redirected too many times")

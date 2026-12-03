"""The SSRF guard (spec 11.2; spec 20 security checklist)."""

from __future__ import annotations

from collections.abc import Callable
from typing import Any

import httpx
import pytest

from app.pipeline.intake.ssrf import (
    MAX_HTML_BYTES,
    MAX_PDF_BYTES,
    FetchError,
    check_url,
    fetch,
    is_public,
)

PUBLIC_V4 = "93.184.216.34"
PUBLIC_V6 = "2606:2800:220:1:248:1893:25c8:1946"

DNS = {
    "example.org": [PUBLIC_V4],
    "www.example.org": [PUBLIC_V4],
    "v6.example.org": [PUBLIC_V6],
    "evil.example": ["10.0.0.5"],
    "mixed.example": [PUBLIC_V4, "127.0.0.1"],
    "redirector.example": [PUBLIC_V4],
}


def resolver(host: str, port: int) -> list[str]:
    if host in DNS:
        return DNS[host]
    try:
        import ipaddress

        return [str(ipaddress.ip_address(host))]
    except ValueError:
        raise OSError("no such host") from None


def client_for(handler: Callable[[httpx.Request], httpx.Response]) -> httpx.Client:
    return httpx.Client(
        transport=httpx.MockTransport(handler), headers={"User-Agent": "Skimr-AI/test"}
    )


def ok(body: bytes = b"<html>hi</html>", content_type: str = "text/html") -> Callable[..., Any]:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(200, content=body, headers={"content-type": content_type})

    return handler


# ---------------------------------------------------------------- addresses


@pytest.mark.parametrize(
    "address",
    [
        "127.0.0.1",
        "10.0.0.1",
        "172.16.5.4",
        "192.168.1.1",
        "169.254.169.254",  # cloud metadata
        "100.64.0.1",  # carrier-grade NAT
        "0.0.0.0",  # noqa: S104 (an address to refuse, not a bind)
        "224.0.0.1",
        "255.255.255.255",
        "::1",
        "fe80::1",
        "fd00:ec2::254",  # AWS metadata over IPv6
        "::ffff:127.0.0.1",
        "::ffff:169.254.169.254",
        "2002:7f00:1::",  # 6to4 wrapping 127.0.0.1
        "64:ff9b::a00:1",  # NAT64 wrapping 10.0.0.1
        "2001:0:4136:e378:8000:63bf:f5ff:fffe",  # Teredo wrapping 10.0.0.1
        "not an address",
    ],
)
def test_private_and_special_addresses_are_refused(address: str) -> None:
    assert not is_public(address)


@pytest.mark.parametrize("address", [PUBLIC_V4, "8.8.8.8", PUBLIC_V6, "64:ff9b::808:808"])
def test_public_addresses_are_allowed(address: str) -> None:
    assert is_public(address)


# ---------------------------------------------------------------- URLs (spec 20 checklist)


@pytest.mark.parametrize(
    "url",
    [
        "http://localhost",  # resolves to loopback
        "http://169.254.169.254/latest/meta-data",
        "http://10.0.0.1",
        "http://127.0.0.1:80/",
        "http://[::1]/",
        "http://2130706433/",  # 127.0.0.1 as one number
        "http://evil.example/",
        "http://mixed.example/",  # one private answer is enough to refuse
        "ftp://example.org/file",
        "file:///etc/passwd",
        "javascript:alert(1)",
        "http://example.org:8080/",
        "https://example.org:22/",
        "http://user:secret@example.org/",
        "http:///nohost",
        "not a url at all",
    ],
)
def test_unsafe_urls_are_refused(url: str) -> None:
    def localhost_aware(host: str, port: int) -> list[str]:
        if host == "localhost":
            return ["127.0.0.1", "::1"]
        if host == "2130706433":
            return ["127.0.0.1"]
        return resolver(host, port)

    with pytest.raises(FetchError) as info:
        check_url(url, localhost_aware)
    assert info.value.code == "unsafe_url"


def test_unknown_host_is_a_fetch_failure() -> None:
    with pytest.raises(FetchError) as info:
        check_url("https://no-such-host.invalid/", resolver)
    assert info.value.code == "fetch_failed"


def test_good_url_passes_and_keeps_the_name() -> None:
    target = check_url("https://WWW.Example.org/paper?id=1", resolver)
    assert target.host == "www.example.org"
    assert target.address == PUBLIC_V4


# ---------------------------------------------------------------- fetching


def test_fetch_connects_to_the_checked_address() -> None:
    seen: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        return httpx.Response(
            200, content=b"<p>hello</p>", headers={"content-type": "text/html; charset=utf-8"}
        )

    result = fetch(client_for(handler), "https://example.org/a?b=1", resolve=resolver)
    assert result.status == 200
    assert result.content_type == "text/html"
    assert result.body == b"<p>hello</p>"
    assert result.url == "https://example.org/a?b=1"
    request = seen[0]
    assert request.url.host == PUBLIC_V4  # pinned: no second DNS lookup
    assert request.headers["host"] == "example.org"
    assert request.extensions["sni_hostname"] == "example.org"
    assert request.headers["user-agent"] == "Skimr-AI/test"


def test_fetch_ipv6_target() -> None:
    seen: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        return httpx.Response(200, content=b"ok")

    fetch(client_for(handler), "http://v6.example.org/", resolve=resolver)
    assert seen[0].url.host == PUBLIC_V6
    assert "sni_hostname" not in seen[0].extensions  # plain http


def test_redirects_are_rechecked_and_refused_when_private() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(302, headers={"location": "http://127.0.0.1/admin"})

    with pytest.raises(FetchError) as info:
        fetch(client_for(handler), "http://redirector.example/", resolve=resolver)
    assert info.value.code == "unsafe_url"


def test_relative_redirects_are_followed() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        if request.url.path == "/old":
            return httpx.Response(301, headers={"location": "/new"})
        return httpx.Response(200, content=b"moved here")

    result = fetch(client_for(handler), "https://example.org/old", resolve=resolver)
    assert result.body == b"moved here"
    assert result.url == "https://example.org/new"


def test_at_most_three_redirects() -> None:
    hops: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        hops.append(request.url.path)
        return httpx.Response(302, headers={"location": f"/hop{len(hops)}"})

    with pytest.raises(FetchError) as info:
        fetch(client_for(handler), "https://example.org/start", resolve=resolver)
    assert info.value.code == "fetch_failed"
    assert len(hops) == 4  # the first request + 3 redirects


def test_error_statuses_are_returned_for_the_caller() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(403, content=b"Access denied")

    result = fetch(client_for(handler), "https://example.org/", resolve=resolver)
    assert (result.status, result.body) == (403, b"Access denied")


@pytest.mark.parametrize(
    ("content_type", "size", "too_large"),
    [
        ("text/html", MAX_HTML_BYTES, False),
        ("text/html", MAX_HTML_BYTES + 1, True),
        ("application/pdf", MAX_HTML_BYTES + 1, False),
        ("application/pdf", MAX_PDF_BYTES + 1, True),
    ],
)
def test_size_limits(content_type: str, size: int, too_large: bool) -> None:
    start = b"%PDF-" if "pdf" in content_type else b"<"
    body = start + b"x" * (size - len(start))
    handler = ok(body, content_type)
    if too_large:
        with pytest.raises(FetchError) as info:
            fetch(client_for(handler), "https://example.org/f", resolve=resolver)
        assert info.value.code == "file_too_large"
    else:
        assert (
            len(fetch(client_for(handler), "https://example.org/f", resolve=resolver).body) == size
        )


def test_pdf_with_vague_content_type_gets_the_pdf_limit() -> None:
    body = b"%PDF-1.7" + b"x" * MAX_HTML_BYTES
    result = fetch(
        client_for(ok(body, "binary/whatever")), "https://example.org/f", resolve=resolver
    )
    assert result.is_pdf


def test_declared_length_is_checked_before_reading() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            headers={"content-type": "text/html", "content-length": str(MAX_PDF_BYTES + 1)},
            content=b"",
        )

    with pytest.raises(FetchError) as info:
        fetch(client_for(handler), "https://example.org/", resolve=resolver)
    assert info.value.code == "file_too_large"


def test_slow_download_hits_the_overall_deadline() -> None:
    times = iter([0.0, 1.0, 25.0, 30.0, 35.0])

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(200, content=b"x" * 10)

    with pytest.raises(FetchError) as info:
        fetch(
            client_for(handler),
            "https://example.org/",
            resolve=resolver,
            monotonic=lambda: next(times),
        )
    assert info.value.code == "fetch_failed"


@pytest.mark.parametrize(
    "error",
    [httpx.ConnectError("refused"), httpx.ReadTimeout("slow"), httpx.RemoteProtocolError("bad")],
)
def test_network_errors_are_fetch_failures(error: Exception) -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise error

    with pytest.raises(FetchError) as info:
        fetch(client_for(handler), "https://example.org/", resolve=resolver)
    assert info.value.code == "fetch_failed"

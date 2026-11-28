from __future__ import annotations

from collections.abc import Callable, Iterator

import httpx
import pytest

from app.pipeline.intake.download import DownloadError, download

URL = "https://res.cloudinary.com/demo/raw/authenticated/s--sig--/v1/file.pdf"


def client(handler: Callable[[httpx.Request], httpx.Response]) -> httpx.Client:
    return httpx.Client(transport=httpx.MockTransport(handler), max_redirects=3)


def fail_code(http: httpx.Client, url: str = URL, **kwargs: object) -> str:
    with pytest.raises(DownloadError) as excinfo:
        download(http, url, **kwargs)  # type: ignore[arg-type]
    assert URL not in excinfo.value.message  # the signed URL never reaches messages
    return excinfo.value.code


def test_downloads_the_body() -> None:
    http = client(lambda r: httpx.Response(200, content=b"%PDF-1.7 data"))
    assert download(http, URL) == b"%PDF-1.7 data"


def test_follows_a_redirect() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        if request.url.path.endswith("file.pdf"):
            return httpx.Response(302, headers={"location": "https://cdn.example/real.pdf"})
        return httpx.Response(200, content=b"%PDF-")

    assert download(client(handler), URL) == b"%PDF-"


def test_redirect_loop_fails() -> None:
    http = client(lambda r: httpx.Response(302, headers={"location": URL}))
    assert fail_code(http) == "download_failed"


@pytest.mark.parametrize("status", [401, 403, 404, 410, 500, 503])
def test_http_errors_fail_the_download(status: int) -> None:
    assert fail_code(client(lambda r: httpx.Response(status))) == "download_failed"


def test_declared_size_over_the_limit_is_too_large() -> None:
    http = client(lambda r: httpx.Response(200, headers={"content-length": "2000"}, content=b""))
    assert fail_code(http, max_bytes=1000) == "file_too_large"


def test_streamed_size_over_the_limit_is_too_large_and_reading_stops() -> None:
    sent: list[int] = []

    def chunks() -> Iterator[bytes]:
        for _ in range(100):
            sent.append(1)
            yield b"x" * 600

    http = client(lambda r: httpx.Response(200, content=chunks()))
    assert fail_code(http, max_bytes=1000) == "file_too_large"
    assert len(sent) < 100  # stopped early, didn't read the whole stream


def test_overall_deadline() -> None:
    ticks = iter([0.0, 10.0, 40.0, 80.0])
    http = client(lambda r: httpx.Response(200, content=iter([b"a", b"b", b"c"])))
    assert fail_code(http, timeout=30.0, monotonic=lambda: next(ticks)) == "download_failed"


def test_network_timeout() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ReadTimeout("slow", request=request)

    assert fail_code(client(handler)) == "download_failed"


def test_connection_error() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectError("refused", request=request)

    assert fail_code(client(handler)) == "download_failed"


@pytest.mark.parametrize("url", ["file:///etc/passwd", "ftp://example.org/a.pdf", "/local/path"])
def test_only_http_urls(url: str) -> None:
    http = client(lambda r: pytest.fail("no request expected"))
    assert fail_code(http, url) == "download_failed"

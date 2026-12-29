# This program is licensed under the terms of the GNU General Public License v3.0.
"""Unit tests for ci/test_site.py, against a local fake of WordPress and Moto.

The fake answers as a working site does, unless a test changes one of its settings: no
network, cluster or container is used. Run with:

  python3 -m unittest discover -s ci/tests
"""

from __future__ import annotations

import base64
import contextlib
import datetime
import io
import json
import os
import struct
import sys
import threading
import unittest
import urllib.parse
import zlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import test_site  # noqa: E402

USER = "rl-ci-admin-test"
PASSWORD = "abcd efgh ijkl mnop qrst uvwx"


class FakeSite:
    """The state the fake serves: uploaded keys, and what the test breaks."""

    def __init__(self) -> None:
        self.keys: list[str] = []
        self.home_status = 200
        self.home_body = b'<html><body><div class="wp-site-blocks"></div></body></html>'
        self.store_upload = True
        self.media_status = 200
        self.base = ""


def make_handler(site: FakeSite) -> type[BaseHTTPRequestHandler]:
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args: object) -> None:  # quiet
            pass

        def reply(self, status: int, body: bytes, content_type: str = "application/json") -> None:
            self.send_response(status)
            self.send_header("Content-Type", content_type)
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def authorized(self) -> bool:
            expected = "Basic " + base64.b64encode(f"{USER}:{PASSWORD}".encode()).decode()
            return self.headers.get("Authorization") == expected

        def do_GET(self) -> None:  # noqa: N802 (http.server's name)
            url = urllib.parse.urlsplit(self.path)
            query = urllib.parse.parse_qs(url.query)
            if url.path == "/" and query.get("rest_route") == ["/"]:
                self.reply(200, json.dumps({"namespaces": ["oembed/1.0", "wp/v2"]}).encode())
            elif url.path == "/":
                self.reply(site.home_status, site.home_body, "text/html")
            elif url.path == "/rl-ci-media-test" and query.get("list-type") == ["2"]:
                keys = "".join(f"<Contents><Key>{key}</Key></Contents>" for key in site.keys)
                body = (
                    '<?xml version="1.0"?><ListBucketResult '
                    f'xmlns="http://s3.amazonaws.com/doc/2006-03-01/">{keys}</ListBucketResult>'
                )
                self.reply(200, body.encode(), "application/xml")
            elif url.path.startswith("/rl-ci-media-test/uploads/"):
                # The bucket is private, as Moto's and production's are: unsigned is refused
                signed = (self.headers.get("Authorization") or "").startswith("AWS4-HMAC-SHA256 ")
                self.reply(site.media_status if signed else 403, b"png", "image/png")
            else:
                self.reply(404, b"{}")

        def do_POST(self) -> None:  # noqa: N802
            query = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
            body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
            if query.get("rest_route") != ["/wp/v2/media"]:
                self.reply(404, b"{}")
                return
            if not self.authorized():
                self.reply(401, b'{"code":"rest_cannot_create"}')
                return
            if not body.startswith(b"\x89PNG"):
                self.reply(400, b'{"code":"rest_upload_unknown_error"}')
                return
            name = self.headers["Content-Disposition"].split('filename="')[1].rstrip('"')
            key = f"uploads/2026/12/{name}"
            if site.store_upload:
                site.keys += [key, key.replace(".png", "-150x150.png")]
            self.reply(201, json.dumps({"id": 7, "source_url": f"{site.base}/rl-ci-media-test/{key}"}).encode())

        def do_DELETE(self) -> None:  # noqa: N802
            query = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
            if query.get("rest_route") == ["/wp/v2/media/7"] and query.get("force") == ["true"] and self.authorized():
                site.keys = []
                self.reply(200, b'{"deleted":true}')
            else:
                self.reply(400, b"{}")

    return Handler


class TestSite(unittest.TestCase):
    def setUp(self) -> None:
        self.site = FakeSite()
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(self.site))
        self.site.base = f"http://127.0.0.1:{self.server.server_address[1]}"
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()
        self.stopped = False

    def stop_server(self) -> None:
        if not self.stopped:
            self.server.shutdown()
            self.server.server_close()
            self.stopped = True

    def tearDown(self) -> None:
        self.stop_server()

    def run_main(self, *extra: str, password: str | None = PASSWORD) -> tuple[int, str]:
        argv = ["--base-url", self.site.base, "--s3-endpoint", self.site.base, *extra]
        env = {"SITE_TEST_APP_PASSWORD": password} if password is not None else {}
        out = io.StringIO()
        with mock.patch.dict(os.environ, env, clear=True), contextlib.redirect_stdout(out):
            with contextlib.redirect_stderr(io.StringIO()):
                code = test_site.main(argv)
        return code, out.getvalue()

    def test_every_test_passes_against_a_working_site(self) -> None:
        code, out = self.run_main()
        self.assertEqual(code, 0, out)
        self.assertIn("All tests passed", out)
        self.assertNotIn("FAIL", out)
        self.assertRegex(out, r"pass: the upload is in the bucket rl-ci-media-test: uploads/2026/12/rl-ci-site-test-")
        self.assertEqual(self.site.keys, [], "the test attachment is deleted")

    def test_an_upload_missing_from_the_bucket_fails(self) -> None:
        self.site.store_upload = False
        code, out = self.run_main()
        self.assertEqual(code, 1)
        self.assertIn("FAIL: the upload is in the bucket rl-ci-media-test: no key found", out)
        self.assertIn("1 test(s) failed", out)

    def test_a_wrong_password_fails_the_upload(self) -> None:
        code, out = self.run_main(password="wrong")
        self.assertEqual(code, 1)
        self.assertIn("FAIL: an upload through the REST API creates an attachment (got: 401)", out)

    def test_a_media_url_that_does_not_answer_fails(self) -> None:
        self.site.media_status = 403
        code, out = self.run_main()
        self.assertEqual(code, 1)
        self.assertRegex(out, r"FAIL: its media URL .* answers 200 \(got: 403\)")

    def test_a_home_page_without_wordpress_markup_fails(self) -> None:
        self.site.home_body = b"<html>It works!</html>"
        code, out = self.run_main()
        self.assertEqual(code, 1)
        self.assertIn("FAIL: the home page has WordPress's markup", out)

    def test_an_unreachable_site_fails_without_stopping(self) -> None:
        self.stop_server()
        code, out = self.run_main()
        self.assertEqual(code, 1)
        self.assertIn("FAIL: the home page answers 200 (got: 0)", out)
        self.assertIn("FAIL: the REST API answers", out)

    def test_no_password_exits_64(self) -> None:
        code, _ = self.run_main(password=None)
        self.assertEqual(code, 64)

    def test_the_password_is_read_from_standard_input(self) -> None:
        with mock.patch("sys.stdin", io.StringIO(PASSWORD + "\n")):
            self.assertEqual(test_site.read_password("-"), PASSWORD)

    def test_an_unknown_option_exits_64(self) -> None:
        with contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit) as raised:
            test_site.parse_args(["--base-url", "http://x", "--bogus"])
        self.assertEqual(raised.exception.code, 64)


class TestPng(unittest.TestCase):
    def test_the_image_is_a_valid_png_of_the_size_asked(self) -> None:
        data = test_site.png_image(20, 10)
        self.assertTrue(data.startswith(b"\x89PNG\r\n\x1a\n"))
        width, height = struct.unpack(">II", data[16:24])
        self.assertEqual((width, height), (20, 10))
        idat_length = struct.unpack(">I", data[33:37])[0]
        rows = zlib.decompress(data[41 : 41 + idat_length])
        self.assertEqual(len(rows), 10 * (1 + 20 * 3))


class TestSigv4(unittest.TestCase):
    NOW = datetime.datetime(2026, 12, 29, 12, 0, 0, tzinfo=datetime.timezone.utc)
    URL = "http://localhost:5000/rl-ci-media-test/uploads/2026/12/a.png"

    def test_the_headers_name_the_key_scope_and_signed_headers(self) -> None:
        headers = test_site.sigv4_headers("GET", self.URL, now=self.NOW)
        self.assertEqual(headers["x-amz-date"], "20261229T120000Z")
        self.assertRegex(
            headers["Authorization"],
            r"^AWS4-HMAC-SHA256 Credential=testing/20261229/us-east-1/s3/aws4_request, "
            r"SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=[0-9a-f]{64}$",
        )

    def test_the_signature_depends_on_the_path(self) -> None:
        first = test_site.sigv4_headers("GET", self.URL, now=self.NOW)["Authorization"]
        again = test_site.sigv4_headers("GET", self.URL, now=self.NOW)["Authorization"]
        other = test_site.sigv4_headers("GET", self.URL.replace("a.png", "b.png"), now=self.NOW)
        self.assertEqual(first, again)
        self.assertNotEqual(first, other["Authorization"])


class TestRestUrl(unittest.TestCase):
    def test_routes_go_through_rest_route(self) -> None:
        self.assertEqual(
            test_site.rest_url("http://site/", "/wp/v2/media/7", force="true"),
            "http://site/?rest_route=%2Fwp%2Fv2%2Fmedia%2F7&force=true",
        )


if __name__ == "__main__":
    unittest.main()

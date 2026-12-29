#!/usr/bin/env python3
# This program is licensed under the terms of the GNU General Public License v3.0.
"""The site's integration tests (Phase 1 step 5.4).

Run against a WordPress installed from the image, with Moto standing in for S3:
  - the home page answers 200 with WordPress's markup;
  - the REST API answers, with the wp/v2 namespace;
  - an upload through the REST API, signed in with the test administrator's application
    password, lands in the bucket (listed through Moto's S3 API, which needs no key), and
    its media URL answers to a request signed with AWS Signature Version 4, since the
    bucket is private like production's (ACLs disabled, no read policy; production serves
    media through CloudFront's Origin Access Control); the attachment is then deleted.

In kind it runs as the pod site-test (ci/manifests/site-test.yaml, started by
scripts/test/kind-test.sh); against Compose it runs on the machine:

  docker compose exec -T wordpress wp user application-password create \\
    rl-ci-admin-test site-test --porcelain |
    python3 ci/test_site.py --base-url http://localhost:8080 --app-password-file -

The application password comes from --app-password-file (a file, or - for standard
input) or the variable SITE_TEST_APP_PASSWORD, never from an option, so it is never in a
process list. Only Python's standard library is used, so the script runs in any image
with Python.

Exit codes: 0 when every test passes, 1 when one fails, 64 for invalid options.
"""

from __future__ import annotations

import argparse
import base64
import datetime
import hashlib
import hmac
import json
import os
import secrets
import struct
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
import zlib
from dataclasses import dataclass, field

S3_NAMESPACE = "{http://s3.amazonaws.com/doc/2006-03-01/}"
# Moto checks no signature, so any key signs; these are the dummy values Moto's own
# documentation uses, never a real AWS key.
MOTO_KEY_ID = "testing"
MOTO_KEY_SECRET = "testing"
MOTO_REGION = "us-east-1"
EXIT_FAILED = 1
EXIT_USAGE = 64


@dataclass
class Response:
    """An HTTP response: its status, headers (lower-case names) and body."""

    status: int
    headers: dict[str, str]
    body: bytes

    def text(self) -> str:
        return self.body.decode("utf-8", errors="replace")


@dataclass
class Results:
    """The tests' results, printed as they are recorded."""

    failures: list[str] = field(default_factory=list)

    def check(self, passed: bool, what: str) -> bool:
        if passed:
            print(f"pass: {what}", flush=True)
        else:
            print(f"FAIL: {what}", flush=True)
            self.failures.append(what)
        return passed


def request(
    method: str,
    url: str,
    *,
    data: bytes | None = None,
    headers: dict[str, str] | None = None,
    auth: tuple[str, str] | None = None,
    timeout: float = 30.0,
) -> Response:
    """Sends a request and returns the response, an HTTP error's included.

    A connection that fails (refused, a name that does not resolve) is status 0, with the
    reason as its body, so a test reports it rather than stopping the run.
    """
    all_headers = dict(headers or {})
    if auth is not None:
        token = base64.b64encode(f"{auth[0]}:{auth[1]}".encode()).decode("ascii")
        all_headers["Authorization"] = f"Basic {token}"
    req = urllib.request.Request(url, data=data, headers=all_headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:  # noqa: S310 (test URLs)
            return Response(resp.status, {k.lower(): v for k, v in resp.headers.items()}, resp.read())
    except urllib.error.HTTPError as err:
        return Response(err.code, {k.lower(): v for k, v in err.headers.items()}, err.read())
    except (urllib.error.URLError, OSError) as err:
        reason = getattr(err, "reason", err)
        return Response(0, {}, f"connection failed: {reason}".encode())


def sigv4_headers(
    method: str,
    url: str,
    *,
    key_id: str = MOTO_KEY_ID,
    key_secret: str = MOTO_KEY_SECRET,
    region: str = MOTO_REGION,
    now: datetime.datetime | None = None,
) -> dict[str, str]:
    """The headers that sign a request with no body to S3 with Signature Version 4.

    The URL's path is used as given (WordPress's media URLs are already percent-encoded),
    which is S3's canonical URI; the query string is sorted. Only the standard library is
    used, so the script still runs in any image with Python.
    """
    parts = urllib.parse.urlsplit(url)
    stamp = (now or datetime.datetime.now(datetime.timezone.utc)).strftime("%Y%m%dT%H%M%SZ")
    day = stamp[:8]
    payload_hash = hashlib.sha256(b"").hexdigest()
    query = "&".join(
        f"{urllib.parse.quote(k, safe='-_.~')}={urllib.parse.quote(v, safe='-_.~')}"
        for k, v in sorted(urllib.parse.parse_qsl(parts.query, keep_blank_values=True))
    )
    canonical_headers = f"host:{parts.netloc}\nx-amz-content-sha256:{payload_hash}\nx-amz-date:{stamp}\n"
    signed_headers = "host;x-amz-content-sha256;x-amz-date"
    canonical_request = "\n".join(
        [method, parts.path or "/", query, canonical_headers, signed_headers, payload_hash]
    )
    scope = f"{day}/{region}/s3/aws4_request"
    string_to_sign = "\n".join(
        ["AWS4-HMAC-SHA256", stamp, scope, hashlib.sha256(canonical_request.encode()).hexdigest()]
    )
    key = f"AWS4{key_secret}".encode()
    for part in (day, region, "s3", "aws4_request"):
        key = hmac.new(key, part.encode(), hashlib.sha256).digest()
    signature = hmac.new(key, string_to_sign.encode(), hashlib.sha256).hexdigest()
    return {
        "x-amz-content-sha256": payload_hash,
        "x-amz-date": stamp,
        "Authorization": (
            f"AWS4-HMAC-SHA256 Credential={key_id}/{scope}, "
            f"SignedHeaders={signed_headers}, Signature={signature}"
        ),
    }


def rest_url(base_url: str, route: str, **params: str) -> str:
    """A REST API URL through ?rest_route=, which works with every permalink setting.

    The kind install sets /%postname%/ permalinks, the Compose install keeps WordPress's
    plain ones, where /wp-json/ does not exist.
    """
    query = urllib.parse.urlencode({"rest_route": route, **params})
    return f"{base_url.rstrip('/')}/?{query}"


def png_image(width: int = 1200, height: int = 900) -> bytes:
    """A valid, all-black PNG, large enough for WordPress to make its thumbnails."""

    def chunk(kind: bytes, payload: bytes) -> bytes:
        crc = zlib.crc32(kind + payload) & 0xFFFFFFFF
        return struct.pack(">I", len(payload)) + kind + payload + struct.pack(">I", crc)

    header = struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0)
    rows = b"".join(b"\x00" + b"\x00" * (width * 3) for _ in range(height))
    return b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", header) + chunk(b"IDAT", zlib.compress(rows, 9)) + chunk(b"IEND", b"")


def bucket_keys(s3_endpoint: str, bucket: str, prefix: str = "") -> list[str] | None:
    """The bucket's object keys (ListObjectsV2, unsigned, as Moto allows), or None."""
    query = urllib.parse.urlencode({"list-type": "2", "prefix": prefix})
    resp = request("GET", f"{s3_endpoint.rstrip('/')}/{urllib.parse.quote(bucket)}?{query}")
    if resp.status != 200:
        return None
    try:
        root = ET.fromstring(resp.body)  # noqa: S314 (Moto's reply, in a test)
    except ET.ParseError:
        return None
    return [node.text or "" for node in root.iter(f"{S3_NAMESPACE}Key")]


def test_home(results: Results, base_url: str) -> None:
    resp = request("GET", f"{base_url.rstrip('/')}/")
    results.check(resp.status == 200, f"the home page answers 200 (got: {resp.status})")
    body = resp.text()
    results.check(
        'class="wp-site-blocks"' in body or "/wp-content/" in body,
        "the home page has WordPress's markup",
    )


def test_rest(results: Results, base_url: str) -> None:
    resp = request("GET", rest_url(base_url, "/"))
    namespaces: list[str] = []
    if resp.status == 200:
        try:
            namespaces = list(json.loads(resp.body).get("namespaces", []))
        except (ValueError, AttributeError):
            namespaces = []
    results.check(
        resp.status == 200 and "wp/v2" in namespaces,
        f"the REST API answers with the wp/v2 namespace (got: {resp.status})",
    )


def test_upload(
    results: Results, base_url: str, s3_endpoint: str, bucket: str, user: str, password: str
) -> None:
    stem = f"rl-ci-site-test-{secrets.token_hex(4)}"
    resp = request(
        "POST",
        rest_url(base_url, "/wp/v2/media"),
        data=png_image(),
        headers={"Content-Type": "image/png", "Content-Disposition": f'attachment; filename="{stem}.png"'},
        auth=(user, password),
        timeout=120.0,
    )
    attachment: dict[str, object] = {}
    if resp.status == 201:
        try:
            attachment = dict(json.loads(resp.body))
        except (ValueError, TypeError):
            attachment = {}
    attachment_id = attachment.get("id")
    source_url = str(attachment.get("source_url") or "")
    if not results.check(
        resp.status == 201 and isinstance(attachment_id, int),
        f"an upload through the REST API creates an attachment (got: {resp.status})",
    ):
        print(resp.text()[:2000], file=sys.stderr)
        return

    keys = bucket_keys(s3_endpoint, bucket) or []
    found = [key for key in keys if stem in key]
    results.check(
        any(key.endswith(f"{stem}.png") for key in found),
        f"the upload is in the bucket {bucket}: {', '.join(found) or 'no key found'}",
    )
    media = (
        request("GET", source_url, headers=sigv4_headers("GET", source_url))
        if source_url
        else Response(0, {}, b"")
    )
    results.check(media.status == 200, f"its media URL {source_url}, signed, answers 200 (got: {media.status})")

    deleted = request(
        "DELETE", rest_url(base_url, f"/wp/v2/media/{attachment_id}", force="true"), auth=(user, password)
    )
    results.check(deleted.status == 200, f"the test attachment is deleted (got: {deleted.status})")


def read_password(path: str | None) -> str:
    """The application password, from a file, standard input (-) or the environment."""
    if path == "-":
        value = sys.stdin.readline()
    elif path:
        with open(path, encoding="utf-8") as handle:
            value = handle.readline()
    else:
        value = os.environ.get("SITE_TEST_APP_PASSWORD", "")
    return value.strip()


def parse_args(argv: list[str]) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="The site's integration tests (Phase 1 step 5.4).")
    parser.add_argument("--base-url", required=True, help="The site's address, its WP_HOME")
    parser.add_argument(
        "--s3-endpoint", default="http://localhost:5000", help="Moto's S3 endpoint (default: %(default)s)"
    )
    parser.add_argument("--bucket", default="rl-ci-media-test", help="The media bucket (default: %(default)s)")
    parser.add_argument("--user", default="rl-ci-admin-test", help="The test administrator (default: %(default)s)")
    parser.add_argument(
        "--app-password-file",
        help="A file holding the application password, or - for standard input "
        "(default: the variable SITE_TEST_APP_PASSWORD)",
    )
    try:
        return parser.parse_args(argv)
    except SystemExit as err:
        if err.code not in (0, None):
            raise SystemExit(EXIT_USAGE) from err
        raise


def main(argv: list[str] | None = None) -> int:
    args = parse_args(sys.argv[1:] if argv is None else argv)
    password = read_password(args.app_password_file)
    if not password:
        print(
            "error: no application password (--app-password-file, or SITE_TEST_APP_PASSWORD)",
            file=sys.stderr,
        )
        return EXIT_USAGE

    results = Results()
    test_home(results, args.base_url)
    test_rest(results, args.base_url)
    test_upload(results, args.base_url, args.s3_endpoint, args.bucket, args.user, password)

    if results.failures:
        print(f"{len(results.failures)} test(s) failed", flush=True)
        return EXIT_FAILED
    print("All tests passed", flush=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())

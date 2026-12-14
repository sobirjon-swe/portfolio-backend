"""Verify the identity of a GitHub Actions production release request."""

import base64
import json
from pathlib import Path
import re
import subprocess
import tempfile
import time
import urllib.request


ISSUER = "https://token.actions.githubusercontent.com"
REF = "refs/heads/main"


def decode(segment):
    if not re.fullmatch(r"[A-Za-z0-9_-]+", segment):
        raise ValueError("Invalid token encoding")
    return base64.urlsafe_b64decode(segment + "=" * (-len(segment) % 4))


def release_audience(component, commit, checksum):
    return f"sobirjonswe.com:release:{component}:{commit}:{checksum}"


def verify_signature(token_header, signed, signature):
    with urllib.request.urlopen(ISSUER + "/.well-known/jwks", timeout=8) as response:
        keys = json.loads(response.read(1024 * 1024))["keys"]
    key = next(
        (
            item for item in keys
            if item["kid"] == token_header["kid"]
            and item["kty"] == "RSA" and item["alg"] == "RS256" and item["use"] == "sig"
        ),
        None,
    )
    if not key or not key.get("x5c"):
        raise ValueError("GitHub signing key unavailable")
    certificate = base64.b64decode(key["x5c"][0], validate=True)
    public_key = subprocess.run(
        ["/usr/bin/openssl", "x509", "-inform", "DER", "-pubkey", "-noout"],
        input=certificate, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
        check=True, timeout=5,
    ).stdout
    with tempfile.TemporaryDirectory(prefix="portfolio-oidc-") as temp:
        directory = Path(temp)
        (directory / "key.pem").write_bytes(public_key)
        (directory / "signature").write_bytes(signature)
        verified = subprocess.run(
            ["/usr/bin/openssl", "dgst", "-sha256", "-verify", str(directory / "key.pem"),
             "-signature", str(directory / "signature")],
            input=signed, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            timeout=5,
        )
    if verified.returncode:
        raise ValueError("GitHub identity signature failed verification")


def verify_release_identity(token, component, commit, checksum):
    if component not in ("frontend", "backend"):
        raise ValueError("Unknown release component")
    if not re.fullmatch(r"[a-f0-9]{40}", commit) or not re.fullmatch(r"[a-f0-9]{64}", checksum):
        raise ValueError("Invalid release commit or checksum")
    if len(token) > 20000 or token.count(".") != 2:
        raise ValueError("Invalid GitHub identity token")
    header, payload, signature = token.split(".")
    metadata = json.loads(decode(header))
    if metadata.get("alg") != "RS256" or not isinstance(metadata.get("kid"), str):
        raise ValueError("Unsupported GitHub identity signature")
    verify_signature(metadata, f"{header}.{payload}".encode("ascii"), decode(signature))

    claims = json.loads(decode(payload))
    repository = f"sobirjon-swe/portfolio-{component}"
    expected = {
        "iss": ISSUER,
        "aud": release_audience(component, commit, checksum),
        "repository": repository,
        "ref": REF,
        "sha": commit,
        "event_name": "push",
        "workflow_ref": f"{repository}/.github/workflows/deploy.yml@{REF}",
    }
    if any(claims.get(name) != value for name, value in expected.items()):
        raise ValueError("Release identity does not match a production push")
    now = int(time.time())
    issued = claims.get("iat", 0)
    valid_from = claims.get("nbf", 0)
    expiry = claims.get("exp", 0)
    if not all(type(value) is int for value in (issued, valid_from, expiry)):
        raise ValueError("Invalid identity lifetime")
    if not (now - 600 <= issued <= now + 10 and valid_from <= now + 10 < expiry):
        raise ValueError("GitHub identity token has expired or is not yet valid")
    run = claims.get("run_number")
    if not isinstance(run, str) or not run.isascii() or not run.isdigit():
        raise ValueError("GitHub identity has no release sequence")
    return int(run)

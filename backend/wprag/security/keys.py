"""API keys, the keys derived from them, and encryption of secrets at rest."""

import hashlib
import hmac
import re
import secrets

from cryptography.fernet import Fernet

_API_KEY = re.compile(r"wprag_([0-9a-f]{12})_([0-9a-f]{64})")


def generate_api_key() -> tuple[str, str, str]:
    kid, secret = secrets.token_hex(6), secrets.token_hex(32)
    return f"wprag_{kid}_{secret}", kid, secret


def parse_api_key(key: str) -> tuple[str, str] | None:
    match = _API_KEY.fullmatch(key)
    return (match[1], match[2]) if match else None


def hash_secret(secret: str) -> str:
    return hashlib.sha256(secret.encode()).hexdigest()


def derive_pass_key(secret: str) -> bytes:
    return hmac.new(secret.encode("ascii"), b"chat-pass-v1", "sha256").digest()


def encrypt(data: bytes, master_key: str) -> bytes:
    return Fernet(master_key).encrypt(data)


def decrypt(token: bytes, master_key: str) -> bytes:
    return Fernet(master_key).decrypt(token)

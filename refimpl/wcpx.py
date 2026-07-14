"""
Reference implementation of the WCPX-1.0 file format in Python.

This exists to (a) validate the spec end-to-end without requiring a full
AzerothCore build, (b) provide an interoperability check for the C++
reference implementation, and (c) give future emulator maintainers a
readable reference when writing their own port.

Dependencies:
  - Python 3.8+
  - `cryptography` (Ed25519, AES-256-GCM, base64 helpers)
  - libargon2 shared library at load time (loaded via ctypes)

Not intended as a production tool. The C++ AC module is authoritative for
production use.
"""

from __future__ import annotations

import base64
import ctypes
import json
import os
import struct
import uuid
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

from cryptography.hazmat.primitives.asymmetric.ed25519 import (
    Ed25519PrivateKey,
    Ed25519PublicKey,
)
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.hazmat.primitives import serialization
from cryptography.exceptions import InvalidSignature

WCPX_MAGIC = b"WCPX"
WCPX_VERSION = 1
SIG_PREFIX = b"wcpx-v1\n"


# --- Argon2id via libargon2 (avoids the argon2-cffi pip dependency) --------
_ARGON2 = ctypes.CDLL("libargon2.so.1")
_ARGON2.argon2id_hash_raw.argtypes = [
    ctypes.c_uint32,           # t_cost
    ctypes.c_uint32,           # m_cost (KiB)
    ctypes.c_uint32,           # parallelism
    ctypes.c_void_p,           # pwd
    ctypes.c_size_t,           # pwdlen
    ctypes.c_void_p,           # salt
    ctypes.c_size_t,           # saltlen
    ctypes.c_void_p,           # hash out
    ctypes.c_size_t,           # hashlen
]
_ARGON2.argon2id_hash_raw.restype = ctypes.c_int


def argon2id(passphrase: bytes, salt: bytes, t_cost: int, m_cost_kb: int,
             parallelism: int, out_len: int = 32) -> bytes:
    out = (ctypes.c_uint8 * out_len)()
    rc = _ARGON2.argon2id_hash_raw(
        t_cost, m_cost_kb, parallelism,
        passphrase, len(passphrase),
        salt, len(salt),
        ctypes.cast(out, ctypes.c_void_p), out_len,
    )
    if rc != 0:
        raise RuntimeError(f"argon2id_hash_raw failed: {rc}")
    return bytes(out)


# --- Canonical JSON --------------------------------------------------------
# Spec §8: sorted keys at every level, UTF-8, no insignificant whitespace,
# shortest-decimal-form numbers, standard JSON string escapes.
def canonicalize(obj: Any) -> str:
    return json.dumps(obj, sort_keys=True, separators=(",", ":"),
                      ensure_ascii=False)


# --- File format ----------------------------------------------------------
@dataclass
class WcpxFile:
    header_json: str            # canonical, INCLUDING signature key
    ciphertext: bytes
    tag: bytes                  # 16 bytes

    def to_bytes(self) -> bytes:
        header_bytes = self.header_json.encode("utf-8")
        if len(header_bytes) > 65535:
            raise ValueError("header too large (>65535 bytes)")
        buf = bytearray()
        buf.extend(WCPX_MAGIC)
        buf.extend(struct.pack(">H", WCPX_VERSION))
        buf.extend(b"\x00")     # flags
        buf.extend(struct.pack(">H", len(header_bytes)))
        buf.extend(header_bytes)
        buf.extend(struct.pack(">I", len(self.ciphertext)))
        buf.extend(self.ciphertext)
        if len(self.tag) != 16:
            raise ValueError("tag must be 16 bytes")
        buf.extend(self.tag)
        return bytes(buf)

    @classmethod
    def from_bytes(cls, buf: bytes) -> "WcpxFile":
        if len(buf) < 9:
            raise ValueError("truncated")
        if buf[:4] != WCPX_MAGIC:
            raise ValueError("bad magic")
        ver, = struct.unpack(">H", buf[4:6])
        if ver != WCPX_VERSION:
            raise ValueError(f"unsupported version {ver}")
        # flags at buf[6]
        hlen, = struct.unpack(">H", buf[7:9])
        p = 9
        if p + hlen + 4 > len(buf):
            raise ValueError("truncated header/len")
        header_json = buf[p : p + hlen].decode("utf-8")
        p += hlen
        plen, = struct.unpack(">I", buf[p : p + 4])
        p += 4
        if p + plen + 16 > len(buf):
            raise ValueError("truncated ct+tag")
        ct = buf[p : p + plen]
        p += plen
        tag = buf[p : p + 16]
        return cls(header_json=header_json, ciphertext=ct, tag=tag)


# --- Signing input --------------------------------------------------------
def _sig_input(canon_header_no_sig: str, ct: bytes, tag: bytes) -> bytes:
    return (
        SIG_PREFIX
        + canon_header_no_sig.encode("utf-8")
        + b"\n"
        + ct
        + tag
    )


# --- Export ---------------------------------------------------------------
@dataclass
class ExportContext:
    server_name: str
    server_contact: str
    server_expansion: str
    private_key: Ed25519PrivateKey
    core: str = "AzerothCore"
    core_version: str = "master"
    argon2_time: int = 3
    argon2_mem_kb: int = 65_536
    argon2_par: int = 4


def build_export(ctx: ExportContext, payload: dict, passphrase: str) -> WcpxFile:
    canon_payload = canonicalize(payload)
    salt = os.urandom(16)
    iv = os.urandom(12)
    key = argon2id(passphrase.encode("utf-8"), salt,
                   ctx.argon2_time, ctx.argon2_mem_kb, ctx.argon2_par)
    aead = AESGCM(key)
    ct_and_tag = aead.encrypt(iv, canon_payload.encode("utf-8"), None)
    # AESGCM concatenates ciphertext||tag; split.
    ct = ct_and_tag[:-16]
    tag = ct_and_tag[-16:]

    pub_raw = ctx.private_key.public_key().public_bytes(
        encoding=serialization.Encoding.Raw,
        format=serialization.PublicFormat.Raw,
    )

    header = {
        "wcpx": "1.0",
        "file_id": str(uuid.uuid4()),
        "issued_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "source": {
            "name": ctx.server_name,
            "core": ctx.core,
            "core_version": ctx.core_version,
            "expansion": ctx.server_expansion,
            "pubkey": base64.b64encode(pub_raw).decode("ascii"),
            "contact": ctx.server_contact,
        },
        "encryption": {
            "algo": "AES-256-GCM",
            "kdf": "argon2id",
            "kdf_salt": base64.b64encode(salt).decode("ascii"),
            "kdf_time_cost": ctx.argon2_time,
            "kdf_memory_cost": ctx.argon2_mem_kb,
            "kdf_parallelism": ctx.argon2_par,
            "iv": base64.b64encode(iv).decode("ascii"),
        },
    }
    canon_header_no_sig = canonicalize(header)
    sig = ctx.private_key.sign(_sig_input(canon_header_no_sig, ct, tag))

    header["signature"] = {
        "algo": "Ed25519",
        "value": base64.b64encode(sig).decode("ascii"),
    }
    final_header = canonicalize(header)
    return WcpxFile(header_json=final_header, ciphertext=ct, tag=tag)


# --- Import ---------------------------------------------------------------
class WcpxError(Exception):
    pass


def strip_signature(canon_header: str) -> str:
    """Remove the `signature` key from a canonicalized header, preserving
    the rest byte-for-byte so signature verification reproduces the exact
    bytes the exporter signed."""
    obj = json.loads(canon_header)
    obj.pop("signature", None)
    return canonicalize(obj)


def verify_and_decrypt(f: WcpxFile, passphrase: str,
                       trust_predicate) -> dict:
    """Full import verification per SPEC §7.
    `trust_predicate(pubkey_b64, source_meta) -> bool` decides trust.
    Returns the decrypted payload dict on success; raises WcpxError otherwise.
    """
    try:
        header = json.loads(f.header_json)
    except json.JSONDecodeError as e:
        raise WcpxError(f"header JSON invalid: {e}")

    if header.get("wcpx") != "1.0":
        raise WcpxError(f"unsupported version {header.get('wcpx')!r}")

    sig_field = header.get("signature")
    if not sig_field or sig_field.get("algo") != "Ed25519":
        raise WcpxError("missing/unsupported signature")

    src = header.get("source", {})
    pubkey_b64 = src.get("pubkey", "")
    try:
        pubkey_raw = base64.b64decode(pubkey_b64)
    except Exception:
        raise WcpxError("bad pubkey encoding")
    if len(pubkey_raw) != 32:
        raise WcpxError(f"bad pubkey length {len(pubkey_raw)}")

    pubkey = Ed25519PublicKey.from_public_bytes(pubkey_raw)
    try:
        sig = base64.b64decode(sig_field["value"])
    except Exception:
        raise WcpxError("bad signature encoding")

    canon_header = canonicalize(header)  # equivalent to raw since header_json is canonical
    canon_no_sig = strip_signature(canon_header)
    try:
        pubkey.verify(sig, _sig_input(canon_no_sig, f.ciphertext, f.tag))
    except InvalidSignature:
        raise WcpxError("signature invalid")

    if not trust_predicate(pubkey_b64, src):
        raise WcpxError("source server not trusted")

    enc = header.get("encryption", {})
    try:
        salt = base64.b64decode(enc["kdf_salt"])
        iv = base64.b64decode(enc["iv"])
    except (KeyError, Exception):
        raise WcpxError("bad encryption params")
    if len(iv) != 12:
        raise WcpxError("bad iv length")

    key = argon2id(passphrase.encode("utf-8"), salt,
                   int(enc.get("kdf_time_cost", 3)),
                   int(enc.get("kdf_memory_cost", 65_536)),
                   int(enc.get("kdf_parallelism", 4)))
    aead = AESGCM(key)
    try:
        pt = aead.decrypt(iv, f.ciphertext + f.tag, None)
    except Exception:
        raise WcpxError("wrong passphrase or tampered payload")

    try:
        payload = json.loads(pt.decode("utf-8"))
    except Exception:
        raise WcpxError("payload not valid JSON")
    return payload


# --- Convenience ----------------------------------------------------------
def generate_key() -> Ed25519PrivateKey:
    return Ed25519PrivateKey.generate()


def save_key_pem(key: Ed25519PrivateKey, path: str | Path) -> None:
    Path(path).write_bytes(
        key.private_bytes(
            encoding=serialization.Encoding.PEM,
            format=serialization.PrivateFormat.PKCS8,
            encryption_algorithm=serialization.NoEncryption(),
        )
    )


def load_key_pem(path: str | Path) -> Ed25519PrivateKey:
    data = Path(path).read_bytes()
    key = serialization.load_pem_private_key(data, password=None)
    if not isinstance(key, Ed25519PrivateKey):
        raise ValueError("not an Ed25519 private key")
    return key


def sample_payload() -> dict:
    """Illustrative sample used in tests and interop checks."""
    return {
        "wcpx_payload": "1.0",
        "active_spec": 0,
        "character": {
            "name": "Grumshag",
            "race": 2,
            "class": 1,
            "gender": 0,
            "level": 80,
            "xp": 3421,
            "played_total_seconds": 512345,
            "played_level_seconds": 8210,
            "faction": "horde",
            "cosmetic": {
                "skin": 5, "face": 3,
                "hair_style": 1, "hair_color": 4,
                "facial_hair": 2,
            },
            "bind": {
                "map": 1, "zone": 1637,
                "x": 1633.75, "y": -4439.11, "z": 15.43, "o": 3.14,
            },
        },
        "talents": [
            {"spell_id": 12294, "current_rank": 1, "spec": 0},
            {"spell_id": 20243, "current_rank": 1, "spec": 0},
        ],
        "spells": [133, 168, 5504, 458, 6725, 32235, 25953, 35010],
        "achievements": [
            {"id": 6, "date": "2024-11-08T21:14:00Z"},
            {"id": 7, "date": "2024-11-08T21:14:00Z"},
            {"id": 545, "date": "2025-03-02T10:00:00Z"},
        ],
        "reputation": [
            {"faction_id": 76, "standing": 6000, "flags": 1},
            {"faction_id": 68, "standing": 42000, "flags": 1},
        ],
        "skills": [
            {"skill_id": 129, "value": 450, "max": 450},   # First Aid
            {"skill_id": 356, "value": 450, "max": 450},   # Fishing
            {"skill_id": 43,  "value": 400, "max": 400},   # Swords
        ],
        "titles": [1, 42, 158],
    }

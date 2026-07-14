"""
Roundtrip tests for the Python reference implementation.

Run: python3 -m unittest test_roundtrip -v
"""

import base64
import json
import tempfile
import unittest
from pathlib import Path

from wcpx import (
    ExportContext,
    WcpxError,
    WcpxFile,
    build_export,
    canonicalize,
    generate_key,
    load_key_pem,
    sample_payload,
    save_key_pem,
    verify_and_decrypt,
)


def trust_all(_pubkey_b64, _src):
    return True


def trust_none(_pubkey_b64, _src):
    return False


class RoundtripTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.tmp_path = Path(self.tmp.name)
        self.priv = generate_key()
        self.ctx = ExportContext(
            server_name="Wakingdream",
            server_contact="https://wakingdream.cc",
            server_expansion="wotlk",
            private_key=self.priv,
        )
        self.payload = sample_payload()

    def tearDown(self):
        self.tmp.cleanup()

    def test_happy_path(self):
        f = build_export(self.ctx, self.payload, "correct horse battery staple")
        out = verify_and_decrypt(f, "correct horse battery staple", trust_all)
        self.assertEqual(out["character"]["name"], "Grumshag")
        self.assertEqual(out["character"]["level"], 80)
        self.assertEqual(len(out["spells"]), 8)
        self.assertEqual(len(out["achievements"]), 3)

    def test_wrong_passphrase(self):
        f = build_export(self.ctx, self.payload, "right")
        with self.assertRaises(WcpxError) as cm:
            verify_and_decrypt(f, "wrong", trust_all)
        self.assertIn("passphrase", str(cm.exception).lower())

    def test_untrusted_source(self):
        f = build_export(self.ctx, self.payload, "pw")
        with self.assertRaises(WcpxError) as cm:
            verify_and_decrypt(f, "pw", trust_none)
        self.assertIn("trusted", str(cm.exception).lower())

    def test_tampered_ciphertext(self):
        f = build_export(self.ctx, self.payload, "pw")
        tampered = bytearray(f.ciphertext)
        tampered[0] ^= 0x01
        f2 = WcpxFile(header_json=f.header_json,
                      ciphertext=bytes(tampered), tag=f.tag)
        with self.assertRaises(WcpxError):
            verify_and_decrypt(f2, "pw", trust_all)

    def test_tampered_header_field(self):
        f = build_export(self.ctx, self.payload, "pw")
        h = json.loads(f.header_json)
        h["source"]["name"] = "AttackerServer"
        f2 = WcpxFile(header_json=canonicalize(h),
                      ciphertext=f.ciphertext, tag=f.tag)
        with self.assertRaises(WcpxError) as cm:
            verify_and_decrypt(f2, "pw", trust_all)
        self.assertIn("signature", str(cm.exception).lower())

    def test_wire_format_binary_roundtrip(self):
        f = build_export(self.ctx, self.payload, "pw")
        blob = f.to_bytes()
        f2 = WcpxFile.from_bytes(blob)
        self.assertEqual(f.header_json, f2.header_json)
        self.assertEqual(f.ciphertext, f2.ciphertext)
        self.assertEqual(f.tag, f2.tag)

    def test_disk_roundtrip(self):
        f = build_export(self.ctx, self.payload, "pw")
        path = self.tmp_path / "sample.wcpx"
        path.write_bytes(f.to_bytes())
        f2 = WcpxFile.from_bytes(path.read_bytes())
        out = verify_and_decrypt(f2, "pw", trust_all)
        self.assertEqual(out["character"]["name"], "Grumshag")

    def test_pubkey_length(self):
        f = build_export(self.ctx, self.payload, "pw")
        # Pubkey embedded in header should be 32 raw bytes (base64 44 chars).
        header = json.loads(f.header_json)
        raw = base64.b64decode(header["source"]["pubkey"])
        self.assertEqual(len(raw), 32)

    def test_pem_key_save_load(self):
        pem_path = self.tmp_path / "srv.key"
        save_key_pem(self.priv, pem_path)
        loaded = load_key_pem(pem_path)
        ctx2 = ExportContext(
            server_name=self.ctx.server_name,
            server_contact=self.ctx.server_contact,
            server_expansion=self.ctx.server_expansion,
            private_key=loaded,
        )
        f = build_export(ctx2, self.payload, "pw")
        out = verify_and_decrypt(f, "pw", trust_all)
        self.assertEqual(out["character"]["name"], "Grumshag")

    def test_canonicalization_stable(self):
        # Canonical form must be byte-stable across runs for the same input.
        payload = self.payload
        a = canonicalize(payload)
        b = canonicalize(payload)
        self.assertEqual(a, b)
        # And unaffected by input key order.
        payload2 = {k: payload[k] for k in reversed(list(payload.keys()))}
        c = canonicalize(payload2)
        self.assertEqual(a, c)


if __name__ == "__main__":
    unittest.main(verbosity=2)

import base64
import json
import subprocess
import tempfile
import unittest
from pathlib import Path

from issuer import issue


class IssuerTest(unittest.TestCase):
    def test_signed_output_verifies_with_php_openssl(self):
        with tempfile.TemporaryDirectory() as directory:
            private = Path(directory) / "key.pem"
            public = Path(directory) / "public.pem"
            subprocess.run(
                ["openssl", "genpkey", "-quiet", "-algorithm", "RSA", "-pkeyopt", "rsa_keygen_bits:2048", "-out", str(private)],
                check=True,
            )
            subprocess.run(
                ["openssl", "pkey", "-in", str(private), "-pubout", "-out", str(public)],
                check=True,
            )
            token, claims = issue("test-installation", "42", "2040-12-31", private)
            payload, signature = token.split(".")
            decoded = json.loads(base64.urlsafe_b64decode(payload + "=" * (-len(payload) % 4)))
            self.assertEqual(decoded, claims)
            self.assertEqual(decoded["role_id"], 42)
            php = (
                "$parts=explode('.',stream_get_contents(STDIN));"
                "$sig=base64_decode(strtr($parts[1],'-_','+/'));"
                "exit(openssl_verify($parts[0],$sig,file_get_contents($argv[1]),OPENSSL_ALGO_SHA256)===1?0:1);"
            )
            subprocess.run(["php", "-r", php, str(public)], input=token.encode(), check=True)

    def test_invalid_inputs_are_rejected(self):
        for installation, role, expiry in [("", "1", ""), ("site", "0", ""), ("site", "1", "2000-01-01")]:
            with self.assertRaises(ValueError):
                issue(installation, role, expiry, "unused")


if __name__ == "__main__":
    unittest.main()

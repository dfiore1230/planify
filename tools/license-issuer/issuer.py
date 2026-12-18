#!/usr/bin/env python3
"""Offline graphical issuer for Planify organization licenses."""

import base64
import datetime
import json
import subprocess
import tkinter as tk
import uuid
from pathlib import Path
from tkinter import filedialog, messagebox, ttk


def encode(value):
    return base64.urlsafe_b64encode(value).rstrip(b"=").decode("ascii")


def issue(installation, role_id, expiry, private_key):
    installation = installation.strip()
    if not installation or len(installation) > 255:
        raise ValueError("Enter the installation ID shown in Planify (at most 255 characters).")
    if not role_id.isascii() or not role_id.isdecimal() or not 1 <= int(role_id) <= 9223372036854775807:
        raise ValueError("Organization ID must be a positive integer.")
    now = datetime.datetime.now(datetime.timezone.utc)
    expires_at = None
    if expiry.strip():
        day = datetime.date.fromisoformat(expiry.strip())
        end = datetime.datetime.combine(day + datetime.timedelta(days=1), datetime.time.min, datetime.timezone.utc)
        if end <= now:
            raise ValueError("The expiration date must not be in the past.")
        expires_at = int(end.timestamp())
    payload = {
        "version": 1,
        "installation": installation,
        "license_id": str(uuid.uuid4()),
        "role_id": int(role_id),
        "plan": "management",
        "issued_at": int(now.timestamp()),
        "expires_at": expires_at,
    }
    encoded = encode(json.dumps(payload, separators=(",", ":"), ensure_ascii=True).encode("utf-8"))
    result = subprocess.run(
        ["openssl", "dgst", "-sha256", "-sign", str(private_key), "-passin", "pass:"],
        input=encoded.encode("ascii"), stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True,
    )
    return encoded + "." + encode(result.stdout), payload


def main():
    root = tk.Tk()
    root.title("Planify Offline License Issuer")
    frame = ttk.Frame(root, padding=18)
    frame.grid(sticky="nsew")
    values = {key: tk.StringVar() for key in ("installation", "role", "expiry", "key")}
    for row, (key, label) in enumerate((
        ("installation", "Installation ID"),
        ("role", "Organization ID"),
        ("expiry", "Last valid UTC date (YYYY-MM-DD; blank = perpetual)"),
        ("key", "Private signing key (PEM)"),
    )):
        ttk.Label(frame, text=label).grid(row=row, column=0, sticky="w", pady=5)
        ttk.Entry(frame, textvariable=values[key], width=50).grid(row=row, column=1, sticky="ew", padx=8)
    ttk.Button(frame, text="Browse", command=lambda: values["key"].set(filedialog.askopenfilename())).grid(row=3, column=2)
    ttk.Label(frame, text="Licenses cannot be revoked. Confirm the organization, installation and term.").grid(
        row=4, column=0, columnspan=3, sticky="w", pady=12
    )

    def create():
        try:
            token, payload = issue(values["installation"].get(), values["role"].get(), values["expiry"].get(), values["key"].get())
            if not messagebox.askyesno(
                "Confirm irrevocable license",
                f"Installation: {payload['installation']}\nOrganization ID: {payload['role_id']}\n"
                f"Last valid UTC date: {values['expiry'].get().strip() or 'Never'}\n\nCreate this license?",
            ):
                return
            destination = filedialog.asksaveasfilename(
                defaultextension=".license", initialfile=payload["license_id"] + ".license",
                filetypes=[("Planify license", "*.license"), ("All files", "*")],
            )
            if not destination:
                return
            with Path(destination).open("x", encoding="ascii") as output:
                output.write(token + "\n")
            messagebox.showinfo("License created", f"Saved {payload['license_id']}.\nImport the file in Planify.")
        except (ValueError, OverflowError, OSError, subprocess.CalledProcessError) as error:
            details = error.stderr.decode("utf-8", errors="replace").strip() if isinstance(error, subprocess.CalledProcessError) else str(error)
            messagebox.showerror("License not created", details or "OpenSSL signing failed.")

    ttk.Button(frame, text="Create license", command=create).grid(row=5, column=1, sticky="e")
    root.mainloop()


if __name__ == "__main__":
    main()

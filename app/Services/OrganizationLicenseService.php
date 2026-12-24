<?php

namespace App\Services;

use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;

class OrganizationLicenseService
{
    public function import(string $license): object
    {
        $publicKey = config('licensing.public_key');
        $installation = config('licensing.installation_id');
        if (! is_string($publicKey) || trim($publicKey) === '' || ! is_string($installation) || trim($installation) === '') {
            throw new RuntimeException('License verification key and installation ID must be configured.');
        }

        $parts = explode('.', trim($license));
        if (count($parts) !== 2 || strlen($license) > 16384) {
            $this->invalid();
        }
        [$payloadPart, $signaturePart] = $parts;
        $payload = $this->decode($payloadPart);
        $signature = $this->decode($signaturePart);
        $key = openssl_pkey_get_public(str_replace('\\n', "\n", $publicKey));
        if ($key === false) {
            throw new RuntimeException('The configured license verification key is invalid.');
        }
        if (openssl_verify($payloadPart, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            $this->invalid();
        }
        try {
            $data = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->invalid();
        }
        if (! is_array($data)
            || ($data['version'] ?? null) !== 1
            || ($data['installation'] ?? null) !== $installation
            || ! is_string($data['license_id'] ?? null)
            || ! Str::isUuid($data['license_id'])
            || ! is_int($data['role_id'] ?? null) || $data['role_id'] < 1
            || ($data['plan'] ?? null) !== 'management'
            || ! is_int($data['issued_at'] ?? null)
            || $data['issued_at'] <= 0 || $data['issued_at'] > now()->timestamp + 300
            || ! array_key_exists('expires_at', $data)
            || ($data['expires_at'] !== null && (! is_int($data['expires_at'])
                || $data['expires_at'] <= $data['issued_at'] || $data['expires_at'] <= now()->timestamp
                || $data['expires_at'] > 253402300799))
        ) {
            $this->invalid();
        }
        if (! Role::whereKey($data['role_id'])->exists()) {
            throw ValidationException::withMessages(['license' => 'The license organization does not exist.']);
        }

        $hash = hash('sha256', $payload);
        return DB::transaction(function () use ($data, $hash) {
            $row = DB::table('issued_organization_licenses')->where('license_id', $data['license_id'])->lockForUpdate()->first();
            if ($row) {
                if (! hash_equals($row->payload_hash, $hash)) {
                    throw ValidationException::withMessages(['license' => 'This license ID has already been used for different license data.']);
                }

                if ($row->removed_at !== null) {
                    DB::table('issued_organization_licenses')->where('id', $row->id)->update([
                        'removed_at' => null,
                        'updated_at' => now(),
                    ]);
                    $row->removed_at = null;
                }

                return $row;
            }
            DB::table('issued_organization_licenses')->insert([
                'license_id' => $data['license_id'],
                'role_id' => $data['role_id'],
                'payload_hash' => $hash,
                'issued_at' => gmdate('Y-m-d H:i:s', $data['issued_at']),
                'expires_at' => $data['expires_at'] === null ? null : gmdate('Y-m-d H:i:s', $data['expires_at']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('issued_organization_licenses')->where('license_id', $data['license_id'])->first();
        });
    }

    private function decode(string $part): string
    {
        if ($part === '' || ! preg_match('/\A[A-Za-z0-9_-]+\z/', $part)) {
            $this->invalid();
        }
        $decoded = base64_decode(strtr($part, '-_', '+/'), true);
        if ($decoded === false || rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $part) {
            $this->invalid();
        }

        return $decoded;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['license' => 'The license is invalid, expired, or not for this installation.']);
    }
}

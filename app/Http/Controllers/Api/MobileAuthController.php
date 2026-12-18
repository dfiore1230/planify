<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Reporting\ReportingAuthorization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MobileAuthController extends Controller
{
    public function start(Request $request)
    {
        $data = $request->validate([
            'challenge' => ['required', 'regex:/^[A-Za-z0-9_-]{43}$/'],
            'device_name' => ['required', 'string', 'max:100'],
            'platform' => ['sometimes', Rule::in(['ios', 'android'])],
        ]);
        DB::table('mobile_auth_requests')->where('expires_at', '<', now())->delete();
        $id = (string) Str::uuid();
        DB::table('mobile_auth_requests')->insert([
            'id' => $id,
            'challenge' => $data['challenge'],
            'device_name' => $data['device_name'],
            'platform' => $data['platform'] ?? 'web',
            'expires_at' => now()->addMinutes(10),
        ]);

        return response()->json([
            'id' => $id,
            'authorization_url' => route('mobile.authorize', ['id' => $id]),
            'expires_in' => 600,
        ])->header('Cache-Control', 'no-store');
    }

    public function exchange(Request $request)
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'verifier' => ['required', 'regex:/^[A-Za-z0-9_-]{43,128}$/'],
        ]);

        return DB::transaction(function () use ($data) {
            $pending = DB::table('mobile_auth_requests')->where('id', $data['id'])->lockForUpdate()->first();
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $data['verifier'], true)), '+/', '-_'), '=');
            abort_unless($pending && now()->lt($pending->expires_at)
                && hash_equals($pending->challenge, $challenge), 401, 'Sign-in expired or invalid.');
            if (! $pending->user_id) {
                return response()->json(['status' => 'pending'], 202)->header('Cache-Control', 'no-store');
            }
            $user = User::find($pending->user_id);
            abort_unless($user && $user->isActive(), 403, 'Account is inactive.');
            $token = 'pm_'.Str::random(64);
            $expires = now()->addDays(30);
            DB::table('mobile_tokens')->where('expires_at', '<', now())->delete();
            DB::table('mobile_tokens')->insert([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $token),
                'credential_version' => hash('sha256', $user->getAuthPassword()),
                'device_name' => $pending->device_name,
                'expires_at' => $expires,
            ]);
            DB::table('mobile_auth_requests')->where('id', $pending->id)->delete();

            return response()->json([
                'token' => $token,
                'expires_at' => $expires->toIso8601String(),
                'user' => $this->userData($user),
            ])->header('Cache-Control', 'no-store');
        });
    }

    public function me(Request $request, ReportingAuthorization $reportingAuthorization)
    {
        $user = $request->user();
        return response()->json([
            'user' => $this->userData($user),
            'permissions' => [
                'resources_view' => $user->hasPermission('resources.view'),
                'resources_manage' => $user->hasPermission('resources.manage'),
                'tickets_scan' => $user->hasPermission('tickets.scan'),
                'reports_view' => $reportingAuthorization->canViewReports($user),
            ],
        ])
            ->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request)
    {
        abort_unless($request->attributes->has('mobile_token_id'), 400, 'This is not a mobile session.');
        DB::table('mobile_tokens')->where('id', $request->attributes->get('mobile_token_id'))->delete();

        return response()->noContent();
    }

    private function userData(User $user): array
    {
        return ['name' => $user->name, 'email' => $user->email];
    }
}

<?php

namespace App\Http\Controllers;

use App\Services\OrganizationLicenseService;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;

class OrganizationLicenseController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->hasSystemRoleSlug('superadmin'), 403);

        return view('licenses.index', [
            'licenses' => DB::table('issued_organization_licenses')
                ->join('roles', 'roles.id', '=', 'issued_organization_licenses.role_id')
                ->select('issued_organization_licenses.*', 'roles.name as role_name')
                ->orderByDesc('issued_organization_licenses.id')->paginate(50),
            'installation' => config('licensing.installation_id'),
            'organizations' => Role::query()
                ->when($request->filled('search'), fn ($query) => $query->where('name', 'like', '%'.$request->string('search').'%'))
                ->orderBy('name')->paginate(50, ['id', 'name'], 'organizations')->withQueryString(),
        ]);
    }

    public function store(Request $request, OrganizationLicenseService $service): RedirectResponse
    {
        abort_unless($request->user()->hasSystemRoleSlug('superadmin'), 403);
        $data = $request->validate(['license' => ['required', 'string', 'max:16384']]);
        try {
            $license = $service->import($data['license']);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['license' => $exception->getMessage()]);
        }

        return redirect()->route('licenses.index')->with('status', "License {$license->license_id} imported.");
    }

    public function destroy(Request $request, string $license): RedirectResponse
    {
        abort_unless($request->user()->hasSystemRoleSlug('superadmin'), 403);

        $removed = DB::table('issued_organization_licenses')
            ->where('license_id', $license)
            ->whereNull('removed_at')
            ->update(['removed_at' => now(), 'updated_at' => now()]);

        abort_if($removed === 0, 404);

        return redirect()->route('licenses.index')->with('status', "License {$license} removed from this installation.");
    }
}

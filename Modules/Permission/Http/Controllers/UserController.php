<?php

namespace Modules\Permission\Http\Controllers;

use App\Models\User;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Hash;
use Inertia\{Inertia, Response};
use Modules\Permission\Http\{
    Requests\UserRequest,
    Resources\RoleResource,
    Resources\UserResource
};
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    private const SUPER_ADMIN = 'Super Admin';

    public function __construct()
    {
        $this->middleware('can:users.view')->only(['index', 'show']);
        $this->middleware('can:users.create')->only(['create', 'store']);
        $this->middleware('can:users.edit')->only(['edit', 'update', 'bulkAssignRoles']);
        $this->middleware('can:users.delete')->only(['destroy']);
    }

    public function index(Request $request): Response
    {
        $query = User::with('roles');

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                    ->orWhere('email', 'like', "%{$request->search}%");
            });
        }

        if ($request->filled('role')) {
            $query->whereHas('roles', function ($q) use ($request) {
                $q->where('name', $request->role);
            });
        }

        $users = $query->orderBy('name')->paginate(10)->withQueryString();
        $roles = Role::orderBy('name')->get();

        return Inertia::render('Permission::users/index', [
            'users' => [
                'data' => UserResource::collection($users->items())->resolve(),
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
            'roles' => RoleResource::collection($roles)->resolve(),
            'filters' => $request->only(['search', 'role']),
        ]);
    }

    public function create(): Response
    {
        $roles = Role::orderBy('name')->get();

        return Inertia::render('Permission::users/create', [
            'roles' => RoleResource::collection($roles)->resolve(),
        ]);
    }

    public function store(UserRequest $request): RedirectResponse
    {
        $this->ensureCanAssignRoles((array) $request->input('roles', []));

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        if ($request->filled('roles')) {
            $user->syncRoles($request->roles);
        }

        return redirect()->route('dashboard.users.index')->with('success', 'User created successfully.');
    }

    public function show(User $user): Response
    {
        $user->load('roles.permissions');

        return Inertia::render('Permission::users/show', [
            'user' => (new UserResource($user))->resolve(),
        ]);
    }

    public function edit(User $user): Response
    {
        $user->load('roles');
        $roles = Role::orderBy('name')->get();

        return Inertia::render('Permission::users/edit', [
            'user' => (new UserResource($user))->resolve(),
            'roles' => RoleResource::collection($roles)->resolve(),
            'userRoles' => $user->roles->pluck('name')->toArray(),
        ]);
    }

    public function update(UserRequest $request, User $user): RedirectResponse
    {
        $this->ensureCanAssignRoles((array) $request->input('roles', []), [$user]);

        $data = [
            'name' => $request->name,
            'email' => $request->email,
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        if ($request->has('roles')) {
            $user->syncRoles($request->roles);
        }

        return redirect()->route('dashboard.users.index')->with('success', 'User updated successfully.');
    }

    public function destroy(User $user): RedirectResponse
    {
        // Prevent self-deletion
        if ($user->id === auth()->id()) {
            return back()->withErrors(['user' => 'Cannot delete your own account.']);
        }

        // Prevent deleting last Super Admin
        if ($user->hasRole('Super Admin')) {
            $superAdminCount = User::role('Super Admin')->count();
            if ($superAdminCount <= 1) {
                return back()->withErrors(['user' => 'Cannot delete the last Super Admin.']);
            }
        }

        $user->delete();

        return redirect()->route('dashboard.users.index')->with('success', 'User deleted successfully.');
    }

    public function bulkAssignRoles(Request $request): RedirectResponse
    {
        $request->validate([
            'user_ids' => ['required', 'array'],
            'user_ids.*' => ['exists:users,id'],
            'roles' => ['required', 'array'],
            'roles.*' => ['exists:roles,name'],
        ]);

        $users = User::whereIn('id', $request->user_ids)->get();

        $this->ensureCanAssignRoles($request->roles, $users);

        foreach ($users as $user) {
            $user->syncRoles($request->roles);
        }

        return back()->with('success', 'Roles assigned to '.count($request->user_ids).' users.');
    }

    /**
     * Only a Super Admin may grant the Super Admin role or modify a Super Admin account.
     * Super Admin bypasses every gate (see PermissionServiceProvider), so letting anyone
     * else hand it out turns "users.edit" (or worse) into full control of the app.
     *
     * @param  array<int, string>  $roles  Role names about to be assigned.
     * @param  iterable<User>  $targets  Users whose roles or account will change.
     */
    private function ensureCanAssignRoles(array $roles, iterable $targets = []): void
    {
        if (auth()->user()?->hasRole(self::SUPER_ADMIN)) {
            return;
        }

        abort_if(
            in_array(self::SUPER_ADMIN, $roles, true),
            403,
            'Only a Super Admin can assign the Super Admin role.'
        );

        foreach ($targets as $target) {
            abort_if(
                $target->hasRole(self::SUPER_ADMIN),
                403,
                'Only a Super Admin can modify a Super Admin account.'
            );
        }
    }
}

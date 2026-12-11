<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminUserController extends Controller
{
    /**
     * List all users with search, role filters, entry count, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::withCount(['journalEntries', 'tags']);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($role = $request->input('role')) {
            if ($role === 'admin') {
                $query->where(function ($q) {
                    $q->where('is_admin', true)->orWhere('role', 'admin');
                });
            } elseif ($role === 'user') {
                $query->where('is_admin', false)->where(function ($q) {
                    $q->where('role', 'user')->orWhereNull('role');
                });
            }
        }

        $sort = $request->input('sort', 'latest');
        if ($sort === 'oldest') {
            $query->oldest();
        } elseif ($sort === 'name') {
            $query->orderBy('name');
        } elseif ($sort === 'entries') {
            $query->orderByDesc('journal_entries_count');
        } else {
            $query->latest();
        }

        $perPage = (int) $request->input('per_page', 15);
        $users = $query->paginate($perPage);

        $transformed = $users->getCollection()->map(function ($u) {
            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role ?? ($u->is_admin ? 'admin' : 'user'),
                'is_admin' => (bool) $u->isAdmin(),
                'avatar' => $u->avatar ? (str_starts_with($u->avatar, 'http') ? $u->avatar : asset('storage/' . $u->avatar)) : null,
                'bio' => $u->bio,
                'journal_entries_count' => $u->journal_entries_count,
                'tags_count' => $u->tags_count,
                'created_at' => $u->created_at?->toISOString(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $transformed,
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    /**
     * Store a newly created user from the admin panel.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => ['required', 'string', Password::defaults()],
            'role' => 'required|in:admin,user',
            'bio' => 'nullable|string|max:1000',
        ]);

        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'bio' => $validated['bio'] ?? null,
            'settings' => [
                'theme' => 'light',
                'auto_save' => true,
                'font_family' => 'sans',
            ],
        ]);
        // role/is_admin are not mass assignable; an admin setting them is
        // exactly the explicit forceFill() case.
        $user->forceFill([
            'role' => $validated['role'],
            'is_admin' => $validated['role'] === 'admin',
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'User created successfully.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'is_admin' => (bool) $user->isAdmin(),
                'bio' => $user->bio,
                'created_at' => $user->created_at?->toISOString(),
            ],
        ], 201);
    }

    /**
     * Update an existing user.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => ['nullable', 'string', Password::defaults()],
            'role' => 'required|in:admin,user',
            'bio' => 'nullable|string|max:1000',
        ]);

        // Whole update + token revocation under the user-row lock
        // login() takes, so a racing login cannot mint a token that
        // survives the revocation.
        $result = DB::transaction(function () use ($request, $user, $validated) {
            $user = User::where('id', $user->id)->lockForUpdate()->firstOrFail();
            $wasAdmin = $user->isAdmin();
            $emailChanged = $validated['email'] !== $user->email;
            $demoting = $wasAdmin && $validated['role'] !== 'admin';

            // Refuse demoting the last remaining admin (incl. self):
            // with token revocation on demotion there would be no way
            // back in short of DB access.
            if ($demoting && User::where(fn ($q) => $q->where('is_admin', true)->orWhere('role', 'admin'))->count() <= 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot demote the last remaining administrator.',
                ], 422);
            }

            $updateData = [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'bio' => $validated['bio'] ?? $user->bio,
            ];
            if (! empty($validated['password'])) {
                $updateData['password'] = Hash::make($validated['password']);
            }

            $user->update($updateData);
            $user->forceFill([
                'role' => $validated['role'],
                'is_admin' => $validated['role'] === 'admin',
            ])->save();

            // Credential or privilege changes revoke existing tokens: a
            // demoted admin or a user whose password/email an admin just
            // changed must not keep riding an old token (issue #5).
            if (! empty($validated['password']) || $emailChanged || ($wasAdmin && ! $user->isAdmin())) {
                $user->tokens()->delete();
            }

            return $user;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }
        $user = $result;

        return response()->json([
            'success' => true,
            'message' => 'User updated successfully.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'is_admin' => (bool) $user->isAdmin(),
                'bio' => $user->bio,
                'created_at' => $user->created_at?->toISOString(),
            ],
        ]);
    }

    /**
     * Delete a user and cascade all their journals/tags.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);

        if ($request->user()->id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot delete your own administrator account.',
            ], 422);
        }

        if ($user->isAdmin()
            && User::where(fn ($q) => $q->where('is_admin', true)->orWhere('role', 'admin'))->count() <= 1) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete the last remaining administrator.',
            ], 422);
        }

        $user->tokens()->delete();
        foreach ($user->journalEntries()->with('images')->get() as $entry) {
            foreach ($entry->images as $image) {
                \Illuminate\Support\Facades\Storage::disk('private')->delete($image->image_path);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($image->image_path);
            }
        }
        $user->journalEntries()->delete();
        $user->tags()->delete();
        $user->delete();

        return response()->json([
            'success' => true,
            'message' => 'User and all associated data deleted successfully.',
        ]);
    }
}

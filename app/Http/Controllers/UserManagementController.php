<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserManagementController extends Controller
{
    public function index(): View
    {
        $users = User::query()
            ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        return view('users.index', compact('users'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureCanManageUsers($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'role' => ['required', Rule::in(['admin', 'viewer'])],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'name.required' => 'Nama pengguna wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.unique' => 'Email tersebut sudah terdaftar.',
            'password.min' => 'Kata sandi minimal 6 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        User::query()->create([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'role' => $validated['role'],
            'password' => Hash::make($validated['password']),
        ]);

        return redirect()->route('users.index')->with('success', 'Akun pengguna baru berhasil ditambahkan.');
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        $this->ensureCanManageUsers($request);

        $validated = $request->validate([
            'role' => ['required', Rule::in(['admin', 'viewer'])],
        ]);

        if ($user->id === $request->user()?->id && $validated['role'] !== 'admin') {
            return back()->with('error', 'Anda tidak dapat menurunkan role akun Anda sendiri.');
        }

        $user->update(['role' => $validated['role']]);

        return back()->with('success', 'Role pengguna "'.$user->name.'" diperbarui menjadi '.strtoupper($validated['role']).'.');
    }

    public function updatePassword(Request $request, User $user): RedirectResponse
    {
        $currentUser = $request->user();
        if ($currentUser !== null && ! $currentUser->isAdmin() && $currentUser->id !== $user->id) {
            abort(403, 'Akses ditolak. Anda hanya dapat mengubah kata sandi akun Anda sendiri.');
        }

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.min' => 'Kata sandi baru minimal 6 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        return back()->with('success', 'Kata sandi untuk "'.$user->name.'" berhasil diperbarui.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->ensureCanManageUsers($request);

        if ($user->id === $request->user()?->id) {
            return back()->with('error', 'Anda tidak dapat menghapus akun yang sedang digunakan.');
        }

        if ($user->isAdmin() && User::query()->where('role', 'admin')->count() <= 1) {
            return back()->with('error', 'Minimal harus tersisa satu akun Admin.');
        }

        $name = $user->name;
        $user->delete();

        return back()->with('success', 'Akun "'.$name.'" berhasil dihapus.');
    }

    protected function ensureCanManageUsers(Request $request): void
    {
        $user = $request->user();
        if ($user !== null && ! $user->isAdmin()) {
            abort(403, 'Akses ditolak. Hanya Admin yang diizinkan mengelola akun pengguna.');
        }
    }
}

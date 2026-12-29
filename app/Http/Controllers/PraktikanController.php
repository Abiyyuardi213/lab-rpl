<?php

namespace App\Http\Controllers;

use App\Exports\PraktikanExport;
use App\Models\Praktikan;
use App\Models\Praktikum;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class PraktikanController extends Controller
{
    protected function buildFilteredQuery(Request $request, Role $praktikanRole)
    {
        $query = User::where('role_id', $praktikanRole->id)
            ->with(['praktikan.pendaftarans.praktikum']);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhereHas('praktikan', function ($pq) use ($search) {
                        $pq->where('npm', 'like', "%{$search}%")
                            ->orWhere('jurusan', 'like', "%{$search}%")
                            ->orWhere('no_hp', 'like', "%{$search}%");
                    });
            });
        }

        $status = $request->query('status');
        if ($status === '1' || $status === 'active') {
            $query->where('status', true);
        } elseif ($status === '0' || $status === 'inactive') {
            $query->where('status', false);
        }

        if ($angkatan = trim((string) $request->query('angkatan', ''))) {
            $query->whereHas('praktikan', function ($pq) use ($angkatan) {
                $pq->where('angkatan', $angkatan);
            });
        }

        if ($jurusan = trim((string) $request->query('jurusan', ''))) {
            $query->whereHas('praktikan', function ($pq) use ($jurusan) {
                $pq->where('jurusan', $jurusan);
            });
        }

        $praktikumId = trim((string) $request->query('praktikum_id', ''));
        $pendaftaranStatus = trim((string) $request->query('pendaftaran_status', ''));

        if ($praktikumId === 'none' || $pendaftaranStatus === 'none') {
            $query->whereDoesntHave('praktikan.pendaftarans');
        } elseif ($praktikumId !== '' || $pendaftaranStatus !== '') {
            $query->whereHas('praktikan.pendaftarans', function ($pq) use ($praktikumId, $pendaftaranStatus) {
                if ($praktikumId !== '') {
                    $pq->where('praktikum_id', $praktikumId);
                }
                if ($pendaftaranStatus !== '') {
                    $pq->where('status', $pendaftaranStatus);
                }
            });
        }

        return $query;
    }

    public function index(Request $request)
    {
        $praktikanRole = Role::where('name', 'Praktikan')->first();
        if (!$praktikanRole) {
            return redirect()->back()->with('error', 'Role Praktikan tidak ditemukan.');
        }

        $praktikans = $this->buildFilteredQuery($request, $praktikanRole)
            ->orderBy('created_at', 'asc')
            ->get();

        $angkatans = Praktikan::whereNotNull('angkatan')
            ->where('angkatan', '!=', '')
            ->distinct()
            ->orderBy('angkatan', 'desc')
            ->pluck('angkatan');

        $jurusans = Praktikan::whereNotNull('jurusan')
            ->where('jurusan', '!=', '')
            ->distinct()
            ->orderBy('jurusan', 'asc')
            ->pluck('jurusan');

        $praktikums = Praktikum::orderBy('nama_praktikum', 'asc')
            ->get(['id', 'kode_praktikum', 'nama_praktikum']);

        return view('admin.praktikan.index', compact('praktikans', 'angkatans', 'jurusans', 'praktikums'));
    }

    public function export(Request $request)
    {
        $praktikanRole = Role::where('name', 'Praktikan')->first();
        if (!$praktikanRole) {
            return redirect()->back()->with('error', 'Role Praktikan tidak ditemukan.');
        }

        $praktikans = $this->buildFilteredQuery($request, $praktikanRole)
            ->orderBy('created_at', 'asc')
            ->get();

        $filename = 'data-praktikan-' . now()->format('Y-m-d_His') . '.xlsx';

        return Excel::download(new PraktikanExport($praktikans), $filename);
    }

    public function create()
    {
        return view('admin.praktikan.create');
    }

    public function store(Request $request)
    {
        $praktikanRole = Role::where('name', 'Praktikan')->first();

        $request->validate([
            'username' => 'nullable|string|unique:users,username',
            'npm' => 'required|string|unique:praktikans,npm',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'jurusan' => 'nullable|string',
            'angkatan' => 'nullable|string',
            'no_hp' => 'nullable|string',
        ]);

        $user = new User();
        $user->username = $request->username ?: $request->npm;
        $user->name = $request->name;
        $user->email = $request->email;
        $user->password = Hash::make($request->password);
        $user->plain_password = $request->password;
        $user->role_id = $praktikanRole->id;
        $user->status = true;

        if ($request->hasFile('profile_picture')) {
            $user->profile_picture = $request->file('profile_picture')->store('profile', 'public');
        }

        $user->save();

        Praktikan::create([
            'user_id' => $user->id,
            'npm' => $request->npm,
            'jurusan' => $request->jurusan,
            'angkatan' => $request->angkatan,
            'no_hp' => $request->no_hp,
        ]);

        return redirect()->route('admin.praktikan.index', ['last_page' => '1'])->with('success', 'Praktikan berhasil ditambahkan.');
    }

    public function show($id)
    {
        $praktikan = User::with(['praktikan.pendaftarans.praktikum', 'praktikan.pendaftarans.sesi'])->findOrFail($id);
        return view('admin.praktikan.show', compact('praktikan'));
    }

    public function edit($id)
    {
        $praktikan = User::with('praktikan')->findOrFail($id);
        return view('admin.praktikan.edit', compact('praktikan'));
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $request->validate([
            'username' => 'nullable|string|unique:users,username,' . $id,
            'npm' => 'required|string|unique:praktikans,npm,' . ($user->praktikan ? $user->praktikan->id : 'NULL'),
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $id,
            'password' => 'nullable|string|min:8',
            'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'jurusan' => 'nullable|string',
            'angkatan' => 'nullable|string',
            'no_hp' => 'nullable|string',
        ]);

        $userData = [
            'username' => $request->username ?: $request->npm,
            'name' => $request->name,
            'email' => $request->email,
        ];

        if ($request->filled('password')) {
            $userData['password'] = Hash::make($request->password);
            $userData['plain_password'] = $request->password;
        }

        if ($request->hasFile('profile_picture')) {
            if ($user->profile_picture) {
                Storage::delete('public/' . $user->profile_picture);
            }
            $userData['profile_picture'] = $request->file('profile_picture')->store('profile', 'public');
        }

        $user->update($userData);

        $user->praktikan()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'npm' => $request->npm,
                'jurusan' => $request->jurusan,
                'angkatan' => $request->angkatan,
                'no_hp' => $request->no_hp,
            ]
        );

        return redirect()->route('admin.praktikan.index')->with('success', 'Praktikan berhasil diperbarui.');
    }

    public function destroy($id)
    {
        try {
            $praktikan = User::findOrFail($id);
            if ($praktikan->profile_picture) {
                Storage::delete('public/' . $praktikan->profile_picture);
            }
            $praktikan->delete();

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Praktikan berhasil dihapus.'
                ]);
            }

            return redirect()->route('admin.praktikan.index')->with('success', 'Praktikan berhasil dihapus.');
        } catch (\Exception $e) {
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal menghapus data: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->back()->with('error', 'Gagal menghapus data: ' . $e->getMessage());
        }
    }

    public function toggleStatus($id)
    {
        $user = User::findOrFail($id);
        $user->status = !$user->status;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Status praktikan berhasil diperbarui.'
        ]);
    }

    public function impersonate($id)
    {
        $user = User::findOrFail($id);
        
        // Log out admin currently and login as the praktikan user
        // We will store the original admin ID in session to allow "return to admin" if needed later.
        $adminId = \Illuminate\Support\Facades\Auth::id();
        session()->put('impersonated_by', $adminId);
        
        \Illuminate\Support\Facades\Auth::login($user);
        
        return redirect()->route('dashboard.redirect')->with('success', 'Berhasil login sebagai ' . $user->name);
    }

    public function leaveImpersonation()
    {
        if (session()->has('impersonated_by')) {
            $adminId = session()->pull('impersonated_by');
            $adminUser = \App\Models\User::find($adminId);
            
            if ($adminUser) {
                \Illuminate\Support\Facades\Auth::login($adminUser);
                return redirect()->route('admin.praktikan.index')->with('success', 'Berhasil kembali ke sesi Admin.');
            }
        }
        
        return redirect()->route('dashboard.redirect');
    }
}

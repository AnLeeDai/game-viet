<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Lieng\Loans;
use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinWager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'verification' => Features::enabled(Features::emailVerification()) && ! $request->user()->hasVerifiedEmail()
                ? ['notice' => route('verification.notice', absolute: false), 'send' => route('verification.send', absolute: false)]
                : null,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());
        if ($request->user()->is_admin && $request->user()->isDirty(['name', 'email'])) {
            throw ValidationException::withMessages(['email' => 'Không thể đổi tên đăng nhập hoặc email tài khoản quản trị ở đây.']);
        }

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        DB::transaction(function () use ($user): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->is_admin) {
                throw ValidationException::withMessages(['password' => 'Không thể xóa tài khoản quản trị giữ quỹ máy.']);
            }
            if (Loans::hasDebt($locked->id, lock: true)) {
                throw ValidationException::withMessages(['password' => 'Hãy tất toán dư nợ Vietcoin trước khi xóa tài khoản.']);
            }
            if (VietcoinWager::query()->where('status', 'held')
                ->where(fn ($query) => $query->where('first_user_id', $locked->id)->orWhere('second_user_id', $locked->id))->exists()
                || LiengWager::query()->where('user_id', $locked->id)->where('status', 'held')->exists()) {
                throw ValidationException::withMessages(['password' => 'Hãy chờ các ván cược được quyết toán trước khi xóa tài khoản.']);
            }
            $locked->delete();
        }, 3);
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}

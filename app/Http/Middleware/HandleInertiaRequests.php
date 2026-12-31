<?php

namespace App\Http\Middleware;

use App\Arcade\Vietcoin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $teamUser = $request->routeIs('home', 'games.*', 'session.account') ? null : $user;

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => Inertia::always([
                'user' => $user,
            ]),
            'vietcoinBalance' => fn () => $user === null ? null : app(Vietcoin::class)->available($user),
            'vietcoinMaxStake' => Vietcoin::MAX_STAKE,
            'canRegister' => Route::has('register'),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'currentTeam' => fn () => $teamUser?->currentTeam ? $teamUser->toUserTeam($teamUser->currentTeam) : null,
            'teams' => fn () => $teamUser?->toUserTeams(includeCurrent: true) ?? [],
        ];
    }
}

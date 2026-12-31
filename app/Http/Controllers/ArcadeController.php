<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Config;
use Inertia\Inertia;
use Inertia\Response;

class ArcadeController extends Controller
{
    public function index(bool $catalogue = false): Response
    {
        $games = collect(Config::array('arcade'))->map(fn (array $game, string $slug) => $game + [
            'slug' => $slug,
            'cover' => asset("images/games/{$slug}.jpg"),
            'href' => match ($slug) {
                'bi-a' => route('games.pool.play'),
                'co-tuong' => route('games.xiangqi.play'),
                'lieng' => route('games.lieng.play'),
                default => route('games.play', $slug),
            },
        ])->values()->all();

        return Inertia::render('welcome', [
            'games' => $games,
            'catalogue' => $catalogue,
        ]);
    }
}

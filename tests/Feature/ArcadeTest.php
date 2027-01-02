<?php

use Inertia\Testing\AssertableInertia as Assert;

test('the homepage and catalogue feature the arcade games', function () {
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->component('welcome')
        ->where('catalogue', false)
        ->where('games.0.href', route('games.play', 'co-vua'))
        ->where('games.1.href', route('games.pool.play'))
        ->where('games.2.href', route('games.xiangqi.play'))
        ->where('games.3.href', route('games.lieng.play'))
        ->where('games.4.href', route('games.phom.play'))
        ->where('games.5.href', route('games.poker.play'))->has('games', 6));

    $this->get(route('games.index'))->assertInertia(fn (Assert $page) => $page
        ->component('welcome')
        ->where('catalogue', true)
        ->where('games.0.href', route('games.play', 'co-vua'))
        ->where('games.1.href', route('games.pool.play'))
        ->where('games.2.href', route('games.xiangqi.play'))
        ->where('games.3.href', route('games.lieng.play'))
        ->where('games.4.href', route('games.phom.play'))
        ->where('games.5.href', route('games.poker.play'))->has('games', 6));
});

test('the catalogue opens a server initialized chess game', function () {
    $this->get(route('games.play', 'co-vua'))->assertInertia(fn (Assert $page) => $page
        ->component('chess')
        ->where('game.mode', 'computer')
        ->missing('game.level')
        ->where('game.turn', 'w')
        ->where('game.pieces.e1', 'wk')
        ->where('game.pieces.e8', 'bk')
        ->has('game.pieces', 32)
        ->has('game.legalMoves', 0)
        ->where('needsStakeChoice', true));

    $this->get('/game-online/lat-the')->assertNotFound();
});

test('the component library receives its options through Inertia', function () {
    $this->get(route('ui-libarary'))->assertInertia(fn (Assert $page) => $page
        ->component('ui-libarary')
        ->where('options', config('ui-library')));
});

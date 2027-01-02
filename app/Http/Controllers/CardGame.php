<?php

namespace App\Http\Controllers;

use App\Lieng\Hand;
use App\Phom\Hand as PhomHand;

trait CardGame
{
    private function poker(): bool
    {
        return request()->routeIs('games.poker.*');
    }

    private function phom(): bool
    {
        return request()->routeIs('games.phom.*');
    }

    private function game(): string
    {
        return $this->poker() ? 'poker' : ($this->phom() ? 'phom' : 'lieng');
    }

    private function capacity(): int
    {
        return $this->phom() ? PhomHand::MAX_SEATS : Hand::MAX_SEATS;
    }

    /** @return array{phom:bool,poker:bool,reserveMultiplier:int} */
    private function cardProps(): array
    {
        return ['phom' => $this->phom(), 'poker' => $this->poker(), 'reserveMultiplier' => 1];
    }
}

<?php

namespace App\Http\Controllers;

use App\Lieng\Hand;
use App\Phom\Hand as PhomHand;
use App\Phom\Settlement;

trait CardGame
{
    private function phom(): bool
    {
        return request()->routeIs('games.phom.*');
    }

    private function game(): string
    {
        return $this->phom() ? 'phom' : 'lieng';
    }

    private function capacity(): int
    {
        return $this->phom() ? PhomHand::MAX_SEATS : Hand::MAX_SEATS;
    }

    /** @return array{phom:bool,reserveMultiplier:int} */
    private function cardProps(): array
    {
        return ['phom' => $this->phom(), 'reserveMultiplier' => $this->phom() ? Settlement::RESERVE : 1];
    }
}

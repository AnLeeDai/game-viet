<?php

namespace App\Session;

use Illuminate\Session\DatabaseSessionHandler;

final class GameSessionHandler extends DatabaseSessionHandler
{
    private ?string $loadedId = null;

    private int $lastActivity = 0;

    public function read($sessionId): string
    {
        $this->loadedId = null;
        $this->exists = false;
        // A freshly generated ID cannot have a stored session yet.
        if (! request()->cookies->has(config('session.cookie'))) {
            return '';
        }

        $session = $this->getQuery()->where('id', $sessionId)->first(['last_activity', 'payload']);
        if ($session === null) {
            return '';
        }
        $this->exists = true;
        if ($this->expired($session)) {
            return '';
        }

        $this->loadedId = $sessionId;
        $this->lastActivity = (int) $session->last_activity;

        return base64_decode($session->payload);
    }

    public function write($sessionId, $data): bool
    {
        // Polls never own the session payload. A slow poll could otherwise undo a
        // concurrent move or restore a guest reward that has already been claimed.
        if ($this->loadedId === $sessionId && request()->routeIs('session.account', 'games.*.rooms.sync', 'vietcoin.heartbeat')) {
            $now = $this->currentTime();
            if ($now - $this->lastActivity >= min(60, $this->minutes * 30)) {
                $this->getQuery()->where('id', $sessionId)->where('last_activity', '<', $now)
                    ->update(['last_activity' => $now]);
            }

            return true;
        }

        return parent::write($sessionId, $data);
    }
}

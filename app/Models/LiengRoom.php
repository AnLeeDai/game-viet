<?php

namespace App\Models;

use App\Lieng\Hand;
use App\Phom\Hand as PhomHand;
use App\Phom\Settlement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-import-type State from Hand
 * @phpstan-import-type State from PhomHand as PhomState
 *
 * @property string $game
 *
 * @phpstan-type Member array{id: int, name: string, ready: bool, seen: int, resumeLoan?: string}
 * @phpstan-type Proposal array{id: string, stake: int, endsAt: int, votes: array<int, bool|null>}
 * @phpstan-type Settings array{bots: int, running: bool, proposal: Proposal|null, requests: array<int, int>, dealAfter: int, paused: bool, notice: string|null, kicked?: array<int, int>}
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property bool $is_public
 * @property bool $balanced
 * @property int $stake
 * @property list<Member> $members
 * @property State|PhomState|null $hand
 * @property ?Settings $table_settings
 * @property ?CarbonImmutable $waiting_until
 */
final class LiengRoom extends Model
{
    public const PRESENCE_SECONDS = 90;

    public const WAITING_MINUTES = 30;

    protected $fillable = ['game', 'code', 'name', 'is_public', 'balanced', 'stake', 'members', 'hand', 'waiting_until'];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean', 'balanced' => 'boolean', 'stake' => 'integer', 'members' => 'array',
            'hand' => 'array', 'waiting_until' => 'immutable_datetime', 'table_settings' => 'array',
        ];
    }

    public function match(): Hand|PhomHand|null
    {
        return $this->hand === null ? null : Hand::restore($this->hand);
    }

    public function memberIndex(int $id): ?int
    {
        foreach ($this->members as $index => $member) {
            if ($member['id'] === $id) {
                return $index;
            }
        }

        return null;
    }

    public function status(): string
    {
        return match (true) {
            $this->waiting_until?->isPast() === true => 'closed',
            $this->hand !== null && $this->hand['winner'] !== null => 'finished',
            $this->hand !== null => 'playing',
            $this->occupied() > 1 => 'ready',
            default => 'waiting',
        };
    }

    /** @return Settings */
    public function settings(): array
    {
        return $this->table_settings ?? [
            'bots' => 0, 'running' => false, 'proposal' => null,
            'requests' => [], 'dealAfter' => 0, 'paused' => false, 'notice' => null,
        ];
    }

    public function occupied(): int
    {
        return count($this->members) + $this->settings()['bots'];
    }

    public function requiredBalance(): int
    {
        return $this->stake * ($this->game === 'phom' ? Settlement::RESERVE : 1);
    }

    public function awaitingResume(): bool
    {
        return array_any($this->members, fn (array $member): bool => isset($member['resumeLoan']));
    }

    public function acceptsFunding(): bool
    {
        return $this->stake > 0 && ! in_array($this->status(), ['playing', 'closed'], true);
    }

    public function wasKicked(int $userId): bool
    {
        return ($this->settings()['kicked'][$userId] ?? 0) > now()->getTimestamp();
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'code' => $this->code, 'name' => $this->name, 'public' => $this->is_public,
            'stake' => $this->stake, ...($this->game === 'phom' ? ['phom' => true] : ['balanced' => $this->balanced]), 'status' => $this->status(),
            'occupied' => $this->occupied(), 'capacity' => $this->game === 'phom' ? PhomHand::MAX_SEATS : Hand::MAX_SEATS,
            'href' => route('games.'.($this->game ?? 'lieng').'.rooms.show', $this->code, absolute: false),
        ];
    }
}

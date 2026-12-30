<?php

namespace App\Models;

use App\Chess\ChessMatch;
use App\Pool\PoolMatch;
use App\Xiangqi\XiangqiMatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use UnexpectedValueException;

/**
 * @phpstan-import-type StoredMatch from ChessMatch as StoredChess
 * @phpstan-import-type StoredMatch from PoolMatch as StoredPool
 * @phpstan-import-type StoredMatch from XiangqiMatch as StoredXiangqi
 * @phpstan-import-type LegacyMatch from ChessMatch as LegacyChess
 * @phpstan-import-type LegacyMatch from XiangqiMatch as LegacyXiangqi
 *
 * @phpstan-type RematchOffer array{id: string, by: string, status: 'pending'|'declined', stake?: int}
 *
 * @property string $code
 * @property string $name
 * @property int $vietcoin_stake
 * @property bool $is_public
 * @property string $white_player
 * @property ?string $black_player
 * @property StoredChess|StoredPool|StoredXiangqi|LegacyChess|LegacyXiangqi $match
 * @property string $game_type
 * @property ?RematchOffer $rematch
 * @property ?CarbonImmutable $closed_at
 * @property ?CarbonImmutable $started_at
 * @property ?CarbonImmutable $presence_grace_until
 * @property bool $white_ready
 * @property bool $black_ready
 */
class ChessRoom extends Model
{
    use MassPrunable;

    public const WAITING_MINUTES = 30;

    public const PRESENCE_SECONDS = 90;

    public const RELOAD_GRACE_SECONDS = 6;

    private const CLOSED_MINUTES = 10;

    private const IDLE_HOURS = 24;

    protected $fillable = ['code', 'game_type', 'name', 'is_public', 'white_player', 'match', 'vietcoin_stake', 'presence_grace_until'];

    protected function casts(): array
    {
        return [
            'vietcoin_stake' => 'integer',
            'match' => 'array', 'rematch' => 'array', 'is_public' => 'boolean',
            'closed_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime', 'presence_grace_until' => 'immutable_datetime',
            'white_ready' => 'boolean', 'black_ready' => 'boolean',
        ];
    }

    public function color(string $player): ?string
    {
        return match ($player) {
            $this->white_player => 'w',
            $this->black_player => 'b',
            default => null,
        };
    }

    public function chessMatch(): ChessMatch
    {
        $data = $this->match;
        if (! isset($data['fen']) && ! isset($data['positions'])) {
            throw new UnexpectedValueException('Room is missing chess match data.');
        }

        return ChessMatch::restore($data);
    }

    public function poolMatch(): PoolMatch
    {
        $data = $this->match;
        if (! isset($data['balls'])) {
            throw new UnexpectedValueException('Room is missing pool match data.');
        }

        return PoolMatch::restore($data);
    }

    public function xiangqiMatch(): XiangqiMatch
    {
        $data = $this->match;
        if (! isset($data['board']) && ! isset($data['boards'])) {
            throw new UnexpectedValueException('Room is missing Xiangqi match data.');
        }

        return XiangqiMatch::restore($data);
    }

    public function restoreMatch(): ChessMatch|PoolMatch|XiangqiMatch
    {
        return match ($this->game_type) {
            'pool' => $this->poolMatch(),
            'xiangqi' => $this->xiangqiMatch(),
            default => $this->chessMatch(),
        };
    }

    public function status(ChessMatch|PoolMatch|XiangqiMatch|null $match = null): string
    {
        if ($this->closed_at !== null || $this->waitingTimedOut()) {
            return 'closed';
        }

        if ($this->started_at === null) {
            return $this->black_player === null ? 'waiting' : 'ready';
        }
        if ($this->presence_grace_until === null && $this->updated_at?->lte(now()->subHours(self::IDLE_HOURS))) {
            return 'closed';
        }

        return ($match ?? $this->restoreMatch())->statusAtCurrentPosition() === 'playing'
            ? 'playing' : 'finished';
    }

    public function waitingTimedOut(): bool
    {
        return $this->closed_at === null && $this->started_at === null && $this->waitingUntil()?->lte(now()) === true;
    }

    public function waitingUntil(): ?CarbonImmutable
    {
        return $this->started_at === null ? $this->created_at?->toImmutable()->addMinutes(self::WAITING_MINUTES) : null;
    }

    /** @return HasMany<ChessRoomPresence, $this> */
    public function presences(): HasMany
    {
        return $this->hasMany(ChessRoomPresence::class);
    }

    public function isPresent(string $player): bool
    {
        return $this->presences()->where('player', $player)->where('departing', false)
            ->where('expires_at', '>', now())->exists();
    }

    public function vacant(): bool
    {
        return $this->presence_grace_until?->lte(now()) === true
            && ! $this->presences()->where('expires_at', '>', now())->exists();
    }

    public function registerPresence(string $lease, string $player, string $color): void
    {
        if ($this->started_at === null && ! $this->isPresent($player)) {
            $this->setReady($color, false);
        }

        if ($this->presence_grace_until === null || $this->presence_grace_until->isFuture()) {
            $this->presence_grace_until = now();
        }
        if ($this->isDirty()) {
            self::withoutTimestamps(fn () => $this->save());
        }
        $this->presences()->updateOrCreate(
            ['id' => $lease, 'player' => $player],
            ['expires_at' => now()->addSeconds(self::PRESENCE_SECONDS)],
        );
    }

    public function setReady(string $color, bool $ready): void
    {
        if ($color === 'w') {
            $this->white_ready = $ready;
        } else {
            $this->black_ready = $ready;
        }
    }

    /** @return array{w: bool, b: bool} */
    public function readiness(): array
    {
        return [
            'w' => $this->white_ready && $this->isPresent($this->white_player),
            'b' => $this->black_ready && $this->black_player !== null && $this->isPresent($this->black_player),
        ];
    }

    public function rematchRevision(): string
    {
        return $this->rematch === null ? '' : $this->rematch['id'].':'.$this->rematch['status'];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        $now = now();

        return static::query()->where(function (Builder $rooms) use ($now) {
            $rooms->where('closed_at', '<=', $now->subMinutes(self::CLOSED_MINUTES))
                ->orWhere(fn (Builder $waiting) => $waiting
                    ->whereNull('closed_at')->whereNull('started_at')
                    ->where('created_at', '<=', $now->subMinutes(self::WAITING_MINUTES)))
                ->orWhere(fn (Builder $idle) => $idle
                    ->whereNull('closed_at')->whereNotNull('black_player')
                    ->whereNull('presence_grace_until')
                    ->where('updated_at', '<=', $now->subHours(self::IDLE_HOURS)))
                ->orWhere(fn (Builder $vacant) => $vacant
                    ->where('presence_grace_until', '<=', $now)
                    ->whereDoesntHave('presences', fn (Builder $presences) => $presences->where('expires_at', '>', $now)));
        });
    }
}

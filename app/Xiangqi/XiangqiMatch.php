<?php

namespace App\Xiangqi;

use App\Arcade\GameBots;

/**
 * @phpstan-type Selection array{from: string, to: string, promotion: null, preview: array<string, mixed>}
 * @phpstan-type Move array{from: string, to: string, promotion: null, piece: string, color: string, san: string, captured: ?string, rook: null, check: bool}
 * @phpstan-type StoredMatch array{id: string, botId?: ?string, mode: string, playerColor: string, board: string, ply: int, lastMove: ?Move, quiet: int, lastQuiet: array{w: int, b: int}, repeats: array<string, list<int>>, status: string, winner: ?string}
 * @phpstan-type LegacyMatch array{id: string, mode: string, playerColor: string, boards: non-empty-list<string>, history: list<Move>, status: string, winner: ?string}
 * @phpstan-type Frame array{ply: int, pieces: array<string, string>, turn: string, check: ?string, lastMove: ?Move}
 */
final class XiangqiMatch
{
    private const NAMES = ['k' => 'Tg', 'a' => 'S', 'e' => 'T', 'n' => 'M', 'r' => 'X', 'c' => 'P', 'p' => 'B'];

    private string $board;

    private int $ply = 0;

    private int $quiet = 0;

    /** @var array{w: int, b: int} */
    private array $lastQuiet = ['w' => 0, 'b' => 0];

    /** @var array<string, list<int>> */
    private array $repeats;

    /** @var ?Move */
    private ?array $lastMove = null;

    /** @var list<Frame> */
    private array $frames = [];

    private string $status = 'playing';

    private ?string $winner = null;

    public function __construct(
        public readonly string $id,
        public readonly string $mode,
        public readonly string $playerColor,
        string $board = Position::INITIAL,
        public readonly ?string $botId = null,
    ) {
        $this->board = $board;
        $this->repeats = [hash('sha256', $board.'w') => [0]];
    }

    /** @param StoredMatch|LegacyMatch $state */
    public static function restore(array $state): self
    {
        $match = new self($state['id'], $state['mode'], $state['playerColor'], botId: $state['botId'] ?? null);
        if (isset($state['boards'])) {
            $match->board = $state['boards'][0];
            $match->repeats = [hash('sha256', $match->board.'w') => [0]];
            foreach ($state['history'] as $index => $move) {
                $match->ply++;
                $match->board = $state['boards'][$index + 1];
                $match->lastMove = $move;
                $match->trackPosition($match->position(), $move);
            }
        } else {
            $match->board = $state['board'];
            $match->ply = $state['ply'];
            $match->lastMove = $state['lastMove'];
            $match->quiet = $state['quiet'];
            $match->lastQuiet = $state['lastQuiet'];
            $match->repeats = [];
            foreach ($state['repeats'] as $key => $plays) {
                $match->repeats[strlen($key) === 91 ? hash('sha256', $key) : $key] = $plays;
            }
        }
        $match->status = $state['status'];
        $match->winner = $state['winner'];

        return $match;
    }

    /** @return StoredMatch */
    public function store(): array
    {
        return [
            'id' => $this->id, 'botId' => $this->botId, 'mode' => $this->mode, 'playerColor' => $this->playerColor,
            'board' => $this->board, 'ply' => $this->ply, 'lastMove' => $this->lastMove,
            'quiet' => $this->quiet, 'lastQuiet' => $this->lastQuiet, 'repeats' => $this->repeats,
            'status' => $this->status, 'winner' => $this->winner,
        ];
    }

    public function ply(): int
    {
        return $this->ply;
    }

    public function version(): int
    {
        return $this->ply() + (int) ($this->status === 'resigned');
    }

    public function statusAtCurrentPosition(): string
    {
        return $this->status;
    }

    public function position(): Position
    {
        return new Position($this->board, $this->ply % 2 === 0 ? 'w' : 'b');
    }

    public function computerTurn(): bool
    {
        return $this->mode === 'computer' && $this->position()->turn !== $this->playerColor;
    }

    public function resign(string $color): void
    {
        if ($this->status === 'playing') {
            $this->status = 'resigned';
            $this->winner = Position::opponent($color);
        }
    }

    public function play(string $from, string $to): bool
    {
        $position = $this->position();
        $source = Position::index($from);
        $target = Position::index($to);
        if ($this->status !== 'playing' || ! in_array([$source, $target], $position->legalMoves(), true)) {
            return false;
        }

        $piece = strtolower($position->board[$source]);
        $captured = $position->board[$target];
        $next = $position->move($source, $target);
        $check = $next->check() !== null;

        $this->board = $next->board;
        $this->ply++;
        $this->lastMove = [
            'from' => $from, 'to' => $to, 'promotion' => null, 'piece' => $piece, 'color' => $position->turn,
            'san' => self::NAMES[$piece].$from.($captured === '.' ? '–' : '×').$to.($check ? '+' : ''),
            'captured' => $captured === '.' ? null : $next->turn.strtolower($captured),
            'rook' => null, 'check' => $check,
        ];

        $repeatedSince = $this->trackPosition($next, $this->lastMove);
        if ($next->legalMoves() === []) {
            $this->status = $check ? 'checkmate' : 'stalemate';
            $this->winner = $position->turn;
        } elseif ($repeatedSince !== null) {
            $redChecked = $this->lastQuiet['w'] <= $repeatedSince;
            $blackChecked = $this->lastQuiet['b'] <= $repeatedSince;
            $this->status = $redChecked === $blackChecked ? 'repetition' : 'perpetual_check';
            $this->winner = $redChecked === $blackChecked ? null : ($redChecked ? 'b' : 'w');
        } elseif ($this->quiet >= 100) {
            $this->status = 'fifty_move';
        }
        $this->frames[] = $this->frame($next);

        return true;
    }

    /** @param Move $move */
    private function trackPosition(Position $position, array $move): ?int
    {
        $this->quiet = $move['captured'] === null ? $this->quiet + 1 : 0;
        if ($move['captured'] !== null) {
            $this->repeats = [];
        }
        if (! $move['check']) {
            $this->lastQuiet[$move['color'] === 'w' ? 'w' : 'b'] = $this->ply;
        }
        $key = hash('sha256', $position->board.$position->turn);
        $previous = $this->repeats[$key] ?? [];
        $this->repeats[$key] = array_slice([...$previous, $this->ply], -2);

        return count($previous) === 2 ? $previous[0] : null;
    }

    /** @return Frame */
    private function frame(Position $position): array
    {
        $pieces = [];
        foreach (str_split($position->board) as $index => $piece) {
            if ($piece !== '.') {
                $pieces[Position::square($index)] = Position::side($piece).strtolower($piece);
            }
        }

        return [
            'ply' => $this->ply, 'pieces' => $pieces, 'turn' => $position->turn,
            'check' => $position->check(), 'lastMove' => $this->lastMove,
        ];
    }

    /** @return list<Frame> */
    public function framesAfter(int $ply): array
    {
        if ($ply >= $this->ply) {
            return [];
        }

        return $this->frames === []
            ? [$this->frame($this->position())]
            : array_values(array_filter($this->frames, fn (array $frame) => $frame['ply'] > $ply));
    }

    public function uciPosition(): string
    {
        return 'position fen '.$this->position()->fen();
    }

    /** @return array{ply: int, pieces: array<string, string>, turn: string, check: ?string, lastMove: ?Move, id: string, mode: string, bot: array{id: string, name: string}|null, playerColor: string, version: int, status: string, winner: ?string, legalMoves: list<Selection>} */
    public function snapshot(?string $playerColor = null, bool $ready = true): array
    {
        $playerColor ??= $this->playerColor;
        $position = $this->position();
        $canMove = $ready && $this->status === 'playing' && ($this->mode === 'local' || $position->turn === $playerColor);
        $frame = $this->frame($position);
        $moves = $canMove ? array_map(fn (array $move): array => [
            'from' => Position::square($move[0]), 'to' => Position::square($move[1]), 'promotion' => null,
            'preview' => [
                'pieces' => [Position::square($move[0]) => null, Position::square($move[1]) => $frame['pieces'][Position::square($move[0])]],
                'turn' => $position->turn === 'w' ? 'b' : 'w', 'rook' => null,
                'captured' => $frame['pieces'][Position::square($move[1])] ?? null,
            ],
        ], $position->legalMoves()) : [];

        return $frame + [
            'id' => $this->id, 'mode' => $this->mode, 'playerColor' => $playerColor,
            'bot' => $ready && $this->mode === 'computer' ? GameBots::opponent('xiangqi', $this->id, $this->botId) : null,
            'version' => $this->version(), 'status' => $this->status, 'winner' => $this->winner,
            'legalMoves' => $moves,
        ];
    }
}

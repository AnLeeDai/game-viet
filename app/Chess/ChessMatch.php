<?php

namespace App\Chess;

use App\Arcade\GameBots;
use PChess\Chess\Board;
use PChess\Chess\Chess;
use PChess\Chess\Move;

/**
 * @phpstan-type Movement array{from: string, to: string}
 * @phpstan-type PlayedMove array{from: string, to: string, color: string, piece: string, promotion: ?string, san: string, captured: ?string, rook: ?Movement}
 * @phpstan-type Frame array{ply: int, pieces: array<string, string>, turn: string, check: ?string, lastMove: ?PlayedMove}
 * @phpstan-type StoredMatch array{
 *     id: string, botId?: ?string, mode: string, playerColor: string,
 *     fen: string, ply: int, opening: bool, lastMove: ?PlayedMove, repetitions: array<string, int>, resigned: ?string
 * }
 * @phpstan-type LegacyMatch array{id: string, mode: string, playerColor: string, positions: non-empty-list<string>, moves: list<PlayedMove>, repetitions: array<string, int>, resigned: ?string}
 */
class ChessMatch
{
    private string $fen;

    private bool $opening;

    private int $ply = 0;

    /** @var ?PlayedMove */
    private ?array $lastMove = null;

    /** @var list<Frame> */
    private array $frames = [];

    /** @var array<string, int> */
    private array $repetitions = [];

    private ?string $resigned = null;

    public function __construct(
        public readonly string $id,
        public readonly string $mode,
        public readonly string $playerColor,
        string $startingFen = Board::DEFAULT_POSITION,
        public readonly ?string $botId = null,
    ) {
        $this->fen = $startingFen;
        $this->opening = $startingFen === Board::DEFAULT_POSITION;
        $this->remember(new Chess($startingFen));
    }

    /** @param StoredMatch|LegacyMatch $state */
    public static function restore(array $state): self
    {
        $match = new self($state['id'], $state['mode'], $state['playerColor'], botId: $state['botId'] ?? null);
        if (isset($state['positions'])) {
            $match->ply = count($state['moves']);
            $match->fen = $state['positions'][$match->ply];
            $match->opening = $state['positions'][0] === Board::DEFAULT_POSITION;
            $match->lastMove = $state['moves'][$match->ply - 1] ?? null;
        } else {
            $match->fen = $state['fen'];
            $match->ply = $state['ply'];
            $match->opening = $state['opening'];
            $match->lastMove = $state['lastMove'];
        }
        foreach ($state['repetitions'] as $key => $count) {
            $match->repetitions[str_contains($key, ' ') ? hash('sha256', $key) : $key] = $count;
        }
        $match->resigned = $state['resigned'];

        return $match;
    }

    /** @return StoredMatch */
    public function store(): array
    {
        return [
            'id' => $this->id, 'botId' => $this->botId, 'mode' => $this->mode, 'playerColor' => $this->playerColor,
            'fen' => $this->fen, 'ply' => $this->ply, 'opening' => $this->opening, 'lastMove' => $this->lastMove,
            'repetitions' => $this->repetitions, 'resigned' => $this->resigned,
        ];
    }

    public function position(): Chess
    {
        return new Chess($this->fen);
    }

    public function uciPosition(): string
    {
        return 'position fen '.$this->fen;
    }

    public function inStandardOpening(): bool
    {
        return $this->ply < 16 && $this->opening;
    }

    public function ply(): int
    {
        return $this->ply;
    }

    public function version(): int
    {
        return $this->ply() + (int) ($this->resigned !== null);
    }

    public function status(Chess $position): string
    {
        return match (true) {
            $this->resigned !== null => 'resigned',
            $position->inCheckmate() => 'checkmate',
            $position->inStalemate() => 'stalemate',
            $position->insufficientMaterial() => 'material',
            $position->halfMovesExceeded() => 'fifty_move',
            ($this->repetitions[$this->positionKey($position)] ?? 0) >= 3 => 'repetition',
            default => 'playing',
        };
    }

    public function statusAtCurrentPosition(): string
    {
        return $this->status($this->position());
    }

    public function computerTurn(Chess $position): bool
    {
        return $this->mode === 'computer' && $position->turn !== $this->playerColor;
    }

    /** @param array{from: string, to: string, promotion: ?string} $selection */
    public function play(Chess $position, array $selection): bool
    {
        $move = $position->move($selection);

        if ($move === null) {
            return false;
        }
        if ($move->promotion !== $selection['promotion']) {
            $position->undo();

            return false;
        }

        $this->fen = $position->fen();
        $this->ply++;
        if ($move->captured !== null || $move->piece->getType() === 'p') {
            $this->repetitions = [];
        }
        $this->remember($position);
        $this->lastMove = [
            'from' => $move->from,
            'to' => $move->to,
            'color' => $move->turn,
            'piece' => $move->piece->getType(),
            'promotion' => $move->promotion,
            'san' => (string) $move->san,
            'captured' => $move->captured === null ? null : self::opposite($move->turn).$move->captured,
            'rook' => $this->castleRook($move),
        ];

        $this->frames[] = $this->frame($position);

        return true;
    }

    public function resign(Chess $position, ?string $playerColor = null): void
    {
        $this->resigned = $playerColor ?? ($this->mode === 'computer' ? $this->playerColor : $position->turn);
    }

    /** @return list<Frame> */
    public function framesAfter(int $afterPly): array
    {
        if ($afterPly >= $this->ply) {
            return [];
        }

        return $this->frames === []
            ? [$this->frame($this->position())]
            : array_values(array_filter($this->frames, fn (array $frame) => $frame['ply'] > $afterPly));
    }

    /** @return Frame */
    private function frame(Chess $position): array
    {
        $pieces = [];
        $checkedKing = null;
        $inCheck = $position->inCheck();

        foreach (Board::SQUARES as $square => $index) {
            $piece = $position->board[$index];
            if ($piece === null) {
                continue;
            }

            $pieces[$square] = $piece->getColor().$piece->getType();
            if ($inCheck && $piece->isKing() && $piece->getColor() === $position->turn) {
                $checkedKing = $square;
            }
        }

        return [
            'ply' => $this->ply,
            'pieces' => $pieces,
            'turn' => $position->turn,
            'check' => $checkedKing,
            'lastMove' => $this->lastMove,
        ];
    }

    /**
     * @return array{
     *     ply: int, pieces: array<string, string>, turn: string, check: ?string, lastMove: ?PlayedMove,
     *     id: string, mode: string, bot: array{id: string, name: string}|null, playerColor: string, version: int, status: string, winner: ?string,
     *     legalMoves: list<array{from: string, to: string, promotion: ?string, preview: array<string, mixed>}>
     * }
     */
    public function snapshot(?string $viewerColor = null, bool $ready = true): array
    {
        $position = $this->position();
        $status = $this->status($position);
        $winner = match ($status) {
            'checkmate' => self::opposite($position->turn),
            'resigned' => self::opposite((string) $this->resigned),
            default => null,
        };

        return $this->frame($position) + [
            'id' => $this->id,
            'mode' => $this->mode,
            'bot' => $ready && $this->mode === 'computer' ? GameBots::opponent('chess', $this->id, $this->botId) : null,
            'playerColor' => $viewerColor ?? $this->playerColor,
            'version' => $this->version(),
            'status' => $status,
            'winner' => $winner,
            'legalMoves' => $ready && $status === 'playing'
                && ($viewerColor === null ? ! $this->computerTurn($position) : $position->turn === $viewerColor)
                ? array_values(array_map(fn (Move $move) => [
                    'from' => $move->from,
                    'to' => $move->to,
                    'promotion' => $move->promotion,
                    'preview' => $this->preview($move),
                ], $position->moves()))
                : [],
        ];
    }

    /** @return array<string, mixed> */
    private function preview(Move $move): array
    {
        $rook = $this->castleRook($move);
        $next = self::opposite($move->turn);
        $pieces = [
            $move->from => null,
            $move->to => $move->turn.($move->promotion ?? $move->piece->getType()),
        ];
        if ($move->flags & Move::BITS['EP_CAPTURE']) {
            $pieces[$move->to[0].$move->from[1]] = null;
        }
        if ($rook !== null) {
            $pieces[$rook['from']] = null;
            $pieces[$rook['to']] = $move->turn.'r';
        }

        return [
            'pieces' => $pieces, 'turn' => $next, 'rook' => $rook,
            'captured' => $move->captured === null ? null : $next.$move->captured,
        ];
    }

    private function remember(Chess $position): void
    {
        $key = $this->positionKey($position);
        $this->repetitions[$key] = ($this->repetitions[$key] ?? 0) + 1;
    }

    private function positionKey(Chess $position): string
    {
        [$board, $turn, $castling, $enPassant] = explode(' ', $position->fen());
        if ($enPassant !== '-') {
            foreach ($position->moves() as $move) {
                if ($move->flags & Move::BITS['EP_CAPTURE']) {
                    return hash('sha256', "{$board} {$turn} {$castling} {$enPassant}");
                }
            }
        }

        return hash('sha256', "{$board} {$turn} {$castling} -");
    }

    /** @return ?Movement */
    private function castleRook(Move $move): ?array
    {
        $rank = $move->from[1];

        return match (true) {
            (bool) ($move->flags & Move::BITS['KSIDE_CASTLE']) => ['from' => 'h'.$rank, 'to' => 'f'.$rank],
            (bool) ($move->flags & Move::BITS['QSIDE_CASTLE']) => ['from' => 'a'.$rank, 'to' => 'd'.$rank],
            default => null,
        };
    }

    private static function opposite(string $color): string
    {
        return $color === 'w' ? 'b' : 'w';
    }
}

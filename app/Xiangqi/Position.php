<?php

namespace App\Xiangqi;

final class Position
{
    private const FILES = 'abcdefghi';

    public const INITIAL = 'RNEAKAENR'
        .'.........'
        .'.C.....C.'
        .'P.P.P.P.P'
        .'.........'
        .'.........'
        .'p.p.p.p.p'
        .'.c.....c.'
        .'.........'
        .'rneakaenr';

    private const STEPS = [[1, 0], [-1, 0], [0, 1], [0, -1]];

    private const DIAGONALS = [[1, 1], [-1, 1], [1, -1], [-1, -1]];

    private const HORSES = [[1, 2], [-1, 2], [1, -2], [-1, -2], [2, 1], [-2, 1], [2, -1], [-2, -1]];

    public function __construct(public readonly string $board = self::INITIAL, public readonly string $turn = 'w') {}

    public static function index(string $square): int
    {
        return 9 * (int) $square[1] + (ord($square[0]) - ord('a'));
    }

    public static function square(int $index): string
    {
        return self::FILES[$index % 9].intdiv($index, 9);
    }

    public static function side(string $piece): string
    {
        return ctype_upper($piece) ? 'w' : 'b';
    }

    public static function opponent(string $color): string
    {
        return $color === 'w' ? 'b' : 'w';
    }

    public function move(int $from, int $to): self
    {
        $board = $this->board;
        $board[$to] = $board[$from];
        $board[$from] = '.';

        return new self($board, self::opponent($this->turn));
    }

    public function fen(): string
    {
        $ranks = array_reverse(str_split(strtr($this->board, 'Ee', 'Bb'), 9));

        return preg_replace_callback('/\.+/', fn (array $empty): string => (string) strlen($empty[0]), implode('/', $ranks))
            .' '.$this->turn.' - - 0 1';
    }

    public function check(): ?string
    {
        $king = strpos($this->board, $this->turn === 'w' ? 'K' : 'k');

        return $king !== false && $this->attacked($king, $this->turn) ? self::square($king) : null;
    }

    /** @return list<array{int, int}> */
    public function legalMoves(): array
    {
        $moves = [];
        $king = strpos($this->board, $this->turn === 'w' ? 'K' : 'k');
        if ($king === false) {
            return [];
        }

        for ($from = 0; $from < 90; $from++) {
            $piece = $this->board[$from];
            if ($piece === '.' || self::side($piece) !== $this->turn) {
                continue;
            }

            foreach ($this->targets($from, $piece) as $to) {
                $destination = $this->board[$to];
                if ($destination !== '.' && (self::side($destination) === $this->turn || strtolower($destination) === 'k')) {
                    continue;
                }

                $next = $this->move($from, $to);
                if (! $next->attacked($from === $king ? $to : $king, $this->turn)) {
                    $moves[] = [$from, $to];
                }
            }
        }

        return $moves;
    }

    private function attacked(int $king, string $color): bool
    {
        $enemyKing = $color === 'w' ? 'k' : 'K';
        for ($from = 0; $from < 90; $from++) {
            $piece = $this->board[$from];
            if ($piece === '.' || self::side($piece) === $color) {
                continue;
            }
            if ($piece === $enemyKing && $from % 9 === $king % 9) {
                $between = min($from, $king) + 9;
                $end = max($from, $king);
                while ($between < $end && $this->board[$between] === '.') {
                    $between += 9;
                }
                if ($between === $end) {
                    return true;
                }
            }
            if (in_array($king, $this->targets($from, $piece), true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function targets(int $from, string $piece): array
    {
        $file = $from % 9;
        $rank = intdiv($from, 9);
        $kind = strtolower($piece);
        $red = self::side($piece) === 'w';
        $acrossRiver = $red ? $rank >= 5 : $rank <= 4;

        if ($kind === 'r' || $kind === 'c') {
            return $this->rays($file, $rank, $kind === 'c');
        }

        $steps = match ($kind) {
            'k' => self::STEPS,
            'a' => self::DIAGONALS,
            'e' => [[2, 2], [-2, 2], [2, -2], [-2, -2]],
            'n' => self::HORSES,
            'p' => $acrossRiver ? [[0, $red ? 1 : -1], [1, 0], [-1, 0]] : [[0, $red ? 1 : -1]],
            default => [],
        };
        $targets = [];
        foreach ($steps as [$dx, $dy]) {
            $x = $file + $dx;
            $y = $rank + $dy;
            if (! self::inside($x, $y)) {
                continue;
            }
            if (($kind === 'k' || $kind === 'a')
                && ($x < 3 || $x > 5 || ($red ? $y > 2 : $y < 7))) {
                continue;
            }
            if ($kind === 'e'
                && (($red ? $y >= 5 : $y <= 4) || $this->board[$from + intdiv($dy, 2) * 9 + intdiv($dx, 2)] !== '.')) {
                continue;
            }
            if ($kind === 'n' && $this->board[$from + intdiv($dy, 2) * 9 + intdiv($dx, 2)] !== '.') {
                continue;
            }
            $targets[] = $y * 9 + $x;
        }

        return $targets;
    }

    /** @return list<int> */
    private function rays(int $file, int $rank, bool $cannon): array
    {
        $targets = [];
        foreach (self::STEPS as [$dx, $dy]) {
            $screen = false;
            for ($x = $file + $dx, $y = $rank + $dy; self::inside($x, $y); $x += $dx, $y += $dy) {
                $to = $y * 9 + $x;
                $occupied = $this->board[$to] !== '.';

                if ($cannon && ! $screen && $occupied) {
                    $screen = true;

                    continue;
                }
                if (! $screen || $occupied) {
                    $targets[] = $to;
                }
                if ($occupied) {
                    break;
                }
            }
        }

        return $targets;
    }

    private static function inside(int $file, int $rank): bool
    {
        return $file >= 0 && $file < 9 && $rank >= 0 && $rank < 10;
    }
}

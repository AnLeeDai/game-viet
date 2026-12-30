import type { ComponentType, CSSProperties, KeyboardEvent } from 'react';
import {
    lazy,
    Suspense,
    useCallback,
    useEffect,
    useRef,
    useState,
} from 'react';
import { sceneBackdrop } from '@/components/arcade/scene-backdrop';
import type { BoardSceneProps } from './board-3d';
import type { GraphicsPreferences } from './graphics-preferences';
import { colorNames, pieceNames } from './types';
import type { Color, Frame, Piece, PieceKind } from './types';

const coordinates = ['8', '7', '6', '5', '4', '3', '2', '1'].flatMap((rank) =>
    ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'].map((file) => file + rank),
);
const reversed = [...coordinates].reverse();
function UnavailableScene({ onUnavailable }: { onUnavailable: () => void }) {
    useEffect(() => onUnavailable(), [onUnavailable]);
    return null;
}

const BoardScene = lazy<ComponentType<BoardSceneProps>>(() =>
    import('./board-3d').catch(() => ({ default: UnavailableScene })),
);
export type BoardProps = {
    frame: Frame;
    orientation: Color;
    selected: string | null;
    selectable: ReadonlySet<string>;
    targets: ReadonlySet<string>;
    animate: boolean;
    graphics: GraphicsPreferences;
    onSelect: (square: string) => void;
    onDropMove: (from: string, to: string) => void;
};

export function ChessPiece({ piece }: { piece: Piece }) {
    return (
        <span
            className="chess-glyph"
            data-color={piece[0]}
            data-kind={piece[1]}
            aria-hidden="true"
        />
    );
}

export function ChessBoard({
    frame,
    orientation,
    selected,
    selectable,
    targets,
    animate,
    graphics,
    onSelect,
    onDropMove,
}: BoardProps) {
    const squares = orientation === 'w' ? coordinates : reversed;
    const buttons = useRef<Record<string, HTMLButtonElement>>({});
    const dragged = useRef<string | null>(null);
    const [focused, setFocused] = useState('e2');
    const [projection, setProjection] = useState<{
        key: string;
        matrix: string;
    }>();
    const [unavailable, setUnavailable] = useState<string>();
    const sceneKey = graphics.detail;
    const updateProjection = useCallback(
        (matrix: string) => setProjection({ key: sceneKey, matrix }),
        [sceneKey],
    );
    const handleUnavailable = useCallback(() => {
        setProjection(undefined);
        setUnavailable(sceneKey);
    }, [sceneKey]);
    const requested = graphics.view === '3d';
    const showScene = requested && unavailable !== sceneKey;
    const projected = showScene && projection?.key === sceneKey;

    function moveFocus(event: KeyboardEvent, index: number) {
        const column = index % 8;
        let next = index;
        switch (event.key) {
            case 'ArrowLeft':
                next -= column > 0 ? 1 : 0;
                break;
            case 'ArrowRight':
                next += column < 7 ? 1 : 0;
                break;
            case 'ArrowUp':
                next = Math.max(0, index - 8);
                break;
            case 'ArrowDown':
                next = Math.min(63, index + 8);
                break;
            default:
                return;
        }
        event.preventDefault();
        const square = squares[next];
        if (square) buttons.current[square]?.focus();
    }

    return (
        <>
            <div
                className="chess-stage"
                data-board={graphics.board}
                data-detail={graphics.detail}
                data-projected={projected || undefined}
                style={
                    {
                        '--chess-backdrop': sceneBackdrop(graphics.backdrop),
                    } as CSSProperties
                }
            >
                {showScene && (
                    <Suspense fallback={null}>
                        <BoardScene
                            key={sceneKey}
                            frame={frame}
                            orientation={orientation}
                            animate={animate}
                            graphics={graphics}
                            onProjection={updateProjection}
                            onUnavailable={handleUnavailable}
                        />
                    </Suspense>
                )}
                <div
                    className="chess-board"
                    style={
                        projected ? { transform: projection.matrix } : undefined
                    }
                    role="group"
                    aria-label="Bàn cờ vua. Dùng phím mũi tên để di chuyển giữa các ô."
                >
                    {squares.map((square, index) => {
                        const piece = frame.pieces[square];
                        const row = Math.floor(index / 8);
                        const column = index % 8;
                        const last = frame.lastMove;
                        const origin = animate
                            ? last?.to === square
                                ? last.from
                                : last?.rook?.to === square
                                  ? last.rook.from
                                  : undefined
                            : undefined;
                        const fromIndex = origin ? squares.indexOf(origin) : -1;
                        const motion =
                            fromIndex >= 0
                                ? ({
                                      '--chess-shift-x': `${((fromIndex % 8) - column) * 100}%`,
                                      '--chess-shift-y': `${(Math.floor(fromIndex / 8) - row) * 100}%`,
                                  } as CSSProperties)
                                : undefined;
                        const label = piece
                            ? `${square}, ${pieceNames[piece[1] as PieceKind]} ${colorNames[piece[0] as Color].toLowerCase()}`
                            : `${square}, ô trống`;
                        const target = targets.has(square);

                        return (
                            <button
                                key={square}
                                type="button"
                                className="chess-square"
                                ref={(element) => {
                                    if (element)
                                        buttons.current[square] = element;
                                    else delete buttons.current[square];
                                }}
                                aria-label={
                                    target ? `${label}, có thể đi đến` : label
                                }
                                aria-pressed={square === selected}
                                tabIndex={square === focused ? 0 : -1}
                                data-square={square}
                                data-dark={
                                    (row + column) % 2 === 1 || undefined
                                }
                                data-selected={square === selected || undefined}
                                data-last={
                                    square === last?.from ||
                                    square === last?.to ||
                                    undefined
                                }
                                data-checked={
                                    square === frame.check || undefined
                                }
                                data-target={target || undefined}
                                data-capture={(target && !!piece) || undefined}
                                draggable={selectable.has(square)}
                                onClick={() => onSelect(square)}
                                onFocus={() => setFocused(square)}
                                onKeyDown={(event) => moveFocus(event, index)}
                                onDragStart={(event) => {
                                    dragged.current = square;
                                    event.dataTransfer.effectAllowed = 'move';
                                    event.dataTransfer.setData(
                                        'text/plain',
                                        square,
                                    );
                                }}
                                onDragEnd={() => {
                                    dragged.current = null;
                                }}
                                onDragOver={(event) => {
                                    if (dragged.current) event.preventDefault();
                                }}
                                onDrop={(event) => {
                                    event.preventDefault();
                                    const from = dragged.current;
                                    dragged.current = null;
                                    if (from) onDropMove(from, square);
                                }}
                            >
                                {column === 0 && (
                                    <span
                                        aria-hidden="true"
                                        className="chess-rank"
                                    >
                                        {square[1]}
                                    </span>
                                )}
                                {row === 7 && (
                                    <span
                                        aria-hidden="true"
                                        className="chess-file"
                                    >
                                        {square[0]}
                                    </span>
                                )}
                                {piece && (
                                    <span
                                        key={
                                            motion
                                                ? `${frame.ply}:${square}`
                                                : piece
                                        }
                                        className="chess-piece"
                                        data-motion={motion ? '' : undefined}
                                        style={motion}
                                    >
                                        <ChessPiece piece={piece} />
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
            </div>
            {requested && !projected && (
                <p className="chess-fallback" role="status">
                    {unavailable === sceneKey
                        ? 'Thiết bị đang hiển thị bàn cờ 2D.'
                        : 'Đang tải phối cảnh 3D…'}
                </p>
            )}
        </>
    );
}

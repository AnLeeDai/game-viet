import { useRef, useState } from 'react';
import type { CSSProperties, KeyboardEvent } from 'react';
import { sceneBackdrop } from '@/components/arcade/scene-backdrop';
import type { BoardProps } from '@/components/chess/board';
import { xiangqiColors, XiangqiPiece, xiangqiPieces } from './piece';

const files = 'abcdefghi'.split('');
const coordinates = Array.from({ length: 10 }, (_, row) =>
    files.map((file) => file + (9 - row)),
).flat();
const reversed = [...coordinates].reverse();

export function XiangqiBoard({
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
    const buttons = useRef<Record<string, HTMLButtonElement | null>>({});
    const dragged = useRef<string | null>(null);
    const [focused, setFocused] = useState('e3');

    function moveFocus(event: KeyboardEvent, index: number) {
        let next = index;
        switch (event.key) {
            case 'ArrowLeft':
                if (index % 9 > 0) next -= 1;
                break;
            case 'ArrowRight':
                if (index % 9 < 8) next += 1;
                break;
            case 'ArrowUp':
                if (index >= 9) next -= 9;
                break;
            case 'ArrowDown':
                if (index < 81) next += 9;
                break;
            default:
                return;
        }
        event.preventDefault();
        buttons.current[squares[next]]?.focus();
    }

    return (
        <div
            className="chess-stage xiangqi-stage"
            data-board={graphics.board}
            data-backdrop={graphics.backdrop}
            data-view={graphics.view}
            data-detail={graphics.detail}
            data-camera={graphics.camera}
            style={
                {
                    '--arcade-scene': sceneBackdrop(graphics.backdrop),
                } as CSSProperties
            }
        >
            <div className="xiangqi-surface">
                <div className="xiangqi-lattice" aria-hidden="true">
                    <div className="xiangqi-half" />
                    <div className="xiangqi-river" lang="zh-Hant">
                        <span>楚河</span>
                        <span>漢界</span>
                    </div>
                    <div className="xiangqi-half" />
                    <i className="xiangqi-palace" />
                    <i className="xiangqi-palace" />
                </div>
                <div
                    className="xiangqi-points"
                    role="group"
                    aria-label="Bàn cờ tướng. Dùng phím mũi tên để di chuyển giữa các giao điểm."
                >
                    {squares.map((square, index) => {
                        const piece = frame.pieces[square];
                        const color = piece?.startsWith('w') ? 'w' : 'b';
                        const kind = piece?.[1] as keyof typeof xiangqiPieces;
                        const last = frame.lastMove;
                        const origin =
                            animate && last?.to === square
                                ? squares.indexOf(last.from)
                                : -1;
                        const isSelected = selected === square;
                        const isTarget = targets.has(square);

                        return (
                            <button
                                key={square}
                                ref={(button) => {
                                    buttons.current[square] = button;
                                }}
                                className="xiangqi-point"
                                type="button"
                                tabIndex={focused === square ? 0 : -1}
                                aria-label={
                                    piece
                                        ? `${square}, ${xiangqiPieces[kind].name} ${xiangqiColors[color].toLowerCase()}`
                                        : `${square}, trống`
                                }
                                aria-pressed={isSelected}
                                data-point={square}
                                data-last={
                                    last?.from === square ||
                                    last?.to === square ||
                                    undefined
                                }
                                data-target={isTarget || undefined}
                                data-capture={
                                    (isTarget && Boolean(piece)) || undefined
                                }
                                data-checked={
                                    frame.check === square || undefined
                                }
                                data-selectable={
                                    selectable.has(square) || undefined
                                }
                                onFocus={() => setFocused(square)}
                                onClick={() => onSelect(square)}
                                onKeyDown={(event) => moveFocus(event, index)}
                                onDragOver={(event) => {
                                    if (dragged.current && isTarget) {
                                        event.preventDefault();
                                        event.dataTransfer.dropEffect = 'move';
                                    }
                                }}
                                onDrop={(event) => {
                                    event.preventDefault();
                                    const from = dragged.current;
                                    dragged.current = null;
                                    if (from && isTarget)
                                        onDropMove(from, square);
                                }}
                            >
                                {piece && (
                                    <span
                                        className="xiangqi-disc"
                                        data-motion={origin >= 0 || undefined}
                                        style={
                                            origin >= 0
                                                ? ({
                                                      '--xiangqi-dx': `${((origin % 9) - (index % 9)) * 122}%`,
                                                      '--xiangqi-dy': `${(Math.floor(origin / 9) - Math.floor(index / 9)) * 122}%`,
                                                  } as CSSProperties)
                                                : undefined
                                        }
                                        draggable={selectable.has(square)}
                                        onDragStart={(event) => {
                                            dragged.current = square;
                                            if (!isSelected) onSelect(square);
                                            event.dataTransfer.effectAllowed =
                                                'move';
                                            event.dataTransfer.setData(
                                                'text/plain',
                                                square,
                                            );
                                        }}
                                        onDragEnd={() => {
                                            dragged.current = null;
                                        }}
                                    >
                                        <XiangqiPiece piece={piece} />
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}

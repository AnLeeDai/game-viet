import type { CSSProperties, PointerEvent } from 'react';
import {
    useCallback,
    useEffect,
    useEffectEvent,
    useRef,
    useState,
} from 'react';
import { sceneBackdrop } from '@/components/arcade/scene-backdrop';
import type { GraphicsPreferences } from '@/components/chess/graphics-preferences';
import { BallSurface } from './ball-surface';
import type { BallPose, Orientation } from './rolling';
import { upright } from './rolling';
import type { Ball, Point, ShotAim } from './types';

const pockets: Point[] = [
    [0, 0],
    [500, 0],
    [1000, 0],
    [0, 500],
    [500, 500],
    [1000, 500],
];

function pointStyle(x: number, y: number): CSSProperties {
    return { left: `${x / 10}%`, top: `${y / 5}%` };
}

function guideLength([x, y]: Point, angle: number, balls: Ball[]) {
    const direction = (angle * Math.PI) / 180;
    const dx = Math.cos(direction);
    const dy = Math.sin(direction);
    const horizontal =
        Math.abs(dx) > 0.0001 ? ((dx > 0 ? 989 : 11) - x) / dx : Infinity;
    const vertical =
        Math.abs(dy) > 0.0001 ? ((dy > 0 ? 489 : 11) - y) / dy : Infinity;
    let distance = Math.min(horizontal, vertical);

    for (const [number, ballX, ballY] of balls) {
        if (number === 0) continue;
        const ox = ballX - x;
        const oy = ballY - y;
        const along = ox * dx + oy * dy;
        const across = ox * dy - oy * dx;
        if (along <= 0 || Math.abs(across) >= 22) continue;
        distance = Math.min(distance, along - Math.sqrt(22 ** 2 - across ** 2));
    }

    return Math.max(0, distance - 12) / 10;
}

export function PoolBall({
    number,
    x,
    y,
    ghost = false,
    orientation,
    drop,
}: {
    number: number;
    x?: number;
    y?: number;
    ghost?: boolean;
    orientation?: Orientation;
    drop?: number;
}) {
    return (
        <span
            className="pool-ball"
            data-ball={number}
            data-stripe={number > 8 || undefined}
            data-ghost={ghost || undefined}
            style={
                x !== undefined && y !== undefined
                    ? ({
                          ...pointStyle(x, y),
                          '--pool-ball-scale':
                              drop === undefined ? 1 : 1 - drop * 0.65,
                          opacity: drop === undefined ? undefined : 1 - drop,
                      } as CSSProperties)
                    : undefined
            }
            aria-label={number === 0 ? 'Bi cái' : `Bi ${number}`}
        >
            {number > 0 && <span className="pool-ball-number">{number}</span>}
            {orientation && (
                <BallSurface number={number} orientation={orientation} />
            )}
        </span>
    );
}

type TablePointer = {
    id: number;
    surface: HTMLDivElement;
    start: Point;
    placing: boolean;
    startOnTable: Point;
    threshold: number;
    fullPull: number;
    dragged: boolean;
};

function tablePoint(
    surface: HTMLDivElement,
    event: { clientX: number; clientY: number },
): Point {
    // Read the projected corners so mouse and touch coordinates work with any camera.
    const [origin, right, bottom] = Array.from(surface.children)
        .slice(0, 3)
        .map((corner) => corner.getBoundingClientRect());
    const ax = right.x - origin.x,
        ay = right.y - origin.y;
    const bx = bottom.x - origin.x,
        by = bottom.y - origin.y;
    const x = event.clientX - origin.x,
        y = event.clientY - origin.y;
    const determinant = ax * by - ay * bx;
    return [
        ((x * by - y * bx) / determinant) * 1000,
        ((ax * y - ay * x) / determinant) * 500,
    ];
}

function pullShot(pointer: TablePointer, x: number, y: number): ShotAim | null {
    const distance = Math.hypot(pointer.start[0] - x, pointer.start[1] - y);
    if (distance < pointer.threshold) return null;
    const pull =
        (distance - pointer.threshold) / (pointer.fullPull - pointer.threshold);
    const [tableX, tableY] = tablePoint(pointer.surface, {
        clientX: x,
        clientY: y,
    });
    const [fromX, fromY] = pointer.startOnTable;
    return {
        angle:
            Math.round(
                (Math.atan2(fromY - tableY, fromX - tableX) * 1800) / Math.PI,
            ) / 10,
        power: Math.min(100, 1 + Math.round(pull * 99)),
    };
}

function placementPoint([x, y]: Point): Point {
    return [Math.min(989, Math.max(11, x)), Math.min(489, Math.max(11, y))];
}

export function PoolTable({
    balls,
    angle,
    power,
    aiming,
    placement,
    placing,
    horizontal,
    graphics,
    poses,
    onAim,
    onPlace,
    onPullShot,
}: {
    balls: Ball[];
    angle: number;
    power: number;
    aiming: boolean;
    placement: Point | null;
    placing: boolean;
    horizontal: boolean;
    graphics: GraphicsPreferences;
    poses?: BallPose[];
    onAim: (point: Point) => void;
    onPlace: (point: Point) => void;
    onPullShot: (shot: ShotAim) => void;
}) {
    const pointer = useRef<TablePointer | null>(null);
    const [pull, setPull] = useState<ShotAim | null>(null);
    const [positionPreview, setPositionPreview] = useState<Point | null>(null);
    const aim = aiming && !placing ? pull : null;
    const activePlacement = placing
        ? (positionPreview ?? placement)
        : placement;
    const cue = balls.find(([number]) => number === 0);
    const origin =
        activePlacement ?? (cue ? ([cue[1], cue[2]] as Point) : null);
    const cueAngle = aim?.angle ?? angle;
    const cueDraw = aim ? 1.45 + aim.power * 0.085 : 1.4 + power / 78;

    const resetPointer = useCallback(() => {
        const current = pointer.current;
        if (!current) return;
        pointer.current = null;
        setPull(null);
        setPositionPreview(null);
        if (current.surface.hasPointerCapture(current.id)) {
            current.surface.releasePointerCapture(current.id);
        }
    }, []);

    function beginPointer(event: PointerEvent<HTMLDivElement>) {
        if (
            !aiming ||
            !event.isPrimary ||
            event.button !== 0 ||
            pointer.current
        )
            return;
        const surface = event.currentTarget;
        pointer.current = {
            id: event.pointerId,
            surface,
            start: [event.clientX, event.clientY],
            placing,
            startOnTable: tablePoint(surface, event),
            threshold: event.pointerType === 'touch' ? 12 : 7,
            fullPull: Math.min(
                event.pointerType === 'touch' ? 115 : 170,
                Math.max(56, surface.offsetWidth * 0.22),
            ),
            dragged: false,
        };
        surface.setPointerCapture(event.pointerId);
        if (placing)
            setPositionPreview(placementPoint(tablePoint(surface, event)));
    }

    const movePointer = useEffectEvent((event: globalThis.PointerEvent) => {
        const current = pointer.current;
        if (
            !aiming ||
            !current ||
            event.pointerId !== current.id ||
            current.placing !== placing
        )
            return;
        if (event.pointerType === 'mouse' && !(event.buttons & 1)) {
            resetPointer();
            return;
        }
        if (placing) {
            setPositionPreview(
                placementPoint(tablePoint(current.surface, event)),
            );
            return;
        }
        const preview = pullShot(current, event.clientX, event.clientY);
        if (preview) current.dragged = true;
        setPull(preview);
    });

    const releasePointer = useEffectEvent((event: globalThis.PointerEvent) => {
        const current = pointer.current;
        if (!current || event.pointerId !== current.id) return;
        resetPointer();
        if (!aiming || current.placing !== placing) return;

        const point = tablePoint(current.surface, event);
        const [x, y] = point;
        const overFelt = x >= 0 && x <= 1000 && y >= 0 && y <= 500;
        if (placing) {
            if (overFelt) onPlace(placementPoint(point));
            return;
        }

        const shot = pullShot(current, event.clientX, event.clientY);
        if (shot) onPullShot(shot);
        else if (!current.dragged && overFelt) onAim(point);
    });

    useEffect(() => {
        if (!aiming || (pointer.current && pointer.current.placing !== placing))
            resetPointer();
        if (!aiming) return;

        function cancelKey(event: KeyboardEvent) {
            if (event.key === 'Escape' && pointer.current) {
                event.preventDefault();
                resetPointer();
            }
        }
        function cancelTouch(event: globalThis.PointerEvent) {
            if (event.pointerType === 'touch' && !event.isPrimary)
                resetPointer();
        }
        function cancelEvent(event: globalThis.PointerEvent) {
            if (event.pointerId === pointer.current?.id) resetPointer();
        }
        function move(event: globalThis.PointerEvent) {
            movePointer(event);
        }
        function release(event: globalThis.PointerEvent) {
            releasePointer(event);
        }

        window.addEventListener('keydown', cancelKey);
        window.addEventListener('blur', resetPointer);
        window.addEventListener('resize', resetPointer);
        window.addEventListener('pointerdown', cancelTouch);
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', release);
        window.addEventListener('pointercancel', cancelEvent);
        return () => {
            window.removeEventListener('keydown', cancelKey);
            window.removeEventListener('blur', resetPointer);
            window.removeEventListener('resize', resetPointer);
            window.removeEventListener('pointerdown', cancelTouch);
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', release);
            window.removeEventListener('pointercancel', cancelEvent);
        };
    }, [aiming, placing, resetPointer]);

    useEffect(() => {
        resetPointer();
    }, [horizontal, graphics.view, graphics.camera, resetPointer]);

    return (
        <div
            className="pool-stage"
            data-view={graphics.view}
            data-board={graphics.board}
            data-pieces={graphics.pieces}
            data-camera={graphics.camera}
            data-detail={graphics.detail}
            style={
                {
                    '--arcade-scene': sceneBackdrop(graphics.backdrop),
                } as CSSProperties
            }
        >
            <div
                className="pool-table"
                data-aiming={aiming || undefined}
                data-placing={placing || undefined}
                data-horizontal={horizontal || undefined}
            >
                <div className="pool-felt-frame">
                    <div
                        className="pool-felt"
                        role="img"
                        aria-label={`Bàn bi-a. Còn ${balls.filter(([number]) => number > 0).length} bi mục tiêu.`}
                        data-pulling={Boolean(aim) || undefined}
                        onPointerDown={beginPointer}
                        onPointerMove={(event) => {
                            if (
                                aiming &&
                                !placing &&
                                !pointer.current &&
                                event.pointerType === 'mouse' &&
                                event.buttons === 0
                            ) {
                                onAim(tablePoint(event.currentTarget, event));
                            }
                        }}
                        onContextMenu={(event) => {
                            if (pointer.current) event.preventDefault();
                        }}
                    >
                        <i className="pool-plane-corner" aria-hidden="true" />
                        <i className="pool-plane-corner" aria-hidden="true" />
                        <i className="pool-plane-corner" aria-hidden="true" />
                        <div className="pool-head-line" aria-hidden="true" />
                        <i className="pool-spot" style={pointStyle(735, 250)} />
                        {pockets.map(([x, y]) => (
                            <i
                                className="pool-pocket"
                                key={`${x}-${y}`}
                                style={pointStyle(x, y)}
                            />
                        ))}
                        {aiming && origin && !placing && (
                            <div
                                className="pool-aim"
                                style={
                                    {
                                        ...pointStyle(...origin),
                                        '--pool-angle': `${cueAngle}deg`,
                                        '--pool-guide-length': `${guideLength(origin, cueAngle, balls)}cqw`,
                                        '--pool-draw': `${cueDraw}cqw`,
                                    } as CSSProperties
                                }
                                aria-hidden="true"
                            >
                                <div className="pool-guide" />
                                <div className="pool-cue" />
                            </div>
                        )}
                        {(
                            poses ??
                            balls.map((ball): BallPose => ({
                                ball,
                                orientation: upright,
                            }))
                        ).map(({ ball: [number, x, y], orientation, drop }) => (
                            <PoolBall
                                key={number}
                                number={number}
                                x={x}
                                y={y}
                                orientation={orientation}
                                drop={drop}
                            />
                        ))}
                        {activePlacement && (
                            <PoolBall
                                number={0}
                                x={activePlacement[0]}
                                y={activePlacement[1]}
                                ghost={placing}
                                orientation={upright}
                            />
                        )}
                    </div>
                    {aim && (
                        <div className="pool-pull-meter" aria-hidden="true">
                            <div className="pool-pull-track">
                                <div
                                    className="pool-pull-fill"
                                    style={{ width: `${aim.power}%` }}
                                />
                            </div>
                            <span>{aim.power}%</span>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

import { useEffect, useEffectEvent, useRef } from 'react';
import { createBoardScene } from './board-scene';
import type { GraphicsPreferences } from './graphics-preferences';
import type { Color, Frame } from './types';

export type BoardSceneProps = {
    frame: Frame;
    orientation: Color;
    animate: boolean;
    graphics: GraphicsPreferences;
    onProjection: (matrix: string) => void;
    onUnavailable: () => void;
};

export default function ChessBoard3D({
    frame,
    orientation,
    animate,
    graphics,
    onProjection,
    onUnavailable,
}: BoardSceneProps) {
    const host = useRef<HTMLDivElement>(null);
    const rendered = useRef<ReturnType<typeof createBoardScene>>(null);

    const setup = useEffectEvent((node: HTMLCanvasElement) => {
        const scene = createBoardScene(node, graphics);
        const matrix = scene.resize(
            Math.max(1, node.clientWidth),
            Math.max(1, node.clientHeight),
            false,
        );
        scene.setFrame(frame, orientation, false);
        project(matrix);
        return scene;
    });
    const project = useEffectEvent((matrix: string) => onProjection(matrix));
    const unavailable = useEffectEvent(() => onUnavailable());

    useEffect(() => {
        const container = host.current;
        if (!container) return;
        let dispose: (() => void) | undefined;
        const start = window.requestAnimationFrame(() => {
            const node = document.createElement('canvas');
            node.className = 'chess-canvas';
            container.appendChild(node);
            let scene: ReturnType<typeof createBoardScene>;
            try {
                scene = setup(node);
            } catch {
                node.remove();
                unavailable();
                return;
            }
            rendered.current = scene;
            let width = node.clientWidth;
            let height = node.clientHeight;
            const observer = new ResizeObserver(() => {
                if (
                    node.clientWidth &&
                    node.clientHeight &&
                    (node.clientWidth !== width || node.clientHeight !== height)
                ) {
                    width = node.clientWidth;
                    height = node.clientHeight;
                    project(scene.resize(width, height));
                }
            });
            const onLost = (event: Event) => {
                event.preventDefault();
                unavailable();
            };
            node.addEventListener('webglcontextlost', onLost);
            observer.observe(node);
            dispose = () => {
                node.removeEventListener('webglcontextlost', onLost);
                observer.disconnect();
                rendered.current = null;
                scene.dispose();
                node.remove();
            };
        });
        return () => {
            window.cancelAnimationFrame(start);
            dispose?.();
        };
    }, []);

    useEffect(() => {
        const scene = rendered.current;
        const node = host.current;
        if (!scene || !node) return;
        if (
            scene.updateSettings(graphics) &&
            node.clientWidth &&
            node.clientHeight
        ) {
            project(scene.resize(node.clientWidth, node.clientHeight, false));
        }
        scene.setFrame(frame, orientation, animate);
    }, [frame, orientation, animate, graphics]);

    return <div ref={host} className="chess-renderer" aria-hidden="true" />;
}

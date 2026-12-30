import {
    ACESFilmicToneMapping,
    BoxGeometry,
    CanvasTexture,
    CircleGeometry,
    Color,
    DirectionalLight,
    Group,
    HemisphereLight,
    InstancedMesh,
    Mesh,
    MeshBasicMaterial,
    MeshPhysicalMaterial,
    MeshStandardMaterial,
    Object3D,
    PCFShadowMap,
    PerspectiveCamera,
    PlaneGeometry,
    Scene,
    ShadowMaterial,
    SRGBColorSpace,
    Vector3,
    WebGLRenderer,
} from 'three';
import type { Material } from 'three';
import { createPieceModels, createPieceTrim } from './piece-models';
import type { GraphicsPreferences } from './graphics-preferences';
import type { Color as PieceColor, Frame, PieceKind } from './types';

const cameraHeights = { table: 41, classic: 51, tactical: 65 };

// Move the accessible HTML squares onto the exact surface projected by the camera.
function projection(camera: PerspectiveCamera, width: number, height: number) {
    const point = (x: number, z: number) => {
        const projected = new Vector3(x, 0, z).project(camera);
        return [
            ((projected.x + 1) * width) / 2,
            ((1 - projected.y) * height) / 2,
        ] as const;
    };
    const [x0, y0] = point(-4, -4);
    const [x1, y1] = point(4, -4);
    const [x2, y2] = point(4, 4);
    const [x3, y3] = point(-4, 4);
    const dx = x0 - x1 + x2 - x3;
    const dy = y0 - y1 + y2 - y3;
    const denominator = (x1 - x2) * (y3 - y2) - (x3 - x2) * (y1 - y2);
    const g = (dx * (y3 - y2) - (x3 - x2) * dy) / denominator;
    const h = ((x1 - x2) * dy - dx * (y1 - y2)) / denominator;

    return `matrix3d(${[
        (x1 - x0 + g * x1) / width,
        (y1 - y0 + g * y1) / width,
        0,
        g / width,
        (x3 - x0 + h * x3) / width,
        (y3 - y0 + h * y3) / width,
        0,
        h / width,
        0,
        0,
        1,
        0,
        x0,
        y0,
        0,
        1,
    ].join(',')})`;
}

function surfaceTexture(board: GraphicsPreferences['board']) {
    const texture = document.createElement('canvas');
    texture.width = texture.height = 128;
    const context = texture.getContext('2d')!;
    const pixels = context.createImageData(128, 128);
    for (let y = 0; y < 128; y += 1) {
        for (let x = 0; x < 128; x += 1) {
            const drift =
                Math.sin(x * 0.054) * 4 + Math.sin((x + y) * 0.084) * 2;
            const grain =
                Math.sin((y + drift) * 1.04) * 8 +
                Math.sin((y + drift) * 0.235) * 10;
            const veins =
                Math.pow(
                    Math.abs(Math.sin(x * 0.09 + y * 0.15 + drift * 0.45)),
                    19,
                ) * 25;
            const noise = ((x * 73 + y * 37 + x * y * 61) % 31) / 31;
            const sample =
                board === 'walnut'
                    ? 234 + grain
                    : 248 - veins * (board === 'marble' ? 1 : 0.47);
            const at = (y * 128 + x) * 4;
            pixels.data[at] =
                pixels.data[at + 1] =
                pixels.data[at + 2] =
                    sample - noise * 11;
            pixels.data[at + 3] = 255;
        }
    }
    context.putImageData(pixels, 0, 0);
    const map = new CanvasTexture(texture);
    map.colorSpace = SRGBColorSpace;
    return map;
}

function contactTexture() {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 64;
    const context = canvas.getContext('2d')!;
    const pixels = context.createImageData(64, 64);
    for (let y = 0; y < 64; y += 1) {
        for (let x = 0; x < 64; x += 1) {
            const at = (y * 64 + x) * 4;
            const distance = Math.hypot(x - 31.5, y - 31.5) / 32;
            pixels.data[at] = pixels.data[at + 1] = pixels.data[at + 2] = 255;
            pixels.data[at + 3] = 190 * Math.max(0, 1 - distance ** 2) ** 2;
        }
    }
    context.putImageData(pixels, 0, 0);
    return new CanvasTexture(canvas);
}

function cell(square: string, orientation: PieceColor) {
    const direction = orientation === 'w' ? 1 : -1;
    return {
        x: (square.charCodeAt(0) - 97 - 3.5) * direction,
        z: (4.5 - Number(square[1])) * direction,
    };
}

export function createBoardScene(
    canvas: HTMLCanvasElement,
    initial: GraphicsPreferences,
) {
    let options = initial;
    let styles = window.getComputedStyle(canvas);
    const skin = (key: string) =>
        new Color(styles.getPropertyValue(key).trim());
    const high = options.detail === 'high';
    const renderer = new WebGLRenderer({
        canvas,
        antialias: true,
        alpha: true,
        powerPreference: 'low-power',
    });
    renderer.setPixelRatio(
        Math.min(window.devicePixelRatio, high ? 1.8 : 1.35),
    );
    renderer.toneMapping = ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.13;
    renderer.shadowMap.enabled = high;
    renderer.shadowMap.type = PCFShadowMap;
    const scene = new Scene();
    const camera = new PerspectiveCamera(39, 1, 0.1, 52);
    function positionCamera(mode: GraphicsPreferences['camera']) {
        const angle = (cameraHeights[mode] * Math.PI) / 180;
        const distance = mode === 'table' ? 16 : 15.2;
        camera.position.set(
            0,
            Math.sin(angle) * distance,
            Math.cos(angle) * distance,
        );
        camera.lookAt(0, 0.2, 0);
    }
    positionCamera(options.camera);

    const cool = options.backdrop === 'moon';
    const ambient = new HemisphereLight(
        skin(cool ? '--palette-chess-moonlight' : '--palette-chess-white'),
        skin('--palette-chess-bounce'),
        2.05,
    );
    const key = new DirectionalLight(
        skin(cool ? '--palette-chess-moonlight' : '--palette-chess-sunlight'),
        3.2,
    );
    key.position.set(-3.9, 8.6, -1.7);
    key.castShadow = high;
    key.shadow.mapSize.set(1024, 1024);
    key.shadow.camera.left = key.shadow.camera.bottom = -6.7;
    key.shadow.camera.right = key.shadow.camera.top = 6.7;
    key.shadow.normalBias = 0.028;
    key.shadow.bias = -0.0002;
    const fill = new DirectionalLight(
        skin(cool ? '--palette-chess-sunlight' : '--palette-chess-moonlight'),
        1.15,
    );
    fill.position.set(6, 4, 5);
    scene.add(ambient, key, fill);

    const base = new Mesh(
        new BoxGeometry(8.68, 0.27, 8.68),
        new MeshPhysicalMaterial({
            color: skin('--chess-rim'),
            roughness: 0.4,
            clearcoat: 0.25,
        }),
    );
    base.position.y = -0.21;
    base.castShadow = high;
    const trim = new Mesh(
        new BoxGeometry(8.72, 0.038, 8.72),
        new MeshStandardMaterial({
            color: skin('--palette-chess-metal'),
            metalness: 0.46,
            roughness: 0.46,
        }),
    );
    trim.position.y = -0.094;
    const bezel = new Mesh(
        new BoxGeometry(8.57, 0.071, 8.57),
        new MeshStandardMaterial({
            color: skin('--chess-rim'),
            roughness: 0.5,
        }),
    );
    bezel.position.y = -0.068;
    scene.add(base, trim, bezel);

    if (high) {
        const floor = new Mesh(
            new PlaneGeometry(22, 22),
            new ShadowMaterial({ opacity: 0.34 }),
        );
        floor.position.y = -0.348;
        floor.rotation.x = -Math.PI / 2;
        floor.receiveShadow = true;
        scene.add(floor);
    }

    let texture = surfaceTexture(options.board);
    const tileGeometry = new BoxGeometry(0.994, 0.066, 0.994);
    const tiles = ['--chess-tile-light', '--chess-tile-dark'].map(
        (tone) =>
            new InstancedMesh(
                tileGeometry,
                new MeshPhysicalMaterial({
                    color: skin(tone),
                    map: texture,
                    roughness: options.board === 'marble' ? 0.36 : 0.54,
                    clearcoat: 0.19,
                }),
                32,
            ),
    );
    const index = [0, 0];
    const tilePosition = new Object3D();
    for (let row = 0; row < 8; row += 1) {
        for (let column = 0; column < 8; column += 1) {
            const dark = (row + column) % 2;
            tilePosition.position.set(column - 3.5, -0.033, row - 3.5);
            tilePosition.rotation.y =
                (((column * 11 + row * 7) % 4) * Math.PI) / 2;
            tilePosition.updateMatrix();
            tiles[dark].setMatrixAt(index[dark], tilePosition.matrix);
            tiles[dark].setColorAt(
                index[dark],
                new Color().setScalar(
                    0.93 + ((column * 37 + row * 71) % 11) * 0.007,
                ),
            );
            index[dark] += 1;
        }
    }
    for (const mesh of tiles) {
        mesh.receiveShadow = high;
        scene.add(mesh);
    }

    const models = createPieceModels(high ? 40 : 28);
    const band = createPieceTrim(28);
    const materials = ['--chess-piece-white', '--chess-piece-black'].map(
        (token) =>
            new MeshPhysicalMaterial({
                color: skin(token),
                roughness: options.pieces === 'alloy' ? 0.29 : 0.34,
                metalness: options.pieces === 'alloy' ? 0.43 : 0.06,
                clearcoat: options.pieces === 'jade' ? 0.8 : 0.32,
            }),
    );
    const accent = new MeshStandardMaterial({
        color: skin('--chess-piece-trim'),
        metalness: 0.37,
        roughness: 0.44,
    });
    const contactMap = contactTexture();
    const contactShape = new CircleGeometry(0.48, 24);
    const contactMaterial = new MeshBasicMaterial({
        map: contactMap,
        color: skin('--palette-chess-contact'),
        transparent: true,
        depthWrite: false,
        opacity: high ? 0.54 : 0.8,
    });
    const group = new Group();
    scene.add(group);
    let animation = 0;
    let viewportWidth = 0;
    let viewportHeight = 0;

    function render() {
        renderer.render(scene, camera);
    }

    return {
        resize(width: number, height: number, repaint = true) {
            if (viewportWidth !== width || viewportHeight !== height) {
                renderer.setSize(width, height, false);
                viewportWidth = width;
                viewportHeight = height;
            }
            camera.aspect = width / height;
            camera.updateProjectionMatrix();
            camera.updateMatrixWorld();
            if (repaint) render();
            return projection(camera, width, height);
        },
        updateSettings(next: GraphicsPreferences) {
            if (options === next) return false;
            styles = window.getComputedStyle(canvas);

            if (next.board !== options.board) {
                texture.dispose();
                texture = surfaceTexture(next.board);
                base.material.color.copy(skin('--chess-rim'));
                bezel.material.color.copy(base.material.color);
                tiles.forEach((tile, index) => {
                    tile.material.color.copy(
                        skin(
                            index === 0
                                ? '--chess-tile-light'
                                : '--chess-tile-dark',
                        ),
                    );
                    tile.material.map = texture;
                    tile.material.roughness =
                        next.board === 'marble' ? 0.36 : 0.54;
                });
            }
            if (next.pieces !== options.pieces) {
                materials.forEach((material, index) => {
                    material.color.copy(
                        skin(
                            index === 0
                                ? '--chess-piece-white'
                                : '--chess-piece-black',
                        ),
                    );
                    material.roughness = next.pieces === 'alloy' ? 0.29 : 0.34;
                    material.metalness = next.pieces === 'alloy' ? 0.43 : 0.06;
                    material.clearcoat = next.pieces === 'jade' ? 0.8 : 0.32;
                });
                accent.color.copy(skin('--chess-piece-trim'));
            }
            if (next.backdrop !== options.backdrop) {
                const moonlight = next.backdrop === 'moon';
                ambient.color.copy(
                    skin(
                        moonlight
                            ? '--palette-chess-moonlight'
                            : '--palette-chess-white',
                    ),
                );
                key.color.copy(
                    skin(
                        moonlight
                            ? '--palette-chess-moonlight'
                            : '--palette-chess-sunlight',
                    ),
                );
                fill.color.copy(
                    skin(
                        moonlight
                            ? '--palette-chess-sunlight'
                            : '--palette-chess-moonlight',
                    ),
                );
            }
            if (next.camera !== options.camera) positionCamera(next.camera);
            options = next;
            return true;
        },
        setFrame(frame: Frame, orientation: PieceColor, animate: boolean) {
            window.cancelAnimationFrame(animation);
            group.clear();
            const animated: {
                part: Group;
                from: ReturnType<typeof cell>;
                to: ReturnType<typeof cell>;
            }[] = [];
            for (const [square, piece] of Object.entries(frame.pieces)) {
                if (!piece) continue;
                const kind = piece[1] as PieceKind;
                const object = new Group();
                const body = new Mesh(
                    models[kind],
                    materials[piece[0] === 'w' ? 0 : 1],
                );
                body.castShadow = high;
                body.receiveShadow = high;
                const inlay = new Mesh(band, accent);
                const scale =
                    options.pieces === 'jade'
                        ? 1.075
                        : options.pieces === 'alloy'
                          ? 0.95
                          : 1;
                body.scale.set(scale, 1, scale);
                inlay.scale.copy(body.scale);
                if (options.pieces === 'alloy') body.scale.y = 1.09;
                const contact = new Mesh(contactShape, contactMaterial);
                contact.rotation.x = -Math.PI / 2;
                contact.position.y = 0.006;
                object.add(contact, body, inlay);
                const to = cell(square, orientation);
                object.position.set(to.x, 0.01, to.z);
                group.add(object);

                const last = frame.lastMove;
                const origin =
                    animate && last?.to === square
                        ? last.from
                        : animate && last?.rook?.to === square
                          ? last.rook.from
                          : undefined;
                if (origin)
                    animated.push({
                        part: object,
                        from: cell(origin, orientation),
                        to,
                    });
            }

            if (!animated.length) {
                render();
                return;
            }

            const start = performance.now();
            const tick = (time: number) => {
                const step = Math.min(1, (time - start) / 205);
                const eased = 1 - (1 - step) ** 3;
                for (const { part, from, to } of animated) {
                    part.position.x = from.x + (to.x - from.x) * eased;
                    part.position.z = from.z + (to.z - from.z) * eased;
                }
                render();
                if (step < 1) animation = window.requestAnimationFrame(tick);
            };
            tick(start);
        },
        dispose() {
            window.cancelAnimationFrame(animation);
            texture.dispose();
            contactMap.dispose();
            const geometries = new Set([
                tileGeometry,
                band,
                contactShape,
                ...Object.values(models),
            ]);
            const sceneMaterials = new Set<Material>([
                ...materials,
                accent,
                contactMaterial,
            ]);
            scene.traverse((object) => {
                if (!(object instanceof Mesh)) return;
                geometries.add(object.geometry);
                for (const material of Array.isArray(object.material)
                    ? object.material
                    : [object.material]) {
                    sceneMaterials.add(material);
                }
            });
            for (const geometry of geometries) geometry.dispose();
            for (const material of sceneMaterials) material.dispose();
            key.shadow.dispose();
            renderer.dispose();
            renderer.forceContextLoss();
        },
    };
}

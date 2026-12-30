import {
    BoxGeometry,
    ExtrudeGeometry,
    LatheGeometry,
    Shape,
    SphereGeometry,
    Vector2,
} from 'three';
import type { BufferGeometry } from 'three';
import { mergeGeometries } from 'three/addons/utils/BufferGeometryUtils.js';
import type { PieceKind } from './types';

type Profile = readonly (readonly [number, number])[];

const base: Profile = [
    [0, 0],
    [0.27, 0],
    [0.323, 0.035],
    [0.33, 0.075],
    [0.31, 0.121],
    [0.28, 0.142],
    [0.28, 0.17],
    [0.3, 0.186],
    [0.284, 0.215],
    [0.224, 0.24],
];

const profiles: Record<PieceKind, Profile> = {
    p: [
        [0.161, 0.29],
        [0.124, 0.41],
        [0.129, 0.48],
        [0.188, 0.51],
        [0.191, 0.545],
        [0.123, 0.576],
        [0.151, 0.612],
        [0.153, 0.674],
        [0.124, 0.728],
        [0.069, 0.761],
        [0, 0.774],
    ],
    n: [
        [0.21, 0.29],
        [0.19, 0.33],
        [0.18, 0.37],
        [0.24, 0.395],
        [0.24, 0.43],
        [0, 0.43],
    ],
    b: [
        [0.169, 0.3],
        [0.123, 0.49],
        [0.115, 0.59],
        [0.21, 0.625],
        [0.213, 0.655],
        [0.145, 0.685],
        [0.171, 0.734],
        [0.171, 0.782],
        [0.138, 0.837],
        [0.078, 0.902],
        [0.045, 0.934],
        [0.058, 0.957],
        [0.046, 0.988],
        [0, 1.008],
    ],
    r: [
        [0.23, 0.283],
        [0.2, 0.377],
        [0.201, 0.568],
        [0.225, 0.61],
        [0.276, 0.64],
        [0.277, 0.717],
        [0.25, 0.739],
        [0.189, 0.739],
        [0.177, 0.676],
        [0, 0.676],
    ],
    q: [
        [0.176, 0.299],
        [0.13, 0.53],
        [0.123, 0.657],
        [0.223, 0.691],
        [0.221, 0.736],
        [0.16, 0.772],
        [0.158, 0.84],
        [0.241, 0.95],
        [0.251, 1.027],
        [0.22, 1.055],
        [0.162, 1.012],
        [0.07, 1.009],
        [0.083, 1.052],
        [0.059, 1.096],
        [0, 1.112],
    ],
    k: [
        [0.189, 0.309],
        [0.141, 0.505],
        [0.134, 0.66],
        [0.24, 0.701],
        [0.239, 0.75],
        [0.167, 0.785],
        [0.177, 0.865],
        [0.221, 0.917],
        [0.221, 0.978],
        [0.172, 1.012],
        [0.103, 1.035],
        [0.101, 1.078],
        [0, 1.081],
    ],
};

function surface(profile: Profile, segments: number) {
    return new LatheGeometry(
        profile.map(([radius, y]) => new Vector2(radius, y)),
        segments,
    );
}

function horseHead() {
    const profile = new Shape()
        .moveTo(-0.23, 0.41)
        .bezierCurveTo(-0.27, 0.57, -0.17, 0.74, -0.07, 0.89)
        .lineTo(-0.06, 1.026)
        .lineTo(0.014, 0.936)
        .lineTo(0.087, 0.988)
        .lineTo(0.113, 0.868)
        .bezierCurveTo(0.14, 0.82, 0.217, 0.753, 0.285, 0.703)
        .quadraticCurveTo(0.312, 0.66, 0.254, 0.617)
        .lineTo(0.173, 0.621)
        .lineTo(0.1, 0.674)
        .quadraticCurveTo(0.043, 0.676, 0.025, 0.606)
        .quadraticCurveTo(-0.015, 0.495, 0.129, 0.425)
        .closePath();
    const geometry = new ExtrudeGeometry(profile, {
        depth: 0.125,
        bevelEnabled: true,
        bevelThickness: 0.027,
        bevelSize: 0.025,
        bevelSegments: 2,
        curveSegments: 8,
    });
    geometry.translate(-0.019, 0, -0.0625);
    geometry.rotateY(-Math.PI / 5);
    return geometry;
}

function finial(kind: PieceKind): BufferGeometry[] {
    switch (kind) {
        case 'n':
            return [horseHead()];
        case 'r':
            return Array.from({ length: 6 }, (_, index) => {
                const angle = (index * Math.PI) / 3;
                return new BoxGeometry(0.137, 0.137, 0.104)
                    .translate(0, 0.772, 0.211)
                    .rotateY(angle);
            });
        case 'q':
            return Array.from({ length: 7 }, (_, index) => {
                const angle = index * ((2 * Math.PI) / 7);
                return new SphereGeometry(0.036, 10, 8).translate(
                    Math.cos(angle) * 0.221,
                    1.058,
                    Math.sin(angle) * 0.221,
                );
            });
        case 'k':
            return [
                new BoxGeometry(0.094, 0.24, 0.103).translate(0, 1.139, 0),
                new BoxGeometry(0.244, 0.082, 0.108).translate(0, 1.165, 0),
            ];
        default:
            return [];
    }
}

function merge(parts: BufferGeometry[]) {
    const unindexed = parts.map((part) =>
        part.index ? part.toNonIndexed() : part,
    );
    const geometry = mergeGeometries(unindexed);
    for (const part of new Set([...parts, ...unindexed])) part.dispose();
    return geometry;
}

export function createPieceModels(segments: number) {
    const kinds: PieceKind[] = ['p', 'n', 'b', 'r', 'q', 'k'];
    return Object.fromEntries(
        kinds.map((kind) => [
            kind,
            merge([
                surface([...base, ...profiles[kind]], segments),
                ...finial(kind),
            ]),
        ]),
    ) as Record<PieceKind, BufferGeometry>;
}

export function createPieceTrim(segments: number) {
    return surface(
        [
            [0.319, 0.047],
            [0.329, 0.056],
            [0.33, 0.068],
            [0.326, 0.083],
            [0.319, 0.091],
        ],
        segments,
    );
}

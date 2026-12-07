/**
 * Shared headwear parts for cap.js and visor.js: the head ellipse, a
 * pre-curved bill (top + under + bound edge + rows of real topstitching)
 * and fabric materials. Front faces +z, floor at y = 0, units are metres.
 */

export const A = 0.083; // head half-width (x)
export const B = 0.1; // head half-depth (z) → ~58 cm circumference

/** Point on the head ellipse at angle th (0 = front, +x = wearer's left). */
export function ring(th, s = 1) {
    return [A * s * Math.sin(th), B * s * Math.cos(th)];
}

/** Outward unit normal of the head ellipse (xz) at th. */
export function ringNormal(th) {
    const nx = Math.sin(th) / A;
    const nz = Math.cos(th) / B;
    const l = Math.hypot(nx, nz);

    return [nx / l, nz / l];
}

/**
 * Pre-curved bill. Returns { group, top(u, v) } where top maps u ∈ [0,1]
 * (side to side) and v ∈ [0,1] (root → edge) to the upper surface.
 */
export function bill(lib, { span = 1.32, depth = 0.072, root = 1.0, y0 = 0.004, pitch = 0.1, bend = 70, droop = 0.006, thick = 0.0034, rows = 6, topMat, underMat, threadMat }) {
    const { THREE } = lib;
    const group = new THREE.Group();
    const D = (th) => depth * Math.pow(Math.max(0, Math.cos((th / span) * (Math.PI / 2))), 0.55);
    const mid = (u, v) => {
        const th = (u * 2 - 1) * span;
        const [bx, bz] = ring(th, root);
        const [nx, nz] = ringNormal(th);
        const d = v * D(th);
        const x = bx + nx * d;
        const z = bz + nz * d;
        // lateral curve (tips droop) + slight downward pitch + rolled edge
        const y = y0 - d * pitch - bend * d * x * x - droop * Math.pow(v, 3) * (D(th) / depth);

        return [x, y, z];
    };
    const top = (u, v) => {
        const [x, y, z] = mid(u, v);

        return [x, y + thick / 2, z];
    };
    const under = (u, v) => {
        const [x, y, z] = mid(u, v);

        return [x, y - thick / 2, z];
    };

    const topGeo = lib.parametric(top, 220, 70);

    if (topGeo.attributes.normal.getY(topGeo.attributes.normal.count >> 1) < 0) {
        lib.flipFaces(topGeo);
    }

    const underGeo = lib.parametric(under, 220, 70);

    if (underGeo.attributes.normal.getY(underGeo.attributes.normal.count >> 1) > 0) {
        lib.flipFaces(underGeo);
    }

    group.add(new THREE.Mesh(topGeo, topMat), new THREE.Mesh(underGeo, underMat));

    // bound edge: a round welt sewn around the outer border
    const edgePts = [];

    for (let i = 0; i <= 160; i++) {
        edgePts.push(new THREE.Vector3(...mid(i / 160, 1)));
    }

    const edge = new THREE.CatmullRomCurve3(edgePts, false, 'centripetal');
    const circle = Array.from({ length: 16 }, (_, i) => [Math.cos((i / 16) * Math.PI * 2) * thick * 0.62, Math.sin((i / 16) * Math.PI * 2) * thick * 0.62]);
    group.add(new THREE.Mesh(lib.sweep(edge, circle, { segments: 400, up: [0, 1, 0] }), topMat));

    // rows of topstitching parallel to the edge
    const normalAt = (u, v) => {
        const e = 1e-3;
        const p = new THREE.Vector3(...top(u, v));
        const pu = new THREE.Vector3(...top(Math.min(1, u + e), v)).sub(p);
        const pv = new THREE.Vector3(...top(u, Math.min(1, v + e))).sub(p);
        const n = new THREE.Vector3().crossVectors(pv, pu).normalize();

        return n.y < 0 ? n.negate() : n;
    };

    for (let r = 0; r < rows; r++) {
        const inset = 0.0055 + r * 0.0052;
        const pts = [];
        const nor = [];

        for (let i = 0; i <= 200; i++) {
            const u = 0.02 + (i / 200) * 0.96;
            const th = (u * 2 - 1) * span;
            const v = 1 - inset / Math.max(D(th), 1e-4);

            if (v > 0.18) {
                pts.push(new THREE.Vector3(...top(u, v)));
                nor.push(normalAt(u, v));
            }
        }

        if (pts.length > 4) {
            const c = new THREE.CatmullRomCurve3(pts, false, 'centripetal');
            group.add(lib.stitchLine(c, { normalAt: (t) => nor[Math.min(nor.length - 1, Math.round(t * (nor.length - 1)))], material: threadMat, pitch: 0.0034, length: 0.0024, radius: 0.00038 }));
        }
    }

    return { group, top, normalAt };
}

/** Black technical twill with a subtle heather, optional inside darkening. */
export function twillMaterial(lib, { color = '#151515', scale = 22, strength = 0.32, sheenColor = '#5e5a54', extraColor = '' } = {}) {
    const { THREE } = lib;
    const tw = lib.twill(512, 48);

    return lib.patch(new THREE.MeshPhysicalMaterial({ color, roughness: 0.86, sheen: 1, sheenColor: new THREE.Color(sheenColor), sheenRoughness: 0.5, side: THREE.DoubleSide }), {
        normalTex: tw.normal,
        scale,
        strength,
        extra: lib.NOISE_GLSL,
        colorFn: `vec3 flColor(vec3 p, vec3 base) {
            vec3 c = base * (0.9 + 0.2 * flVnoise(p * 140.0)) * (0.96 + 0.08 * flVnoise(p * 18.0));
            ${extraColor}
            return gl_FrontFacing ? c : c * 0.55;
        }`,
    });
}

export function threadMaterial(lib, color = '#2a2a2a', sheen = '#8a857c') {
    const { THREE } = lib;

    return new THREE.MeshPhysicalMaterial({ color, roughness: 0.5, sheen: 1, sheenColor: new THREE.Color(sheen), sheenRoughness: 0.35 });
}

export function goldMaterial(lib, roughness = 0.26) {
    const { THREE } = lib;

    return new THREE.MeshPhysicalMaterial({ color: '#CDAE78', metalness: 1, roughness, clearcoat: 0.5, clearcoatRoughness: 0.12 });
}

export function roundedBox(THREE, w, h, d, r) {
    const shape = new THREE.Shape();
    const x = -w / 2;
    const y = -h / 2;
    shape.moveTo(x + r, y);
    shape.lineTo(x + w - r, y);
    shape.quadraticCurveTo(x + w, y, x + w, y + r);
    shape.lineTo(x + w, y + h - r);
    shape.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
    shape.lineTo(x + r, y + h);
    shape.quadraticCurveTo(x, y + h, x, y + h - r);
    shape.lineTo(x, y + r);
    shape.quadraticCurveTo(x, y, x + r, y);
    const g = new THREE.ExtrudeGeometry(shape, { depth: Math.max(1e-4, d - r), bevelEnabled: true, bevelThickness: r / 2, bevelSize: r / 2, bevelSegments: 4, curveSegments: 8 });
    g.translate(0, 0, -Math.max(1e-4, d - r) / 2);

    return g;
}

/** Orient an object on the head ring at angle th: +z out of the ring, +y up. */
export function placeOnRing(THREE, obj, th, y, s = 1) {
    const [x, z] = ring(th, s);
    const [nx, nz] = ringNormal(th);
    const n = new THREE.Vector3(nx, 0, nz);
    const up = new THREE.Vector3(0, 1, 0);
    const right = new THREE.Vector3().crossVectors(up, n).normalize();
    obj.quaternion.setFromRotationMatrix(new THREE.Matrix4().makeBasis(right, up, n));
    obj.position.set(x, y, z);

    return obj;
}

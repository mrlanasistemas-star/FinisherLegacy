/**
 * JERSEY FL — short-sleeve technical running jersey as a "ghost mannequin"
 * shot: graphite piqué knit, raglan seams with champagne piping, laser-
 * perforated black side panels, a ribbed crew collar, bonded hems, an FL on
 * the chest and the FINISHER LEGACY signature across the upper back.
 * SDF shell meshed with surface nets (like trisuit.js). Front faces +z.
 */

// torso cross-sections: [y, half-width, half-depth, z-centre]
const TORSO = [
    [-0.02, 0.172, 0.104, 0.0],
    [0.08, 0.168, 0.1, 0.0],
    [0.18, 0.16, 0.097, 0.003],
    [0.28, 0.163, 0.101, 0.006],
    [0.38, 0.172, 0.107, 0.01],
    [0.46, 0.178, 0.106, 0.008],
    [0.53, 0.176, 0.097, 0.002],
    [0.58, 0.16, 0.083, -0.005],
    [0.62, 0.122, 0.068, -0.008],
    [0.655, 0.085, 0.057, -0.008],
];
const SLEEVE = { a: [0.12, 0.565, -0.004], b: [0.262, 0.432, 0.002], r0: 0.07, r1: 0.056 };
const RAGLAN = [[0.06, 0.648], [0.168, 0.505]];

function table(rows, step = 0.001) {
    const y0 = rows[0][0];
    const y1 = rows[rows.length - 1][0];
    const n = Math.round((y1 - y0) / step) + 1;
    const cols = rows[0].length - 1;
    const out = new Float32Array(n * cols);

    for (let i = 0; i < n; i++) {
        const y = y0 + i * step;
        let k = 0;

        while (k < rows.length - 2 && rows[k + 1][0] < y) {
            k++;
        }

        const p0 = rows[Math.max(0, k - 1)];
        const p1 = rows[k];
        const p2 = rows[k + 1];
        const p3 = rows[Math.min(rows.length - 1, k + 2)];
        const t = Math.min(1, Math.max(0, (y - p1[0]) / (p2[0] - p1[0])));

        for (let c = 1; c <= cols; c++) {
            out[i * cols + c - 1] = 0.5 * (2 * p1[c] + (-p0[c] + p2[c]) * t + (2 * p0[c] - 5 * p1[c] + 4 * p2[c] - p3[c]) * t * t + (-p0[c] + 3 * p1[c] - 3 * p2[c] + p3[c]) * t * t * t);
        }
    }

    return (y) => {
        const f = Math.min(n - 1.001, Math.max(0, (y - y0) / step));
        const i = Math.floor(f);
        const t = f - i;
        const r = [];

        for (let c = 0; c < cols; c++) {
            r.push(out[i * cols + c] * (1 - t) + out[(i + 1) * cols + c] * t);
        }

        return r;
    };
}

const torsoAt = table(TORSO);
const sub = (a, b) => [a[0] - b[0], a[1] - b[1], a[2] - b[2]];
const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
const AX = sub(SLEEVE.b, SLEEVE.a);
const AXL = Math.hypot(...AX);
const AXN = AX.map((v) => v / AXL);

function ellipsoid(x, y, z, cx, cy, cz, rx, ry, rz) {
    const qx = (x - cx) / rx;
    const qy = (y - cy) / ry;
    const qz = (z - cz) / rz;

    return (Math.sqrt(qx * qx + qy * qy + qz * qz) - 1) * Math.min(rx, ry, rz);
}

function makeSdf(lib) {
    const { smin, smax } = lib;
    const T = 0.004;
    const sleeve = (x, y, z) => {
        const p = [Math.abs(x), y, z];
        const ap = sub(p, SLEEVE.a);
        const t = Math.max(-0.2, Math.min(1.2, dot(ap, AXN) / AXL));
        const c = [SLEEVE.a[0] + AX[0] * t, SLEEVE.a[1] + AX[1] * t, SLEEVE.a[2] + AX[2] * t];
        const r = SLEEVE.r0 + (SLEEVE.r1 - SLEEVE.r0) * Math.max(0, Math.min(1, t));

        return Math.hypot(...sub(p, c)) - r;
    };
    const solid = (x, y, z) => {
        const [a, b, c] = torsoAt(y);
        let torso = (Math.hypot(x / a, (z - c) / b) - 1) * Math.min(a, b);
        torso = smax(torso, y - (0.66 - 1.5 * x * x), 0.03);
        let d = smin(torso, sleeve(x, y, z), 0.035);
        // knit drape: soft vertical folds below the chest, a few diagonal pulls at the underarm
        const below = 1 - Math.min(1, Math.max(0, (y - 0.12) / 0.3));
        d += 0.0016 * below * Math.sin(x * 70 + lib.noise3(x * 8, y * 3, z * 8) * 2.5) * Math.min(1, Math.abs(z) * 12);
        const pit = Math.exp(-(((Math.abs(x) - 0.15) / 0.035) ** 2) - (((y - 0.49) / 0.05) ** 2));
        d += 0.0012 * pit * Math.sin((y + Math.abs(x) * 0.8) * 230);
        d += 0.0007 * lib.fbm3(x * 16, y * 16, z * 16, 3);

        return d;
    };

    return (x, y, z) => {
        const d = solid(x, y, z);
        let s = Math.max(d, -(d + T));
        const neck = Math.min(ellipsoid(x, y, z, 0, 0.668, -0.004, 0.066, 0.048, 0.07), ellipsoid(x, y, z, 0, 0.64, 0.075, 0.05, 0.035, 0.05));
        s = smax(s, -neck, 0.002);
        // hem (slightly longer at the back) and sleeve openings
        s = smax(s, 0.002 + 0.012 * Math.max(0, -z / 0.1) - y, 0.002);
        const p = [Math.abs(x), y, z];
        // cut only the sleeve tube beyond its end plane (not the torso below it)
        const q = sub(p, SLEEVE.a);
        const along = dot(q, AXN);
        const radial = Math.hypot(q[0] - AXN[0] * along, q[1] - AXN[1] * along, q[2] - AXN[2] * along);
        const region = Math.max(-dot(sub(p, SLEEVE.b), AXN), radial - SLEEVE.r1 - 0.02);
        s = smax(s, -region, 0.002);

        return s;
    };
}

const GLSL = `
const vec3 SA = vec3(${SLEEVE.a.join(', ')});
const vec3 SN = vec3(${AXN.map((v) => v.toFixed(5)).join(', ')});
const float SL = ${AXL.toFixed(5)};
float flSegment(vec2 p, vec2 a, vec2 b) { vec2 pa = p - a, ba = b - a; float h = clamp(dot(pa, ba) / dot(ba, ba), 0.0, 1.0); return length(pa - ba * h); }
// raglan seam: signed-ish distance from the neck-to-underarm line (front and back)
float flRaglan(vec3 p) { return flSegment(vec2(abs(p.x), p.y), vec2(${RAGLAN[0].join(', ')}), vec2(${RAGLAN[1].join(', ')})); }
float flEll(vec3 p, vec3 c, vec3 r) { return (length((p - c) / r) - 1.0) * min(r.x, min(r.y, r.z)); }
float flNeck(vec3 p) { return min(flEll(p, vec3(0.0, 0.668, -0.004), vec3(0.066, 0.048, 0.07)), flEll(p, vec3(0.0, 0.64, 0.075), vec3(0.05, 0.035, 0.05))); }
float flCollar(vec3 p) { return 1.0 - smoothstep(0.0085, 0.0095, abs(flNeck(p))); }
float flSleeveT(vec3 p) { return dot(vec3(abs(p.x), p.y, p.z) - SA, SN) / SL; }
float flSidePanel(vec3 p) {
    float hw = mix(0.028, 0.04, smoothstep(0.0, 0.3, p.y)) * (1.0 - smoothstep(0.36, 0.45, p.y));
    return max(max(abs(p.z - 0.004) - hw, 0.12 - abs(p.x)), abs(p.x) - 0.19);
}
float flInside(vec3 p) {
    vec3 q = vec3(abs(p.x), p.y, p.z) - SA;
    float along = dot(q, SN) / SL;
    vec3 r = q - SN * dot(q, SN);
    if (along > 0.3 && length(r) < ${(SLEEVE.r0 + 0.012).toFixed(3)}) {
        return smoothstep(0.1, -0.1, dot(normalize(vec3(sign(p.x) * vWN.x, vWN.y, vWN.z)), normalize(r + 1e-4)));
    }
    return smoothstep(0.1, -0.1, dot(normalize(vWN.xz + 1e-4), normalize(p.xz + 1e-4)));
}
`;

export async function build(lib, angle) {
    const { THREE } = lib;
    const group = new THREE.Group();

    const geo = lib.sdfMesh(makeSdf(lib), [-0.34, -0.015, -0.135], [0.34, 0.7, 0.135], 0.0021);
    const pq = lib.pique(512, 72);
    const mat = lib.patch(new THREE.MeshPhysicalMaterial({
        color: '#2a2a2c', roughness: 0.78, sheen: 0.9, sheenColor: new THREE.Color('#58565a'), sheenRoughness: 0.45, side: THREE.DoubleSide,
    }), {
        normalTex: pq.normal,
        scale: 18,
        strength: 0.3,
        extra: lib.NOISE_GLSL + GLSL,
        colorFn: `vec3 flColor(vec3 p, vec3 base) {
            vec3 c = base * (0.93 + 0.14 * flVnoise(p * 90.0));
            // perforated side panels (black)
            float panel = 1.0 - smoothstep(-0.0006, 0.0006, flSidePanel(p));
            vec2 g = vec2(p.z / 0.0045, p.y / 0.0045); g.x += mod(floor(g.y), 2.0) * 0.5;
            float hole = 1.0 - smoothstep(0.16, 0.24, length(fract(g) - 0.5));
            c = mix(c, vec3(0.012), panel);
            c = mix(c, vec3(0.0015), panel * hole);
            // champagne piping: raglan seams, sleeve cuffs; ribbed black collar
            float rag = 1.0 - smoothstep(0.0011, 0.0017, flRaglan(p));
            float st = flSleeveT(p);
            vec3 sq = vec3(abs(p.x), p.y, p.z) - SA;
            float srad = length(sq - SN * dot(sq, SN));
            float cuff = (st > 0.6 && srad < ${(SLEEVE.r1 + 0.012).toFixed(3)}) ? 1.0 - smoothstep(0.0011, 0.0017, abs(st * SL - SL + 0.016)) : 0.0;
            float hem = 1.0 - smoothstep(0.0009, 0.0015, abs(p.y - 0.002 - 0.012 * max(0.0, -p.z / 0.1) - 0.014));
            vec3 champagne = vec3(0.43, 0.31, 0.17);
            c = mix(c, champagne, max(rag, cuff));
            c = mix(c, base * 0.7, hem);
            float collar = flCollar(p);
            c = mix(c, vec3(0.016), collar);
            c = mix(c, champagne, (1.0 - smoothstep(0.0008, 0.0013, abs(abs(flNeck(p)) - 0.0102))) * (1.0 - flInside(p)));
            return c * mix(1.0, 0.4, flInside(p));
        }`,
        roughFn: `float flRough(vec3 p, float r) {
            float rag = 1.0 - smoothstep(0.0011, 0.0017, flRaglan(p));
            return mix(r, 0.42, rag);
        }`,
        heightFn: `float flHeight(vec3 p) {
            float rag = flRaglan(p);
            float h = 0.0004 * exp(-pow(rag / 0.0013, 2.0)) - 0.00025 * exp(-pow((rag - 0.003) / 0.0009, 2.0));
            h += flCollar(p) * 0.00014 * sin(atan(p.x, p.z) * 320.0);
            float panelEdge = flSidePanel(p);
            h += flSeam(panelEdge, 0.0012);
            return h;
        }`,
        sheenFn: `vec3 flSheen(vec3 p) {
            float rag = 1.0 - smoothstep(0.0011, 0.0017, flRaglan(p));
            return mix(vec3(1.0), vec3(1.6, 1.25, 0.8), rag);
        }`,
        aoFn: `float flOcclusion(vec3 p) { return mix(1.0, 0.2, flInside(p)); }`,
    });
    const shirt = new THREE.Mesh(geo, mat);
    group.add(shirt);

    // --- logos ---------------------------------------------------------------
    const printMat = (canvas, metal = 0.3) => new THREE.MeshPhysicalMaterial({
        map: lib.textureFrom(canvas), transparent: true, alphaTest: 0.4, depthWrite: false, polygonOffset: true, polygonOffsetFactor: -4,
        roughness: 0.4, metalness: metal, clearcoat: 0.5, clearcoatRoughness: 0.25, bumpMap: lib.textureFrom(canvas, false), bumpScale: 0.3,
    });
    const place = async (x, y, sign, w, canvas, metal) => {
        const hit = lib.projectPoints(shirt, [[x, y]], 'z', sign)[0];

        if (!hit) {
            console.warn('jersey: no surface at', x, y);

            return;
        }

        group.add(await lib.decal(shirt, hit.p, hit.n, [w, (w * canvas.height) / canvas.width], printMat(canvas, metal)));
    };
    const logo = await lib.logoCanvas({ pad: 0.02, height: 600, twoTone: ['#D4BA8C', '#111111'] });
    await place(0.075, 0.5, 1, 0.06, logo, 0.35);
    {
        const c = document.createElement('canvas');
        c.width = 2048;
        c.height = 256;
        const g = c.getContext('2d');
        g.fillStyle = '#D0B78C';
        g.font = 'italic 900 150px "Arial Black", Arial, sans-serif';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.letterSpacing = '24px';
        g.fillText('FINISHER LEGACY', 1024, 132);
        await place(0, 0.53, -1, 0.21, c, 0.3);
        // reflective tab at the lower back
        const r = document.createElement('canvas');
        r.width = 512;
        r.height = 128;
        const rg = r.getContext('2d');
        rg.fillStyle = '#9c9b98';
        rg.beginPath();
        rg.roundRect(0, 0, 512, 128, 30);
        rg.fill();
        rg.fillStyle = '#2a2a2a';
        rg.font = 'italic 800 58px "Arial Black", Arial, sans-serif';
        rg.textAlign = 'center';
        rg.textBaseline = 'middle';
        rg.fillText('MAKE IT LAST', 256, 68);
        await place(0, 0.09, -1, 0.06, r, 0.75);
    }

    const views = {
        hero: { azimuth: 0.42, elevation: 0.1, fov: 22, fill: 0.84 },
        back: { azimuth: Math.PI - 0.38, elevation: 0.1, fov: 22, fill: 0.84 },
        side: { azimuth: Math.PI / 2 + 0.1, elevation: 0.06, fov: 22, fill: 0.84 },
        detail: { azimuth: 0.36, elevation: 0.16, fov: 16, fill: 0.9 },
    };
    const view = { ...(views[angle] ?? views.hero) };

    if (angle === 'detail') {
        view.focus = lib.focusBox(group, [0.3, 0.22, 0.06], [0.04, 0.55, 0.06]);
    }

    return { object: group, view, studio: { float: 0.06, contactOpacity: 0.35, contactBlur: 4, floorShadow: 0.1, aoRadius: 0.02 } };
}

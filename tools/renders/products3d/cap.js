/**
 * GORRA FL — five-panel performance cap in black technical twill: a soft
 * crown sewn from five panels (real topstitching on every seam), embroidered
 * eyelets, a covered button, a pre-curved bill with six stitch rows and a
 * graphite under-bill, an adjustable back strap with a champagne-gold
 * slide and the FL monogram in 3D satin-stitch embroidery on the front.
 * Front faces +z, floor at y = 0, units are metres.
 */
import { A, B, bill, goldMaterial, placeOnRing, ring, roundedBox, threadMaterial, twillMaterial } from './headwear.js';

const H = 0.112; // crown height at the front
const OPEN_W = 0.38; // half-angle of the back opening (rad)
const OPEN_H = 0.046;
const SEAMS = [0.98, 2.12, Math.PI, 2 * Math.PI - 2.12, 2 * Math.PI - 0.98]; // panel seams (θ)

const heightAt = (th) => H - 0.008 * (1 - Math.cos(th)) / 2;
const openingY = (th) => {
    const q = (th - Math.PI) / OPEN_W;

    return Math.abs(q) < 1 ? OPEN_H * Math.sqrt(1 - q ** 4) : 0;
};

/** Crown surface at (θ, ψ): ψ = 0 base … π/2 apex. */
function crown(th, psi) {
    const e = 0.62 + 0.16 * (1 - Math.cos(th)) / 2; // fuller, more upright front
    const rho = Math.pow(Math.max(0, Math.cos(psi)), e) * (1 + 0.025 * Math.sin(psi * 2));
    const [x, z] = ring(th, rho);
    const sag = 0.0006 * Math.sin(psi * 2) ** 2 * Math.cos(th * 5); // soft panel puckering

    return [x * (1 + sag * 8), heightAt(th) * Math.sin(psi), z * (1 + sag * 8)];
}

const psiMin = (th) => Math.asin(Math.min(0.999, openingY(th) / heightAt(th)));

export async function build(lib, angle) {
    const { THREE } = lib;
    const group = new THREE.Group();

    const seamGLSL = `
float flSeamDist(vec3 p) {
    float th = atan(p.x / ${A.toFixed(4)}, p.z / ${B.toFixed(4)});
    if (th < 0.0) th += 6.2831853;
    float r = length(p.xz);
    float d = 1.0;
    ${SEAMS.map((s) => `d = min(d, abs(th - ${s.toFixed(5)}));`).join('\n    ')}
    return d * max(r, 0.004);
}`;
    const shell = twillMaterial(lib, { color: '#0d0d0d', sheenColor: '#34322e' });
    // seam ridges / grooves for the crown panels (bump only, threads are geometry)
    const crownMat = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#0d0d0d', roughness: 0.86, sheen: 1, sheenColor: new THREE.Color('#34322e'), sheenRoughness: 0.5, side: THREE.DoubleSide }), {
        normalTex: lib.twill(512, 48).normal,
        scale: 22,
        strength: 0.32,
        extra: lib.NOISE_GLSL + seamGLSL,
        colorFn: `vec3 flColor(vec3 p, vec3 base) {
            vec3 c = base * (0.9 + 0.2 * flVnoise(p * 140.0)) * (0.96 + 0.08 * flVnoise(p * 18.0));
            c *= 1.0 - 0.25 * exp(-pow(flSeamDist(p) / 0.0009, 2.0));
            return gl_FrontFacing ? c : c * 0.5;
        }`,
        heightFn: `float flHeight(vec3 p) { float s = flSeamDist(p); return flSeam(s, 0.0026) * 1.6 * smoothstep(${(H - 0.006).toFixed(4)}, ${(H - 0.03).toFixed(4)}, p.y); }`,
        aoFn: `float flOcclusion(vec3 p) { return gl_FrontFacing ? 1.0 - 0.3 * exp(-pow(flSeamDist(p) / 0.0016, 2.0)) : 0.45; }`,
    });
    const thread = threadMaterial(lib, '#262626', '#7d786f');
    const gold = goldMaterial(lib);

    // --- crown ------------------------------------------------------------------
    const crownGeo = lib.parametric((u, v) => {
        const th = Math.PI + u * Math.PI * 2;
        const t = th % (Math.PI * 2);
        const p0 = psiMin(t);
        const psi = p0 + (Math.PI / 2 - p0) * (1 - (1 - v) ** 1.25);

        return crown(t, psi);
    }, 360, 150, { wrapU: true });

    {
        // make the front faces point out of the head
        const pa = crownGeo.attributes.position;
        const na = crownGeo.attributes.normal;
        let score = 0;

        for (let i = 0; i < pa.count; i += 97) {
            score += pa.getX(i) * na.getX(i) + pa.getZ(i) * na.getZ(i);
        }

        if (score < 0) {
            lib.flipFaces(crownGeo);
        }
    }

    const crownMesh = new THREE.Mesh(crownGeo, crownMat);
    group.add(crownMesh);

    // outward normal of the crown surface (finite differences)
    const crownNormal = (th, psi) => {
        const e = 1e-3;
        const p = new THREE.Vector3(...crown(th, psi));
        const a = new THREE.Vector3(...crown(th + e, psi)).sub(p);
        const b = new THREE.Vector3(...crown(th, Math.min(Math.PI / 2 - 1e-3, psi + e))).sub(p);

        return new THREE.Vector3().crossVectors(a, b).normalize();
    };

    // --- topstitching along every panel seam (two rows) -----------------------
    for (const s of SEAMS) {
        for (const side of [-1, 1]) {
            const pts = [];
            const nor = [];

            for (let i = 0; i <= 120; i++) {
                const psi0 = psiMin(s) + 0.02;
                const psi = psi0 + (1.3 - psi0) * (i / 120);
                const r = Math.hypot(...ring(s, Math.cos(psi) ** 0.7));
                const th = s + (side * 0.0034) / Math.max(r, 0.02);
                pts.push(new THREE.Vector3(...crown(th, psi)));
                nor.push(crownNormal(th, psi));
            }

            const c = new THREE.CatmullRomCurve3(pts, false, 'centripetal');
            group.add(lib.stitchLine(c, { normalAt: (t) => nor[Math.round(t * 120)], material: thread, pitch: 0.0031, length: 0.0022, radius: 0.00036 }));
        }
    }

    // --- embroidered eyelets ----------------------------------------------------
    const eyeletMat = threadMaterial(lib, '#1d1d1d', '#77726a');
    const holeMat = new THREE.MeshBasicMaterial({ color: '#050505' });

    for (const th of [(0.98 + 2.12) / 2, 2 * Math.PI - (0.98 + 2.12) / 2, (2.12 + Math.PI) / 2 + 0.05, 2 * Math.PI - (2.12 + Math.PI) / 2 - 0.05]) {
        const psi = 0.98;
        const p = new THREE.Vector3(...crown(th, psi));
        const n = crownNormal(th, psi);
        const ring_ = new THREE.Mesh(new THREE.TorusGeometry(0.0034, 0.0011, 12, 40), eyeletMat);
        ring_.position.copy(p).addScaledVector(n, 0.0004);
        ring_.lookAt(ring_.position.clone().add(n));
        ring_.scale.set(1, 1, 0.55);
        ring_.userData.castShadow = false;
        const hole = new THREE.Mesh(new THREE.CircleGeometry(0.0026, 32), holeMat);
        hole.position.copy(p).addScaledVector(n, 0.0002);
        hole.lookAt(hole.position.clone().add(n));
        hole.userData.castShadow = false;
        group.add(ring_, hole);
    }

    // --- covered button ---------------------------------------------------------
    {
        const btn = new THREE.Mesh(new THREE.SphereGeometry(0.0078, 48, 24), lib.patch(new THREE.MeshPhysicalMaterial({ color: '#151515', roughness: 0.8, sheen: 1, sheenColor: new THREE.Color('#5e5a54') }), { normalTex: lib.twill(256, 24).normal, scale: 40, strength: 0.3 }));
        btn.scale.set(1, 0.42, 1);
        btn.position.set(0, heightAt(Math.PI / 2) + 0.0018, 0);
        group.add(btn);
    }

    // --- opening binding + sweatband ------------------------------------------
    {
        const pts = [];

        for (let i = 0; i <= 120; i++) {
            const th = Math.PI - OPEN_W - 0.03 + ((OPEN_W + 0.03) * 2 * i) / 120;
            const psi = psiMin(th);
            const p = new THREE.Vector3(...crown(th, psi));
            pts.push(p);
        }

        const c = new THREE.CatmullRomCurve3(pts, false, 'centripetal');
        const circle = Array.from({ length: 14 }, (_, i) => [Math.cos((i / 14) * Math.PI * 2) * 0.0022, Math.sin((i / 14) * Math.PI * 2) * 0.0022]);
        group.add(new THREE.Mesh(lib.sweep(c, circle, { segments: 240 }), shell));
        // the base hem all around the head opening
        const hem = [];

        for (let i = 0; i <= 200; i++) {
            const th = Math.PI + OPEN_W + ((2 * Math.PI - 2 * OPEN_W) * i) / 200;
            const [x, z] = ring(th, 1.004);
            hem.push(new THREE.Vector3(x, 0.0014, z));
        }

        group.add(new THREE.Mesh(lib.sweep(new THREE.CatmullRomCurve3(hem), circle.map(([a, b]) => [a * 0.7, b * 0.7]), { segments: 400 }), shell));

        // inner sweatband (visible from the back)
        const band = new THREE.CatmullRomCurve3(Array.from({ length: 161 }, (_, i) => {
            const th = Math.PI + OPEN_W + 0.02 + ((2 * Math.PI - 2 * OPEN_W - 0.04) * i) / 160;
            const [x, z] = ring(th, 0.95);

            return new THREE.Vector3(x, 0.016, z);
        }));
        const terry = lib.terry(256);
        const sweat = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#1e1e1e', roughness: 0.92, sheen: 1, sheenColor: new THREE.Color('#4e4b46'), side: THREE.DoubleSide }), { normalTex: terry.normal, scale: 60, strength: 0.5 });
        group.add(new THREE.Mesh(lib.sweep(band, lib.roundedRect(0.028, 0.0022, 0.001, 3), { segments: 320, up: [0, 1, 0] }), sweat));
    }

    // --- back strap + gold slide --------------------------------------------------
    {
        const strapMat = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#141414', roughness: 0.84, sheen: 1, sheenColor: new THREE.Color('#5e5a54') }), { normalTex: lib.twill(256, 24).normal, scale: 30, strength: 0.3 });
        const arc = (a0, a1, s, y) => new THREE.CatmullRomCurve3(Array.from({ length: 41 }, (_, i) => {
            const th = a0 + ((a1 - a0) * i) / 40;
            const [x, z] = ring(th, s);

            return new THREE.Vector3(x, y, z);
        }));
        group.add(new THREE.Mesh(lib.sweep(arc(Math.PI - OPEN_W - 0.06, Math.PI + 0.1, 1.012, 0.0125), lib.roundedRect(0.019, 0.0024, 0.001, 3), { segments: 120, up: [0, 1, 0] }), strapMat));
        group.add(new THREE.Mesh(lib.sweep(arc(Math.PI - 0.16, Math.PI + OPEN_W + 0.06, 1.04, 0.0125), lib.roundedRect(0.0185, 0.0024, 0.001, 3), { segments: 120, up: [0, 1, 0] }), strapMat));
        // slide buckle: a rounded gold frame with a centre bar
        const slide = new THREE.Group();
        const frame = new THREE.Shape();
        frame.moveTo(-0.0125, -0.0135);
        frame.lineTo(0.0125, -0.0135);
        frame.lineTo(0.0125, 0.0135);
        frame.lineTo(-0.0125, 0.0135);
        frame.closePath();
        for (const x of [-0.0065, 0.0065]) {
            const hole = new THREE.Path();
            hole.moveTo(x - 0.0035, -0.0105);
            hole.lineTo(x + 0.0035, -0.0105);
            hole.lineTo(x + 0.0035, 0.0105);
            hole.lineTo(x - 0.0035, 0.0105);
            hole.closePath();
            frame.holes.push(hole);
        }
        const fg = new THREE.ExtrudeGeometry(frame, { depth: 0.0012, bevelEnabled: true, bevelThickness: 0.0008, bevelSize: 0.0009, bevelSegments: 4, curveSegments: 6 });
        fg.translate(0, 0, -0.0006);
        slide.add(new THREE.Mesh(fg, gold));
        placeOnRing(THREE, slide, Math.PI + 0.04, 0.0125, 1.065);
        group.add(slide);
        // strap tip + metal tip
        const tip = new THREE.Mesh(roundedBox(THREE, 0.012, 0.0195, 0.0036, 0.0012), gold);
        placeOnRing(THREE, tip, Math.PI - 0.21, 0.0125, 1.056);
        tip.rotateY(-0.2);
        group.add(tip);
    }

    // --- bill ----------------------------------------------------------------------
    const under = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#232322', roughness: 0.9, sheen: 1, sheenColor: new THREE.Color('#57534c') }), { normalTex: lib.twill(512, 48).normal, scale: 22, strength: 0.3 });
    const billTop = twillMaterial(lib, { color: '#0d0d0d', sheenColor: '#34322e' });
    const { group: billGroup } = bill(lib, { span: 1.3, depth: 0.074, y0: 0.0035, pitch: 0.12, bend: 62, rows: 6, topMat: billTop, underMat: under, threadMat: thread });
    group.add(billGroup);

    // --- 3D embroidered FL on the front panel ------------------------------------
    {
        const logo = await lib.logoCanvas({ pad: 0.02, height: 700, twoTone: ['#D4BA8C', '#151515'] });
        const emb = lib.embroidery(logo, { angle: 1.1, density: 0.006, border: 0.03 });
        const mat = lib.embroideryMaterial(emb, { bumpScale: 2.2 });
        const psi = 0.56;
        const p = new THREE.Vector3(...crown(0, psi));
        const n = crownNormal(0, psi);
        const w = 0.074;
        group.add(await lib.decal(crownMesh, p, n, [w, (w * logo.height) / logo.width], mat));
    }

    // small embroidered wordmark above the strap opening
    {
        const c = document.createElement('canvas');
        c.width = 2048;
        c.height = 220;
        const g = c.getContext('2d');
        g.fillStyle = '#CDB287';
        g.font = 'italic 800 150px "Arial Black", Arial, sans-serif';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.letterSpacing = '26px';
        g.fillText('FINISHER LEGACY', 1024, 118);
        const emb = lib.embroidery(c, { angle: 1.57, density: 0.0018, border: 0.004 });
        const psi = psiMin(Math.PI) + 0.24;
        const p = new THREE.Vector3(...crown(Math.PI, psi));
        group.add(await lib.decal(crownMesh, p, crownNormal(Math.PI, psi), [0.07, 0.0075], lib.embroideryMaterial(emb, { bumpScale: 0.8 })));
    }

    // tip forward so the bill rests on the floor, like a cap set down on a table
    group.rotation.x = 0.16;

    const views = {
        hero: { azimuth: 0.62, elevation: 0.36, fov: 22, fill: 0.82 },
        front: { azimuth: 0.0, elevation: 0.2, fov: 22, fill: 0.8 },
        side: { azimuth: Math.PI / 2 + 0.05, elevation: 0.12, fov: 22, fill: 0.82 },
        back: { azimuth: Math.PI - 0.55, elevation: 0.34, fov: 22, fill: 0.8 },
        detail: { azimuth: 0.28, elevation: 0.2, fov: 14, fill: 1.0 },
    };
    const view = { ...(views[angle] ?? views.hero) };

    if (angle === 'detail') {
        view.focus = lib.focusBox(group, [0.11, 0.075, 0.03], crown(0, 0.56));
    }

    return { object: group, view, studio: { contactOpacity: 0.85, contactBlur: 2, floorShadow: 0.2, aoRadius: 0.012, keySize: 0.2 } };
}

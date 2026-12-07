/**
 * VISERA FL — lightweight running visor: a structured technical band
 * (laser-perforated at the temples, champagne piping on the top edge), a
 * terry sweatband inside, a pre-curved bill with topstitching, an elastic
 * hook-and-loop back strap with a rubber FL tab and a discreet FL print on
 * the front. Front faces +z, floor at y = 0, units are metres.
 */
import { bill, placeOnRing, ring, roundedBox, threadMaterial } from './headwear.js';

const SIDE = 2.25; // band ends (θ) where the back strap takes over
const H0 = 0.046; // band height at the front
const thetaOf = (p) => Math.atan2(p.x / 0.083, p.z / 0.1);
const bandH = (th) => 0.024 + (H0 - 0.024) * Math.pow(Math.max(0, Math.cos((th / SIDE) * (Math.PI / 2))), 1.2);

export async function build(lib, angle) {
    const { THREE } = lib;
    const group = new THREE.Group();
    const ring3 = (th, s, y) => {
        const [x, z] = ring(th, s);

        return new THREE.Vector3(x, y, z);
    };
    const arc = (a0, a1, s, yFn, n = 160) => new THREE.CatmullRomCurve3(Array.from({ length: n + 1 }, (_, i) => {
        const th = a0 + ((a1 - a0) * i) / n;

        return ring3(th, s, yFn(th));
    }), false, 'centripetal');

    // --- materials ------------------------------------------------------------
    const pq = lib.pique(512, 64);
    const bandMat = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#0e0e0e', roughness: 0.7, sheen: 0.8, sheenColor: new THREE.Color('#3a3834'), sheenRoughness: 0.45, side: THREE.DoubleSide }), {
        normalTex: pq.normal,
        scale: 45,
        strength: 0.35,
        extra: lib.NOISE_GLSL,
        colorFn: `vec3 flColor(vec3 p, vec3 base) {
            // laser-cut perforations over the temples
            float th = atan(p.x / 0.083, p.z / 0.1);
            float zone = smoothstep(0.75, 0.95, abs(th)) * smoothstep(${(SIDE - 0.05).toFixed(3)}, ${(SIDE - 0.3).toFixed(3)}, abs(th));
            vec2 g = vec2(th * 0.092 / 0.0042, p.y / 0.0042);
            g.x += mod(floor(g.y), 2.0) * 0.5;
            float hole = 1.0 - smoothstep(0.17, 0.24, length(fract(g) - 0.5));
            float inBand = step(0.006, p.y) * step(p.y, ${(0.024 - 0.006).toFixed(4)} + 0.012 * zone);
            vec3 c = base * (0.92 + 0.16 * flVnoise(p * 120.0));
            c = mix(c, vec3(0.002), hole * zone * inBand);
            return gl_FrontFacing ? c : c * 0.5;
        }`,
    });
    const terry = lib.terry(256);
    const sweatMat = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#1c1c1c', roughness: 0.94, sheen: 1, sheenColor: new THREE.Color('#47443e'), side: THREE.DoubleSide }), { normalTex: terry.normal, scale: 60, strength: 0.55 });
    const rib = lib.heightTextures(128, (x, y) => Math.sin((x / 128) * Math.PI * 2 * 8) * 0.6 + Math.sin((y / 128) * Math.PI * 2 * 24) * 0.2, 2);
    const elasticMat = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#111', roughness: 0.72, sheen: 1, sheenColor: new THREE.Color('#3f3d39') }), { normalTex: rib.normal, scale: 70, strength: 0.6 });
    const piping = new THREE.MeshPhysicalMaterial({ color: '#A98B5C', roughness: 0.4, metalness: 0.45, sheen: 0.6, sheenColor: new THREE.Color('#d9c194'), sheenRoughness: 0.3, clearcoat: 0.3 });
    const thread = threadMaterial(lib, '#262626', '#6d685f');

    // --- band ------------------------------------------------------------------
    {
        const curve = arc(-SIDE, SIDE, 1.0, (th) => bandH(th) / 2, 240);
        const geo = lib.sweep(curve, lib.roundedRect(H0, 0.0032, 0.0014, 4), {
            segments: 600,
            up: [0, 1, 0],
            scale: (t) => [bandH(thetaOf(curve.getPointAt(t))) / H0, 1],
        });
        group.add(new THREE.Mesh(geo, bandMat));
        // champagne piping along the top edge, tonal binding on the bottom
        group.add(new THREE.Mesh(lib.sweep(arc(-SIDE + 0.01, SIDE - 0.01, 1.0, (th) => bandH(th) + 0.0004, 240), lib.roundedRect(0.0032, 0.0036, 0.0016, 4), { segments: 600, up: [0, 1, 0] }), piping));
        group.add(new THREE.Mesh(lib.sweep(arc(-SIDE + 0.01, SIDE - 0.01, 1.0, () => 0.0009, 240), lib.roundedRect(0.0026, 0.0038, 0.0012, 4), { segments: 600, up: [0, 1, 0] }), bandMat));
        // topstitch just under the piping
        const st = arc(-SIDE + 0.06, SIDE - 0.06, 1.0, (th) => bandH(th) - 0.0042, 240);
        group.add(lib.stitchLine(st, { normalAt: (t) => {
            const p = st.getPointAt(t);
            const th = thetaOf(p);

            return new THREE.Vector3(Math.sin(th) / 0.083, 0, Math.cos(th) / 0.1).normalize();
        }, material: thread, pitch: 0.003, length: 0.0021, lift: 0.0017 }));
        // sweatband inside
        const sb = arc(-SIDE + 0.25, SIDE - 0.25, 0.962, () => 0.016, 200);
        group.add(new THREE.Mesh(lib.sweep(sb, lib.roundedRect(0.03, 0.0032, 0.0014, 3), { segments: 400, up: [0, 1, 0] }), sweatMat));
    }

    // --- elastic hook-and-loop back strap ------------------------------------------
    {
        const y = 0.013;
        group.add(new THREE.Mesh(lib.sweep(arc(SIDE - 0.12, Math.PI + 0.32, 1.012, () => y, 80), lib.roundedRect(0.022, 0.0026, 0.0011, 3), { segments: 200, up: [0, 1, 0] }), elasticMat));
        group.add(new THREE.Mesh(lib.sweep(arc(Math.PI - 0.32, 2 * Math.PI - SIDE + 0.12, 1.012, () => y, 80), lib.roundedRect(0.022, 0.0026, 0.0011, 3), { segments: 200, up: [0, 1, 0] }), elasticMat));
        // overlapping closure tab with a rubber FL badge
        group.add(new THREE.Mesh(lib.sweep(arc(Math.PI - 0.34, Math.PI + 0.34, 1.042, () => y, 60), lib.roundedRect(0.0215, 0.0026, 0.0011, 3), { segments: 120, up: [0, 1, 0] }), elasticMat));
        const logo = await lib.logoCanvas({ pad: 0.06, height: 300, twoTone: ['#D4BA8C', '#0d0d0d'] });
        const cw = 640;
        const ch = 320;
        const c = document.createElement('canvas');
        c.width = cw;
        c.height = ch;
        const g = c.getContext('2d');
        g.fillStyle = '#0c0c0c';
        g.beginPath();
        g.roundRect(0, 0, cw, ch, 70);
        g.fill();
        g.strokeStyle = '#C9AE8B';
        g.lineWidth = 14;
        g.beginPath();
        g.roundRect(18, 18, cw - 36, ch - 36, 56);
        g.stroke();
        const lw = 420;
        g.drawImage(logo, (cw - lw) / 2, (ch - (lw * logo.height) / logo.width) / 2, lw, (lw * logo.height) / logo.width);
        const badge = new THREE.Mesh(roundedBox(THREE, 0.034, 0.017, 0.0024, 0.002), [
            new THREE.MeshPhysicalMaterial({ map: lib.textureFrom(c), roughness: 0.5, clearcoat: 0.6, clearcoatRoughness: 0.35, bumpMap: lib.textureFrom(c, false), bumpScale: 0.6 }),
            new THREE.MeshPhysicalMaterial({ color: '#0c0c0c', roughness: 0.5, clearcoat: 0.4 }),
        ]);
        // ExtrudeGeometry groups: 0 = caps, 1 = sides; map the cap UVs to the badge
        const uv = badge.geometry.attributes.uv;
        const pos = badge.geometry.attributes.position;

        for (let i = 0; i < uv.count; i++) {
            uv.setXY(i, pos.getX(i) / 0.034 + 0.5, pos.getY(i) / 0.017 + 0.5);
        }

        placeOnRing(THREE, badge, Math.PI, y, 1.07);
        group.add(badge);
    }

    // --- bill ----------------------------------------------------------------------
    const tw = lib.twill(512, 48);
    const billTop = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#0d0d0d', roughness: 0.84, sheen: 1, sheenColor: new THREE.Color('#34322e'), sheenRoughness: 0.5, side: THREE.DoubleSide }), { normalTex: tw.normal, scale: 22, strength: 0.3 });
    const under = lib.patch(new THREE.MeshPhysicalMaterial({ color: '#232322', roughness: 0.9, sheen: 1, sheenColor: new THREE.Color('#4f4b45') }), { normalTex: tw.normal, scale: 22, strength: 0.3 });
    const { group: billGroup } = bill(lib, { span: 1.28, depth: 0.07, y0: 0.0035, pitch: 0.1, bend: 58, rows: 5, topMat: billTop, underMat: under, threadMat: thread });
    group.add(billGroup);

    // --- discreet FL print on the front of the band ----------------------------
    {
        const logo = await lib.logoCanvas({ pad: 0.02, height: 600, twoTone: ['#D4BA8C', '#1a1a1a'] });
        const mat = new THREE.MeshPhysicalMaterial({
            map: lib.textureFrom(logo), transparent: true, alphaTest: 0.4, depthWrite: false, polygonOffset: true, polygonOffsetFactor: -4,
            roughness: 0.42, metalness: 0.35, clearcoat: 0.6, clearcoatRoughness: 0.25, bumpMap: lib.textureFrom(logo, false), bumpScale: 0.4,
        });
        const band = group.children[0];
        const w = 0.05;
        group.add(await lib.decal(band, new THREE.Vector3(0, 0.0255, 0.1016), new THREE.Vector3(0, 0, 1), [w, (w * logo.height) / logo.width], mat));
    }

    group.rotation.x = 0.13;

    const views = {
        hero: { azimuth: 0.6, elevation: 0.36, fov: 22, fill: 0.84 },
        front: { azimuth: 0.0, elevation: 0.22, fov: 22, fill: 0.82 },
        back: { azimuth: Math.PI - 0.6, elevation: 0.42, fov: 22, fill: 0.84 },
        detail: { azimuth: 0.3, elevation: 0.22, fov: 14, fill: 1.0 },
    };
    const view = { ...(views[angle] ?? views.hero) };

    if (angle === 'detail') {
        view.focus = lib.focusBox(group, [0.09, 0.05, 0.03], [0, 0.026, 0.1]);
    }

    return { object: group, view, studio: { contactOpacity: 0.85, contactBlur: 2, floorShadow: 0.2, aoRadius: 0.01, keySize: 0.2 } };
}

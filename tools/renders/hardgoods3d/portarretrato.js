/**
 * PORTARRETRATO INTELIGENTE — the 20 × 25 cm finish photo sandwiched between
 * two clear acrylic sheets (chamfered corners, the Legacy Tag silhouette)
 * held by four rose-gold standoffs, standing in a carbon base with the NFC
 * chip. Same family as the tag and the cheer card: carbon twill body, a
 * forged-carbon front panel with a chamfered rose-gold foil rim, the FL
 * monogram, "ACERCA TU CELULAR" spaced caps and the NFC wave, and a
 * brushed rose-gold collar where the acrylic enters the base.
 *
 * The print uses the real "carbono" template (config/portrait.php,
 * components/marketing/PortraitFrame.vue): brand photo + labelled
 * placeholders, never invented race data. Units are metres.
 *
 * Angles: hero, front, side, detail (the base), scene (on a shelf with a medal).
 */
const PW = 0.2; // print
const PH = 0.25;
const MARGIN = 0.016;
const AW = PW + MARGIN * 2; // acrylic sheet
const SINK = 0.012; // acrylic inside the base
const AH = PH + MARGIN * 2 + SINK;
const AT = 0.003;
const GAP = 0.0006;
const CH = 0.008; // acrylic corner chamfer
const BW = 0.27; // base
const BH = 0.042;
const BD = 0.072;
const BCH = 0.011;

async function printCanvas(kit) {
    const w = 2000;
    const h = 2500;
    const c = kit.canvas(w, h);
    const g = c.getContext('2d');
    g.fillStyle = '#0b0b0c';
    g.fillRect(0, 0, w, h);
    const photo = await kit.loadImage('/public/media/home/story/medal-closeup.jpeg');
    const px = 100;
    const py = 100;
    const pw = w - 200;
    const ph = 1900;
    const s = Math.max(pw / photo.width, ph / photo.height);
    const sw = pw / s;
    const sh = ph / s;
    g.drawImage(photo, (photo.width - sw) / 2, (photo.height - sh) * 0.3, sw, sh, px, py, pw, ph);
    // band (carbono template): name, event, gold rule, time, FL monogram
    const by = py + ph + 90;
    g.fillStyle = '#F8F7F3';
    g.font = `700 92px Georgia, serif`;
    g.letterSpacing = '6px';
    g.textBaseline = 'alphabetic';
    g.fillText('TU NOMBRE', 120, by + 40);
    g.fillStyle = 'rgba(248,247,243,0.62)';
    g.font = `500 46px ${kit.FONT}`;
    g.letterSpacing = '5px';
    g.fillText('TU CARRERA · LUGAR Y FECHA', 122, by + 120);
    g.fillStyle = 'rgba(201,174,139,0.75)';
    g.fillRect(120, by + 170, w - 240, 3);
    g.fillStyle = '#C9AE8B';
    g.font = `700 80px Georgia, serif`;
    g.letterSpacing = '4px';
    g.fillText('TU TIEMPO', 120, by + 270);
    const mono = await kit.monogram();
    const mw = 250;
    g.globalAlpha = 0.92;
    g.drawImage(mono, w - 120 - mw, by - 40, mw, (mw * mono.height) / mono.width);
    g.globalAlpha = 1;

    return c;
}

async function basePrint(kit) {
    const ppm = 6000; // px per metre on the base front
    const w = Math.round(BW * ppm);
    const h = Math.round(BH * ppm);
    const mm = ppm / 1000;
    const p = new kit.Print(w, h, { rough: 0.38, foilRough: 0.2 });
    const forged = kit.forgedCarbon({ w, h, flakes: 2600, scale: 0.36, seed: 8, tone: 0.8 });
    p.ink((g) => g.drawImage(forged, 0, 0));
    const shape = kit.chamferShape(BW, BH, BCH, 0.0015);
    const rim = kit.chamferShape(BW - 0.005, BH - 0.005, BCH - 0.0012, 0.001);
    p.foil((g) => {
        g.translate(2.5 * mm, 2.5 * mm);
        kit.shapePath(g, rim, BW - 0.005, BH - 0.005, w - 5 * mm, h - 5 * mm);
        g.lineWidth = 0.55 * mm;
        g.stroke();
    });
    // FL | ACERCA TU CELULAR  )))
    const logoW = 30 * mm;
    await p.logo(w * 0.5 - 92 * mm, h / 2 - (logoW * 361) / 800 / 2, logoW);
    p.foil((g) => {
        g.fillRect(w * 0.5 - 55 * mm, h / 2 - 7 * mm, 0.5 * mm, 14 * mm);
        kit.spaced(g, 'ACERCA TU CELULAR', w * 0.5 + 6 * mm, h / 2 + 0.3 * mm, { size: 5.6 * mm, weight: 600, spacing: 0.34 });
        kit.nfcIcon(g, w * 0.5 + 76 * mm, h / 2, 10 * mm);
    }, { box: [w * 0.3, 0, w * 0.7, h] });

    return { material: p.material({ clearcoat: 0.6, clearcoatRoughness: 0.15 }), shape };
}

function standoff(kit, mat) {
    const { THREE } = kit;
    const r = 0.0046;
    const prof = [
        [0, 0], [r * 0.82, 0], [r, r * 0.2], [r, 0.0034], [r * 0.9, 0.0042], [r * 0.55, 0.0046], [0, 0.0046],
    ].map(([x, y]) => new THREE.Vector2(x, y));
    const geo = new THREE.LatheGeometry(prof, 48);
    geo.rotateX(Math.PI / 2);
    const m = new THREE.Mesh(geo, mat);

    return m;
}

async function frame(kit) {
    const { THREE } = kit;
    const group = new THREE.Group();

    // base: carbon block with the chamfered front silhouette
    const baseShape = kit.chamferShape(BW, BH, BCH, 0.0015);
    const carbon = kit.carbonMaterial({ tile: 0.022, roughness: 0.4, clearcoat: 1 });
    const body = new THREE.Mesh(new THREE.ExtrudeGeometry(baseShape, { depth: BD - 0.002, bevelEnabled: true, bevelThickness: 0.001, bevelSize: 0.001, bevelSegments: 4, curveSegments: 12 }), carbon);
    body.position.set(0, BH / 2, -(BD - 0.002) / 2);
    group.add(body);
    const { material: frontMat } = await basePrint(kit);
    const frontCap = new THREE.Mesh(kit.capGeometry(kit.chamferShape(BW - 0.0012, BH - 0.0012, BCH - 0.0005, 0.0013), BW - 0.0012, BH - 0.0012), frontMat);
    frontCap.position.set(0, BH / 2, BD / 2 + 0.00005);
    group.add(frontCap);
    // brushed rose-gold collar around the acrylic slot
    const metal = kit.roseMetal({ roughness: 0.28, anisotropy: 0.75 });
    const collarShape = kit.roundedShape(AW + 0.014, 0.022, 0.003);
    const collar = new THREE.Mesh(new THREE.ExtrudeGeometry(collarShape, { depth: 0.0016, bevelEnabled: true, bevelThickness: 0.0004, bevelSize: 0.0004, bevelSegments: 3 }), metal);
    collar.rotation.x = -Math.PI / 2;
    collar.position.set(0, BH + 0.0004, 0);
    group.add(collar);

    // print between two acrylic sheets
    const printTex = kit.textureFrom(await printCanvas(kit));
    const print = new THREE.Mesh(new THREE.PlaneGeometry(PW, PH), new THREE.MeshPhysicalMaterial({ map: printTex, roughness: 0.42 }));
    const printBack = new THREE.Mesh(new THREE.PlaneGeometry(PW, PH), new THREE.MeshStandardMaterial({ color: '#efeee9', roughness: 0.9 }));
    printBack.rotation.y = Math.PI;
    const yPrint = BH + MARGIN + PH / 2 - 0.001;
    print.position.set(0, yPrint, 0.00002);
    printBack.position.set(0, yPrint, -0.00002);
    group.add(print, printBack);
    // Clear acrylic: the faces only tint what is behind them a hair cooler
    // and darker (untoned, so the paper stays paper — any added light reads
    // as frosted white on the light backdrop); polished edges catch light
    // with the usual green-white of cast acrylic.
    const acrylicFace = new THREE.MeshBasicMaterial({ color: '#c3d2cb', transparent: true, opacity: 0.06, depthWrite: false, toneMapped: false });
    const acrylicEdge = new THREE.MeshPhysicalMaterial({
        color: '#d9ece4',
        roughness: 0.08,
        transparent: true,
        opacity: 0.55,
        clearcoat: 1,
        clearcoatRoughness: 0.03,
        depthWrite: false,
    });
    const acrylic = [acrylicFace, acrylicEdge];
    const sheetShape = kit.chamferShape(AW, AH, CH, 0.0012);
    const sheetGeo = new THREE.ExtrudeGeometry(sheetShape, { depth: AT - 0.0006, bevelEnabled: true, bevelThickness: 0.0003, bevelSize: 0.0003, bevelSegments: 2, curveSegments: 8 });
    const yAcr = BH - SINK + AH / 2;

    for (const side of [1, -1]) {
        const sheet = new THREE.Mesh(sheetGeo, acrylic);
        sheet.position.set(0, yAcr, side > 0 ? GAP / 2 + 0.0003 : -GAP / 2 - AT + 0.0003);
        sheet.userData.castShadow = false;
        sheet.renderOrder = 2;
        group.add(sheet);
    }

    const pinMat = kit.roseMetal({ roughness: 0.16, anisotropy: 0 });
    const inset = 0.0088;
    const pinYs = [BH - SINK + AH - inset, BH + 0.0095];

    for (const y of pinYs) {
        for (const x of [-(AW / 2 - inset), AW / 2 - inset]) {
            const f = standoff(kit, pinMat);
            f.position.set(x, y, GAP / 2 + AT);
            const b = standoff(kit, pinMat);
            b.rotation.y = Math.PI;
            b.position.set(x, y, -GAP / 2 - AT);
            group.add(f, b);
        }
    }

    group.userData.base = body;

    return group;
}

function focusBox(kit, size, pos) {
    const { THREE } = kit;
    const m = new THREE.Mesh(new THREE.BoxGeometry(...size), new THREE.MeshBasicMaterial({ colorWrite: false, depthWrite: false }));
    m.position.set(...pos);
    m.userData.castShadow = false;
    m.userData.noContactShadow = true;

    return m;
}

function medal(kit) {
    const { THREE } = kit;
    const group = new THREE.Group();
    const R = 0.036;
    // relief as a bump map: rim, laurel, wording of a generic finisher medal
    const c = kit.canvas(1024);
    const g = c.getContext('2d');
    g.fillStyle = '#000';
    g.fillRect(0, 0, 1024, 1024);
    g.strokeStyle = '#fff';
    g.lineWidth = 34;
    g.beginPath();
    g.arc(512, 512, 470, 0, Math.PI * 2);
    g.stroke();
    g.lineWidth = 8;
    g.beginPath();
    g.arc(512, 512, 420, 0, Math.PI * 2);
    g.stroke();
    g.fillStyle = '#fff';

    for (const side of [-1, 1]) {
        for (let k = 0; k < 9; k++) {
            const a = Math.PI / 2 + side * (0.55 + k * 0.2);
            g.save();
            g.translate(512 + Math.cos(a) * 350, 512 + Math.sin(a) * 350);
            g.rotate(a + side * 0.9);
            g.beginPath();
            g.ellipse(0, 0, 44, 16, 0, 0, Math.PI * 2);
            g.fill();
            g.restore();
        }
    }

    g.textAlign = 'center';
    g.textBaseline = 'middle';
    g.font = `700 150px ${kit.FONT}`;
    g.fillText('42K', 512, 470);
    g.font = `600 64px ${kit.FONT}`;
    g.letterSpacing = '14px';
    g.fillText('FINISHER', 520, 610);
    const bump = kit.textureFrom(c, false);
    const gold = new THREE.MeshPhysicalMaterial({ color: '#E2BC74', metalness: 1, roughness: 0.3, bumpMap: bump, bumpScale: 2.5, clearcoat: 0.3 });
    const disc = new THREE.Mesh(new THREE.CylinderGeometry(R, R, 0.004, 96), [new THREE.MeshPhysicalMaterial({ color: '#D6AE66', metalness: 1, roughness: 0.25 }), gold, gold]);
    // CylinderGeometry caps use the radial uv layout; good enough for the relief
    disc.position.y = 0.002;
    group.add(disc);
    const ring = new THREE.Mesh(new THREE.TorusGeometry(0.006, 0.0012, 16, 48), new THREE.MeshPhysicalMaterial({ color: '#D6AE66', metalness: 1, roughness: 0.25 }));
    ring.rotation.x = Math.PI / 2;
    ring.position.set(0, 0.0013, -R - 0.004);
    group.add(ring);

    // ribbon lying on the shelf, curling back from the medal
    const rc = kit.canvas(64, 512);
    const rg = rc.getContext('2d');
    rg.fillStyle = '#1D2A4A';
    rg.fillRect(0, 0, 64, 512);
    rg.fillStyle = '#E9E4DA';
    rg.fillRect(10, 0, 5, 512);
    rg.fillRect(49, 0, 5, 512);
    rg.fillStyle = '#B23A3A';
    rg.fillRect(26, 0, 12, 512);
    const rtex = kit.textureFrom(rc, true, true);
    rtex.repeat.set(1, 6);
    const pts = [
        [0, -R - 0.009], [0.004, -R - 0.04], [-0.01, -R - 0.08], [-0.05, -R - 0.1], [-0.085, -R - 0.075], [-0.1, -R - 0.03], [-0.09, -R + 0.02],
    ].map(([x, z]) => new THREE.Vector3(x, 0, z));
    const curve = new THREE.CatmullRomCurve3(pts, false, 'centripetal');
    const N = 160;
    const width = 0.022;
    const pos = [];
    const uvs = [];
    const idx = [];

    for (let i = 0; i <= N; i++) {
        const t = i / N;
        const p = curve.getPointAt(t);
        const tan = curve.getTangentAt(t);
        const side = new THREE.Vector3(-tan.z, 0, tan.x).normalize();
        const lift = 0.0006 + 0.0025 * Math.max(0, Math.sin(t * Math.PI * 3)) * (1 - t);

        for (const s of [-1, 1]) {
            pos.push(p.x + side.x * s * width / 2, lift + (s > 0 ? 0.0004 : 0) * Math.sin(t * 9), p.z + side.z * s * width / 2);
            uvs.push(s > 0 ? 1 : 0, t * curve.getLength() / 0.05);
        }

        if (i < N) {
            const a = i * 2;
            idx.push(a, a + 2, a + 1, a + 1, a + 2, a + 3);
        }
    }

    const geo = new THREE.BufferGeometry();
    geo.setAttribute('position', new THREE.Float32BufferAttribute(pos, 3));
    geo.setAttribute('uv', new THREE.Float32BufferAttribute(uvs, 2));
    geo.setIndex(idx);
    geo.computeVertexNormals();
    rtex.repeat.set(1, 1);
    const ribbon = new THREE.Mesh(geo, new THREE.MeshPhysicalMaterial({ map: rtex, roughness: 0.55, sheen: 1, sheenColor: new THREE.Color('#8890a8'), sheenRoughness: 0.4, side: THREE.DoubleSide }));
    group.add(ribbon);

    return group;
}

function book(kit, w, h, d, cover) {
    const { THREE } = kit;
    const group = new THREE.Group();
    const pages = new THREE.Mesh(new THREE.BoxGeometry(w - 0.004, h - 0.003, d - 0.004), new THREE.MeshStandardMaterial({ color: '#EDE6D6', roughness: 0.9 }));
    pages.position.set(0.002, h / 2, 0);
    const mat = new THREE.MeshPhysicalMaterial({ color: cover, roughness: 0.7, sheen: 0.6, sheenColor: new THREE.Color('#ffffff') });
    const top = new THREE.Mesh(new THREE.BoxGeometry(w, 0.0018, d), mat);
    top.position.y = h - 0.0009;
    const bottom = top.clone();
    bottom.position.y = 0.0009;
    const spine = new THREE.Mesh(new THREE.BoxGeometry(0.0022, h, d), mat);
    spine.position.set(-w / 2 + 0.0011, h / 2, 0);
    group.add(pages, top, bottom, spine);

    return group;
}

function plaster(kit) {
    const c = kit.canvas(512);
    const g = c.getContext('2d');
    const img = g.createImageData(512, 512);

    for (let y = 0; y < 512; y++) {
        for (let x = 0; x < 512; x++) {
            const v = 128 + 90 * (kit.fbm(x / 40, y / 40, 4, 512 / 40) - 0.5) + 40 * (kit.vnoise(x / 3, y / 3, 512 / 3) - 0.5);
            const o = (y * 512 + x) * 4;
            img.data[o] = img.data[o + 1] = img.data[o + 2] = v;
            img.data[o + 3] = 255;
        }
    }

    g.putImageData(img, 0, 0);
    const t = kit.textureFrom(c, false, true);
    t.repeat.set(6, 6);

    return t;
}

export async function build(kit, angle) {
    const { THREE } = kit;
    const root = new THREE.Group();
    const f = await frame(kit);
    root.add(f);

    const studio = { env: { front: 0 }, keyDir: [-0.9, 1.5, 1.3], key: 1.6, contactOpacity: 0.7, contactBlur: 2.6, floorShadow: 0.14, envIntensity: 1.0 };

    if (angle === 'hero') {
        return { object: root, view: { azimuth: 0.5, elevation: 0.14, fov: 24, fill: 0.8, offsetY: 0.02 }, studio };
    }

    if (angle === 'front') {
        return { object: root, view: { azimuth: 0, elevation: 0.06, fov: 24, fill: 0.8, offsetY: 0.02 }, studio: { ...studio, keyDir: [-0.7, 1.4, 1.5] } };
    }

    if (angle === 'side') {
        return { object: root, view: { azimuth: 1.15, elevation: 0.12, fov: 24, fill: 0.8, offsetY: 0.02 }, studio: { ...studio, keyDir: [0.4, 1.5, 1.4], rimDir: [-1.2, 1.0, -1.2] } };
    }

    if (angle === 'detail') {
        const focus = focusBox(kit, [BW * 0.86, 0.075, BD], [0, 0.03, 0]);
        root.add(focus);

        return { object: root, view: { azimuth: 0.38, elevation: 0.2, fov: 18, fill: 0.95, focus, offsetY: 0 }, studio: { ...studio, keyDir: [-1.1, 1.3, 1.2] } };
    }

    // scene: on a walnut shelf against a warm plaster wall, next to the medal
    const set = new THREE.Group();
    const wallMat = new THREE.MeshStandardMaterial({ color: '#E7E0D4', roughness: 0.95, bumpMap: plaster(kit), bumpScale: 0.6 });
    const wall = new THREE.Mesh(new THREE.PlaneGeometry(3, 2), wallMat);
    wall.position.set(0, 0.6, -0.15);
    const woodTex = kit.textureFrom(kit.wood({ base: [120, 82, 52] }), true, true);
    woodTex.repeat.set(1.4, 1);
    const shelfMat = new THREE.MeshPhysicalMaterial({ map: woodTex, roughness: 0.48, clearcoat: 0.25, clearcoatRoughness: 0.35 });
    const shelf = new THREE.Mesh(new THREE.BoxGeometry(1.4, 0.032, 0.26), shelfMat);
    shelf.position.set(0, -0.016, -0.02);
    // the floor far below, out of focus anyway
    set.add(wall, shelf);
    set.traverse((o) => {
        o.userData.noFrame = true;
        o.userData.noContactShadow = true;
    });
    root.add(set);

    const m = medal(kit);
    m.rotation.y = -0.35;
    m.position.set(0.175, 0, 0.1);
    root.add(m);
    const books = new THREE.Group();
    const b1 = book(kit, 0.17, 0.028, 0.23, '#2F3B33');
    const b2 = book(kit, 0.15, 0.022, 0.2, '#8C6B4F');
    b2.position.y = 0.028;
    b2.rotation.y = 0.12;
    books.add(b1, b2);
    books.rotation.y = 0.25;
    books.position.set(-0.27, 0, -0.03);
    root.add(books);
    f.rotation.y = 0.12;
    f.position.set(0, 0, -0.03);

    // window light: an invisible mullion grid casts soft bars over wall and shelf
    const gobo = new THREE.Shape();
    gobo.moveTo(-1.2, -1.2);
    gobo.lineTo(1.2, -1.2);
    gobo.lineTo(1.2, 1.2);
    gobo.lineTo(-1.2, 1.2);
    gobo.closePath();

    for (const [x, y] of [[-0.22, -0.2], [0.03, -0.2], [-0.22, 0.12], [0.03, 0.12]]) {
        const hole = new THREE.Path();
        hole.moveTo(x, y);
        hole.lineTo(x + 0.23, y);
        hole.lineTo(x + 0.23, y + 0.3);
        hole.lineTo(x, y + 0.3);
        hole.closePath();
        gobo.holes.push(hole);
    }

    const goboMesh = new THREE.Mesh(new THREE.ShapeGeometry(gobo), new THREE.MeshBasicMaterial({ colorWrite: false, depthWrite: false, side: THREE.DoubleSide }));
    const keyDir = new THREE.Vector3(-1.3, 1.0, 0.8).normalize();
    goboMesh.position.copy(new THREE.Vector3(0, 0.15, 0).addScaledVector(keyDir, 0.75));
    goboMesh.lookAt(new THREE.Vector3(0, 0.15, 0));
    goboMesh.userData.noFrame = true;
    goboMesh.userData.noContactShadow = true;
    goboMesh.userData.receiveShadow = false;
    root.add(goboMesh);

    const focus = focusBox(kit, [0.5, 0.34, 0.2], [0.03, 0.17, 0.02]);
    root.add(focus);

    return {
        object: root,
        view: { azimuth: 0.3, elevation: 0.3, fov: 30, fill: 0.98, focus, offsetY: -0.04 },
        studio: {
            set: 'scene',
            keyDir: keyDir.toArray(),
            keyColor: 0xffe6cc,
            key: 2.2,
            shadowRadius: 16,
            exposure: 1.08,
            span: 0.5,
            shadowExtent: 0.7,
            lightTarget: [0, 0.15, 0],
            contactSize: 0.9,
            contactHeight: 0.08,
            contactBlur: 2.4,
            contactOpacity: 0.6,
            envIntensity: 0.55,
            env: { warm: [1, 0.93, 0.85] },
            vignette: 0.16,
        },
    };
}

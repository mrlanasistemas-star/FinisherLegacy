/**
 * TARJETA DE ÁNIMO NFC — a 54 × 85.6 mm PVC card (credit-card size, worn
 * vertical like the Legacy Tag) with an NTAG213 chip. Same family as the
 * redesigned tag: carbon-twill print, forged-carbon lower panel behind a
 * stepped rose-gold line, a chamfered-octagon foil rim, the rose-gold FL,
 * "FINISHER LEGACY" spaced caps and the NFC wave. The back says where to
 * tap ("Acerca tu celular"). Units are metres.
 *
 * Angles: hero (front, upright), back, pair (front + back lying), detail
 * (macro of the foil and edge), scene (a phone tapping it on a table).
 */
const W = 0.054;
const H = 0.0856;
const T = 0.00084;
const R = 0.00318;
const PX = 20000; // print pixels per metre (20 px/mm)

let prints = null;

async function makePrints(kit) {
    if (prints) {
        return prints;
    }

    const w = Math.round(W * PX);
    const h = Math.round(H * PX);
    const mm = PX / 1000;
    const rimShape = kit.chamferShape(W - 0.006, H - 0.006, 0.0065, 0.0008);

    // ---- front ----------------------------------------------------------------
    const front = new kit.Print(w, h, { rough: 0.4, foilRough: 0.2 });
    const twill = kit.carbonTwill({ size: 1024, tows: 16, dark: 7, light: 54, contrast: 0.5 });
    front.ink((g) => {
        const pat = g.createPattern(twill, 'repeat');
        pat.setTransform(new DOMMatrix().rotate(-28).scale(0.34));
        g.fillStyle = pat;
        g.fillRect(0, 0, w, h);
        // soft light fall-off printed into the design (like the tag art)
        const lg = g.createLinearGradient(0, 0, w, h);
        lg.addColorStop(0, 'rgba(255,230,215,0.07)');
        lg.addColorStop(0.5, 'rgba(0,0,0,0)');
        lg.addColorStop(1, 'rgba(0,0,0,0.25)');
        g.fillStyle = lg;
        g.fillRect(0, 0, w, h);
    });
    // forged-carbon lower panel behind a stepped line
    const step = [
        [0, 0.71 * h], [0.4 * w, 0.71 * h], [0.56 * w, 0.6 * h], [w, 0.6 * h],
    ];
    const forged = kit.forgedCarbon({ w, h, flakes: 4200, scale: 0.42, seed: 21, tone: 0.75 });
    front.ink((g) => {
        g.save();
        g.beginPath();
        step.forEach(([x, y], i) => (i ? g.lineTo(x, y) : g.moveTo(x, y)));
        g.lineTo(w, h);
        g.lineTo(0, h);
        g.closePath();
        g.clip();
        g.drawImage(forged, 0, 0);
        const sh = g.createLinearGradient(0, 0.6 * h, 0, h);
        sh.addColorStop(0, 'rgba(0,0,0,0.35)');
        sh.addColorStop(0.2, 'rgba(0,0,0,0)');
        g.fillStyle = sh;
        g.fillRect(0, 0, w, h);
        g.restore();
    }, 0.3);
    front.foil((g) => {
        g.lineWidth = 1.1 * mm;
        g.lineJoin = 'round';
        g.beginPath();
        step.forEach(([x, y], i) => (i ? g.lineTo(x, y) : g.moveTo(x, y)));
        g.stroke();
    }, { box: [0, 0.6 * h, w, 0.72 * h] });
    // chamfered-octagon rim (the tag silhouette) in foil
    front.foil((g) => {
        g.translate(3 * mm, 3 * mm);
        kit.shapePath(g, rimShape, W - 0.006, H - 0.006, w - 6 * mm, h - 6 * mm);
        g.lineWidth = 0.45 * mm;
        g.stroke();
    }, { box: [0, 0, w, h] });
    await front.logo(w * 0.22, h * 0.085, w * 0.56);
    front.foil((g) => {
        g.save();
        g.font = `italic 700 ${9.6 * mm}px ${kit.FONT}`;
        g.fontStretch = 'condensed';
        g.textAlign = 'center';
        g.textBaseline = 'alphabetic';
        g.letterSpacing = `${0.25 * mm}px`;
        g.fillText('ENVÍAME', w / 2, h * 0.405);
        g.fillText('ÁNIMO.', w / 2, h * 0.405 + 10.4 * mm);
        g.restore();
    }, { box: [w * 0.2, h * 0.3, w * 0.8, h * 0.52] });
    front.ink((g) => {
        g.fillStyle = 'rgba(240,226,214,0.78)';
        kit.spaced(g, 'TU VOZ EN CADA ENTRENAMIENTO', w / 2, h * 0.548, { size: 1.55 * mm, weight: 500, spacing: 0.22 });
    });
    front.foil((g) => {
        kit.spaced(g, 'FINISHER LEGACY', w / 2, h * 0.84, { size: 2.3 * mm, weight: 600, spacing: 0.34 });
        kit.nfcIcon(g, w / 2 - 1.5 * mm, h * 0.905, 5.4 * mm);
    }, { box: [w * 0.25, h * 0.8, w * 0.75, h * 0.95] });

    // ---- back -----------------------------------------------------------------
    const back = new kit.Print(w, h, { rough: 0.42, foilRough: 0.2 });
    const forged2 = kit.forgedCarbon({ w, h, flakes: 6500, scale: 0.42, seed: 5, tone: 0.75 });
    back.ink((g) => {
        g.drawImage(forged2, 0, 0);
        const rg = g.createRadialGradient(w / 2, h * 0.4, 0, w / 2, h * 0.4, h * 0.7);
        rg.addColorStop(0, 'rgba(0,0,0,0)');
        rg.addColorStop(1, 'rgba(0,0,0,0.35)');
        g.fillStyle = rg;
        g.fillRect(0, 0, w, h);
    });
    back.foil((g) => {
        g.translate(3 * mm, 3 * mm);
        kit.shapePath(g, rimShape, W - 0.006, H - 0.006, w - 6 * mm, h - 6 * mm);
        g.lineWidth = 0.45 * mm;
        g.stroke();
    });
    // tap target: thin ring + NFC wave where the chip sits
    back.foil((g) => {
        g.lineWidth = 0.4 * mm;
        g.beginPath();
        g.arc(w / 2, h * 0.36, 11 * mm, 0, Math.PI * 2);
        g.stroke();
        kit.nfcIcon(g, w / 2 - 2.6 * mm, h * 0.36, 11 * mm);
    }, { box: [w * 0.3, h * 0.25, w * 0.7, h * 0.47] });
    back.foil((g) => {
        kit.spaced(g, 'ACERCA TU CELULAR', w / 2, h * 0.555, { size: 2.6 * mm, weight: 700, spacing: 0.2 });
    });
    back.ink((g) => {
        g.fillStyle = 'rgba(240,226,214,0.8)';
        kit.spaced(g, 'Y DÉJAME UN MENSAJE DE VOZ', w / 2, h * 0.6, { size: 1.6 * mm, weight: 500, spacing: 0.2 });
        g.fillStyle = 'rgba(240,226,214,0.5)';
        kit.spaced(g, 'SIN APP · SIN CUENTA', w / 2, h * 0.635, { size: 1.35 * mm, weight: 500, spacing: 0.24 });
    });
    await back.logo(w * 0.38, h * 0.78, w * 0.24);
    back.foil((g) => {
        kit.spaced(g, 'FINISHER LEGACY', w / 2, h * 0.9, { size: 1.9 * mm, weight: 600, spacing: 0.34 });
    });

    prints = { front: front.material(), back: back.material() };

    return prints;
}

async function card(kit) {
    const { THREE } = kit;
    const { front, back } = await makePrints(kit);
    const shape = kit.roundedShape(W, H, R);
    const group = new THREE.Group();
    const edge = new THREE.MeshPhysicalMaterial({ color: '#232124', roughness: 0.45, clearcoat: 0.4, clearcoatRoughness: 0.3 });
    const body = new THREE.Mesh(new THREE.ExtrudeGeometry(shape, { depth: T, bevelEnabled: false, curveSegments: 16 }), edge);
    body.position.z = -T / 2;
    const f = new THREE.Mesh(kit.capGeometry(shape, W, H), front);
    f.position.z = T / 2 + 0.000004;
    const b = new THREE.Mesh(kit.capGeometry(shape, W, H), back);
    b.rotation.y = Math.PI;
    b.position.z = -T / 2 - 0.000004;
    group.add(body, f, b);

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

function phoneScreen(kit) {
    const w = 1080;
    const h = 2226;
    const c = kit.canvas(w, h);
    const g = c.getContext('2d');
    g.fillStyle = '#F7F4EE';
    g.fillRect(0, 0, w, h);
    g.fillStyle = '#0B0B0C';
    g.font = `600 44px ${kit.FONT}`;
    g.fillText('9:41', 90, 92);
    g.fillRect(w - 190, 66, 90, 36);
    // eyebrow + heading
    g.fillStyle = '#9C7B5E';
    kit.spaced(g, 'ENVÍAME ÁNIMO', w / 2, 330, { size: 34, weight: 600, spacing: 0.3 });
    g.fillStyle = '#0B0B0C';
    g.font = `700 92px Georgia, serif`;
    g.textAlign = 'center';
    g.fillText('Mándale ánimo', w / 2, 470);
    g.font = `400 40px ${kit.FONT}`;
    g.fillStyle = '#6E6A63';
    g.fillText('Desde la Tarjeta de ánimo', w / 2, 545);
    // voice card
    const card = (x, y, cw, ch, r) => {
        g.beginPath();
        g.roundRect(x, y, cw, ch, r);
    };
    g.save();
    g.shadowColor = 'rgba(11,11,12,0.12)';
    g.shadowBlur = 40;
    g.shadowOffsetY = 14;
    g.fillStyle = '#FFFFFF';
    card(80, 650, w - 160, 980, 56);
    g.fill();
    g.restore();
    g.fillStyle = '#0B0B0C';
    g.font = `600 46px ${kit.FONT}`;
    g.fillText('Tu mensaje de voz', w / 2, 760);
    // record button: black disc with a rose-gold ring and mic
    const cx = w / 2;
    const cy = 1110;
    for (let k = 3; k >= 1; k--) {
        g.beginPath();
        g.arc(cx, cy, 170 + k * 46, 0, Math.PI * 2);
        g.strokeStyle = `rgba(201,151,123,${0.32 / k})`;
        g.lineWidth = 6;
        g.stroke();
    }
    g.beginPath();
    g.arc(cx, cy, 170, 0, Math.PI * 2);
    g.fillStyle = '#0B0B0C';
    g.fill();
    g.lineWidth = 10;
    g.strokeStyle = kit.roseGradient(g, cx - 170, cy - 170, cx + 170, cy + 170);
    g.stroke();
    g.fillStyle = kit.roseGradient(g, cx - 60, cy - 90, cx + 60, cy + 90);
    g.beginPath();
    g.roundRect(cx - 34, cy - 92, 68, 120, 34);
    g.fill();
    g.lineWidth = 12;
    g.strokeStyle = g.fillStyle;
    g.beginPath();
    g.arc(cx, cy - 10, 62, 0.15, Math.PI - 0.15);
    g.stroke();
    g.fillRect(cx - 6, cy + 50, 12, 40);
    g.fillRect(cx - 40, cy + 86, 80, 12);
    g.fillStyle = '#6E6A63';
    g.font = `500 40px ${kit.FONT}`;
    g.fillText('Toca para grabar', w / 2, 1460);
    // fields
    const field = (y, label, value) => {
        g.textAlign = 'left';
        g.fillStyle = '#0B0B0C';
        g.font = `600 36px ${kit.FONT}`;
        g.fillText(label, 100, y);
        g.strokeStyle = '#E4DED3';
        g.lineWidth = 3;
        card(90, y + 26, w - 180, 112, 28);
        g.stroke();
        g.fillStyle = '#A29C92';
        g.font = `400 38px ${kit.FONT}`;
        g.fillText(value, 130, y + 96);
        g.textAlign = 'center';
    };
    field(1740, 'Tu nombre', 'Ej. Lucía');
    // send button
    g.fillStyle = '#0B0B0C';
    card(90, 2010, w - 180, 128, 64);
    g.fill();
    g.fillStyle = '#F7F4EE';
    g.font = `600 44px ${kit.FONT}`;
    g.fillText('Enviar mensaje', w / 2, 2090);

    return c;
}

function phone(kit) {
    const { THREE } = kit;
    const PW = 0.0716;
    const PH = 0.1476;
    const PT = 0.0078;
    const group = new THREE.Group();
    const bev = 0.0016;
    const shape = kit.roundedShape(PW - bev * 2, PH - bev * 2, 0.0098);
    const frameMat = new THREE.MeshPhysicalMaterial({ color: '#3A3836', metalness: 1, roughness: 0.34 });
    const body = new THREE.Mesh(new THREE.ExtrudeGeometry(shape, { depth: PT - bev * 2, bevelEnabled: true, bevelThickness: bev, bevelSize: bev, bevelSegments: 6, curveSegments: 24 }), [
        new THREE.MeshPhysicalMaterial({ color: '#141416', roughness: 0.25, clearcoat: 1, clearcoatRoughness: 0.05 }),
        frameMat,
    ]);
    body.position.z = -(PT - bev * 2) / 2;
    group.add(body);
    // glass + screen on the +z face
    const glassShape = kit.roundedShape(PW - 0.0012, PH - 0.0012, 0.0105);
    const glass = new THREE.Mesh(kit.capGeometry(glassShape, PW - 0.0012, PH - 0.0012), new THREE.MeshPhysicalMaterial({ color: '#050506', roughness: 0.05, clearcoat: 1, clearcoatRoughness: 0.02 }));
    glass.position.z = PT / 2 + 0.00002;
    const sw = PW - 0.0052;
    const sh = PH - 0.0052;
    const screenShape = kit.roundedShape(sw, sh, 0.0082);
    const screenTex = kit.textureFrom(phoneScreen(kit));
    // the lit page is shown as-is (no tone mapping), a reflective glass layer is added on top
    const screen = new THREE.Mesh(kit.capGeometry(screenShape, sw, sh), new THREE.MeshBasicMaterial({ map: screenTex, color: '#ececec', toneMapped: false }));
    screen.position.z = PT / 2 + 0.00005;
    const reflection = new THREE.Mesh(kit.capGeometry(screenShape, sw, sh), new THREE.MeshPhysicalMaterial({ color: '#000', roughness: 0.04, transparent: true, blending: THREE.AdditiveBlending, depthWrite: false }));
    reflection.position.z = PT / 2 + 0.00008;
    reflection.userData.castShadow = false;
    group.add(reflection);
    // camera island hint (dynamic island)
    const island = new THREE.Mesh(kit.capGeometry(kit.roundedShape(0.019, 0.0055, 0.00275), 0.019, 0.0055), new THREE.MeshBasicMaterial({ color: '#000' }));
    island.position.set(0, sh / 2 - 0.0052, PT / 2 + 0.00007);
    group.add(glass, screen, island);

    return group;
}

export async function build(kit, angle) {
    const { THREE } = kit;
    const root = new THREE.Group();

    if (angle === 'hero' || angle === 'back') {
        const c = await card(kit);
        c.rotation.set(-0.06, angle === 'back' ? Math.PI + 0.32 : -0.32, 0.02);
        root.add(c);

        return {
            object: root,
            view: { azimuth: angle === 'back' ? -0.12 : 0.12, elevation: 0.1, fov: 22, fill: 0.74, offsetY: 0.02 },
            studio: { keyDir: [-0.6, 2.4, 1.3], key: 1.7, contactOpacity: 0.55, contactBlur: 3.2, floorShadow: 0.1, envIntensity: 1.05 },
        };
    }

    if (angle === 'pair') {
        const a = await card(kit);
        a.rotation.set(-Math.PI / 2, 0, 0.14);
        a.position.set(-0.012, T / 2, 0.028);
        const b = await card(kit);
        b.rotation.set(-Math.PI / 2, Math.PI, -0.22);
        b.position.set(0.017, T * 1.5, -0.03);
        root.add(a, b);

        return {
            object: root,
            view: { azimuth: 0.18, elevation: 0.95, fov: 22, fill: 0.8, offsetY: 0 },
            studio: { keyDir: [-0.9, 1.5, 0.9], key: 1.6, contactOpacity: 0.7, contactBlur: 1.6, contactHeight: 0.01, floorShadow: 0.14 },
        };
    }

    if (angle === 'detail') {
        const c = await card(kit);
        c.rotation.set(-Math.PI / 2, 0, 0.5);
        c.position.y = T / 2;
        root.add(c);
        // frame the lower half: headline foil, stepped rose-gold line, NFC wave and edge
        const focus = focusBox(kit, [0.03, 0.001, 0.03], [0, 0, 0]);
        focus.position.copy(new THREE.Vector3(0, 0, -H * 0.02).applyAxisAngle(new THREE.Vector3(0, 1, 0), 0.5));
        root.add(focus);

        return {
            object: root,
            view: { azimuth: -0.15, elevation: 0.42, fov: 16, fill: 0.95, focus, offsetY: 0 },
            studio: { keyDir: [-1.2, 0.9, 0.6], key: 1.9, contactOpacity: 0.8, contactBlur: 1.2, contactHeight: 0.004, floorShadow: 0.18, span: 0.1 },
        };
    }

    // scene: on a light oak table, a phone taps the card and the cheer page opens
    const table = new THREE.Mesh(new THREE.PlaneGeometry(1.2, 1.2).rotateX(-Math.PI / 2), new THREE.MeshPhysicalMaterial({
        map: (() => {
            const t = kit.textureFrom(kit.wood(), true, true);
            t.repeat.set(3, 3);

            return t;
        })(),
        roughness: 0.52,
        clearcoat: 0.15,
        clearcoatRoughness: 0.4,
    }));
    table.userData.noFrame = true;
    table.userData.noContactShadow = true;
    root.add(table);
    const c = await card(kit);
    c.rotation.set(-Math.PI / 2, 0, -0.18);
    c.position.set(0.006, T / 2, 0.03);
    root.add(c);
    const c2 = await card(kit);
    c2.rotation.set(-Math.PI / 2, Math.PI, 0.42);
    c2.position.set(0.085, T / 2, 0.075);
    root.add(c2);
    const p = phone(kit);
    p.rotation.set(-Math.PI / 2 + 0.16, 0, 0.42);
    p.position.set(-0.04, 0.017, -0.052);
    root.add(p);

    return {
        object: root,
        view: { azimuth: 0.1, elevation: 1.0, fov: 26, fill: 0.84, offsetY: 0 },
        studio: {
            set: 'scene',
            keyDir: [-1.0, 1.6, 0.5],
            key: 1.5,
            span: 0.25,
            contactSize: 0.6,
            contactHeight: 0.06,
            contactBlur: 2.2,
            contactOpacity: 0.65,
            vignette: 0.12,
            envIntensity: 0.9,
        },
    };
}

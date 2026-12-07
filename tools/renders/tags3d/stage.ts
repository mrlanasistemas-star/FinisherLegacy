/**
 * Studio stage for the Finisher Legacy Tag renders. Bundled by render.mjs
 * (rolldown, `@` → resources/js) so it uses the SAME model as the site:
 * resources/js/components/three/tagModel.ts + the shared layers of
 * components/tag/tagFace.ts. Nothing here redraws the tag.
 *
 *   stage.html?design=carmesi&view=hero&w=2400&h=3000
 *   view: hero | front | back | detail | group | group-night
 *   design: carmesi | rose | grafito-oro | carbono-forjado
 *   phrase=0 → the "ACERCA TU CELULAR" / "TAP NFC" variant
 *   locale: es (default) | en — language printed on the tag
 *
 * Sets window.__result to a PNG data URL (or "error: …").
 */
import * as THREE from 'three';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';
import { Reflector } from 'three/examples/jsm/objects/Reflector.js';
import type { TagPresetSlug } from '@/components/tag/tagPresets';
import {
    TAG_PRESETS,
    TAG_PRESET_ORDER,
    tagLocale,
} from '@/components/tag/tagPresets';
import { loadArtworkFonts, loadTagImages } from '@/components/three/tagArtwork';
import type { TagModelOptions } from '@/components/three/tagModel';
import {
    H,
    STRAP_TOP,
    W,
    configureRenderer,
    createTagModel,
} from '@/components/three/tagModel';

declare global {
    interface Window {
        __result?: string;
    }
}

const q = new URLSearchParams(location.search);
const view = q.get('view') ?? 'hero';
const design = (q.get('design') ?? 'carmesi') as TagPresetSlug;
const width = Number(q.get('w') ?? 1200);
const height = Number(q.get('h') ?? 1500);
const withPhrase = q.get('phrase') !== '0';
const locale = tagLocale(q.get('locale'));
const night = view === 'group-night';

function options(slug: TagPresetSlug): TagModelOptions {
    const preset = TAG_PRESETS[slug];

    return {
        name: `Signature ${preset.name}`,
        subtitle: null,
        year: null,
        accent: '#c9a45c',
        bodyColor: '#141416',
        backColor: '#0b0b0c',
        strapColor: '#121214',
        metalColor: '#c9a45c',
        preset: slug,
        phrase: withPhrase ? preset.phrases[locale] : null,
        backLine: null,
        locale,
    };
}

/** Soft radial contact shadow texture. */
function contactTexture(strength: number): THREE.CanvasTexture {
    const c = document.createElement('canvas');
    c.width = 512;
    c.height = 256;
    const ctx = c.getContext('2d')!;
    ctx.translate(256, 128);
    ctx.scale(2.2, 1);
    const g = ctx.createRadialGradient(0, 0, 0, 0, 0, 116);
    g.addColorStop(0, `rgba(20,18,14,${strength})`);
    g.addColorStop(0.35, `rgba(20,18,14,${strength * 0.45})`);
    g.addColorStop(1, 'rgba(20,18,14,0)');
    ctx.fillStyle = g;
    ctx.beginPath();
    ctx.arc(0, 0, 116, 0, Math.PI * 2);
    ctx.fill();
    const t = new THREE.CanvasTexture(c);
    t.colorSpace = THREE.SRGBColorSpace;

    return t;
}

/** A studio softbox environment: RoomEnvironment + two big bright panels. */
function studioEnvironment(renderer: THREE.WebGLRenderer): THREE.Texture {
    const pmrem = new THREE.PMREMGenerator(renderer);
    const room = new RoomEnvironment();
    const panel = (w: number, h: number, intensity: number) =>
        new THREE.Mesh(
            new THREE.PlaneGeometry(w, h),
            new THREE.MeshBasicMaterial({
                color: new THREE.Color(
                    intensity,
                    intensity * 0.97,
                    intensity * 0.93,
                ),
                side: THREE.DoubleSide,
            }),
        );
    const top = panel(8, 3, night ? 9 : 6);
    top.position.set(0, 9, 3);
    top.rotation.x = Math.PI / 2;
    room.add(top);
    const left = panel(2, 7, night ? 7 : 4);
    left.position.set(-9, 2, 4);
    left.rotation.y = Math.PI / 2.4;
    room.add(left);
    const right = panel(1.4, 7, night ? 6 : 3);
    right.position.set(9, 3, -2);
    right.rotation.y = -Math.PI / 2;
    room.add(right);
    const env = pmrem.fromScene(room, 0.02).texture;
    pmrem.dispose();

    return env;
}

async function main(): Promise<string> {
    const designs: TagPresetSlug[] =
        view === 'group' || view === 'group-night'
            ? TAG_PRESET_ORDER
            : [design];
    const all = designs.map(options);
    await loadArtworkFonts(4000);
    await Promise.all(all.map((o) => loadTagImages(o)));

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const renderer = new THREE.WebGLRenderer({
        canvas,
        antialias: true,
        alpha: true,
        preserveDrawingBuffer: true,
    });
    renderer.setPixelRatio(1);
    renderer.setSize(width, height, false);
    configureRenderer(renderer);
    renderer.toneMappingExposure = night ? 1.0 : 1.0;
    renderer.shadowMap.enabled = true;
    renderer.shadowMap.type = THREE.VSMShadowMap;
    renderer.setClearColor(0x000000, 0);

    const scene = new THREE.Scene();
    scene.environment = studioEnvironment(renderer);
    scene.environmentIntensity = night ? 0.7 : 0.65;

    const key = new THREE.DirectionalLight(0xfff4e6, night ? 1.6 : 1.5);
    key.position.set(2.5, 7, 6);
    key.castShadow = true;
    key.shadow.mapSize.set(2048, 2048);
    key.shadow.radius = 18;
    key.shadow.blurSamples = 24;
    key.shadow.bias = -0.0004;
    const cam = key.shadow.camera as THREE.OrthographicCamera;
    cam.left = -6;
    cam.right = 6;
    cam.top = 6;
    cam.bottom = -6;
    cam.near = 0.5;
    cam.far = 30;
    scene.add(key);
    const rim = new THREE.DirectionalLight(0xffe2c4, night ? 2.4 : 1.2);
    rim.position.set(-5, 4, -4);
    scene.add(rim);
    const fill = new THREE.DirectionalLight(0xffffff, 0.5);
    fill.position.set(-4, 1, 5);
    scene.add(fill);

    // Highest-quality textures for print-size renders.
    const quality = { scale: view === 'detail' ? 10 : 8, detailScale: 5 };
    const floorY = -H / 2;
    const spacing = W * 1.28;
    const models = all.map((o, i) => {
        const model = createTagModel(renderer, o, undefined, quality);
        model.group.traverse((obj) => {
            if (obj instanceof THREE.Mesh) {
                obj.castShadow = true;
                obj.receiveShadow = true;
            }
        });
        const holder = new THREE.Group();
        holder.add(model.group);
        holder.position.x = (i - (all.length - 1) / 2) * spacing;
        scene.add(holder);

        return { model, holder };
    });

    // Floor: shadow catcher + contact shadow (paper), or a dark mirror (night).
    const floor = new THREE.Mesh(
        new THREE.PlaneGeometry(11, 11),
        new THREE.ShadowMaterial({ opacity: night ? 0.4 : 0.11 }),
    );
    floor.rotation.x = -Math.PI / 2;
    floor.position.y = floorY - 0.001;
    floor.receiveShadow = true;
    scene.add(floor);

    if (night) {
        const mirror = new Reflector(new THREE.PlaneGeometry(40, 40), {
            textureWidth: Math.min(width, 2048),
            textureHeight: Math.min(height, 2048),
            color: new THREE.Color('#5a5a5f'),
        });
        mirror.rotation.x = -Math.PI / 2;
        mirror.position.y = floorY - 0.004;
        scene.add(mirror);
        const dim = new THREE.Mesh(
            new THREE.PlaneGeometry(40, 40),
            new THREE.MeshBasicMaterial({
                color: '#0b0b0c',
                transparent: true,
                opacity: 0.78,
                depthWrite: false,
            }),
        );
        dim.rotation.x = -Math.PI / 2;
        dim.position.y = floorY - 0.002;
        scene.add(dim);
    }

    const contact = contactTexture(night ? 0.8 : 0.55);
    models.forEach(({ holder }) => {
        const blob = new THREE.Mesh(
            new THREE.PlaneGeometry(W * 1.5, 0.55),
            new THREE.MeshBasicMaterial({
                map: contact,
                transparent: true,
                depthWrite: false,
            }),
        );
        blob.rotation.x = -Math.PI / 2;
        blob.position.set(holder.position.x, floorY + 0.002, 0);
        scene.add(blob);
    });

    // Views.
    const camera = new THREE.PerspectiveCamera(24, width / height, 0.1, 200);
    const centerY = (floorY + STRAP_TOP) / 2;
    const look = new THREE.Vector3(0, centerY, 0);

    if (view === 'hero') {
        models[0].holder.rotation.y = -0.42;
        camera.fov = 22;
        camera.position.set(2.6, centerY + 1.6, 15.5);
    } else if (view === 'front') {
        camera.fov = 22;
        camera.position.set(0, centerY + 0.25, 16);
    } else if (view === 'back') {
        models[0].holder.rotation.y = Math.PI;
        camera.fov = 22;
        camera.position.set(0, centerY + 0.25, 16);
    } else if (view === 'detail') {
        models[0].holder.rotation.y = -0.62;
        models[0].holder.rotation.x = 0.08;
        camera.fov = 20;
        look.set(-0.2, H / 2 - 0.75, 0);
        camera.position.set(1.6, H / 2 + 0.7, 6.6);
    } else {
        models.forEach(({ holder }, i) => {
            holder.rotation.y = (i - 1.5) * -0.07;
        });
        camera.fov = 22;
        camera.position.set(0, centerY + 1.0, 18.5);
        look.y = centerY - 0.1;
    }

    camera.aspect = width / height;
    camera.updateProjectionMatrix();
    camera.lookAt(look);
    renderer.render(scene, camera);

    // Composite on the backdrop (paper for the store, ink for "night").
    const out = document.createElement('canvas');
    out.width = width;
    out.height = height;
    const ctx = out.getContext('2d')!;
    const bg = ctx.createRadialGradient(
        width * 0.5,
        height * 0.42,
        0,
        width * 0.5,
        height * 0.5,
        Math.max(width, height) * 0.75,
    );

    if (night) {
        bg.addColorStop(0, '#26262a');
        bg.addColorStop(0.6, '#121214');
        bg.addColorStop(1, '#060607');
    } else {
        bg.addColorStop(0, '#FBFAF6');
        bg.addColorStop(0.65, '#F4F1EA');
        bg.addColorStop(1, '#E9E4D8');
    }

    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, width, height);
    ctx.drawImage(canvas, 0, 0);

    models.forEach(({ model }) => model.dispose());
    renderer.dispose();

    return out.toDataURL('image/png');
}

main()
    .then((png) => {
        window.__result = png;
    })
    .catch((e: unknown) => {
        console.error(e instanceof Error ? e.stack : String(e));
        window.__result = `error: ${e instanceof Error ? e.stack : String(e)}`;
    });

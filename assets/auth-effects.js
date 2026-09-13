(() => {
function storedEffectsQuality() {
    try {
        const value = localStorage.getItem('mozzy-effects-quality');
        return ['low', 'balanced', 'cinematic'].includes(value) ? value : 'balanced';
    } catch {
        return 'balanced';
    }
}

const effectsQuality = storedEffectsQuality();
const authFluidCanvas = document.querySelector('[data-auth-fluid]');
const authWaterCanvas = document.querySelector('[data-auth-water]');

if (authWaterCanvas) {
    const sceneRoot = authWaterCanvas.closest('[data-water-scene]');
    const context = authWaterCanvas.getContext('2d');
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const compactScene = window.matchMedia('(max-width: 700px)');
    let sceneWidth = 0;
    let sceneHeight = 0;
    let pixelRatio = 1;
    let lastFrame = 0;
    let animationFrame = 0;
    let rootVisible = true;
    let sceneVisible = !document.hidden;
    const ripples = [];
    const surfaceEffects = [];
    const waterBands = [];
    const mozzies = [];
    const baseFrameInterval = effectsQuality === 'cinematic' ? 16 : effectsQuality === 'low' ? 40 : 30;
    let obstacleBounds = [];
    let fluidRenderer = null;

    function sceneRect() {
        return sceneRoot?.getBoundingClientRect() ?? {
            left: 0,
            top: 0,
            right: window.innerWidth,
            bottom: window.innerHeight,
            width: window.innerWidth,
            height: window.innerHeight,
        };
    }

    function createFluidRenderer(canvas) {
        if (!canvas || effectsQuality === 'low' || reduceMotion.matches) return null;

        const gl = canvas.getContext('webgl2', {
            alpha: true,
            antialias: false,
            depth: false,
            stencil: false,
            powerPreference: effectsQuality === 'cinematic' ? 'high-performance' : 'default',
            preserveDrawingBuffer: false,
        });
        if (!gl) return null;

        const vertexSource = `#version 300 es
            precision highp float;
            const vec2 positions[3] = vec2[3](
                vec2(-1.0, -1.0),
                vec2(3.0, -1.0),
                vec2(-1.0, 3.0)
            );
            out vec2 vUv;
            void main() {
                vec2 position = positions[gl_VertexID];
                vUv = position * 0.5 + 0.5;
                gl_Position = vec4(position, 0.0, 1.0);
            }
        `;
        const fragmentSource = `#version 300 es
            precision highp float;
            in vec2 vUv;
            out vec4 outColor;
            uniform vec2 uResolution;
            uniform float uTime;
            uniform float uDark;
            uniform vec4 uImpacts[8];

            float waveAt(vec2 uv) {
                float aspect = uResolution.x / max(1.0, uResolution.y);
                float height = 0.0;
                for (int index = 0; index < 8; index++) {
                    vec4 impact = uImpacts[index];
                    if (impact.w <= 0.0 || impact.z < 0.0 || impact.z > 5.0) continue;
                    vec2 delta = uv - impact.xy;
                    delta.x *= aspect;
                    float distanceToImpact = length(delta);
                    float ring = sin(distanceToImpact * 68.0 - impact.z * 9.5);
                    float envelope = exp(-distanceToImpact * 7.5) * exp(-impact.z * 0.82);
                    height += ring * envelope * impact.w;
                }
                float currentA = sin(uv.y * 31.0 + uTime * 0.28 + sin(uv.x * 7.0)) * 0.015;
                float currentB = sin(uv.x * 18.0 - uTime * 0.19 + uv.y * 12.0) * 0.009;
                return height * mix(0.24, 0.12, uDark) + currentA + currentB;
            }

            float impactInkAt(vec2 uv) {
                float aspect = uResolution.x / max(1.0, uResolution.y);
                float ink = 0.0;
                for (int index = 0; index < 8; index++) {
                    vec4 impact = uImpacts[index];
                    if (impact.w <= 0.0 || impact.z < 0.0 || impact.z > 5.0) continue;
                    vec2 delta = uv - impact.xy;
                    delta.x *= aspect;
                    float distanceToImpact = length(delta);
                    float phase = distanceToImpact * 68.0 - impact.z * 9.5;
                    float contour = pow(abs(sin(phase)), 18.0);
                    float envelope = exp(-distanceToImpact * 6.5) * exp(-impact.z * 0.72);
                    ink += contour * envelope * impact.w;
                }
                return clamp(ink, 0.0, 1.0);
            }

            float ambientInkAt(vec2 uv, vec2 center, float offset) {
                float aspect = uResolution.x / max(1.0, uResolution.y);
                vec2 delta = uv - center;
                delta.x *= aspect;
                float distanceToCenter = length(delta);
                float cycle = mod(uTime * 0.075 + offset, 1.0);
                float radius = 0.025 + cycle * 0.19;
                float first = 1.0 - smoothstep(0.0035, 0.008, abs(distanceToCenter - radius));
                float second = 1.0 - smoothstep(0.0035, 0.008, abs(distanceToCenter - max(0.0, radius - 0.014)));
                float third = 1.0 - smoothstep(0.0035, 0.008, abs(distanceToCenter - radius - 0.014));
                float cycleOpacity = 0.38 + (1.0 - cycle) * 0.62;
                return max(first, max(second * 0.82, third * 0.68)) * cycleOpacity * 0.92;
            }

            void main() {
                vec2 uv = vUv;
                vec2 texel = 1.6 / uResolution;
                float height = waveAt(uv);
                float dx = waveAt(uv + vec2(texel.x, 0.0)) - waveAt(uv - vec2(texel.x, 0.0));
                float dy = waveAt(uv + vec2(0.0, texel.y)) - waveAt(uv - vec2(0.0, texel.y));
                vec3 normal = normalize(vec3(-dx * 18.0, -dy * 18.0, 1.0));
                vec3 lightDirection = normalize(vec3(-0.38, -0.52, 0.76));
                float diffuse = max(0.0, dot(normal, lightDirection));
                float fresnel = pow(1.0 - max(0.0, normal.z), 2.0);
                float glint = pow(max(0.0, dot(reflect(-lightDirection, normal), vec3(0.0, 0.0, 1.0))), 20.0);

                vec3 darkWater = vec3(0.067, 0.078, 0.071);
                vec3 lightWater = vec3(0.871);
                vec3 base = mix(lightWater, darkWater, uDark);
                vec3 lightReflected = mix(vec3(0.722), vec3(0.969), diffuse);
                vec3 darkReflected = mix(vec3(0.031, 0.039, 0.035), vec3(0.145, 0.169, 0.157), diffuse);
                vec3 reflected = mix(lightReflected, darkReflected, uDark);
                vec3 accent = vec3(1.0, 0.34, 0.13) * glint;
                vec3 color = mix(base, reflected, 0.22 + abs(height) * 1.8) + accent * 0.45 + fresnel * 0.08;
                float deepShadow = smoothstep(0.015, 0.08, -height) * uDark;
                float lightTrough = smoothstep(0.012, 0.07, -height) * (1.0 - uDark);
                color = mix(color, vec3(0.031, 0.039, 0.035), deepShadow * 0.58);
                color = mix(color, vec3(0.722), lightTrough * 0.52);
                float impactInk = impactInkAt(uv) * (1.0 - uDark);
                float ambientInk = (
                    ambientInkAt(uv, vec2(0.075, 0.54), 0.08)
                    + ambientInkAt(uv, vec2(0.925, 0.36), 0.57)
                ) * (1.0 - uDark);
                float visibleInk = clamp(impactInk + ambientInk, 0.0, 1.0);
                color = mix(color, vec3(0.28), visibleInk * 0.92);
                float alpha = mix(0.27, 0.29, uDark) + min(0.18, abs(height) * 1.7) + glint * 0.08 + visibleInk * 0.38;
                outColor = vec4(color, alpha);
            }
        `;

        function compile(type, source) {
            const shader = gl.createShader(type);
            gl.shaderSource(shader, source);
            gl.compileShader(shader);
            if (!gl.getShaderParameter(shader, gl.COMPILE_STATUS)) {
                gl.deleteShader(shader);
                return null;
            }
            return shader;
        }

        const vertexShader = compile(gl.VERTEX_SHADER, vertexSource);
        const fragmentShader = compile(gl.FRAGMENT_SHADER, fragmentSource);
        if (!vertexShader || !fragmentShader) return null;

        const program = gl.createProgram();
        gl.attachShader(program, vertexShader);
        gl.attachShader(program, fragmentShader);
        gl.linkProgram(program);
        gl.deleteShader(vertexShader);
        gl.deleteShader(fragmentShader);
        if (!gl.getProgramParameter(program, gl.LINK_STATUS)) return null;

        const resolutionLocation = gl.getUniformLocation(program, 'uResolution');
        const timeLocation = gl.getUniformLocation(program, 'uTime');
        const darkLocation = gl.getUniformLocation(program, 'uDark');
        const impactsLocation = gl.getUniformLocation(program, 'uImpacts[0]');
        const impacts = Array.from({length: 8}, () => ({x: 0, y: 0, born: -10000, strength: 0}));
        let nextImpact = 0;
        let lost = false;

        const renderer = {
            resize(width, height) {
                const desktopScale = effectsQuality === 'cinematic' ? .82 : .52;
                const scale = compactScene.matches
                    ? Math.min(desktopScale, effectsQuality === 'cinematic' ? .56 : .36)
                    : desktopScale;
                const targetWidth = Math.max(320, Math.min(1600, Math.round(width * scale)));
                const targetHeight = Math.max(240, Math.min(1000, Math.round(height * scale)));
                if (canvas.width !== targetWidth || canvas.height !== targetHeight) {
                    canvas.width = targetWidth;
                    canvas.height = targetHeight;
                    gl.viewport(0, 0, targetWidth, targetHeight);
                }
            },
            splash(x, y, strength = 1) {
                impacts[nextImpact] = {
                    x: Math.max(0, Math.min(1, x / Math.max(1, sceneWidth))),
                    y: 1 - Math.max(0, Math.min(1, y / Math.max(1, sceneHeight))),
                    born: performance.now(),
                    strength,
                };
                nextImpact = (nextImpact + 1) % impacts.length;
            },
            render(timestamp) {
                if (lost) return;
                const values = new Float32Array(32);
                impacts.forEach((impact, index) => {
                    values[index * 4] = impact.x;
                    values[index * 4 + 1] = impact.y;
                    values[index * 4 + 2] = (timestamp - impact.born) / 1000;
                    values[index * 4 + 3] = impact.strength;
                });
                gl.useProgram(program);
                gl.uniform2f(resolutionLocation, canvas.width, canvas.height);
                gl.uniform1f(timeLocation, timestamp / 1000);
                gl.uniform1f(darkLocation, (sceneRoot?.dataset.theme || document.documentElement.dataset.theme) === 'dark' ? 1 : 0);
                gl.uniform4fv(impactsLocation, values);
                gl.drawArrays(gl.TRIANGLES, 0, 3);
            },
            lose() {
                lost = true;
                canvas.classList.remove('is-active');
            },
        };

        canvas.classList.add('is-active');
        return renderer;
    }

    fluidRenderer = createFluidRenderer(authFluidCanvas);
    authFluidCanvas?.addEventListener('webglcontextlost', (event) => {
        event.preventDefault();
        fluidRenderer?.lose();
        fluidRenderer = null;
    });
    authFluidCanvas?.addEventListener('webglcontextrestored', () => {
        fluidRenderer = createFluidRenderer(authFluidCanvas);
        fluidRenderer?.resize(sceneWidth, sceneHeight);
        startScene();
    });

    function scenePalette() {
        const dark = (sceneRoot?.dataset.theme || document.documentElement.dataset.theme) === 'dark';

        return dark
            ? {body: 'rgba(232, 224, 211, .78)', wing: 'rgba(224, 218, 208, .24)', accent: '#ff7543', ripple: 'rgba(201, 211, 210, .38)', glint: 'rgba(255, 117, 67, .6)', lineBoost: 1}
            : {body: 'rgba(48, 44, 38, .62)', wing: 'rgba(65, 60, 52, .18)', accent: '#e95a28', ripple: 'rgba(75, 75, 75, .58)', glint: 'rgba(233, 90, 40, .62)', lineBoost: 1.35};
    }

    function addRipple(x, y, strength = 1, warm = false) {
        ripples.push({
            x,
            y,
            age: 0,
            duration: 1500 + Math.random() * 500,
            radius: 11 + Math.random() * 5,
            strength,
            warm,
            seed: Math.random() * Math.PI * 2,
        });
        if (ripples.length > 28) ripples.shift();
    }

    function addSurfaceEffect(type, x, y, heading = 0) {
        surfaceEffects.push({
            type,
            x,
            y,
            heading,
            age: 0,
            duration: type === 'impact' ? 980 : 760,
            seed: Math.random() * Math.PI * 2,
        });
        if (surfaceEffects.length > 14) surfaceEffects.shift();
        fluidRenderer?.splash(x, y, type === 'impact' ? 1 : type === 'takeoff' ? .72 : .42);
    }

    function createMozzy(index) {
        const margin = 46;
        const x = margin + Math.random() * Math.max(1, sceneWidth - margin * 2);
        const y = margin + Math.random() * Math.max(1, sceneHeight - margin * 2);

        return {
            x,
            y,
            fromX: x,
            fromY: y,
            targetX: x,
            targetY: y,
            progress: 0,
            duration: 2400,
            state: 'flying',
            stateAge: Math.random() * 1600,
            nextLanding: 1700 + index * 430 + Math.random() * 2400,
            heading: Math.random() * Math.PI * 2,
            altitude: 1,
            wingPhase: Math.random() * Math.PI * 2,
            size: .8 + Math.random() * .35,
        };
    }

    function refreshObstacleBounds(rootBounds) {
        const elements = sceneRoot
            ? [...sceneRoot.querySelectorAll('[data-water-obstacle]')]
            : [...document.querySelectorAll('.auth-shell')];

        obstacleBounds = elements.map((element) => {
            const bounds = element.getBoundingClientRect();
            return {
                left: bounds.left - rootBounds.left,
                right: bounds.right - rootBounds.left,
                top: bounds.top - rootBounds.top,
                bottom: bounds.bottom - rootBounds.top,
            };
        });
    }

    function chooseFlightTarget(mozzy) {
        const margin = 34;
        let targetX;
        let targetY;
        let attempts = 0;

        do {
            targetX = margin + Math.random() * Math.max(1, sceneWidth - margin * 2);
            targetY = margin + Math.random() * Math.max(1, sceneHeight - margin * 2);
            attempts += 1;
        } while (
            attempts < 12
            && obstacleBounds.some((obstacle) => (
                targetX > obstacle.left - 28
                && targetX < obstacle.right + 28
                && targetY > obstacle.top - 28
                && targetY < obstacle.bottom + 28
            ))
        );

        mozzy.fromX = mozzy.x;
        mozzy.fromY = mozzy.y;
        mozzy.targetX = targetX;
        mozzy.targetY = targetY;
        mozzy.progress = 0;
        mozzy.duration = 2300 + Math.random() * 2600;
    }

    function resetScene() {
        const bounds = sceneRect();
        pixelRatio = Math.min(window.devicePixelRatio || 1, compactScene.matches ? 1.25 : 1.5);
        sceneWidth = Math.max(1, Math.round(bounds.width));
        sceneHeight = Math.max(1, Math.round(bounds.height));
        refreshObstacleBounds(bounds);
        authWaterCanvas.width = Math.round(sceneWidth * pixelRatio);
        authWaterCanvas.height = Math.round(sceneHeight * pixelRatio);
        context.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);
        fluidRenderer?.resize(sceneWidth, sceneHeight);

        const required = compactScene.matches ? 2 : 5;
        while (mozzies.length < required) {
            const mozzy = createMozzy(mozzies.length);
            chooseFlightTarget(mozzy);
            mozzies.push(mozzy);
        }
        mozzies.splice(required);

        waterBands.length = 0;
        const bandCount = compactScene.matches ? 4 : 7;
        for (let index = 0; index < bandCount; index += 1) {
            waterBands.push({
                y: sceneHeight * ((index + .7) / (bandCount + .2)),
                amplitude: 2 + Math.random() * 5,
                phase: Math.random() * Math.PI * 2,
                speed: .00012 + Math.random() * .0001,
                alpha: .055 + Math.random() * .035,
            });
        }
    }

    function easeInOut(value) {
        return value < .5 ? 2 * value * value : 1 - Math.pow(-2 * value + 2, 2) / 2;
    }

    function updateMozzy(mozzy, elapsed) {
        mozzy.stateAge += elapsed;
        mozzy.wingPhase += elapsed * .035;

        if (mozzy.state === 'flying') {
            mozzy.progress = Math.min(1, mozzy.progress + elapsed / mozzy.duration);
            const eased = easeInOut(mozzy.progress);
            const curve = Math.sin(mozzy.progress * Math.PI) * (18 + mozzy.size * 10);
            const nextX = mozzy.fromX + (mozzy.targetX - mozzy.fromX) * eased;
            const nextY = mozzy.fromY + (mozzy.targetY - mozzy.fromY) * eased + curve * Math.sin(mozzy.heading + mozzy.progress * 3);
            mozzy.heading = Math.atan2(nextY - mozzy.y, nextX - mozzy.x);
            mozzy.x = nextX;
            mozzy.y = nextY;
            mozzy.altitude = 1;

            if (mozzy.stateAge >= mozzy.nextLanding && mozzy.progress > .58) {
                mozzy.state = 'landing';
                mozzy.stateAge = 0;
                addSurfaceEffect('dimple', mozzy.x, mozzy.y + 6, mozzy.heading);
            } else if (mozzy.progress >= 1) {
                chooseFlightTarget(mozzy);
            }
        } else if (mozzy.state === 'landing') {
            mozzy.altitude = Math.max(0, 1 - mozzy.stateAge / 620);
            mozzy.y += Math.sin(mozzy.wingPhase) * .08;
            if (mozzy.stateAge >= 620) {
                mozzy.state = 'resting';
                mozzy.stateAge = 0;
                mozzy.altitude = 0;
                addSurfaceEffect('impact', mozzy.x, mozzy.y + 6, mozzy.heading);
                addRipple(mozzy.x, mozzy.y + 6, 1.15, true);
                addRipple(mozzy.x, mozzy.y + 6, .56);
            }
        } else if (mozzy.state === 'resting') {
            mozzy.altitude = 0;
            if (mozzy.stateAge > 520 && !mozzy.restRipple) {
                addRipple(mozzy.x, mozzy.y + 6, .3);
                mozzy.restRipple = true;
            }
            if (mozzy.stateAge >= 900 + mozzy.size * 700) {
                mozzy.state = 'takeoff';
                mozzy.stateAge = 0;
                mozzy.restRipple = false;
                addSurfaceEffect('takeoff', mozzy.x, mozzy.y + 6, mozzy.heading);
                addRipple(mozzy.x, mozzy.y + 6, .82, true);
            }
        } else {
            mozzy.altitude = Math.min(1, mozzy.stateAge / 540);
            mozzy.y -= elapsed * .008;
            if (mozzy.stateAge >= 540) {
                mozzy.state = 'flying';
                mozzy.stateAge = 0;
                mozzy.nextLanding = 2300 + Math.random() * 4300;
                chooseFlightTarget(mozzy);
            }
        }
    }

    function drawRipple(ripple, palette) {
        const progress = ripple.age / ripple.duration;
        const alpha = (1 - progress) * ripple.strength;
        const wobble = Math.sin(progress * Math.PI * 5 + ripple.seed) * (1.8 * (1 - progress));
        const radius = ripple.radius + progress * 58 * ripple.strength + wobble;
        context.strokeStyle = ripple.warm
            ? palette.glint.replace(/[\d.]+\)$/, `${Math.max(0, alpha * .65)})`)
            : palette.ripple.replace(/[\d.]+\)$/, `${Math.max(0, alpha * .72)})`);
        context.lineWidth = Math.max(.5, 1.15 - progress * .55) * palette.lineBoost;

        const ringCount = ripple.warm ? 3 : 2;
        for (let ring = 0; ring < ringCount; ring += 1) {
            const ringRadius = radius + ring * (2.5 + progress * 2);
            const pointCount = 52;
            context.beginPath();
            for (let point = 0; point <= pointCount; point += 1) {
                const angle = (point / pointCount) * Math.PI * 2;
                const irregularity = (
                    Math.sin(angle * 3 + ripple.seed + ring * 1.7) * .7
                    + Math.sin(angle * 5 - ripple.seed * .65 + ring) * .35
                ) * (1 - progress * .55);
                const x = ripple.x + Math.cos(angle) * (ringRadius + irregularity);
                const y = ripple.y + Math.sin(angle) * (ringRadius + irregularity);
                if (point === 0) context.moveTo(x, y);
                else context.lineTo(x, y);
            }
            context.closePath();
            context.globalAlpha = 1 - ring * .2;
            context.stroke();
        }
        context.globalAlpha = 1;
    }

    function drawWaterSurface(timestamp, palette) {
        waterBands.forEach((band, index) => {
            const drift = Math.sin(timestamp * band.speed + band.phase) * band.amplitude;
            const y = band.y + drift;
            context.beginPath();
            context.moveTo(-30, y);
            context.bezierCurveTo(
                sceneWidth * .24,
                y + Math.sin(timestamp * .00017 + index) * band.amplitude,
                sceneWidth * .72,
                y - Math.cos(timestamp * .00013 + index) * band.amplitude,
                sceneWidth + 30,
                y + drift * .45,
            );
            context.strokeStyle = palette.ripple.replace(/[\d.]+\)$/, `${band.alpha})`);
            context.lineWidth = .8 * palette.lineBoost;
            context.stroke();
        });

        if (palette.lineBoost > 1) {
            [
                {x: sceneWidth * .075, y: sceneHeight * .46, offset: .08},
                {x: sceneWidth * .925, y: sceneHeight * .64, offset: .57},
            ].forEach((source) => {
                const cycle = ((timestamp * .000075) + source.offset) % 1;
                const radius = 18 + cycle * Math.min(sceneWidth, sceneHeight) * .19;
                [0, -10, 10].forEach((ringOffset, index) => {
                    context.beginPath();
                    context.arc(source.x, source.y, Math.max(2, radius + ringOffset), 0, Math.PI * 2);
                    context.strokeStyle = `rgba(75, 75, 75, ${(1 - cycle) * (.22 - index * .035)})`;
                    context.lineWidth = 1.1;
                    context.stroke();
                });
            });
        }
    }

    function drawSurfaceEffect(effect, palette) {
        const progress = Math.min(1, effect.age / effect.duration);
        const fade = 1 - progress;
        context.save();
        context.translate(effect.x, effect.y);
        context.rotate(effect.heading);

        if (effect.type === 'dimple') {
            const pull = Math.sin(progress * Math.PI);
            const gradient = context.createRadialGradient(0, 0, 0, 0, 0, 15 + pull * 6);
            gradient.addColorStop(0, `rgba(0, 0, 0, ${.11 * pull})`);
            gradient.addColorStop(.58, `rgba(0, 0, 0, ${.035 * pull})`);
            gradient.addColorStop(1, 'rgba(0, 0, 0, 0)');
            context.fillStyle = gradient;
            context.beginPath();
            context.arc(0, 0, 12 + pull * 5, 0, Math.PI * 2);
            context.fill();
        } else if (effect.type === 'impact') {
            const flash = Math.max(0, 1 - progress * 7);
            if (flash > 0) {
                const glow = context.createRadialGradient(0, 0, 0, 0, 0, 13);
                glow.addColorStop(0, palette.glint.replace(/[\d.]+\)$/, `${flash * .72})`));
                glow.addColorStop(1, 'rgba(255, 117, 67, 0)');
                context.fillStyle = glow;
                context.fillRect(-14, -8, 28, 16);
            }

            if (progress < .48) {
                const dropletProgress = progress / .48;
                [-1, 1].forEach((direction) => {
                    const x = direction * (5 + dropletProgress * 8);
                    const y = -Math.sin(dropletProgress * Math.PI) * 7;
                    context.beginPath();
                    context.arc(x, y, Math.max(.45, 1.25 * (1 - dropletProgress)), 0, Math.PI * 2);
                    context.fillStyle = palette.ripple.replace(/[\d.]+\)$/, `${fade * .85})`);
                    context.fill();
                });
            }

            const rebound = Math.sin(Math.min(1, progress * 1.55) * Math.PI);
            context.beginPath();
            context.arc(0, 0, 6 + rebound * 5, 0, Math.PI * 2);
            context.strokeStyle = palette.ripple.replace(/[\d.]+\)$/, `${fade * .72})`);
            context.lineWidth = .8 * palette.lineBoost;
            context.stroke();
        } else {
            const pull = Math.sin(Math.min(1, progress * 1.4) * Math.PI);
            const gradient = context.createRadialGradient(0, 0, 0, 0, 0, 13);
            gradient.addColorStop(0, `rgba(0, 0, 0, ${pull * .085})`);
            gradient.addColorStop(1, 'rgba(0, 0, 0, 0)');
            context.fillStyle = gradient;
            context.beginPath();
            context.arc(0, 0, 6 + pull * 5, 0, Math.PI * 2);
            context.fill();

            context.strokeStyle = palette.ripple.replace(/[\d.]+\)$/, `${fade * .68})`);
            context.lineWidth = .75 * palette.lineBoost;
            [0, 3].forEach((offset, index) => {
                const takeoffRadius = 7 + progress * 25 + offset;
                context.beginPath();
                context.arc(0, 0, takeoffRadius, 0, Math.PI * 2);
                context.globalAlpha = 1 - index * .25;
                context.stroke();
            });
            context.globalAlpha = 1;
        }
        context.restore();
    }

    function drawMozzy(mozzy, palette) {
        const scale = mozzy.size * (.78 + mozzy.altitude * .28);
        const wingLift = Math.sin(mozzy.wingPhase) * (mozzy.state === 'resting' ? .2 : 1);
        context.save();
        context.translate(mozzy.x, mozzy.y - mozzy.altitude * 8);
        context.rotate(mozzy.heading + Math.PI / 2);
        context.scale(scale, scale);

        context.save();
        context.rotate(-(mozzy.heading + Math.PI / 2));
        const shadowAlpha = .04 + (1 - mozzy.altitude) * .13;
        context.fillStyle = `rgba(0, 0, 0, ${shadowAlpha})`;
        context.beginPath();
        context.ellipse(0, 7 + mozzy.altitude * 7, 5 + mozzy.altitude * 3, 1.5 + mozzy.altitude, 0, 0, Math.PI * 2);
        context.fill();
        context.restore();

        context.fillStyle = palette.wing;
        context.beginPath();
        context.ellipse(-5, -1, 7, 2.8 + Math.abs(wingLift), -.5, 0, Math.PI * 2);
        context.ellipse(5, -1, 7, 2.8 + Math.abs(wingLift), .5, 0, Math.PI * 2);
        context.fill();

        context.strokeStyle = palette.body;
        context.lineWidth = 1;
        context.beginPath();
        context.moveTo(0, -8);
        context.lineTo(0, 8);
        context.moveTo(-1, -5);
        context.lineTo(-7, -10);
        context.moveTo(1, -5);
        context.lineTo(7, -10);
        context.moveTo(-1, 1);
        context.lineTo(-8, 5);
        context.moveTo(1, 1);
        context.lineTo(8, 5);
        context.stroke();

        context.fillStyle = palette.accent;
        context.beginPath();
        context.ellipse(0, 4, 1.8, 4.2, 0, 0, Math.PI * 2);
        context.fill();
        context.fillStyle = palette.body;
        context.beginPath();
        context.arc(0, -6, 2.2, 0, Math.PI * 2);
        context.fill();
        context.restore();
    }

    function renderScene(timestamp) {
        if (!sceneVisible) return;
        if (!lastFrame) lastFrame = timestamp;
        const elapsed = Math.min(50, timestamp - lastFrame);
        const frameInterval = compactScene.matches ? Math.max(40, baseFrameInterval) : baseFrameInterval;

        if (elapsed < frameInterval) {
            animationFrame = window.requestAnimationFrame(renderScene);
            return;
        }
        lastFrame = timestamp;
        context.clearRect(0, 0, sceneWidth, sceneHeight);
        const palette = scenePalette();
        fluidRenderer?.render(timestamp);
        if (!fluidRenderer) drawWaterSurface(timestamp, palette);

        ripples.forEach((ripple) => {
            ripple.age += elapsed;
            drawRipple(ripple, palette);
        });
        for (let index = ripples.length - 1; index >= 0; index -= 1) {
            if (ripples[index].age >= ripples[index].duration) ripples.splice(index, 1);
        }

        surfaceEffects.forEach((effect) => {
            effect.age += elapsed;
            drawSurfaceEffect(effect, palette);
        });
        for (let index = surfaceEffects.length - 1; index >= 0; index -= 1) {
            if (surfaceEffects[index].age >= surfaceEffects[index].duration) surfaceEffects.splice(index, 1);
        }

        mozzies.forEach((mozzy) => {
            updateMozzy(mozzy, elapsed);
            drawMozzy(mozzy, palette);
        });
        animationFrame = window.requestAnimationFrame(renderScene);
    }

    function startScene() {
        window.cancelAnimationFrame(animationFrame);
        lastFrame = 0;
        context.clearRect(0, 0, sceneWidth, sceneHeight);
        if (reduceMotion.matches) {
            const palette = scenePalette();
            [
                {x: sceneWidth * .14, y: sceneHeight * .72, radius: 38},
                {x: sceneWidth * .87, y: sceneHeight * .28, radius: 26},
            ].forEach((mark) => {
                context.beginPath();
                context.arc(mark.x, mark.y, mark.radius, 0, Math.PI * 2);
                context.strokeStyle = palette.ripple;
                context.lineWidth = palette.lineBoost;
                context.stroke();
            });
            fluidRenderer?.render(0);
        } else if (sceneVisible) {
            animationFrame = window.requestAnimationFrame(renderScene);
        }
    }

    window.addEventListener('resize', () => {
        resetScene();
        startScene();
    });
    document.addEventListener('visibilitychange', () => {
        sceneVisible = rootVisible && !document.hidden;
        startScene();
    });
    reduceMotion.addEventListener('change', startScene);
    document.addEventListener('pointerdown', (event) => {
        if (event.target.closest('.auth-shell, [data-water-obstacle]') || reduceMotion.matches) return;
        const bounds = sceneRect();
        if (
            event.clientX < bounds.left
            || event.clientX > bounds.right
            || event.clientY < bounds.top
            || event.clientY > bounds.bottom
        ) return;
        const x = event.clientX - bounds.left;
        const y = event.clientY - bounds.top;
        addSurfaceEffect('impact', x, y);
        addRipple(x, y, .9, true);
    });

    if (sceneRoot && 'IntersectionObserver' in window) {
        new IntersectionObserver(([entry]) => {
            rootVisible = entry.isIntersecting;
            sceneVisible = rootVisible && !document.hidden;
            startScene();
        }, {threshold: .02}).observe(sceneRoot);
    }

    resetScene();
    startScene();
}

})();

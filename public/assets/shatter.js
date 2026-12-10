(() => {
    /**
     * Configurable glass-shatter transition settings.
     * - shardCountDesktop: 12-20 triangles/Voronoi sectors on desktop
     * - shardCountMobile: capped at 12 on mobile & low-end hardware
     * - durationMs: total shatter animation duration (700-900 ms)
     * - navigateAtMs: reveal/navigation handoff point (~250 ms)
     * - fadeDurationMs: reduced-motion / slow-device fade fallback (150 ms)
     */
    const SHATTER_CONFIG = {
        shardCountDesktop: 16,
        shardCountMobile: 12,
        durationMs: 820,
        navigateAtMs: 250,
        fadeDurationMs: 150,
        fetchTimeoutMs: 1200,
    };

    window.SHATTER_CONFIG = SHATTER_CONFIG;

    let activeAbort = null;
    let activeStage = null;
    let frameCheckSlow = false;
    let frameCheckDone = false;
    const prefetchedUrls = new Set();

    function prefersReducedMotion() {
        return Boolean(
            window.matchMedia &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches
        );
    }

    function isMobileViewport() {
        return window.innerWidth <= 768 ||
            (window.matchMedia && window.matchMedia('(pointer: coarse)').matches);
    }

    function isLowSpecHardware() {
        const cores = navigator.hardwareConcurrency;
        const mem = navigator.deviceMemory;
        const saveData = Boolean(navigator.connection && navigator.connection.saveData);
        return saveData || (typeof cores === 'number' && cores <= 2) || (typeof mem === 'number' && mem <= 2);
    }

    function runQuickFrameCheck() {
        if (frameCheckDone || typeof window.requestAnimationFrame !== 'function') {
            return;
        }
        frameCheckDone = true;
        let t0 = 0;
        window.requestAnimationFrame((ts1) => {
            t0 = ts1;
            window.requestAnimationFrame((ts2) => {
                if (ts2 - t0 > 45) {
                    frameCheckSlow = true;
                }
            });
        });
    }

    function getShardTargetCount() {
        if (isMobileViewport() || frameCheckSlow || (typeof navigator.hardwareConcurrency === 'number' && navigator.hardwareConcurrency <= 4)) {
            return Math.min(12, SHATTER_CONFIG.shardCountMobile);
        }
        return Math.max(12, Math.min(20, SHATTER_CONFIG.shardCountDesktop));
    }

    function shouldUseFadeFallback() {
        if (prefersReducedMotion()) return true;
        if (isLowSpecHardware()) return true;
        if (typeof Element.prototype.animate !== 'function') return true;
        if (typeof window.DOMParser !== 'function' || typeof window.fetch !== 'function') return true;
        return false;
    }

    function cleanupStage(shardNodes) {
        if (Array.isArray(shardNodes)) {
            shardNodes.forEach((node) => {
                node.style.willChange = 'auto';
            });
        }
        if (activeStage && activeStage.parentNode) {
            activeStage.parentNode.removeChild(activeStage);
        }
        activeStage = null;
        document.documentElement.classList.remove('shatter-active');
    }

    function sanitizeSnapshot(root) {
        if (!root) return;
        root.removeAttribute('id');
        root.setAttribute('aria-hidden', 'true');
        const nodes = root.querySelectorAll('[id], a, button, input, select, textarea, script');
        nodes.forEach((el) => {
            if (el.tagName === 'SCRIPT') {
                el.remove();
                return;
            }
            el.removeAttribute('id');
            el.setAttribute('aria-hidden', 'true');
            el.setAttribute('tabindex', '-1');
        });
    }

    function getImpactOrigin(event, triggerEl) {
        if (event && event.detail > 0 && (event.clientX !== 0 || event.clientY !== 0)) {
            return { x: event.clientX, y: event.clientY };
        }
        if (triggerEl && typeof triggerEl.getBoundingClientRect === 'function') {
            const rect = triggerEl.getBoundingClientRect();
            return {
                x: Math.max(0, Math.min(window.innerWidth, rect.left + rect.width / 2)),
                y: Math.max(0, Math.min(window.innerHeight, rect.top + rect.height / 2)),
            };
        }
        return { x: window.innerWidth / 2, y: window.innerHeight / 2 };
    }

    /**
     * Builds 12-20 irregular glass-like polygonal shards around the impact point (ox, oy)
     * by splitting sectors into an inner ring of sharp triangles and an outer ring of
     * irregular trapezoids/quads covering the entire viewport.
     */
    function generateGlassMesh(vw, vh, ox, oy, targetCount) {
        const clampedCount = Math.max(12, Math.min(20, targetCount));
        const sectors = Math.max(6, Math.round(clampedCount / 2));
        const maxRadius = Math.hypot(Math.max(ox, vw - ox), Math.max(oy, vh - oy)) * 1.2;
        const innerRadius = Math.max(70, Math.min(vw, vh) * 0.22);

        const angles = [];
        for (let i = 0; i < sectors; i++) {
            const jitter = (Math.sin(i * 12.9898 + ox * 0.05) * 0.5) * (Math.PI / sectors) * 0.65;
            angles.push((i / sectors) * Math.PI * 2 + jitter);
        }

        const innerPts = angles.map((ang, i) => {
            const r = innerRadius * (0.72 + ((i * 29) % 11) * 0.045);
            return [Math.round(ox + Math.cos(ang) * r), Math.round(oy + Math.sin(ang) * r)];
        });

        const outerPts = angles.map((ang, i) => {
            const angOffset = ((i % 2 === 0 ? 1 : -1) * 0.055);
            const r = maxRadius * (0.96 + ((i * 17) % 5) * 0.04);
            return [Math.round(ox + Math.cos(ang + angOffset) * r), Math.round(oy + Math.sin(ang + angOffset) * r)];
        });

        const shards = [];
        for (let i = 0; i < sectors; i++) {
            const next = (i + 1) % sectors;
            const a1 = angles[i];
            const a2 = angles[next] < a1 ? angles[next] + Math.PI * 2 : angles[next];
            const midAng = (a1 + a2) / 2;

            // Inner sharp triangle shard
            shards.push({
                poly: [[Math.round(ox), Math.round(oy)], innerPts[i], innerPts[next]],
                ring: 0,
                angle: midAng,
                cx: Math.round((ox + innerPts[i][0] + innerPts[next][0]) / 3),
                cy: Math.round((oy + innerPts[i][1] + innerPts[next][1]) / 3),
            });

            // Outer polygonal shard
            shards.push({
                poly: [innerPts[i], outerPts[i], outerPts[next], innerPts[next]],
                ring: 1,
                angle: midAng,
                cx: Math.round((innerPts[i][0] + outerPts[i][0] + outerPts[next][0] + innerPts[next][0]) / 4),
                cy: Math.round((innerPts[i][1] + outerPts[i][1] + outerPts[next][1] + innerPts[next][1]) / 4),
            });
        }

        return { shards: shards.slice(0, clampedCount), innerPts, outerPts };
    }

    function createCrackOverlay(vw, vh, ox, oy, innerPts, outerPts) {
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('class', 'shatter-crack-svg');
        svg.setAttribute('viewBox', `0 0 ${vw} ${vh}`);
        svg.setAttribute('width', String(vw));
        svg.setAttribute('height', String(vh));
        svg.setAttribute('aria-hidden', 'true');

        outerPts.forEach((pt, i) => {
            const line = document.createElementNS(ns, 'line');
            line.setAttribute('x1', String(Math.round(ox)));
            line.setAttribute('y1', String(Math.round(oy)));
            line.setAttribute('x2', String(pt[0]));
            line.setAttribute('y2', String(pt[1]));
            line.setAttribute('class', i % 2 === 0 ? 'shatter-crack-line' : 'shatter-crack-accent');
            svg.appendChild(line);
        });

        const ring = document.createElementNS(ns, 'polygon');
        ring.setAttribute('points', innerPts.map((p) => `${p[0]},${p[1]}`).join(' '));
        ring.setAttribute('class', 'shatter-crack-line');
        svg.appendChild(ring);

        return svg;
    }

    function swapNextDocument(html, finalUrl, pushState) {
        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');
        const nextShell = doc.getElementById('app-shell');
        const currentShell = document.getElementById('app-shell');
        if (!nextShell || !currentShell) {
            return false;
        }

        document.title = doc.title || document.title;
        currentShell.replaceWith(nextShell);

        if (pushState) {
            window.history.pushState({ shatterNav: true }, '', finalUrl);
        }
        window.scrollTo(0, 0);

        if (typeof window.initRegistryUI === 'function') {
            window.initRegistryUI();
        }

        const main = document.getElementById('main-content');
        if (main) {
            main.focus({ preventScroll: true });
        }
        return true;
    }

    async function fetchHtml(url, signal) {
        const timeoutId = window.setTimeout(() => {
            if (activeAbort) activeAbort.abort();
        }, SHATTER_CONFIG.fetchTimeoutMs);

        try {
            const res = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'glass-shatter' },
                signal,
            });
            window.clearTimeout(timeoutId);
            if (!res.ok) return null;
            const ctype = res.headers.get('content-type') || '';
            if (ctype && !ctype.includes('text/html')) return null;
            return { html: await res.text(), finalUrl: res.url || url };
        } catch (_) {
            window.clearTimeout(timeoutId);
            return null;
        }
    }

    function prefetchUrl(url) {
        if (!url || prefetchedUrls.has(url)) return;
        prefetchedUrls.add(url);
        const link = document.createElement('link');
        link.rel = 'prefetch';
        link.as = 'document';
        link.href = url;
        document.head.appendChild(link);
    }

    async function runFadeFallback(url, pushState) {
        cleanupStage();
        if (activeAbort) activeAbort.abort();
        activeAbort = new AbortController();

        const stage = document.createElement('div');
        stage.className = 'shatter-fade-stage';
        stage.setAttribute('aria-hidden', 'true');
        document.body.appendChild(stage);
        activeStage = stage;

        if (typeof stage.animate === 'function') {
            stage.animate([{ opacity: 0 }, { opacity: 0.35 }], {
                duration: Math.round(SHATTER_CONFIG.fadeDurationMs / 2),
                easing: 'ease-out',
                fill: 'forwards',
            });
        }

        const fetched = await fetchHtml(url, activeAbort.signal);
        if (!fetched || !swapNextDocument(fetched.html, fetched.finalUrl, pushState)) {
            cleanupStage();
            window.location.assign(url);
            return;
        }

        if (typeof stage.animate === 'function') {
            const fadeOut = stage.animate([{ opacity: 0.35 }, { opacity: 0 }], {
                duration: SHATTER_CONFIG.fadeDurationMs,
                easing: 'ease-out',
                fill: 'forwards',
            });
            fadeOut.onfinish = () => cleanupStage();
            fadeOut.oncancel = () => cleanupStage();
        } else {
            cleanupStage();
        }
    }

    async function runShatterTransition(url, ox, oy, pushState) {
        if (shouldUseFadeFallback()) {
            return runFadeFallback(url, pushState);
        }

        cleanupStage();
        if (activeAbort) activeAbort.abort();
        activeAbort = new AbortController();

        const currentShell = document.getElementById('app-shell');
        if (!currentShell) {
            window.location.assign(url);
            return;
        }

        // Batch all DOM measurements before writes to prevent layout thrashing
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const scrollY = window.scrollY;
        const shardCount = getShardTargetCount();

        const baseSnapshot = currentShell.cloneNode(true);
        sanitizeSnapshot(baseSnapshot);
        baseSnapshot.classList.add('shatter-snapshot-root');
        baseSnapshot.style.width = `${vw}px`;
        baseSnapshot.style.transform = `translate3d(0, ${-scrollY}px, 0)`;
        if (scrollY > 0) {
            const snapTopbar = baseSnapshot.querySelector('.topbar');
            if (snapTopbar) {
                snapTopbar.style.position = 'relative';
                snapTopbar.style.zIndex = '5';
                snapTopbar.style.transform = `translate3d(0, ${scrollY}px, 0)`;
            }
        }

        const { shards, innerPts, outerPts } = generateGlassMesh(vw, vh, ox, oy, shardCount);

        const stage = document.createElement('div');
        stage.className = 'shatter-stage';
        stage.setAttribute('aria-hidden', 'true');

        const veil = document.createElement('div');
        veil.className = 'shatter-blood-veil';
        stage.appendChild(veil);

        const shardPairs = shards.map((shard) => {
            const el = document.createElement('div');
            el.className = 'shatter-shard';
            el.style.clipPath = `polygon(${shard.poly.map((p) => `${p[0]}px ${p[1]}px`).join(', ')})`;
            el.style.transformOrigin = `${shard.cx}px ${shard.cy}px`;
            el.style.willChange = 'transform, opacity';

            el.appendChild(baseSnapshot.cloneNode(true));

            const coat = document.createElement('div');
            coat.className = 'shatter-glass-coat';
            el.appendChild(coat);

            stage.appendChild(el);
            return { el, shard };
        });

        const impact = document.createElement('div');
        impact.className = 'shatter-impact-ring';
        impact.style.left = `${Math.round(ox)}px`;
        impact.style.top = `${Math.round(oy)}px`;
        stage.appendChild(impact);

        const crackSvg = createCrackOverlay(vw, vh, ox, oy, innerPts, outerPts);
        stage.appendChild(crackSvg);

        const shardNodes = shardPairs.map((p) => p.el);

        // Start fetching next page immediately in parallel with fracture onset
        const fetchPromise = fetchHtml(url, activeAbort.signal);
        const minRevealDelay = new Promise((resolve) => window.setTimeout(resolve, SHATTER_CONFIG.navigateAtMs));

        window.requestAnimationFrame(() => {
            document.documentElement.classList.add('shatter-active');
            document.body.appendChild(stage);
            activeStage = stage;

            impact.animate(
                [
                    { transform: 'scale(0.35)', opacity: 0.95 },
                    { transform: 'scale(2.1)', opacity: 0 },
                ],
                { duration: 240, easing: 'cubic-bezier(0.16, 1, 0.3, 1)', fill: 'forwards' }
            );

            crackSvg.animate(
                [
                    { opacity: 0, transform: 'scale(0.96)' },
                    { opacity: 0.95, transform: 'scale(1)', offset: 0.25 },
                    { opacity: 0, transform: 'scale(1.03)' },
                ],
                { duration: 300, easing: 'cubic-bezier(0.16, 1, 0.3, 1)', fill: 'forwards' }
            );

            // Initial micro-fracture jitter before shards peel away at ~250ms
            shardPairs.forEach(({ el, shard }, idx) => {
                const microX = Math.round(Math.cos(shard.angle) * (shard.ring === 0 ? 7 : 4));
                const microY = Math.round(Math.sin(shard.angle) * (shard.ring === 0 ? 7 : 4));
                el.animate(
                    [
                        { transform: 'translate3d(0, 0, 0) rotateZ(0deg)', opacity: 1 },
                        { transform: `translate3d(${microX}px, ${microY}px, 8px) rotateZ(${(idx % 2 === 0 ? 0.6 : -0.6)}deg)`, opacity: 0.98 },
                    ],
                    { duration: SHATTER_CONFIG.navigateAtMs, easing: 'cubic-bezier(0.22, 1, 0.36, 1)', fill: 'forwards' }
                );
            });
        });

        const [fetched] = await Promise.all([fetchPromise, minRevealDelay]);
        if (!fetched || !swapNextDocument(fetched.html, fetched.finalUrl, pushState)) {
            cleanupStage(shardNodes);
            window.location.assign(url);
            return;
        }

        // Next page is now mounted underneath: shards fall away so total stays within 700-900ms
        const maxShardDelay = 48;
        const fallDuration = Math.max(400, SHATTER_CONFIG.durationMs - SHATTER_CONFIG.navigateAtMs - maxShardDelay);
        let cleaned = false;
        const finishCleanup = () => {
            if (cleaned) return;
            cleaned = true;
            cleanupStage(shardNodes);
        };
        const safetyTimer = window.setTimeout(finishCleanup, fallDuration + maxShardDelay + 120);

        const veilAnim = veil.animate(
            [{ opacity: 0.52 }, { opacity: 0 }],
            { duration: fallDuration, easing: 'ease-out', fill: 'forwards' }
        );

        const shardAnims = shardPairs.map(({ el, shard }, idx) => {
            const radialDist = shard.ring === 0 ? 75 + (idx % 3) * 18 : 115 + (idx % 4) * 24;
            const dx = Math.round(Math.cos(shard.angle) * radialDist);
            const dy = Math.round(Math.sin(shard.angle) * radialDist + (shard.ring === 0 ? 85 : 130));
            const rotZ = ((idx % 2 === 0 ? 1 : -1) * (8 + (idx % 5) * 3.5)).toFixed(1);
            const rotX = ((idx % 3 === 0 ? 1 : -1) * (10 + (idx % 4) * 4)).toFixed(1);
            const rotY = ((idx % 2 === 0 ? -1 : 1) * (8 + (idx % 3) * 4)).toFixed(1);
            const delay = shard.ring === 0 ? (idx % 4) * 6 : 16 + (idx % 5) * 7;

            return el.animate(
                [
                    {
                        transform: `translate3d(${Math.round(Math.cos(shard.angle) * 6)}px, ${Math.round(Math.sin(shard.angle) * 6)}px, 8px) rotateX(0deg) rotateY(0deg) rotateZ(0deg)`,
                        opacity: 0.98,
                    },
                    {
                        transform: `translate3d(${dx}px, ${dy}px, -45px) rotateX(${rotX}deg) rotateY(${rotY}deg) rotateZ(${rotZ}deg)`,
                        opacity: 0,
                    },
                ],
                {
                    duration: fallDuration,
                    delay,
                    easing: 'cubic-bezier(0.22, 1, 0.36, 1)',
                    fill: 'forwards',
                }
            );
        });

        Promise.all([
            veilAnim.finished.catch(() => {}),
            ...shardAnims.map((a) => a.finished.catch(() => {})),
        ]).then(() => {
            window.clearTimeout(safetyTimer);
            finishCleanup();
        });
    }

    function resolveTransitionTarget(node) {
        if (!node || typeof node.closest !== 'function') return null;
        const trigger = node.closest('[data-transition="shatter"]');
        if (!trigger) return null;

        if (trigger.tagName === 'A') {
            if (trigger.target && trigger.target !== '_self') return null;
            if (trigger.hasAttribute('download')) return null;
        }

        const rawHref = trigger.tagName === 'A'
            ? trigger.getAttribute('href')
            : (trigger.dataset.href || trigger.getAttribute('formaction'));
        if (!rawHref || rawHref.startsWith('#') || rawHref.startsWith('mailto:') || rawHref.startsWith('tel:')) {
            return null;
        }

        try {
            const parsed = new URL(rawHref, window.location.href);
            if (parsed.origin !== window.location.origin) return null;
            if (parsed.href === window.location.href) return null;
            return { el: trigger, url: parsed.href };
        } catch (_) {
            return null;
        }
    }

    // Prefetch on hover/focus without blocking
    document.addEventListener('pointerenter', (e) => {
        const target = resolveTransitionTarget(e.target);
        if (target) prefetchUrl(target.url);
    }, true);

    document.addEventListener('focusin', (e) => {
        const target = resolveTransitionTarget(e.target);
        if (target) prefetchUrl(target.url);
    });

    // Support Space on button[data-transition="shatter"] & Enter on links/buttons
    document.addEventListener('keydown', (e) => {
        if (e.key !== ' ' && e.key !== 'Enter') return;
        const target = resolveTransitionTarget(e.target);
        if (!target) return;

        if (e.key === ' ' && target.el.tagName === 'BUTTON') {
            e.preventDefault();
            const origin = getImpactOrigin(null, target.el);
            runShatterTransition(target.url, origin.x, origin.y, true);
        }
    });

    document.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
            return;
        }
        const target = resolveTransitionTarget(e.target);
        if (!target) return;

        e.preventDefault();
        const origin = getImpactOrigin(e, target.el);
        runShatterTransition(target.url, origin.x, origin.y, true);
    });

    window.addEventListener('popstate', () => {
        runFadeFallback(window.location.href, false);
    });

    runQuickFrameCheck();
})();

'use strict';
// Real Chromium verification of Desk Image Framing Studio under production CSP (style-src 'self'),
// mobile touch geometry (>= 44px targets, >= 13px type, touch-action: none, zero horizontal overflow),
// pointer drag crosshair updates, and Publishing framed thumbnails.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright-core');

const root = path.resolve(__dirname, '..');
const deskDir = path.join(root, 'assets/desk');
const cspHeader = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' https: data:; connect-src 'self'; font-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

const sampleSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900"><rect width="1600" height="900" fill="#182b3a"/><circle cx="480" cy="300" r="140" fill="#d0b382"/></svg>';

(async () => {
    const executablePath = process.env.LUNARA_BROWSER_EXECUTABLE || process.env.CHROME_PATH || ['C:/Program Files/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome'].find(fs.existsSync);
    const browser = await chromium.launch({ headless: true, ...(executablePath ? { executablePath } : {}) });
    try {
        const context = await browser.newContext();
        const page = await context.newPage();
        const cspViolations = [];
        const pageErrors = [];
        const apiCalls = [];

        page.on('pageerror', err => pageErrors.push(err.message));
        await page.exposeFunction('__recordCspViolation', detail => cspViolations.push(detail));

        let revision = 'rev1';
        const workspace = {
            revision,
            validation: { valid: true, errors: [], warnings: [] },
            workspace: {
                id: 42,
                title: 'Framing Studio Browser Test',
                content: '<p>Supported editorial story.</p>',
                excerpt: 'Short summary.',
                featured_media: 9,
                image: {
                    url: 'https://desk.local/still-1600x900.svg',
                    width: 1600,
                    height: 900,
                    alt_text: 'Director on set',
                },
                framing: { focal_x: 50, focal_y: 30, zoom: 100, fit: 'cover', slots: {}, crops: {} },
                acf: { journal_image_credit: 'LUNARA FILM Archive', journal_image_alt: 'Director on set', journal_source_items: [] },
                publication: { gpt_publish_enabled: true },
            },
        };

        await page.route('https://desk.local/**', async route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/journal-desk/') {
                const bootstrap = JSON.stringify({
                    apiBase: 'https://desk.local/wp-json/lunara/v1/',
                    nonce: 'nonce',
                    siteUrl: 'https://desk.local/',
                    deskUrl: 'https://desk.local/journal-desk/',
                    settingsUrl: 'https://desk.local/wp-admin/',
                    name: 'Dalton',
                    version: '2.1.0',
                    timezone: 'America/Chicago',
                    maxUploadBytes: 10485760,
                });
                const html = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/desk/desk.css"></head><body><div id="journal-desk"></div><div id="announcements" class="sr-only" aria-live="polite"></div><script id="desk-config" type="application/json">${bootstrap}</script><script src="/assets/desk/desk-state.js" defer></script><script src="/assets/desk/desk.js" defer></script><script src="/csp-listener.js" defer></script></body></html>`;
                return route.fulfill({ status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Content-Security-Policy': cspHeader }, body: html });
            }
            if (url.pathname === '/csp-listener.js') {
                return route.fulfill({
                    status: 200,
                    headers: { 'Content-Type': 'application/javascript; charset=utf-8' },
                    body: "document.addEventListener('securitypolicyviolation', e => { if (window.__recordCspViolation) window.__recordCspViolation(e.violatedDirective + ':' + e.blockedURI); });",
                });
            }
            if (url.pathname === '/assets/desk/desk.css') {
                return route.fulfill({ status: 200, headers: { 'Content-Type': 'text/css; charset=utf-8' }, body: fs.readFileSync(path.join(deskDir, 'desk.css'), 'utf8') });
            }
            if (url.pathname === '/assets/desk/desk-state.js') {
                return route.fulfill({ status: 200, headers: { 'Content-Type': 'application/javascript; charset=utf-8' }, body: fs.readFileSync(path.join(deskDir, 'desk-state.js'), 'utf8') });
            }
            if (url.pathname === '/assets/desk/desk.js') {
                return route.fulfill({ status: 200, headers: { 'Content-Type': 'application/javascript; charset=utf-8' }, body: fs.readFileSync(path.join(deskDir, 'desk.js'), 'utf8') });
            }
            if (url.pathname === '/still-1600x900.svg') {
                return route.fulfill({ status: 200, headers: { 'Content-Type': 'image/svg+xml' }, body: sampleSvg });
            }
            if (url.pathname.startsWith('/wp-json/lunara/v1/')) {
                apiCalls.push({ path: url.pathname, method: route.request().method(), body: route.request().postData() });
                let payload = {};
                if (url.pathname.endsWith('/wire')) {
                    payload = { stories: [], sources: [], counts: { total: 0, covered: 0 }, availability: { ready: true, can_refresh: true } };
                } else if (url.pathname.endsWith('/dispatch/pitches')) {
                    payload = { pitch_mode: true, pitches: [] };
                } else if (url.pathname.endsWith('/journal/desk')) {
                    payload = { drafts: [{ id: 42, title: 'Framing Studio Browser Test', source_count: 0, modified_gmt: '2026-10-24T12:00:00Z' }], draft_count: 1, dispatch: {}, pagination: {} };
                } else if (url.pathname.endsWith('/app/settings')) {
                    payload = { version_id: 1, config_version: '1.0.0', publication: { enabled: true, can_publish: true }, voice: { summary: '', current_refinement: '', banned_phrases: [] }, sources: [], selection: {} };
                } else if (url.pathname.endsWith('/drafts/42')) {
                    payload = workspace;
                } else if (url.pathname.endsWith('/media/9/crop')) {
                    const req = JSON.parse(route.request().postData() || '{}');
                    revision = 'rev2';
                    payload = {
                        cropped: true,
                        attachment_id: 9,
                        aspect: req.aspect,
                        slot: req.slot,
                        attached_to_post: true,
                        revision,
                        crop: {
                            url: 'https://desk.local/still-1600x900.svg',
                            width: 1200,
                            height: 675,
                            source_width: 1600,
                            source_height: 900,
                            aspect: req.aspect,
                            slot: req.slot,
                            focal_x: req.focal_x,
                            focal_y: req.focal_y,
                            zoom: req.zoom,
                            fit: req.fit,
                        },
                        crops: {
                            [req.aspect]: {
                                url: 'https://desk.local/still-1600x900.svg',
                                width: 1200,
                                height: 675,
                                source_width: 1600,
                                source_height: 900,
                                aspect: req.aspect,
                                slot: req.slot,
                                focal_x: req.focal_x,
                                focal_y: req.focal_y,
                                zoom: req.zoom,
                                fit: req.fit,
                            },
                        },
                    };
                } else if (url.pathname.endsWith('/app/publishing')) {
                    payload = {
                        timezone: 'America/Chicago',
                        today: '2026-10-24',
                        published_today: 1,
                        target_per_day: 3,
                        reserve_target: 9,
                        ready_count: 1,
                        coverage_days: 1,
                        scheduled: [],
                        reserve: [],
                        attention: [],
                        publication: { enabled: true, can_publish: true },
                        recent_published: [{
                            id: 99,
                            title: 'Published Framed Story',
                            date: '2026-10-24 14:00:00',
                            published_at: '2026-10-24T14:00:00Z',
                            url: 'https://desk.local/journal/99/',
                            thumbnail: 'https://desk.local/still-1600x900.svg',
                            framing: { focal_x: 24, focal_y: 36, zoom: 110, fit: 'cover' },
                        }],
                    };
                }
                return route.fulfill({ status: 200, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
            }
            return route.abort();
        });

        await page.setViewportSize({ width: 375, height: 900 });
        await page.goto('https://desk.local/journal-desk/', { waitUntil: 'networkidle' });
        await page.click('[data-view="queue"]');
        await page.waitForSelector('[data-draft="42"]');
        await page.click('[data-draft="42"]');
        await page.waitForSelector('[data-framing-studio]');

        for (const width of [320, 375, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            const metrics = await page.evaluate(() => {
                const studio = document.querySelector('[data-framing-studio]');
                const stage = document.querySelector('[data-framing-stage]');
                const controls = Array.from(studio.querySelectorAll('button, input[type="range"]'));
                const shortControls = controls
                    .filter(el => el.getBoundingClientRect().height < 44)
                    .map(el => `${el.tagName}.${el.className}:${el.getBoundingClientRect().height}`);
                const smallTexts = Array.from(studio.querySelectorAll('button, .label, .help'))
                    .filter(el => parseFloat(getComputedStyle(el).fontSize) < 13)
                    .map(el => `${el.tagName}.${el.className}:${getComputedStyle(el).fontSize}`);
                return {
                    touchAction: getComputedStyle(stage).touchAction,
                    shortControls,
                    smallTexts,
                    overflow: document.documentElement.scrollWidth > window.innerWidth,
                    scrollWidth: document.documentElement.scrollWidth,
                    innerWidth: window.innerWidth,
                };
            });
            assert.equal(metrics.touchAction, 'none', `${width}px framing stage must set touch-action: none`);
            assert.deepEqual(metrics.shortControls, [], `${width}px all framing controls must be >= 44px`);
            assert.deepEqual(metrics.smallTexts, [], `${width}px all framing text must be >= 13px`);
            assert.equal(metrics.overflow, false, `${width}px desk review must fit viewport (${metrics.scrollWidth} > ${metrics.innerWidth})`);
        }

        // Real pointer drag across stage updates crosshair and live preview objectPosition.
        await page.setViewportSize({ width: 375, height: 900 });
        await page.locator('[data-framing-stage]').evaluate(el => el.scrollIntoView({ block: 'center', inline: 'nearest' }));
        const box = await page.locator('[data-framing-stage-img]').boundingBox();
        assert.ok(box && box.width > 50 && box.height > 30, 'Framing stage image must paint with positive bounds');
        await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5);
        await page.mouse.down();
        await page.mouse.move(box.x + box.width * 0.2, box.y + box.height * 0.7, { steps: 5 });
        await page.mouse.up();

        const afterDrag = await page.evaluate(() => ({
            left: document.querySelector('[data-framing-crosshair]').style.left,
            top: document.querySelector('[data-framing-crosshair]').style.top,
            objPos: document.querySelector('[data-framing-preview-img]').style.objectPosition,
        }));
        assert.equal(afterDrag.left, '20%');
        assert.equal(afterDrag.top, '70%');
        assert.equal(afterDrag.objPos, '20% 70%');

        await page.click('#apply-crop-button');
        await page.waitForSelector('.notice');
        assert.ok(apiCalls.some(c => c.path.endsWith('/media/9/crop')), 'Browser Apply Crop must hit crop endpoint');

        await page.click('[data-view="publishing"]');
        await page.waitForSelector('.publishing-thumb');
        const pubThumb = await page.evaluate(() => {
            const img = document.querySelector('.publishing-thumb');
            return {
                objectPosition: img.style.objectPosition,
                objectFit: img.style.objectFit,
                overflow: document.documentElement.scrollWidth > window.innerWidth,
            };
        });
        assert.equal(pubThumb.objectPosition, '24% 36%');
        assert.equal(pubThumb.objectFit, 'cover');
        assert.equal(pubThumb.overflow, false, 'Publishing with framed thumbnails must not overflow 375px mobile viewport');

        assert.deepEqual(cspViolations, [], 'Desk Framing Studio must cause zero CSP violations under style-src self');
        assert.deepEqual(pageErrors, [], 'Desk Framing Studio must raise zero runtime page errors');

        console.log('Desk Framing Studio browser CSP, pointer-drag, 44px touch target, 13px floor, and mobile/desktop viewport checks passed.');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exit(1);
});

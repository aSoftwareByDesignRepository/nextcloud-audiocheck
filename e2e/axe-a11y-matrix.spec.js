// @ts-check
/**
 * Axe a11y matrix — WCAG 2.1 A/AA over every declared surface × theme.
 *
 * One run per (surface, theme) at 1280×800 against the whole rendered page —
 * the Nextcloud chrome around the app is deliberately included: what a user
 * actually gets is the full document, and undecidable NC-chrome results land
 * in the "needs review" table of the report instead of being suppressed.
 *
 * Policy: a WCAG 2.1 A/AA *violation* fails the cell. *Incomplete* results
 * (axe could not decide, e.g. color-contrast under layered backgrounds) are
 * collected into craft/web/axe-report.md for human review — listed, never
 * hidden.
 *
 * Themes are emulated per page via helpers/matrix.js applyThemeClass (the
 * exact classes/attributes Nextcloud theming emits). Nothing is persisted to
 * the fixture user, so this spec runs in the regular parallel pool under its
 * own `axe` project:
 *   npx playwright test e2e/axe-a11y-matrix.spec.js --project=axe
 */
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const {
	MANIFEST,
	OUT_DIR,
	appUrl,
	resolveSurfacePath,
	waitForSurface,
	applyThemeClass,
} = require('./helpers/matrix.js');
const { login, resolveE2eCreds } = require('../tests/e2e/helpers/auth.js');

const APP = '/apps/audiocheck';
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];
const THEMES = ['light', 'dark', 'light-highcontrast'];
// The axe matrix always scans at desktop width; responsive coverage is the
// screenshot matrix's job.
const AXE_VIEWPORT = { width: 1280, height: 800 };

const runs = [];

function hasAnyCreds() {
	return !!(
		process.env.NC_ADMIN_USER
		|| process.env.E2E_USER
		|| fs.existsSync(path.join(__dirname, '..', '.auth', 'storage-state.json'))
	);
}

async function ensureAuthed(page) {
	if (process.env.NC_ADMIN_USER || process.env.E2E_USER) {
		await login(page, resolveE2eCreds('ADMIN'));
	}
}

function impactCounts(violations) {
	const byImpact = {};
	for (const v of violations) {
		const key = v.impact || 'unknown';
		byImpact[key] = (byImpact[key] || 0) + 1;
	}
	return byImpact;
}

function writeReport() {
	fs.mkdirSync(OUT_DIR, { recursive: true });
	const totalRuns = runs.length;
	const violations = runs.reduce((n, r) => n + r.violations.length, 0);
	const byImpact = {};
	for (const r of runs) {
		for (const [impact, count] of Object.entries(impactCounts(r.violations))) {
			byImpact[impact] = (byImpact[impact] || 0) + count;
		}
	}
	const passes = runs.reduce((n, r) => n + r.passes.length, 0);
	const incompleteRows = [];
	for (const r of runs) {
		for (const inc of r.incomplete) {
			const selectors = (inc.nodes || [])
				.map((node) => `\`${(node.target || []).join(', ')}\``)
				.join('<br>');
			incompleteRows.push(`| ${r.surface} | ${r.theme} | ${inc.id} | ${selectors} |`);
		}
	}
	const violationRows = [];
	for (const r of runs) {
		for (const v of r.violations) {
			const selectors = (v.nodes || [])
				.map((node) => `\`${(node.target || []).join(', ')}\``)
				.join('<br>');
			violationRows.push(`| ${r.surface} | ${r.theme} | ${v.id} | ${v.impact || ''} | ${selectors} |`);
		}
	}
	const lines = [
		'# AudioCheck axe matrix (WCAG 2.1 A/AA)',
		'',
		`Generated: ${new Date().toISOString()} · viewport ${AXE_VIEWPORT.width}×${AXE_VIEWPORT.height} · tags ${TAGS.join(', ')}`,
		'',
		`Runs: ${totalRuns} · violations: ${violations} · by impact: ${JSON.stringify(byImpact)} · rule passes: ${passes} · incomplete: ${incompleteRows.length}`,
		'',
	];
	if (violations === 0) {
		lines.push('Clean: no WCAG 2.1 A/AA violations on any page × theme.', '');
	} else {
		lines.push(
			`## Violations (${violations}) — each is a release blocker`,
			'',
			'| page | theme | rule | impact | selectors |',
			'| --- | --- | --- | --- | --- |',
			...violationRows,
			'',
		);
	}
	lines.push(
		'## Needs review (axe could not decide automatically)',
		'',
		'| page | theme | rule | selectors |',
		'| --- | --- | --- | --- |',
		...incompleteRows,
		'',
	);
	fs.writeFileSync(path.join(OUT_DIR, 'axe-report.md'), lines.join('\n'));
}

test.describe('AXE_A11Y_MATRIX', () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!hasAnyCreds(), 'Requires NC_* / E2E_* credentials or .auth/storage-state.json');
		await ensureAuthed(page);
		await page.setViewportSize(AXE_VIEWPORT);
	});

	for (const surface of MANIFEST.surfaces) {
		for (const theme of THEMES) {
			test(`axe ${surface.id} @ ${theme}`, async ({ page }) => {
				// The playlist-detail surface has no seeded id in this spec —
				// the built-in Favorites view renders the same playlist shell.
				const url = appUrl(resolveSurfacePath(surface, 'favorites'));
				await page.goto(url, { waitUntil: 'domcontentloaded' });
				await waitForSurface(page, surface);
				await applyThemeClass(page, theme);
				await page.evaluate(() => new Promise((r) =>
					requestAnimationFrame(() => requestAnimationFrame(r))));
				const results = await new AxeBuilder({ page })
					.withTags(TAGS)
					.exclude('.ac-toast')
					.exclude('.ac-toast-fallback')
					.analyze();
				runs.push({
					surface: surface.id,
					theme,
					violations: results.violations,
					passes: results.passes,
					incomplete: results.incomplete,
				});
				expect(
					results.violations,
					`axe ${surface.id} @ ${theme}: ` + JSON.stringify(results.violations, null, 2),
				).toEqual([]);
			});
		}
	}

	test.afterAll(() => {
		writeReport();
	});
});

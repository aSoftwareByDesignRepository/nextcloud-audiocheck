const fs = require('fs');
const path = require('path');
const { defineConfig } = require('@playwright/test');

function resolveStorageState() {
	if (process.env.E2E_STORAGE_STATE) {
		const resolved = path.resolve(process.env.E2E_STORAGE_STATE);
		return fs.existsSync(resolved) ? resolved : undefined;
	}
	const autoPath = path.join(__dirname, '.auth', 'storage-state.json');
	if (fs.existsSync(autoPath)) {
		return autoPath;
	}
	return undefined;
}

// Specs that mutate shared instance state — the same Nextcloud instance and
// fixture users as every other parallel spec. ds-chrome-surfaces flips the
// app access policy through /api/admin/policy while probing denied/user/admin
// surfaces, so it must not interleave with siblings that render or validate
// the same policy-controlled chrome. These run serialized via project deps
// below (same recipe as budgetcheck/arbeitszeitcheck).
const STATEFUL_SPECS = [
	/ds-chrome-surfaces\.spec\.js/,
]

module.exports = defineConfig({
	globalSetup: require.resolve('./e2e/global-setup.js'),
	testDir: '.',
	globalTeardown: './e2e/global-teardown.mjs',

	testMatch: ['e2e/**/*.spec.js', 'tests/e2e/**/*.spec.js'],
	timeout: 60_000,
	expect: { timeout: 10_000 },
	use: {
		headless: true,
		baseURL: (process.env.E2E_BASE || process.env.BASE_URL || process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, ''),
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		storageState: resolveStorageState(),
	},
	reporter: [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
	projects: [
		{
			name: 'chromium',
			testIgnore: STATEFUL_SPECS,
		},
		...STATEFUL_SPECS.map((match, i) => ({
			name: `stateful-${i}`,
			testMatch: match,
			dependencies: [i === 0 ? 'chromium' : `stateful-${i - 1}`],
		})),
	],
});

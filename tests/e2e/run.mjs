// End-to-end walk of the FluxImporter admin against a local WordPress (wp-env or test.test).
// Every locator is scoped to the plugin's React root so WordPress admin chrome
// (sidebar "Posts", "Editor", ...) can never be matched by accident.

import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname( fileURLToPath( import.meta.url ) );
const require = createRequire( import.meta.url );
const { chromium } = require( 'playwright' );

// Overridable so this is not tied to one machine. CHROME_PATH is needed because the
// bundled browser build may not match the installed playwright version.
const CHROME_PATH = process.env.CHROME_PATH || undefined;
const SHOTS = `${ HERE }/shots`;
mkdirSync( SHOTS, { recursive: true } );

const BASE = process.env.WP_BASE || 'https://test.test';
const ADMIN = `${ BASE }/wp-admin`;
const USER = process.env.WP_USER || 'e2ebot';
const PASS = process.env.WP_PASS || 'E2eBot!Pass123';

// This walk overwrites the shared flux_importer_settings option: it saves AI instructions
// and settings, and resets the whole option at the end — taking the predecessor plugin's
// real settings with it unless they were snapshotted first. Refuse to run blind.
if ( '1' !== process.env.FLUX_E2E_ACK_SETTINGS_RESET ) {
	// eslint-disable-next-line no-console
	console.error(
		[
			'',
			'Refusing to run: this walk overwrites the shared flux_importer_settings option',
			'(AI instructions, and a full reset at the end), which would discard the',
			"predecessor plugin's real settings stored under the same option.",
			'',
			'Snapshot the option first — see .claude/skills/importer-e2e/SKILL.md (Setup) —',
			'then rerun with FLUX_E2E_ACK_SETTINGS_RESET=1.',
			'',
		].join( '\n' )
	);
	process.exit( 2 );
}

const CSV_FIXTURE = `${ HERE }/fixture-semicolons.csv`;
const NAME = `E2E Semicolons ${ Date.now() }`;
// The rollback dialog's screenshots are named after the admin colour scheme the walk runs under.
const SCHEME = process.env.FLUX_E2E_SCHEME || 'default';
// Where the site fetches the walk's feed (tests/e2e/mu-plugins/flux-e2e-feed.php) from itself: on
// wp-env, the WordPress container answers on http://localhost.
const FEED_BASE =
	process.env.FLUX_E2E_FEED_BASE || ( /^http:\/\/localhost:\d+$/.test( BASE ) ? 'http://localhost' : BASE );

const consoleErrors = [];
const pageErrors = [];
const failedRequests = [];
const steps = [];
let shotN = 0;

const log = ( m ) => console.log( m ); // eslint-disable-line no-console

async function shot( page, name ) {
	shotN += 1;
	const file = `${ SHOTS }/${ String( shotN ).padStart( 2, '0' ) }-${ name }.png`;
	await page.screenshot( { path: file, fullPage: true } );
	return file;
}

// FLUX_E2E_ONLY=connector-kinds,sources-add-a-source runs only those steps, after signing in.
const ONLY = ( process.env.FLUX_E2E_ONLY || '' ).split( ',' ).filter( Boolean );

async function step( page, name, fn ) {
	if ( ONLY.length > 0 && ! [ 'login', 'rest-root', ...ONLY ].includes( name ) ) {
		return null;
	}
	log( `\n== ${ name }` );
	try {
		const detail = await fn();
		steps.push( { name, ok: true, detail: detail ?? '' } );
		log( `   PASS ${ detail ? '- ' + detail : '' }` );
		return detail;
	} catch ( err ) {
		steps.push( { name, ok: false, detail: err.message.split( '\n' )[ 0 ] } );
		log( `   FAIL - ${ err.message.split( '\n' )[ 0 ] }` );
		await shot( page, `FAIL-${ name }` ).catch( () => {} );
		return null;
	}
}

const browser = await chromium.launch( {
	headless: true,
	...( CHROME_PATH ? { executablePath: CHROME_PATH } : {} ),
	args: [ `--host-resolver-rules=MAP ${ new URL( BASE ).hostname } 127.0.0.1` ],
} );
const context = await browser.newContext( {
	ignoreHTTPSErrors: true,
	viewport: { width: 1500, height: 1100 },
} );
const page = await context.newPage();

page.on( 'console', ( m ) => m.type() === 'error' && consoleErrors.push( m.text() ) );
page.on( 'pageerror', ( e ) => pageErrors.push( e.message ) );
page.on( 'response', async ( r ) => {
	if ( r.status() >= 400 && r.url().includes( '/wp-json/' ) ) {
		let body = '';
		try {
			body = ( await r.text() ).slice( 0, 400 );
		} catch {}
		failedRequests.push( `${ r.status() } ${ r.request().method() } ${ r.url() }\n      ${ body }` );
	}
} );

const importsApp = () => page.locator( '#flux-importer-imports' );
const settingsApp = () => page.locator( '#flux-importer-settings' );

/**
 * Calls the plugin's REST API from the admin page, with the nonce the page was given.
 *
 * @param {string} method The HTTP method.
 * @param {string} route  The route after the namespace ("jobs").
 * @param {Object} [body] A JSON body.
 * @return {Promise<{status: number, body: Object}>} The answer.
 */
async function rest( method, route, body ) {
	return page.evaluate(
		async ( [ m, r, b ] ) => {
			const { restUrl, restNonce } = window.__fluxRest();
			const res = await fetch( restUrl + r, {
				method: m,
				headers: {
					'X-WP-Nonce': restNonce,
					...( b ? { 'Content-Type': 'application/json' } : {} ),
				},
				body: b ? JSON.stringify( b ) : undefined,
			} );
			return { status: res.status, body: await res.json() };
		},
		[ method, route, body ]
	);
}

// Sets the walk's stub AI provider (tests/e2e/mu-plugins/flux-e2e-ai-stub.php), which answers through WordPress
// 7.0's AI Client on the site itself: 'off' (not connected), 'fail' (connected, answers 503) or 'map' (connected,
// answers a mapping suggestion).
async function stubAi( mode ) {
	const res = await page.evaluate(
		async ( [ on ] ) => {
			const { restUrl, restNonce } = window.__fluxRest();
			const url = restUrl.replace( /flux-importer\/v1\/?$/, 'flux-e2e/v1/ai' );
			const r = await fetch( url, {
				method: 'POST',
				headers: { 'X-WP-Nonce': restNonce, 'Content-Type': 'application/json' },
				body: JSON.stringify( { mode: on } ),
			} );
			return { status: r.status, body: await r.json() };
		},
		[ mode ]
	);
	if ( 200 !== res.status ) {
		throw new Error(
			'the stub AI provider did not answer — is flux-e2e-ai-stub.php installed in wp-content/mu-plugins? '
				+ JSON.stringify( res.body ).slice( 0, 200 )
		);
	}
}

let fileId = null;
let templateId = null;
let jobId = null;

/**
 * Deletes the posts the walk's import created (its real job's `created` rows), through the core
 * REST API, so the walk runs again on the same site with the same keys.
 *
 * @return {Promise<string>} What it removed.
 */
async function removeWalkPosts() {
	if ( null === jobId ) {
		return 'no dry run, so no posts';
	}
	if ( ! page.url().includes( 'page=flux-importer' ) ) {
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
	}
	const dry = await rest( 'GET', `jobs/${ jobId }` );
	const real = dry.body?.startedAs ?? null;
	if ( null === real ) {
		return 'the dry run was not started, so no posts';
	}
	const rows = await rest( 'GET', `jobs/${ real }/records?limit=200` );
	const ids = ( rows.body.items ?? [] )
		.filter( ( r ) => 'created' === r.status && r.entityId )
		.map( ( r ) => r.entityId );
	const gone = await page.evaluate( async ( postIds ) => {
		const { restUrl, restNonce } = window.__fluxRest();
		const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
		const statuses = [];
		for ( const id of postIds ) {
			const res = await fetch( `${ core }posts/${ id }?force=true`, {
				method: 'DELETE',
				headers: { 'X-WP-Nonce': restNonce },
			} );
			statuses.push( res.status );
		}
		return statuses;
	}, ids );
	// The walk's rollback moved the posts to the Trash; one deleted already answers 404.
	if ( gone.some( ( status ) => 200 !== status && 404 !== status ) ) {
		throw new Error( `deleting posts ${ ids.join( ', ' ) } answered ${ gone.join( ', ' ) }` );
	}
	return `deleted posts ${ ids.join( ', ' ) || '(none)' } of job ${ real }`;
}

// Everything from the login on runs inside `try`, so the posts the walk made go however it ends.
try {
	// ---------------------------------------------------------------- login
	await step( page, 'login', async () => {
		// After load: the login page's script moves the focus once it runs, which can send typing to the wrong field.
		await page.goto( `${ BASE }/wp-login.php`, { waitUntil: 'load' } );
		await page.fill( '#user_login', USER );
		await page.fill( '#user_pass', PASS );
		await Promise.all( [
			page.waitForURL( /wp-admin/, { timeout: 30000 } ),
			page.click( '#wp-submit' ),
		] );
		return 'logged in';
	} );

	// The imports screen has no fluxImporterMain (Task 15): the walk's REST calls take the root from
	// the settings screen's and the nonce from core's apiFetch on the page they run on.
	await step( page, 'rest-root', async () => {
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, { waitUntil: 'networkidle' } );
		const root = await page.evaluate( () => window.fluxImporterMain.restUrl );
		await context.addInitScript( ( url ) => {
			window.__fluxRest = () =>
				window.fluxImporterMain ?? { restUrl: url, restNonce: window.wp?.apiFetch?.nonceMiddleware?.nonce };
		}, root );
		const probe = await page.evaluate( () => typeof window.__fluxRest );
		if ( 'undefined' !== probe ) {
			throw new Error( 'the init script ran early' );
		}
		return root;
	} );

	// The plugin keeps no AI provider or key of its own: the AI tab says what WordPress's AI Client has. The
	// walk's stub provider starts disconnected, so the tab points to Settings → Connectors.
	await step( page, 'settings-ai-off', async () => {
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, { waitUntil: 'networkidle' } );
		await settingsApp().waitFor( { timeout: 20000 } );
		await stubAi( 'off' );
		await page.reload( { waitUntil: 'networkidle' } );
		await settingsApp().waitFor( { timeout: 20000 } );
		await page.waitForTimeout( 1500 );
		await settingsApp().getByRole( 'tab', { name: 'AI' } ).click();
		await page.waitForTimeout( 800 );
		const t = await settingsApp().innerText();
		if ( /API key|Provider/.test( t ) ) {
			throw new Error( 'the AI tab still offers a provider or a key: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		if ( ! /Connect an AI provider under Settings → Connectors/.test( t ) ) {
			throw new Error( 'the AI tab does not point to Connectors: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		const link = settingsApp().getByRole( 'link', { name: /Open Connectors/ } );
		if ( ! /options-connectors\.php$/.test( ( await link.getAttribute( 'href' ) ) || '' ) ) {
			throw new Error( 'Open Connectors does not lead to Settings → Connectors' );
		}
		await shot( page, 'settings-ai-off' );
		return 'no provider connected: the AI tab points to Settings → Connectors, with no key field';
	} );

	// ------------------------------------------------------------------ settings
	// General offers the Last import column and no chunk size (Task 24d: a job's steps are bounded by
	// time, so a record count did nothing). The range error is the AI tab's Instructions, at most 4000 characters.
	await step( page, 'settings-page-renders', async () => {
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, {
			waitUntil: 'networkidle',
		} );
		await settingsApp().waitFor( { timeout: 20000 } );
		await page.waitForTimeout( 2000 );
		await shot( page, 'settings-general' );
		// Scoped to the app: "Settings" appears all over wp-admin, so matching the whole
		// body would pass on a page where the app never mounted.
		const generalTab = settingsApp().getByRole( 'tab', { name: 'General' } );
		if ( ( await generalTab.count() ) === 0 ) {
			throw new Error( 'no General tab' );
		}
		const columns = settingsApp().getByRole( 'group', { name: 'Show a Last import column' } );
		if ( ( await columns.getByRole( 'checkbox', { name: 'Pages' } ).count() ) !== 1 ) {
			throw new Error( 'no Pages checkbox under Show a Last import column' );
		}
		const t = await settingsApp().innerText();
		if ( /Chunk size|Records processed per request/i.test( t ) ) {
			throw new Error( 'the General tab still offers a chunk size' );
		}
		return 'General shows the Last import column and no chunk size';
	} );

	await step( page, 'settings-rejects-out-of-range', async () => {
		await settingsApp().getByRole( 'tab', { name: 'AI' } ).click();
		await page.waitForTimeout( 800 );
		await settingsApp().getByLabel( 'Instructions' ).fill( 'x'.repeat( 4001 ) );
		await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
		await page.waitForTimeout( 2500 );
		await shot( page, 'settings-range-error' );
		const t = await settingsApp().innerText();
		if ( ! /out of range/i.test( t ) ) {
			throw new Error( 'no inline range error: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		return 'inline error shown';
	} );

	await step( page, 'settings-save-last-import-pages', async () => {
		await settingsApp().getByLabel( 'Instructions' ).fill( '' );
		await settingsApp().getByRole( 'tab', { name: 'General' } ).click();
		await page.waitForTimeout( 800 );
		const pages = settingsApp()
			.getByRole( 'group', { name: 'Show a Last import column' } )
			.getByRole( 'checkbox', { name: 'Pages' } );
		await pages.check();
		await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
		await page.waitForTimeout( 2500 );
		await shot( page, 'settings-saved' );
		const t = await settingsApp().innerText();
		if ( ! /Settings saved/i.test( t ) ) {
			throw new Error( 'no success notice: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		if ( /out of range/i.test( t ) ) {
			throw new Error( 'the range error did not clear after a good save' );
		}
		return 'saved';
	} );

	await step( page, 'settings-persist-after-reload', async () => {
		await page.reload( { waitUntil: 'networkidle' } );
		await settingsApp().waitFor( { timeout: 20000 } );
		await page.waitForTimeout( 2000 );
		const pages = settingsApp()
			.getByRole( 'group', { name: 'Show a Last import column' } )
			.getByRole( 'checkbox', { name: 'Pages' } );
		if ( ! ( await pages.isChecked() ) ) {
			throw new Error( 'Pages did not stay ticked' );
		}
		// Back as it was: a later step turns the column on for posts itself.
		await pages.uncheck();
		await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
		await settingsApp().getByText( 'Settings saved.' ).first().waitFor( { timeout: 10000 } );
		await settingsApp().getByRole( 'tab', { name: 'Advanced' } ).click();
		await page.waitForTimeout( 800 );
		await shot( page, 'settings-advanced' );
		const t = await settingsApp().innerText();
		// Nothing queues imports in Redis, so the tab offers no Redis settings (Task 24 fix round 1).
		if ( ! /Let AI agents use the import tools/.test( t ) || ! /Reset to defaults/.test( t ) || /Redis/i.test( t ) ) {
			throw new Error( 'advanced tab incomplete: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		return 'Pages persisted (then unticked); Advanced tab renders';
	} );

	// Task 19 fix round 1 (Ruling 64): agent access is off until an administrator turns it on; on, the tab lists
	// the 8 tools; saved and reloaded, it stays on; turned off again at the end.
	await step( page, 'settings-agent-access', async () => {
		const box = () => settingsApp().getByLabel( 'Let AI agents use the import tools' );
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, { waitUntil: 'networkidle' } );
		await settingsApp().waitFor( { timeout: 20000 } );
		await settingsApp().getByRole( 'tab', { name: 'Advanced' } ).click();
		await page.waitForTimeout( 800 );
		const before = await rest( 'GET', 'settings' );
		if ( 'off' !== before.body?.data?.agent?.state || ( await box().isChecked() ) ) {
			throw new Error( 'agent access was not off: ' + JSON.stringify( before.body?.data?.agent ).slice( 0, 200 ) );
		}
		let t = await settingsApp().innerText();
		if ( ! /whatever this setting says/.test( t ) || /flux-importer\/dry-run/.test( t ) ) {
			throw new Error( 'the off state is wrong: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		await box().check();
		await page.waitForTimeout( 300 );
		t = await settingsApp().innerText();
		const listed = [ 'list-templates', 'get-template', 'list-sources', 'list-schedules', 'dry-run', 'start-import',
			'next-batch', 'import-status' ].filter( ( n ) => t.includes( `flux-importer/${ n }` ) );
		if ( 8 !== listed.length ) {
			throw new Error( `the tab lists ${ listed.length } of the 8 tools` );
		}
		await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
		await page.waitForTimeout( 2000 );
		await page.reload( { waitUntil: 'networkidle' } );
		await settingsApp().waitFor( { timeout: 20000 } );
		await settingsApp().getByRole( 'tab', { name: 'Advanced' } ).click();
		await page.waitForTimeout( 800 );
		if ( ! ( await box().isChecked() ) ) {
			throw new Error( 'agent access did not stay on after a reload' );
		}
		const on = await rest( 'GET', 'settings' );
		if ( 'on' !== on.body?.data?.agent?.state ) {
			throw new Error( 'the server does not say on: ' + JSON.stringify( on.body?.data?.agent ).slice( 0, 200 ) );
		}
		await shot( page, `settings-agent-access-on-1280-${ SCHEME }` );
		await page.setViewportSize( { width: 390, height: 900 } );
		await page.waitForTimeout( 500 );
		const wide = await page.evaluate( () => document.documentElement.scrollWidth > window.innerWidth + 1 );
		await shot( page, `settings-agent-access-on-390-${ SCHEME }` );
		await page.setViewportSize( { width: 1500, height: 1100 } );
		if ( wide ) {
			throw new Error( 'the Advanced tab scrolls sideways at 390 px' );
		}
		await box().uncheck();
		await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
		await page.waitForTimeout( 2000 );
		const off = await rest( 'GET', 'settings' );
		if ( 'off' !== off.body?.data?.agent?.state ) {
			throw new Error( 'agent access did not turn off' );
		}
		return 'off by default; on lists the 8 tools and survives a reload; off again';
	} );

	// With a provider connected to WordPress, the AI tab says the suggestions use it. The stub answers 503 to every
	// prompt until the AI suggestions step, so the wizard asks it and falls back to name matching.
	await step( page, 'settings-ai-connected', async () => {
		await stubAi( 'fail' );
		await page.reload( { waitUntil: 'networkidle' } );
		await settingsApp().waitFor( { timeout: 20000 } );
		await page.waitForTimeout( 1500 );
		await settingsApp().getByRole( 'tab', { name: 'AI' } ).click();
		await page.waitForTimeout( 800 );
		const t = await settingsApp().innerText();
		if ( ! /An AI provider is connected to WordPress/.test( t ) ) {
			throw new Error( 'the AI tab does not see the provider: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		const status = await rest( 'GET', 'ai/status' );
		if ( true !== status.body?.data?.available ) {
			throw new Error( `ai/status answered ${ JSON.stringify( status.body ).slice( 0, 200 ) }` );
		}
		await shot( page, 'settings-ai-connected' );
		return 'a provider connected to WordPress: the AI tab and ai/status say so';
	} );

	// ------------------------------------------------------- the New import wizard
	// Task 15: the walk's import goes through the wizard. Source takes the CSV upload (semicolons),
	// Map fills the Key and the Title by name matching and adds the price as a custom field, Options
	// save it as the walk's template, Preview makes and shows the dry run, and Run import runs it.
	// The same file through the saved template again changes nothing: Preview and Run say so.

	const wizard = () => page.goto( `${ ADMIN }/admin.php?page=flux-importer&view=new`, { waitUntil: 'networkidle' } );
	const noSideways = async ( what ) => {
		const over = await page.evaluate(
			() => document.documentElement.scrollWidth - document.documentElement.clientWidth
		);
		if ( over > 0 ) {
			throw new Error( `${ what } scrolls sideways by ${ over }px` );
		}
	};
	// Each step's pictures at the desktop and phone widths, under the walk's colour scheme.
	// The labels of the form controls a person can see, so a phone width hides none of them.
	const shownControls = () =>
		importsApp()
			.locator( 'select, textarea, input:not([type="hidden"])' )
			.evaluateAll( ( controls ) =>
				controls
					.filter( ( el ) => el.checkVisibility() )
					.map( ( el ) => el.getAttribute( 'aria-label' ) || el.labels?.[ 0 ]?.innerText || el.id || el.name )
			);
	const bothWidths = async ( name ) => {
		let wide = [];
		for ( const width of [ 1280, 390 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await page.waitForTimeout( 400 );
			await noSideways( `${ name } at ${ width }px` );
			await shot( page, `${ name }-${ SCHEME }-${ width }` );
			const shown = await shownControls();
			if ( 1280 === width ) {
				wide = shown;
			} else {
				const hidden = wide.filter( ( label ) => ! shown.includes( label ) );
				if ( hidden.length ) {
					throw new Error( `${ name } at 390px hides ${ hidden.join( ', ' ) }` );
				}
				// WordPress 7.1 prints a cell's data-colname over the primary cell too.
				const labelled = await importsApp()
					.locator( 'td.column-primary' )
					.evaluateAll( ( cells ) =>
						cells.filter( ( td ) => /^["'].+["']$/.test( getComputedStyle( td, '::before' ).content ) ).length
					);
				if ( labelled ) {
					throw new Error( `${ name } at 390px writes a column name over ${ labelled } primary cells` );
				}
			}
		}
		await page.setViewportSize( { width: 1280, height: 900 } );
	};
	const chooseFile = async ( file ) => {
		await importsApp().locator( 'input[type="file"]' ).setInputFiles( file );
		await importsApp().getByLabel( 'Delimiter' ).selectOption( ';' );
		await importsApp().getByRole( 'cell', { name: 'price', exact: true } ).waitFor( { timeout: 20000 } );
	};

	await step( page, 'wizard-upload-map-preview-run', async () => {
		await page.setViewportSize( { width: 1280, height: 900 } );
		await wizard();
		await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
		await chooseFile( CSV_FIXTURE );
		const sample = await importsApp().locator( '.flux-wizard-sample' ).innerText();
		if ( ! /3 records · 3 keys/.test( sample ) || ! sample.includes( 'Semicolon Lamp' ) ) {
			throw new Error( `the sample reads "${ sample.replace( /\s+/g, ' ' ).slice( 0, 200 ) }"` );
		}
		await bothWidths( 'wizard-source' );

		await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
		await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
		const key = await importsApp().getByLabel( 'Value for Key' ).inputValue();
		const title = await importsApp().getByLabel( 'Value for Title' ).inputValue();
		if ( 'sku' !== key || 'name' !== title ) {
			throw new Error( `name matching chose Key "${ key }" and Title "${ title }"` );
		}
		await importsApp().getByLabel( 'Custom field key' ).fill( 'price' );
		await importsApp().getByRole( 'button', { name: 'Add a custom field' } ).click();
		await importsApp().getByLabel( 'Value for Custom field price' ).selectOption( 'price' );
		const details = importsApp().getByRole( 'region', { name: 'Details: Custom field price' } );
		await details.getByLabel( 'Mapping type' ).selectOption( 'number' );
		await details.getByText( '19.50' ).waitFor( { timeout: 5000 } );
		await importsApp().getByLabel( 'Save as template' ).check();
		await importsApp().getByLabel( 'Template name' ).fill( NAME );
		await bothWidths( 'wizard-map' );

		await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
		await importsApp().getByText( 'Dry run of 3 records. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
		const tiles = await importsApp().locator( '.flux-imports-plan__tiles' ).innerText();
		if ( ! /3\s+to create/.test( tiles ) ) {
			throw new Error( `the plan's counts read "${ tiles.replace( /\n/g, ' ' ) }"` );
		}
		await importsApp().getByText( 'post_title: — → Semicolon Lamp' ).waitFor( { timeout: 10000 } );
		await importsApp().getByText( 'Entries will be published.' ).waitFor( { timeout: 5000 } );
		await bothWidths( 'wizard-preview' );

		await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
		await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 60000 } );
		const counts = await importsApp().locator( '.flux-imports-counts' ).innerText();
		if ( '3 created' !== counts.trim() ) {
			throw new Error( `the run's counts read "${ counts }"` );
		}
		const entries = importsApp().getByRole( 'link', { name: 'View the entries' } );
		if ( 'edit.php?post_type=post' !== ( await entries.getAttribute( 'href' ) ) ) {
			throw new Error( `View the entries goes to ${ await entries.getAttribute( 'href' ) }` );
		}
		await bothWidths( 'wizard-run' );

		const templates = await rest( 'GET', 'templates' );
		const saved = templates.body.items.find( ( t ) => t.name === NAME );
		if ( ! saved ) {
			throw new Error( 'the template saved from Options is not listed' );
		}
		templateId = saved.id;
		const full = await rest( 'GET', `templates/${ templateId }` );
		const fields = full.body.template.fields;
		if ( 'number' !== fields[ 'meta:price' ]?.type || 'name' !== fields.post_title?.from ) {
			throw new Error( `the saved template maps ${ JSON.stringify( fields ) }` );
		}
		const dry = await rest( 'GET', 'jobs?dryRun=1' );
		const mine = dry.body.items.find( ( j ) => j.templateId === templateId && j.startedAs );
		if ( ! mine ) {
			throw new Error( 'no dry run of the template was started' );
		}
		jobId = mine.id;
		const real = await rest( 'GET', `jobs/${ mine.startedAs }` );
		if ( 'wizard' !== real.body.origin || 3 !== real.body.counters.created ) {
			throw new Error( `the import: ${ JSON.stringify( real.body ).slice( 0, 200 ) }` );
		}
		return `saved "${ NAME }" (${ templateId }); dry run ${ jobId } planned 3 creates; the import ${ mine.startedAs } created 3`;
	} );

	await step( page, 'wizard-rerun-says-no-changes', async () => {
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer&view=new&template=${ encodeURIComponent( templateId ) }`, {
			waitUntil: 'networkidle',
		} );
		await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
		await chooseFile( CSV_FIXTURE );
		const picker = importsApp().getByLabel( 'Saved template' );
		if ( templateId !== ( await picker.inputValue() ) ) {
			throw new Error( `?template= did not preselect the template: ${ await picker.inputValue() }` );
		}
		await importsApp().getByRole( 'button', { name: 'Load template' } ).click();
		// A template that needs nothing re-mapped goes straight to Preview once the sample is read.
		await importsApp().getByRole( 'heading', { level: 2, name: 'Preview' } ).waitFor( { timeout: 20000 } );
		await importsApp().getByText( 'Dry run of 3 records. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
		await importsApp().locator( '.flux-imports-plan__none' ).getByText( 'No changes' ).waitFor( { timeout: 10000 } );
		const tiles = await importsApp().locator( '.flux-imports-plan__tiles' ).innerText();
		if ( ! /3\s+unchanged/.test( tiles ) ) {
			throw new Error( `the plan's counts read "${ tiles.replace( /\n/g, ' ' ) }"` );
		}
		await bothWidths( 'wizard-rerun-preview' );
		await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
		await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 60000 } );
		const counts = await importsApp().locator( '.flux-imports-counts' ).innerText();
		if ( 'No changes' !== counts.trim() ) {
			throw new Error( `the re-run's counts read "${ counts }"` );
		}
		await importsApp().getByText( '3 records were already up to date.' ).waitFor( { timeout: 5000 } );
		await bothWidths( 'wizard-rerun-run' );
		return 'the same file again: Preview "No changes" (3 unchanged), Run "No changes"';
	} );

	// Back while the AI provider answers (the walk holds the request): Map again offers the
	// suggestions by name, and Next: Preview is not held for good.
	await step( page, 'wizard-back-during-ai', async () => {
		let held = null;
		const asks = ( url ) => url.href.includes( 'suggest-mappings' );
		const hold = ( route ) => {
			held = route;
		};
		await page.route( asks, hold );
		try {
			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await chooseFile( CSV_FIXTURE );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( 'Asking the AI provider for suggestions…' ).waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'Back', exact: true } ).click();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 10000 } );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /^Suggestions by name matching\.$/ ).waitFor( { timeout: 10000 } );
			if ( ! ( await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).isEnabled() ) ) {
				throw new Error( 'Next: Preview stays disabled after Back during the AI request' );
			}
			if ( null === held ) {
				throw new Error( 'the wizard never asked the AI provider: is a provider set up?' );
			}
			await shot( page, `wizard-back-during-ai-${ SCHEME }` );
			return 'Back while the AI answered, then Map again: suggestions by name matching, Next: Preview enabled';
		} finally {
			await page.unroute( asks, hold );
			await held?.abort().catch( () => {} );
		}
	} );

	// Parity slice 13: the stub provider, connected to WordPress's AI Client, answers a mapping suggestion once
	// the prompt is EmDash's (system instruction, JSON schema, payload in <import_data>). Its answer maps Title and
	// Order, names two targets never sent, and asks a decimal comma the values don't have: Map shows the
	// AI's rows with the AI badge, drops the rest, and says so in plain words.
	await step( page, 'wizard-ai-suggestions', async () => {
		await stubAi( 'map' );
		const asked = [];
		const seen = ( response ) => {
			if ( response.url().includes( 'suggest-mappings' ) ) {
				asked.push( response );
			}
		};
		page.on( 'response', seen );
		try {
			await page.setViewportSize( { width: 1280, height: 900 } );
			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await chooseFile( CSV_FIXTURE );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( 'Suggestions by AI and name matching.' ).waitFor( { timeout: 60000 } );
			const value = ( field ) => importsApp().getByLabel( `Value for ${ field }` ).inputValue();
			const chosen = {
				key: await value( 'Key' ),
				title: await value( 'Title' ),
				order: await value( 'Order' ),
				author: await value( 'Author' ),
			};
			if ( 'sku' !== chosen.key || 'name' !== chosen.title || 'price' !== chosen.order || '' !== chosen.author ) {
				throw new Error( `the AI suggestions chose ${ JSON.stringify( chosen ) }` );
			}
			const titleRow = importsApp().getByRole( 'row' ).filter( { has: page.getByLabel( 'Value for Title' ) } );
			if ( ! /\bAI\b/.test( await titleRow.innerText() ) ) {
				throw new Error( `Title carries no AI badge: ${ ( await titleRow.innerText() ).replace( /\s+/g, ' ' ) }` );
			}
			await importsApp()
				.getByText(
					'2 AI suggestions named fields that do not exist and were dropped. 1 option the AI suggested is not allowed and was dropped.'
				)
				.waitFor( { timeout: 5000 } );
			const details = importsApp().getByRole( 'region', { name: 'Details: Order' } );
			if ( await details.count() ) {
				const type = await details.getByLabel( 'Mapping type' ).inputValue();
				if ( 'number' !== type ) {
					throw new Error( `Order maps as ${ type }` );
				}
			}
			const body = await asked[ 0 ]?.json();
			const answer = body?.data;
			if ( 'ai' !== answer?.method || 'wordpress' !== answer?.ai?.provider || 'flux-stub-model' !== answer?.ai?.model ) {
				throw new Error( `the route answered ${ JSON.stringify( answer ).slice( 0, 300 ) }` );
			}
			const order = answer.template?.fields?.menu_order;
			if ( 'number' !== order?.type || 'price' !== order?.from || 'decimal' in order ) {
				throw new Error( `Order's mapping is ${ JSON.stringify( order ) }` );
			}
			await bothWidths( 'wizard-map-ai' );
			return `Map: Key sku, Title name (AI), Order price as a number (AI, decimal comma dropped), Author left; sent ${ JSON.stringify( answer.sent ) }`;
		} finally {
			page.off( 'response', seen );
			await stubAi( 'fail' );
		}
	} );

	// A dry run that stopped (paused here, over REST, while the walk holds its first step) says so,
	// and Try again resumes it to its end.
	await step( page, 'wizard-dry-run-try-again', async () => {
		let held = null;
		const steps = ( url ) => /jobs(\/|%2F)\d+(\/|%2F)run/.test( url.href );
		const hold = ( route ) => {
			if ( held ) {
				route.continue();
				return;
			}
			held = route;
		};
		await wizard();
		await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
		await chooseFile( CSV_FIXTURE );
		await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
		await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
		await page.route( steps, hold );
		let id = null;
		try {
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			for ( let i = 0; i < 80 && null === held; i++ ) {
				await page.waitForTimeout( 250 );
			}
			if ( null === held ) {
				throw new Error( 'the dry run was never stepped' );
			}
			id = Number( /jobs(?:\/|%2F)(\d+)(?:\/|%2F)run/.exec( held.request().url() )[ 1 ] );
			const paused = await rest( 'POST', `jobs/${ id }/pause` );
			if ( 200 !== paused.status ) {
				throw new Error( `pausing the dry run answered ${ paused.status }` );
			}
			await held.continue();
		} finally {
			await page.unroute( steps, hold );
		}
		await importsApp().getByText( /^The dry run is paused after \d+ records?\. Nothing is written\.$/ ).waitFor( { timeout: 20000 } );
		if ( await importsApp().locator( '.flux-imports-plan__none' ).count() ) {
			throw new Error( 'the stopped dry run says "No changes"' );
		}
		if ( await importsApp().getByRole( 'button', { name: 'Run import' } ).isEnabled() ) {
			throw new Error( 'Run import is offered for a stopped dry run' );
		}
		await bothWidths( 'wizard-dry-run-stopped' );
		await importsApp().getByRole( 'button', { name: 'Try again' } ).click();
		await importsApp().getByText( 'Dry run of 3 records. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
		if ( ! ( await importsApp().getByRole( 'button', { name: 'Run import' } ).isEnabled() ) ) {
			throw new Error( 'Run import is not offered after Try again' );
		}
		const job = ( await rest( 'GET', `jobs/${ id }` ) ).body;
		if ( 'completed' !== job.status ) {
			throw new Error( `after Try again the dry run is ${ job.status }` );
		}
		return `dry run ${ id } paused mid-way: "paused" lead, no "No changes", Run import held; Try again resumed it to its end`;
	} );

	// The REST API keeps its own rules: a template of another version is refused, a second one under
	// a taken name too, and a real run starts only from a finished dry run.
	await step( page, 'rest-rules', async () => {
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer`, { waitUntil: 'networkidle' } );
		await importsApp().waitFor( { timeout: 20000 } );
		const csv = readFileSync( CSV_FIXTURE, 'utf8' );
		const answer = await page.evaluate( async ( text ) => {
			const { restUrl, restNonce } = window.__fluxRest();
			const form = new FormData();
			form.append( 'file', new File( [ text ], 'fixture-semicolons.csv', { type: 'text/csv' } ) );
			const res = await fetch( restUrl + 'files', {
				method: 'POST',
				headers: { 'X-WP-Nonce': restNonce },
				body: form,
			} );
			return { status: res.status, body: await res.json() };
		}, csv );
		if ( 201 !== answer.status ) {
			throw new Error( `upload answered ${ answer.status }: ${ JSON.stringify( answer.body ).slice( 0, 200 ) }` );
		}
		fileId = answer.body.data.id;
		const template = ( await rest( 'GET', `templates/${ templateId }` ) ).body.template;
		const bad = await rest( 'POST', 'templates', { name: `${ NAME } v2`, template: { ...template, version: 2 } } );
		if ( 400 !== bad.status || 'unsupported_template_version' !== bad.body.code ) {
			throw new Error( `a version 2 template answered ${ bad.status } ${ bad.body.code }` );
		}
		const again = await rest( 'POST', 'templates', { name: NAME, template } );
		if ( 409 !== again.status || 'name_taken' !== again.body.code ) {
			throw new Error( `a second save under the name answered ${ again.status } ${ again.body.code }` );
		}
		const real = await rest( 'POST', 'jobs', { templateId, fileId, delimiter: ';' } );
		if ( 409 !== real.status || 'dry_run_required' !== real.body.code ) {
			throw new Error( `a real run without a dry run answered ${ real.status } ${ real.body.code }` );
		}
		const both = await rest( 'POST', 'jobs', { templateId, template, fileId, dryRun: true } );
		if ( 400 !== both.status ) {
			throw new Error( `a saved and an inline template together answered ${ both.status }` );
		}
		const created = await rest( 'POST', 'jobs', { templateId, fileId, delimiter: ';', dryRun: true } );
		const early = await rest( 'POST', `jobs/${ created.body.id }/start` );
		if ( 409 !== early.status || 'dry_run_incomplete' !== early.body.code ) {
			throw new Error( `starting an unfinished dry run answered ${ early.status } ${ early.body.code }` );
		}
		const started = await rest( 'POST', `jobs/${ jobId }/start` );
		if ( 200 !== started.status ) {
			throw new Error( `starting the wizard's dry run again answered ${ started.status }` );
		}
		return 'version 2 and a taken name refused; no real run without a finished dry run; a started dry run answers its import';
	} );

	await step( page, 'verify-posts-created', async () => {
		await page.goto( `${ ADMIN }/edit.php?post_type=post&s=Semicolon`, { waitUntil: 'networkidle' } );
		await page.waitForTimeout( 1000 );
		await shot( page, 'posts-list' );
		// Assert on the table rows, not the page text: the search heading echoes the term.
		const titles = [ 'Semicolon Lamp', 'Semicolon Clock', 'Semicolon Board' ];
		for ( const title of titles ) {
			const row = page.locator( '#the-list tr' ).filter( { hasText: title } );
			if ( ( await row.count() ) === 0 ) {
				throw new Error( `no post row titled "${ title }"` );
			}
		}
		return 'three posts, one per record';
	} );

	// The import is rolled back from its row: the dialog's dry rollback counts the 3 posts to
	// delete, and Roll back 3 entries starts the rollback. The dialog is closed while the
	// rollback runs (its own steps held back), and the scheduler's tick finishes it in the
	// background (WordPress Ruling 31): the posts go to the Trash and the rows say Rolled back.
	await step( page, 'jobs-dry-rollback-and-rollback', async () => {
		await page.setViewportSize( { width: 1280, height: 900 } );
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
		await importsApp().waitFor( { timeout: 20000 } );
		const real = ( await rest( 'GET', `jobs/${ jobId }` ) ).body.startedAs;
		// The walk's first import, not the re-run after it that changed nothing.
		const firstRow = importsApp()
			.locator( '.flux-imports-jobs tbody tr' )
			.filter( { has: page.locator( `[data-job="${ real }"]` ) } );
		const opener = firstRow.getByRole( 'button', { name: `Roll back ${ NAME }` } );
		await opener.click();
		const dialog = page.getByRole( 'dialog', { name: `Roll back ${ NAME }?` } );
		await dialog.waitFor( { timeout: 10000 } );
		await dialog.getByText( 'A dry rollback found 3 entries. 3 will change.' ).waitFor( { timeout: 30000 } );
		const tiles = await dialog.locator( '.flux-imports-rollback__tiles' ).innerText();
		if ( ! /3\s+to delete/.test( tiles ) || /to restore|kept/.test( tiles ) ) {
			throw new Error( `the dry rollback's tiles read "${ tiles.replace( /\n/g, ' ' ) }"` );
		}
		for ( const width of [ 1280, 390 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await page.waitForTimeout( 500 );
			const sideways = await page.evaluate( () => {
				const frame = document.querySelector( '.flux-imports-rollback' );
				return {
					page: document.documentElement.scrollWidth - window.innerWidth,
					frame: frame ? frame.scrollWidth - frame.clientWidth : 0,
				};
			} );
			if ( sideways.page > 0 || sideways.frame > 0 ) {
				throw new Error( `sideways scroll at ${ width }px: ${ JSON.stringify( sideways ) }` );
			}
			await shot( page, `rollback-dialog-${ SCHEME }-${ width }` );
		}
		await page.setViewportSize( { width: 1280, height: 900 } );

		// Keep the dialog's first step of the real rollback from reaching the site.
		const held = [];
		const hold = ( route ) => {
			held.push( route );
		};
		await page.route( /\/jobs\/\d+\/run/, hold );
		await dialog.getByRole( 'button', { name: 'Roll back 3 entries' } ).click();
		const rolling = page.getByRole( 'dialog', { name: `Rolling back ${ NAME }` } );
		await rolling
			.getByText( 'You can close this. The rollback keeps running and shows in Jobs.' )
			.waitFor( { timeout: 10000 } );
		await page.waitForTimeout( 300 );
		await shot( page, `rollback-closable-${ SCHEME }` );
		await rolling.getByText( 'Close', { exact: true } ).click();
		await rolling.waitFor( { state: 'detached', timeout: 10000 } );
		await page.unroute( /\/jobs\/\d+\/run/, hold );
		// The closed dialog no longer reads the answer; a made-up one keeps the console quiet.
		await Promise.all(
			held.map( ( route ) =>
				route
					.fulfill( { status: 200, contentType: 'application/json', body: '{"more":true}' } )
					.catch( () => {} )
			)
		);
		await page.waitForTimeout( 300 );
		const focused = await page.evaluate( () => document.activeElement?.getAttribute( 'data-job' ) );
		if ( String( real ) !== focused ) {
			throw new Error( `focus went to ${ focused }, not the import's row ${ real }` );
		}
		if ( 0 === held.length ) {
			throw new Error( 'the dialog never tried to step the rollback' );
		}
		const rolledBackBy = ( await rest( 'GET', `jobs/${ real }` ) ).body.rolledBackBy;
		// No window stepped it: WordPress's cron may already have run the tick the rollback scheduled.
		const midway = ( await rest( 'GET', `jobs/${ rolledBackBy }` ) ).body.status;

		// WordPress's cron runs the tick the rollback scheduled; nobody steps it from a window.
		let status = midway;
		for ( let i = 0; i < 40 && 'completed' !== status; i++ ) {
			await page.request.get( `${ BASE }/wp-cron.php` ).catch( () => null );
			await page.waitForTimeout( 2500 );
			status = ( await rest( 'GET', `jobs/${ rolledBackBy }` ) ).body.status;
		}
		if ( 'completed' !== status ) {
			throw new Error( `the rollback was left ${ status } in the background` );
		}
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
		await importsApp().waitFor( { timeout: 20000 } );
		const rows = importsApp().locator( '.flux-imports-jobs tbody tr' );
		await rows.filter( { hasText: `Rollback of ${ NAME }` } ).first().getByText( '3 deleted' ).waitFor( { timeout: 10000 } );
		await rows.filter( { hasText: NAME } ).filter( { hasText: 'Rolled back' } ).first().waitFor( { timeout: 10000 } );
		await page.waitForTimeout( 400 );
		await shot( page, `rollback-finished-in-background-${ SCHEME }` );
		const done = await rest( 'GET', `jobs/${ rolledBackBy }/records?filter=change` );
		const deleted = done.body.items.filter( ( r ) => 'reverted' === r.status && 'delete' === r.action );
		if ( 3 !== deleted.length ) {
			throw new Error( `the rollback's rows: ${ JSON.stringify( done.body ).slice( 0, 300 ) }` );
		}
		const again = await rest( 'POST', `jobs/${ real }/rollback`, { dryRun: true } );
		if ( 409 !== again.status ) {
			throw new Error( `a second rollback answered ${ again.status }` );
		}
		return `import ${ real } rolled back by ${ rolledBackBy } in the background, its window's `
			+ `${ held.length } step(s) held back (${ midway } when the dialog closed): 3 posts to the Trash; `
			+ 'a second rollback refused';
	} );

	await step( page, 'verify-posts-rolled-back', async () => {
		await page.goto( `${ ADMIN }/edit.php?post_type=post&s=Semicolon`, { waitUntil: 'networkidle' } );
		const left = await page.locator( '#the-list tr' ).filter( { hasText: 'Semicolon Lamp' } ).count();
		if ( left > 0 ) {
			throw new Error( 'a rolled-back post is still listed' );
		}
		await page.goto( `${ ADMIN }/edit.php?post_type=post&post_status=trash&s=Semicolon`, { waitUntil: 'networkidle' } );
		for ( const title of [ 'Semicolon Lamp', 'Semicolon Clock', 'Semicolon Board' ] ) {
			if ( 0 === ( await page.locator( '#the-list tr' ).filter( { hasText: title } ).count() ) ) {
				throw new Error( `"${ title }" is not in the Trash` );
			}
		}
		return 'the three posts are in the Trash, where they can be restored';
	} );

	// Parity slice 8: a template that removes missing entries. The first feed creates three posts;
	// the second lists two, so its plan has one to remove (Move to Trash), and Run import trashes
	// it: the row reads "1 removed". Everything it made is deleted after.
	await step( page, 'jobs-missing-entries-removed', async () => {
		const missingName = `${ NAME } missing`;
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
		await importsApp().waitFor( { timeout: 20000 } );
		const upload = ( text ) =>
			page.evaluate( async ( body ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const form = new FormData();
				form.append( 'file', new File( [ body ], 'missing.csv', { type: 'text/csv' } ) );
				const res = await fetch( restUrl + 'files', {
					method: 'POST',
					headers: { 'X-WP-Nonce': restNonce },
					body: form,
				} );
				return ( await res.json() ).data.id;
			}, text );
		const drive = async ( id ) => {
			for ( let i = 0; i < 50; i++ ) {
				const ran = await rest( 'POST', `jobs/${ id }/run` );
				if ( ! ran.body.more ) {
					return ran.body;
				}
			}
			throw new Error( `job ${ id } never ended` );
		};
		const stamp = Date.now();
		const rows = ( keys ) =>
			'sku,name\n' + keys.map( ( k ) => `walk-missing-${ stamp }-${ k },Missing walk ${ k }` ).join( '\n' ) + '\n';
		const saved = await rest( 'POST', 'templates', {
			name: missingName,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: { post_title: { type: 'text', from: 'name' } },
				rules: { owner: `walk-missing-${ stamp }`, missing: { action: 'trash', maxPercent: 50 } },
			},
		} );
		if ( 201 !== saved.status ) {
			throw new Error( `the template answered ${ saved.status }: ${ JSON.stringify( saved.body ).slice( 0, 200 ) }` );
		}
		const missingTemplate = saved.body.template;
		const made = [];
		try {
			const first = await rest( 'POST', 'jobs', { templateId: missingTemplate.id, fileId: await upload( rows( [ 1, 2, 3 ] ) ), dryRun: true } );
			await drive( first.body.id );
			const firstReal = await rest( 'POST', `jobs/${ first.body.id }/start` );
			const firstDone = await drive( firstReal.body.id );
			if ( 3 !== firstDone.counters.created ) {
				throw new Error( `the first feed created ${ firstDone.counters.created }` );
			}
			const created = await rest( 'GET', `jobs/${ firstReal.body.id }/records?limit=50` );
			made.push( ...created.body.items.map( ( r ) => r.entityId ) );

			const second = await rest( 'POST', 'jobs', { templateId: missingTemplate.id, fileId: await upload( rows( [ 1, 2 ] ) ), dryRun: true } );
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().locator( '.flux-imports-dry-runs summary' ).click();
			await importsApp().locator( `[data-dry-run="${ second.body.id }"]` ).click();
			const dialog = page.getByRole( 'dialog', { name: `Dry run of ${ missingName }` } );
			await dialog.waitFor( { timeout: 10000 } );
			await dialog.getByText( 'Move to Trash' ).waitFor( { timeout: 30000 } );
			const counts = await dialog.locator( '.flux-imports-plan__tiles' ).innerText();
			if ( ! /1\s+to remove/.test( counts ) ) {
				throw new Error( `the plan's counts read "${ counts.replace( /\n/g, ' ' ) }"` );
			}
			await dialog.getByText( 'status: publish → trashed' ).waitFor( { timeout: 10000 } );
			await page.waitForTimeout( 400 );
			await shot( page, `jobs-missing-plan-${ SCHEME }` );
			// The plan's tiles wrap at a phone's width (review M5).
			await page.setViewportSize( { width: 390, height: 900 } );
			await page.waitForTimeout( 400 );
			const tilesOver = await dialog.locator( '.flux-imports-plan__tiles' ).evaluate(
				( el ) => el.scrollWidth - el.clientWidth
			);
			const pageOver = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( tilesOver > 0 || pageOver > 0 ) {
				throw new Error( `at 390 px the tiles scroll by ${ tilesOver }px and the page by ${ pageOver }px` );
			}
			await shot( page, `jobs-missing-plan-390-${ SCHEME }` );
			await page.setViewportSize( { width: 1280, height: 900 } );
			await dialog.getByRole( 'button', { name: 'Run import' } ).click();
			await dialog.waitFor( { state: 'detached', timeout: 10000 } );
			const row = importsApp().locator( '.flux-imports-jobs tbody tr' ).filter( { hasText: missingName } ).first();
			await row.getByText( 'Completed' ).waitFor( { timeout: 30000 } );
			await row.getByText( /1 removed/ ).waitFor( { timeout: 10000 } );
			await page.waitForTimeout( 400 );
			await shot( page, `jobs-missing-removed-${ SCHEME }` );
			const trashed = await page.evaluate( async ( id ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				const res = await fetch( `${ core }posts/${ id }?context=edit`, { headers: { 'X-WP-Nonce': restNonce } } );
				return ( await res.json() ).status;
			}, made[ 2 ] );
			if ( 'trash' !== trashed ) {
				throw new Error( `the missing post is ${ trashed }` );
			}
			return `plan: 1 to remove (Move to Trash), its tiles wrap at 390 px; the import row reads 1 removed; post ${ made[ 2 ] } is in the Trash`;
		} finally {
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const id of ids ) {
					await fetch( `${ core }posts/${ id }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, made );
			const listed = await rest( 'GET', 'templates' );
			for ( const item of ( listed.body.items ?? [] ).filter( ( t ) => t.name === missingName ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ------------------------------------------------------------ media (parity slice 9)
	// An import that downloads a featured image and an image in the content (a relative src, resolved
	// against the mapping's baseUrl), both served by the feed mu-plugin; then its rollback deletes the post's
	// images with it.
	await step( page, 'media-import-and-rollback', async () => {
		const mediaName = `${ NAME } media`;
		const stamp = Date.now();
		const made = { post: null, attachments: [] };
		await page.setViewportSize( { width: 1280, height: 900 } );
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, {
			waitUntil: 'networkidle',
		} );
		await importsApp().waitFor( { timeout: 20000 } );
		const core = async ( method, route ) =>
			page.evaluate(
				async ( [ m, r ] ) => {
					const { restUrl, restNonce } = window.__fluxRest();
					const res = await fetch(
						restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' ) +
							r,
						{
							method: m,
							headers: { 'X-WP-Nonce': restNonce },
						}
					);
					return { status: res.status, body: await res.json() };
				},
				[ method, route ]
			);
		const drive = async ( id ) => {
			for ( let i = 0; i < 50; i++ ) {
				const ran = await rest( 'POST', `jobs/${ id }/run` );
				if ( ! ran.body.more ) {
					return ran.body;
				}
			}
			throw new Error( `job ${ id } never ended` );
		};
		const quote = ( v ) => `"${ String( v ).replace( /"/g, '""' ) }"`;
		const csv =
			'sku,name,photo,alt,body\n' +
			[
				`walk-media-${ stamp }`,
				'Media walk lamp',
				`${ FEED_BASE }/flux-e2e-images/walk-lamp-red.png`,
				'  A red lamp  ',
				// A lazy-loaded image: a `data:` placeholder, its real source relative in `data-src`.
				'<p>The lamp, in blue:</p><p><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" ' +
					'data-src="../flux-e2e-images/walk-lamp-blue.png" alt="A blue lamp"></p>',
			]
				.map( quote )
				.join( ',' ) +
			'\n';
		const saved = await rest( 'POST', 'templates', {
			name: mediaName,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: {
					post_title: { type: 'text', from: 'name' },
					post_thumbnail: {
						type: 'image',
						from: 'photo',
						alt: { from: 'alt' },
					},
					post_content: {
						type: 'portableText',
						from: 'body',
						format: 'html',
						baseUrl: `${ FEED_BASE }/news/`,
					},
				},
			},
		} );
		if ( 201 !== saved.status ) {
			throw new Error(
				`the template answered ${ saved.status }: ${ JSON.stringify(
					saved.body
				).slice( 0, 200 ) }`
			);
		}
		const mediaTemplate = saved.body.template;
		try {
			const fileIdMedia = await page.evaluate( async ( body ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const form = new FormData();
				form.append(
					'file',
					new File( [ body ], 'media-walk.csv', { type: 'text/csv' } )
				);
				const res = await fetch( restUrl + 'files', {
					method: 'POST',
					headers: { 'X-WP-Nonce': restNonce },
					body: form,
				} );
				return ( await res.json() ).data.id;
			}, csv );
			const dry = await rest( 'POST', 'jobs', {
				templateId: mediaTemplate.id,
				fileId: fileIdMedia,
				dryRun: true,
			} );
			const dryDone = await drive( dry.body.id );
			const plan = await rest(
				'GET',
				`jobs/${ dry.body.id }/records?limit=5`
			);
			const thumbChange = JSON.stringify(
				plan.body.items?.[ 0 ]?.changes ?? plan.body.items?.[ 0 ] ?? {}
			);
			if ( ! thumbChange.includes( 'new media from' ) ) {
				throw new Error(
					`the dry run's row shows no new media: ${ thumbChange.slice(
						0,
						300
					) }`
				);
			}
			const realJob = await rest( 'POST', `jobs/${ dry.body.id }/start` );
			const done = await drive( realJob.body.id );
			if ( 1 !== done.counters.created ) {
				throw new Error(
					`the import: ${ JSON.stringify( done ).slice( 0, 300 ) }`
				);
			}
			const rows = await rest(
				'GET',
				`jobs/${ realJob.body.id }/records?limit=5`
			);
			made.post = rows.body.items[ 0 ].entityId;
			const post = await core(
				'GET',
				`posts/${ made.post }?context=edit`
			);
			const featured = post.body.featured_media;
			const inContent = /wp-image-(\d+)/.exec(
				post.body.content?.raw ?? ''
			);
			if (
				! featured ||
				! inContent ||
				String( featured ) === inContent[ 1 ]
			) {
				throw new Error(
					`featured ${ featured }, content ${ (
						post.body.content?.raw ?? ''
					).slice( 0, 300 ) }`
				);
			}
			made.attachments = [ featured, Number( inContent[ 1 ] ) ];
			const media = await core(
				'GET',
				`media/${ featured }?context=edit`
			);
			if (
				'A red lamp' !== media.body.alt_text ||
				media.body.post !== made.post ||
				'image/png' !== media.body.mime_type
			) {
				throw new Error(
					`the featured image: ${ JSON.stringify( media.body ).slice(
						0,
						300
					) }`
				);
			}
			const blue = await core(
				'GET',
				`media/${ made.attachments[ 1 ] }?context=edit`
			);
			if (
				! ( post.body.content.raw ?? '' ).includes(
					blue.body.source_url
				)
			) {
				throw new Error(
					'the content image does not point at its attachment'
				);
			}
			if ( /data:|data-src/.test( post.body.content.raw ?? '' ) ) {
				throw new Error( 'the lazy placeholder stayed in the content' );
			}

			// The post's featured image in the editor, and the media library's entries, at both widths.
			for ( const width of [ 1280, 390 ] ) {
				await page.setViewportSize( { width, height: 900 } );
				// The block editor keeps polling, so it never goes network-idle.
				await page.goto(
					`${ ADMIN }/post.php?post=${ made.post }&action=edit`,
					{ waitUntil: 'load' }
				);
				await page
					.locator( '.editor-header, .edit-post-header' )
					.first()
					.waitFor( { timeout: 30000 } );
				await page.evaluate( () => {
					window.wp?.data
						?.dispatch( 'core/preferences' )
						?.set( 'core/edit-post', 'welcomeGuide', false );
				} );
				const guide = page.locator( '.edit-post-welcome-guide' );
				if ( await guide.isVisible().catch( () => false ) ) {
					await page.keyboard.press( 'Escape' );
				}
				// WordPress 7.2 draws the featured image with its media-edit control.
				const panel = page
					.locator( '.editor-post-featured-image img, .editor-sidebar .media-edit__thumbnail' )
					.first();
				if ( ! ( await panel.isVisible().catch( () => false ) ) ) {
					const settings = page
						.getByRole( 'button', {
							name: 'Settings',
							exact: true,
						} )
						.first();
					if ( 'true' !== ( await settings.getAttribute( 'aria-pressed' ) ) ) {
						await settings.click();
					}
					// Before WordPress 6.6 the featured image has its own panel, closed on a new site.
					const closed = page.getByRole( 'button', {
						name: 'Featured image',
						expanded: false,
					} );
					if ( await closed.isVisible().catch( () => false ) ) {
						await closed.click();
					}
				}
				await panel.waitFor( { timeout: 15000 } );
				await page.waitForTimeout( 600 );
				await shot(
					page,
					`media-featured-image-${ SCHEME }-${ width }`
				);
				await page.goto(
					`${ ADMIN }/upload.php?mode=list&s=walk-lamp`,
					{ waitUntil: 'networkidle' }
				);
				const listed = await page
					.locator( '#the-list tr' )
					.filter( { hasText: 'walk-lamp' } )
					.count();
				if ( listed < 2 ) {
					throw new Error(
						`the media library lists ${ listed } walk images`
					);
				}
				await page
					.locator( '#the-list' )
					.getByText( 'Media walk lamp' )
					.first()
					.waitFor( { state: 'attached', timeout: 10000 } ); // Uploaded to: a column phones hide
				const over = await page.evaluate(
					() =>
						document.documentElement.scrollWidth -
						document.documentElement.clientWidth
				);
				if ( over > 0 ) {
					throw new Error(
						`the media library scrolls sideways by ${ over }px at ${ width }px`
					);
				}
				await shot( page, `media-library-${ SCHEME }-${ width }` );
			}
			await page.setViewportSize( { width: 1280, height: 900 } );

			// The rollback: a dry one counts the post and its two images, then the real one deletes them.
			await page.goto(
				`${ ADMIN }/admin.php?page=flux-importer&tab=jobs`,
				{ waitUntil: 'networkidle' }
			);
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp()
				.getByRole( 'button', { name: `Roll back ${ mediaName }` } )
				.click();
			const dialog = page.getByRole( 'dialog', {
				name: `Roll back ${ mediaName }?`,
			} );
			await dialog.waitFor( { timeout: 10000 } );
			await dialog
				.getByText( 'A dry rollback found 3 entries. 3 will change.' )
				.first()
				.waitFor( { timeout: 30000 } );
			const tiles = await dialog
				.locator( '.flux-imports-rollback__tiles' )
				.innerText();
			if ( ! /3\s+to delete/.test( tiles ) || /kept/.test( tiles ) ) {
				throw new Error(
					`the dry rollback's tiles read "${ tiles.replace(
						/\n/g,
						' '
					) }"`
				);
			}
			await page.waitForTimeout( 400 );
			await shot( page, `media-rollback-dialog-${ SCHEME }` );
			await dialog
				.getByRole( 'button', { name: /^Roll back \d+ entr/ } )
				.click();
			let rolledBackBy = null;
			let status = null;
			for ( let i = 0; i < 60 && 'completed' !== status; i++ ) {
				await page.waitForTimeout( 1000 );
				rolledBackBy = (
					await rest( 'GET', `jobs/${ realJob.body.id }` )
				).body.rolledBackBy;
				if ( rolledBackBy ) {
					status = ( await rest( 'GET', `jobs/${ rolledBackBy }` ) )
						.body.status;
					if ( 'completed' !== status ) {
						await page.request
							.get( `${ BASE }/wp-cron.php` )
							.catch( () => null );
					}
				}
			}
			if ( 'completed' !== status ) {
				throw new Error( `the rollback was left ${ status }` );
			}
			const reverted = await rest(
				'GET',
				`jobs/${ rolledBackBy }/records?filter=change`
			);
			const deleted = reverted.body.items.filter(
				( r ) => 'reverted' === r.status && 'delete' === r.action
			);
			if ( 3 !== deleted.length ) {
				throw new Error(
					`the rollback's rows: ${ JSON.stringify(
						reverted.body
					).slice( 0, 300 ) }`
				);
			}
			const trashed = (
				await core( 'GET', `posts/${ made.post }?context=edit` )
			).body.status;
			const gone = [];
			for ( const id of made.attachments ) {
				gone.push( ( await core( 'GET', `media/${ id }` ) ).status );
			}
			if (
				'trash' !== trashed ||
				gone.some( ( code ) => 404 !== code )
			) {
				throw new Error(
					`after the rollback the post is ${ trashed } and its images answer ${ gone.join(
						', '
					) }`
				);
			}
			return (
				`import ${ realJob.body.id } (dry run ${ dry.body.id }, ${ dryDone.counters.created } to create) set ` +
				`featured image ${ made.attachments[ 0 ] } (alt "A red lamp") and content image ${ made.attachments[ 1 ] } ` +
				`(lazy data-src, relative, resolved); rollback ${ rolledBackBy } trashed post ${ made.post } and deleted both images`
			);
		} finally {
			if ( ! page.url().includes( 'page=flux-importer' ) ) {
				await page.goto(
					`${ ADMIN }/admin.php?page=flux-importer&tab=jobs`,
					{ waitUntil: 'networkidle' }
				);
			}
			for ( const id of made.attachments ) {
				await core( 'DELETE', `media/${ id }?force=true` ).catch(
					() => null
				);
			}
			if ( made.post ) {
				await core( 'DELETE', `posts/${ made.post }?force=true` ).catch(
					() => null
				);
			}
			const listed = await rest( 'GET', 'templates' );
			for ( const item of ( listed.body.items ?? [] ).filter(
				( t ) => t.name === mediaName
			) ) {
				await rest(
					'DELETE',
					`templates/${ item.id }?revision=${ item.revision }`
				);
			}
		}
	} );

	// ----------------------------------------------------------- block layout
	// A `blocks` mapping (parity slice 10): a synced pattern made in the editor's own block API (so its markup is
	// what this WordPress's `save()` writes) holds placeholders in a heading, an image (with a link and a caption),
	// a paragraph with a link, a button, a media-text, a cover, a quote, a pullquote, a details and a table. The
	// wizard picks it for the Content (Task 15), saves the template, previews and runs it. One record has every value,
	// the other none of the optional ones (no images, captions, citations or summary, a relative link). Both posts
	// open in the block editor with every block valid (screenshots at 1280 and 390 px; fix round 1, I1).
	await step( page, 'block-layout-import', async () => {
		const layoutName = `${ NAME } layout`;
		const stamp = Date.now();
		const made = { pattern: null, posts: [], attachments: [] };
		const core = async ( method, route, body ) =>
			page.evaluate(
				async ( [ m, r, b ] ) => {
					const { restUrl, restNonce } = window.__fluxRest();
					const res = await fetch(
						restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' ) +
							r,
						{
							method: m,
							headers: {
								'X-WP-Nonce': restNonce,
								...( b
									? { 'Content-Type': 'application/json' }
									: {} ),
							},
							body: b ? JSON.stringify( b ) : undefined,
						}
					);
					return { status: res.status, body: await res.json() };
				},
				[ method, route, body ]
			);
		const openEditor = async ( url ) => {
			// The block editor keeps polling, so it never goes network-idle.
			await page.goto( url, { waitUntil: 'load' } );
			await page
				.locator( '.editor-header, .edit-post-header' )
				.first()
				.waitFor( { timeout: 30000 } );
			await page.evaluate( () => {
				window.wp?.data
					?.dispatch( 'core/preferences' )
					?.set( 'core/edit-post', 'welcomeGuide', false );
			} );
			const guide = page.locator( '.edit-post-welcome-guide' );
			if ( await guide.isVisible().catch( () => false ) ) {
				await page.keyboard.press( 'Escape' );
			}
		};
		await page.setViewportSize( { width: 1280, height: 900 } );
		try {
			// The pattern, serialized by this WordPress's own blocks.
			await openEditor( `${ ADMIN }/post-new.php` );
			const content = await page.evaluate( () => {
				const { createBlock, serialize } = window.wp.blocks;
				return serialize( [
					createBlock( 'core/heading', { content: '{{ name }}' } ),
					createBlock( 'core/image', {
						url: '{{ photo }}',
						alt: '{{ name }}',
						sizeSlug: 'large',
						href: '{{ link }}',
						linkDestination: 'custom',
						caption: '{{ credit }}',
					} ),
					createBlock( 'core/paragraph', {
						content: '{{ description }} <a href="{{ link }}">More</a>',
					} ),
					createBlock( 'core/buttons', {}, [
						createBlock( 'core/button', {
							text: 'Buy {{ name }}',
							url: '{{ shop_url }}',
						} ),
					] ),
					createBlock(
						'core/media-text',
						{
							mediaUrl: '{{ detail }}',
							mediaType: 'image',
							mediaAlt: 'Detail of {{ name }}',
							// The maker's page: an absolute URL in both records, so the bare record's media-text
							// keeps a link while its image is dropped (Task 24 fix round 1).
							href: '{{ maker }}',
						},
						[
							createBlock( 'core/paragraph', {
								content: 'Made in {{ origin }}',
							} ),
						]
					),
					createBlock(
						'core/cover',
						{ url: '{{ banner }}', alt: '{{ name }}', dimRatio: 30 },
						[
							createBlock( 'core/paragraph', {
								content: '{{ name }}, {{ origin }}',
							} ),
						]
					),
					createBlock( 'core/quote', { citation: '{{ author }}' }, [
						createBlock( 'core/paragraph', {
							content: '{{ description }}',
						} ),
					] ),
					createBlock( 'core/pullquote', {
						value: '{{ name }}',
						citation: '{{ author }}',
					} ),
					createBlock( 'core/details', { summary: '{{ question }}' }, [
						createBlock( 'core/paragraph', {
							content: 'Made in {{ origin }}',
						} ),
					] ),
					createBlock( 'core/table', {
						caption: '{{ credit }}',
						body: [
							{
								cells: [
									{ content: '{{ name }}', tag: 'td' },
									{ content: '{{ origin }}', tag: 'td' },
								],
							},
						],
					} ),
				] );
			} );
			await page.goto(
				`${ ADMIN }/admin.php?page=flux-importer&tab=jobs`,
				{ waitUntil: 'networkidle' }
			);
			await importsApp().waitFor( { timeout: 20000 } );
			const pattern = await core( 'POST', 'blocks', {
				title: `Walk layout ${ stamp }`,
				status: 'publish',
				content,
			} );
			if ( 201 !== pattern.status ) {
				throw new Error(
					`the pattern answered ${ pattern.status }: ${ JSON.stringify(
						pattern.body
					).slice( 0, 200 ) }`
				);
			}
			made.pattern = pattern.body.id;
			const listed = await rest( 'GET', 'layouts' );
			const item = ( listed.body.items ?? [] ).find(
				( l ) => l.pattern === String( made.pattern )
			);
			if ( ! item || 3 !== item.images || 'synced' !== item.kind ) {
				throw new Error(
					`layouts lists the pattern as ${ JSON.stringify( item ) }`
				);
			}

			const quote = ( v ) => `"${ String( v ).replace( /"/g, '""' ) }"`;
			const full = [
				`walk-layout-${ stamp }`,
				'Layout walk lamp',
				'A <b>bright</b> lamp --> for desks & shelves',
				`${ FEED_BASE }/flux-e2e-images/walk-layout-red.png`,
				`${ FEED_BASE }/flux-e2e-images/walk-layout-blue.png`,
				`${ FEED_BASE }/flux-e2e-images/walk-layout-green.png`,
				'https://shop.example/lamp?colour=red&size=s',
				'Cluj',
				'https://shop.example/lamp',
				'Photo: Ana',
				'Ion Creangă',
				'What size?',
				'https://maker.example/cluj',
			];
			// No images, caption, citation, summary or origin; links that are not absolute URLs, except the maker's.
			const bare = [
				`walk-layout-bare-${ stamp }`,
				'Layout walk bare lamp',
				'Plain',
				'',
				'',
				'',
				'not a url',
				'',
				'/relative',
				'',
				'',
				'',
				'https://maker.example/plain',
			];
			const csv =
				'sku,name,description,photo,detail,banner,shop_url,origin,link,credit,author,question,maker\n' +
				[ full, bare ]
					.map( ( row ) => row.map( quote ).join( ',' ) )
					.join( '\n' ) +
				'\n';

			// The layout is chosen in the wizard's Map step: Content, A block layout, then the pattern.
			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await importsApp().locator( 'input[type="file"]' ).setInputFiles( {
				name: 'layout-walk.csv',
				mimeType: 'text/csv',
				buffer: Buffer.from( csv ),
			} );
			await importsApp().getByRole( 'cell', { name: 'question', exact: true } ).waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
			// The author column is a byline for the layout's citation, not a user. Author looks up a user, so name
			// matching leaves it alone and says so (Ruling 58): mapped, the name would fail with author_not_found.
			const author = await importsApp().getByLabel( 'Value for Author' ).inputValue();
			if ( '' !== author ) {
				throw new Error( `name matching mapped Author to "${ author }"` );
			}
			await importsApp()
				.getByText( 'Author and Parent look up existing users and posts, so they aren’t suggested.' )
				.waitFor( { timeout: 5000 } );
			await importsApp().getByLabel( 'Value for Content' ).selectOption( '__layout' );
			const picker = importsApp().getByLabel( 'Block layout' );
			await picker.locator( `option[value="${ made.pattern }"]` ).waitFor( { state: 'attached', timeout: 20000 } );
			await picker.selectOption( String( made.pattern ) );
			const about = await importsApp().locator( '.flux-wizard-layout__about' ).innerText();
			if ( ! /Placeholders: .*name/.test( about ) ) {
				throw new Error( `the chosen layout reads "${ about.replace( /\s+/g, ' ' ) }"` );
			}
			await importsApp().getByLabel( 'Save as template' ).check();
			await importsApp().getByLabel( 'Template name' ).fill( layoutName );
			await importsApp().locator( '.flux-wizard-layout' ).scrollIntoViewIfNeeded();
			await bothWidths( 'wizard-layout-map' );
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText( 'Dry run of 2 records. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
			const tiles = await importsApp().locator( '.flux-imports-plan__tiles' ).innerText();
			if ( ! /2\s+to create/.test( tiles ) ) {
				throw new Error( `the plan's counts read "${ tiles.replace( /\n/g, ' ' ) }"` );
			}
			// The plan reads the post's content as text, not block markup (carry from slice 10).
			const shownContent = await importsApp()
				.locator( '.flux-imports-changes li' )
				.filter( { hasText: /^post_content:/ } )
				.first()
				.innerText();
			if ( /<!--|wp:/.test( shownContent ) || ! shownContent.includes( 'Layout walk lamp' ) ) {
				throw new Error( `the plan shows the content as "${ shownContent.slice( 0, 200 ) }"` );
			}
			await bothWidths( 'wizard-layout-preview' );
			await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
			await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 120000 } );
			const counts = await importsApp().locator( '.flux-imports-counts' ).innerText();
			if ( '2 created' !== counts.trim() ) {
				throw new Error( `the import's counts read "${ counts }"` );
			}
			const listedTemplates = await rest( 'GET', 'templates' );
			const layoutTemplate = listedTemplates.body.items.find( ( t ) => t.name === layoutName );
			const dryRuns = await rest( 'GET', 'jobs?dryRun=1' );
			const dry = {
				body: dryRuns.body.items.find( ( j ) => j.templateId === layoutTemplate?.id && j.startedAs ),
			};
			if ( ! dry.body ) {
				throw new Error( 'no started dry run of the layout template' );
			}
			const real = dry.body.startedAs;
			const rows = await rest( 'GET', `jobs/${ real }/records?limit=5` );
			made.posts = ( rows.body.items ?? [] )
				.map( ( r ) => r.entityId )
				.filter( Boolean );
			const posts = {};
			for ( const id of made.posts ) {
				const got = await core( 'GET', `posts/${ id }?context=edit` );
				posts[ got.body.title?.raw ] = {
					id,
					raw: got.body.content?.raw ?? '',
				};
			}
			const filled = posts[ 'Layout walk lamp' ];
			const empty = posts[ 'Layout walk bare lamp' ];
			if ( ! filled || ! empty ) {
				throw new Error(
					`the import made ${ JSON.stringify( Object.keys( posts ) ) }`
				);
			}
			made.attachments = [ ...filled.raw.matchAll( /wp-image-(\d+)/g ) ]
				.map( ( m ) => Number( m[ 1 ] ) )
				.filter( ( id, i, all ) => all.indexOf( id ) === i );
			const expected = [
				'Layout walk lamp</h2>',
				'A &lt;b&gt;bright&lt;/b&gt; lamp --&gt; for desks &amp; shelves',
				'>Buy Layout walk lamp</a>',
				'Made in Cluj',
				'Layout walk lamp, Cluj',
				'<figcaption class="wp-element-caption">Photo: Ana</figcaption>',
				'<cite>Ion Creangă</cite>',
				'<summary>What size?</summary>',
				'<a href="https://shop.example/lamp">More</a>',
				'<a href="https://maker.example/cluj"><img',
			];
			const missing = expected.filter( ( s ) => ! filled.raw.includes( s ) );
			if (
				missing.length ||
				/\{\{/.test( filled.raw ) ||
				3 !== made.attachments.length
			) {
				throw new Error(
					`the post's content misses ${ JSON.stringify(
						missing
					) } or keeps a placeholder, with images ${ made.attachments.join(
						', '
					) }: ${ filled.raw.slice( 0, 400 ) }`
				);
			}
			// The record without the optional values: what each block's save() writes for them.
			const left = [
				/\{\{/,
				/<figcaption/,
				/<cite/,
				/wp-image-/,
				/<img[^>]*src=/,
				/href="\/relative"/,
			].filter( ( re ) => re.test( empty.raw ) );
			// Its media-text image is dropped, so the maker's link goes with it: every version saves an empty figure.
			if ( empty.raw.includes( 'maker.example' ) ) {
				left.push( 'the media-text link' );
			}
			if (
				left.length ||
				! empty.raw.includes( '<summary>Details</summary>' ) ||
				! empty.raw.includes( '<figure class="wp-block-media-text__media"></figure>' )
			) {
				throw new Error(
					`the bare post keeps ${ left.join( ', ' ) }: ${ empty.raw.slice(
						0,
						600
					) }`
				);
			}

			// Both posts in the block editor: every block valid, at both widths.
			const checked = [];
			for ( const [ label, post ] of [
				[ 'post', filled ],
				[ 'bare-post', empty ],
			] ) {
				for ( const width of [ 1280, 390 ] ) {
					await page.setViewportSize( { width, height: 900 } );
					await openEditor(
						`${ ADMIN }/post.php?post=${ post.id }&action=edit`
					);
					// The editor's canvas is an iframe, except before WordPress 6.6 on a screen with meta
					// boxes, such as the Import box on an imported post.
					await page
						.locator( 'iframe[name="editor-canvas"], .editor-styles-wrapper' )
						.first()
						.waitFor( { timeout: 30000 } );
					const framed =
						( await page.locator( 'iframe[name="editor-canvas"]' ).count() ) > 0;
					const blocks = await page.evaluate( () => {
						const all = [];
						const walk = ( list ) =>
							list.forEach( ( b ) => {
								all.push(
									b.isValid
										? { name: b.name, valid: true }
										: {
												name: b.name,
												valid: false,
												html: b.originalContent,
												issues: ( b.validationIssues || [] ).map(
													( i ) => i.args
												),
										  }
								);
								walk( b.innerBlocks );
							} );
						walk(
							window.wp.data.select( 'core/block-editor' ).getBlocks()
						);
						return all;
					} );
					const invalid = blocks.filter( ( b ) => ! b.valid );
					if ( blocks.length < 15 || invalid.length ) {
						throw new Error(
							`the editor reads ${ label } ${ post.id } as ${
								blocks.length
							} blocks, invalid: ${ JSON.stringify( invalid ) }`
						);
					}
					const canvas = framed
						? page.frameLocator( 'iframe[name="editor-canvas"]' )
						: page;
					await canvas
						.locator( '.wp-block-table' )
						.first()
						.waitFor( { timeout: 15000 } );
					if ( post === filled ) {
						await canvas
							.locator( '.wp-block-cover img' )
							.first()
							.waitFor( { timeout: 15000 } );
					}
					// The canvas scrolls inside the editor: grow the window to the whole post for the screenshot.
					const tall = await ( framed
						? canvas.locator( 'html' )
						: page.locator( '.interface-interface-skeleton__content' ).first()
					).evaluate( ( el ) => el.scrollHeight );
					await page.setViewportSize( {
						width,
						height: Math.min( 5000, tall + 160 ),
					} );
					await page.waitForTimeout( 800 );
					await shot( page, `layout-${ label }-editor-${ SCHEME }-${ width }` );
					checked.push( `${ label } ${ blocks.length } blocks valid at ${ width }` );
				}
			}
			await page.setViewportSize( { width: 1280, height: 900 } );
			return (
				`pattern ${ made.pattern } (3 image placeholders) filled by import ${ real } (from dry run ` +
				`${ dry.body.id }, chosen in the wizard's Map step) into posts ${ filled.id } (images ` +
				`${ made.attachments.join( ', ' ) }) and ${ empty.id } (no optional values); ${ checked.join( '; ' ) }`
			);
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			if ( ! page.url().includes( 'page=flux-importer' ) ) {
				await page.goto(
					`${ ADMIN }/admin.php?page=flux-importer&tab=jobs`,
					{ waitUntil: 'networkidle' }
				);
			}
			for ( const id of made.attachments ) {
				await core( 'DELETE', `media/${ id }?force=true` ).catch(
					() => null
				);
			}
			for ( const id of made.posts ) {
				await core( 'DELETE', `posts/${ id }?force=true` ).catch(
					() => null
				);
			}
			if ( made.pattern ) {
				await core( 'DELETE', `blocks/${ made.pattern }?force=true` ).catch(
					() => null
				);
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const t of ( templates.body.items ?? [] ).filter(
				( x ) => x.name === layoutName
			) ) {
				await rest( 'DELETE', `templates/${ t.id }?revision=${ t.revision }` );
			}
		}
	} );

	// ---------------------------------------------------------- imports home
	// Jobs and Templates show what the run above made; Sources and Schedules are empty
	// until the steps below add one of each.
	const HOME_TABS = {
		jobs: [ 'Jobs', /^\d+ imports?\b/ ],
		templates: [ 'Templates', /^\d+ templates?\b/ ],
		sources: [ 'Sources', 'No URL sources yet' ],
		schedules: [ 'Schedules', 'No schedules yet' ],
	};

	for ( const width of [ 1280, 782 ] ) {
		await step( page, `imports-home-${ width }`, async () => {
			await page.setViewportSize( { width, height: 900 } );
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			const tabs = importsApp().getByRole( 'tab' );
			if ( ( await tabs.count() ) !== 4 ) {
				throw new Error( `expected 4 tabs, got ${ await tabs.count() }` );
			}
			// New import opens the wizard (Task 15).
			const newImport = await importsApp().getByRole( 'link', { name: 'New import' } ).getAttribute( 'href' );
			if ( 'admin.php?page=flux-importer&view=new' !== newImport ) {
				throw new Error( `New import goes to ${ newImport }` );
			}
			// With a provider's kinds (the walk's e2e-files mu-plugin), the empty Sources tab says "No sources yet"
			// and makes no Pro pitch; without any, it keeps the URL wording and the one Pro line (P19).
			const otherKinds = ( ( await rest( 'GET', 'sources/kinds' ) ).body.kinds ?? [] ).length > 0;
			HOME_TABS.sources[ 1 ] = otherKinds ? 'No sources yet' : 'No URL sources yet';
			const seen = [];
			for ( const [ id, [ label, expected ] ] of Object.entries( HOME_TABS ) ) {
				await importsApp().getByRole( 'tab', { name: label } ).click();
				if ( 'string' === typeof expected ) {
					await importsApp().getByRole( 'heading', { name: expected } ).waitFor( { timeout: 10000 } );
				} else {
					const summary = importsApp().locator( '.flux-imports-summary' );
					await summary.waitFor( { timeout: 10000 } );
					if ( ! expected.test( await summary.innerText() ) ) {
						throw new Error( `${ label } summary reads "${ await summary.innerText() }"` );
					}
				}
				if ( ! page.url().includes( `tab=${ id }` ) ) {
					throw new Error( `the URL did not keep tab=${ id }: ${ page.url() }` );
				}
				// The alert region stays mounted while empty, so only one that says something is a failure.
				if ( ( await importsApp().getByRole( 'alert' ).filter( { hasText: /\S/ } ).count() ) > 0 ) {
					throw new Error( `${ label } shows the failed state` );
				}
				const overflow = await page.evaluate(
					() => document.documentElement.scrollWidth - document.documentElement.clientWidth
				);
				if ( overflow > 0 ) {
					throw new Error( `${ label } scrolls sideways by ${ overflow }px at ${ width }px` );
				}
				// The tab underline slides for 0.1 s; let it settle before the picture.
				await page.waitForTimeout( 400 );
				await shot( page, `imports-home-${ id }-${ width }` );
				seen.push( `${ label }: ${ await tabs.filter( { hasText: label } ).innerText() }`.replace( /\n/g, ' ' ) );
			}
			const listed = await rest( 'GET', 'templates' );
			const count = await tabs.filter( { hasText: 'Templates' } ).innerText();
			if ( ! count.includes( String( listed.body.total ) ) ) {
				throw new Error( `the Templates tab shows "${ count }", the route says ${ listed.body.total }` );
			}
			const pro = importsApp().getByRole( 'link', { name: /Flux Importer Pro/ } );
			await importsApp().getByRole( 'tab', { name: 'Sources' } ).click();
			await importsApp().getByRole( 'heading', { name: HOME_TABS.sources[ 1 ] } ).waitFor( { timeout: 10000 } );
			if ( otherKinds ) {
				if ( ( await pro.count() ) > 0 ) {
					throw new Error( 'the Sources empty state pitches Pro on a site with other kinds' );
				}
			} else if ( ( await pro.getAttribute( 'href' ) ) !== 'https://www.fluximporter.com/pricing/' ) {
				throw new Error( 'the Sources empty state has no pricing link' );
			}
			await page.reload( { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			const selected = importsApp().getByRole( 'tab', { selected: true } );
			// The tab's name, then its count: on a new line before WordPress 7.2's components, on the same one after.
			if ( ! /^Sources(\s|\d|$)/.test( await selected.innerText() ) ) {
				throw new Error( 'a reload did not reopen the Sources tab' );
			}
			return `${ seen.join( '; ' ) }; no sideways scroll; reload keeps the tab`;
		} );
	}
	await page.setViewportSize( { width: 1500, height: 1100 } );

	// ---------------------------------------------------------- add a source
	// Saving does not fetch, so the address only has to be well formed and public by its
	// spelling. The source is deleted again through the route.
	await step( page, 'sources-add-a-source', async () => {
		const source = `E2E Feed ${ Date.now() }`;
		// The source is deleted whatever fails, so the next run's Sources tab is empty again.
		try {
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=sources`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'Add a source' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'Add a source' } );
			await dialog.waitFor( { timeout: 5000 } );
			const save = dialog.getByRole( 'button', { name: 'Save' } );
			if ( await save.isEnabled() ) {
				throw new Error( 'Save is offered before a name and an address' );
			}
			await dialog.getByLabel( 'Name' ).fill( source );
			await dialog.getByLabel( 'Address' ).fill( 'https://feeds.example.com/e2e.csv' );
			await page.waitForTimeout( 500 );
			await shot( page, 'sources-add-dialog' );
			await save.click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Saved ${ source }.` } ).waitFor( { timeout: 10000 } );
			if ( ( await page.getByRole( 'dialog' ).count() ) > 0 ) {
				throw new Error( 'the dialog stayed open after a save' );
			}
			const listed = await rest( 'GET', 'sources' );
			const row = listed.body.items.find( ( item ) => item.name === source );
			if ( ! row || row.url !== 'https://feeds.example.com/e2e.csv' ) {
				throw new Error( `the route does not list the saved source: ${ JSON.stringify( listed.body ) }` );
			}
			const summary = importsApp().locator( '.flux-imports-summary' );
			await summary.waitFor( { timeout: 10000 } );
			if ( ! ( await summary.innerText() ).startsWith( `${ listed.body.total } source` ) ) {
				throw new Error( `the summary reads "${ await summary.innerText() }", the route says ${ listed.body.total }` );
			}
			await shot( page, 'sources-saved' );

			await importsApp().getByRole( 'button', { name: 'Add a source' } ).click();
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Name' ).fill( source );
			await dialog.getByLabel( 'Address' ).fill( 'https://feeds.example.com/other.csv' );
			await dialog.getByRole( 'button', { name: 'Save' } ).click();
			await dialog.getByText( 'A source with this name already exists.' ).waitFor( { timeout: 10000 } );
			await page.keyboard.press( 'Escape' );
			await dialog.waitFor( { state: 'detached', timeout: 5000 } );
			return `saved "${ source }", listed by the route (total ${ listed.body.total }), a second one by that name refused, deleted`;
		} finally {
			const saved = await rest( 'GET', 'sources' );
			for ( const item of ( saved.body?.items ?? [] ).filter( ( i ) => i.name === source ) ) {
				const removed = await rest( 'DELETE', `sources/${ item.id }` );
				if ( 200 !== removed.status ) {
					throw new Error( `the source could not be deleted: ${ removed.status }` );
				}
			}
		}
	} );

	// ---------------------------------------------------------- a connector kind (Task 21b)
	// `tests/e2e/mu-plugins/flux-e2e-provider.php` adds the kind `e2e-files` with a form, as Pro adds its
	// connectors. The walk adds a source of that kind in the Sources dialog (its password stored as a credential,
	// never shown again), sees it in the table, then picks it in the wizard's Saved tab: the format proposed from
	// the path's extension waits for a yes, and Next reaches Map. Pictures at 1280 and 782 px, with no sideways
	// scroll. The source and its credential are deleted however it ends.
	await step( page, 'connector-kinds', async () => {
		const name = `E2E Files ${ Date.now() }`;
		const widths = [ 1280, 782 ];
		try {
			const kinds = await rest( 'GET', 'sources/kinds' );
			const kind = ( kinds.body.kinds ?? [] ).find( ( k ) => 'e2e-files' === k.kind );
			if ( ! kind?.form ) {
				throw new Error( 'no e2e-files kind: copy tests/e2e/mu-plugins/flux-e2e-provider.php to wp-content/mu-plugins/' );
			}
			if ( ( kinds.body.kinds ?? [] ).some( ( k ) => 'url' === k.kind ) ) {
				throw new Error( 'sources/kinds lists url' );
			}

			await page.setViewportSize( { width: 1280, height: 900 } );
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=sources`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'Add a source' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'Add a source' } );
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Kind' ).selectOption( 'e2e-files' );
			await dialog.getByText( 'E2E files are a test connector: nothing is sent anywhere.' ).waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Name' ).fill( name );
			await dialog.getByLabel( 'Host (required)' ).fill( 'files.e2e.test' );
			await dialog.getByLabel( 'Port' ).fill( '22.5' );
			await dialog.getByText( 'Enter a whole number.' ).waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Port' ).fill( '2121' );
			await dialog.getByLabel( 'User (required)' ).fill( 'feeds' );
			await dialog.getByLabel( 'Path (required)' ).fill( '/exports/products-*.csv' );
			const save = dialog.getByRole( 'button', { name: 'Save' } );
			if ( await save.isEnabled() ) {
				throw new Error( 'Save is offered before the password' );
			}
			await dialog.getByLabel( 'Password (required)' ).fill( 'e2e-pa55' );
			await noSideways( 'the connector dialog at 1280 px' );
			await dialog.getByLabel( 'Kind' ).scrollIntoViewIfNeeded();
			await shot( page, 'connector-dialog-1280' );
			await save.click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Saved ${ name }.` } ).waitFor( { timeout: 10000 } );

			const row = ( await rest( 'GET', 'sources' ) ).body.items.find( ( item ) => item.name === name );
			const secret = row?.config?.credentials?.password;
			if ( 'e2e-files' !== row?.kind || 'string' !== typeof secret || 2121 !== row.config.port ) {
				throw new Error( `the route keeps ${ JSON.stringify( row ) }` );
			}
			if ( JSON.stringify( row ).includes( 'e2e-pa55' ) ) {
				throw new Error( 'the source row holds the password' );
			}
			const credential = ( await rest( 'GET', 'credentials' ) ).body.items.find( ( c ) => c.name === secret );
			if ( 'secret' !== credential?.kind ) {
				throw new Error( `the password is not a secret credential: ${ JSON.stringify( credential ) }` );
			}

			for ( const width of widths ) {
				await page.setViewportSize( { width, height: 900 } );
				const listed = importsApp().getByRole( 'row' ).filter( { hasText: name } );
				await listed.getByText( 'E2E files · files.e2e.test · /exports/products-*.csv' ).waitFor( { timeout: 10000 } );
				await noSideways( `the Sources table at ${ width } px` );
				await shot( page, `connector-sources-${ width }` );
			}
			// An edit shows the stored password as Saved, with Replace, never its value.
			await importsApp().getByRole( 'button', { name: `Edit ${ name }` } ).click();
			const edit = page.getByRole( 'dialog', { name: `Edit ${ name }` } );
			await edit.getByRole( 'button', { name: 'Replace the saved Password' } ).waitFor( { timeout: 5000 } );
			const typed = await edit.locator( 'input' ).evaluateAll( ( inputs ) => inputs.map( ( i ) => i.value ) );
			if ( typed.includes( 'e2e-pa55' ) || ( await edit.innerText() ).includes( 'e2e-pa55' ) ) {
				throw new Error( 'the edit dialog shows the password' );
			}
			await edit.getByText( 'None yet.' ).waitFor( { timeout: 5000 } );
			await noSideways( 'the edit dialog at 782 px' );
			// The modal fades in.
			await page.waitForTimeout( 400 );
			await shot( page, 'connector-edit-782' );
			await page.keyboard.press( 'Escape' );
			await edit.waitFor( { state: 'detached', timeout: 5000 } );

			for ( const width of widths ) {
				await page.setViewportSize( { width, height: 900 } );
				await wizard();
				await importsApp().getByRole( 'tab', { name: 'Saved source' } ).click();
				const saved = importsApp().getByRole( 'row' ).filter( { hasText: name } );
				await saved.getByText( 'E2E files · files.e2e.test · /exports/products-*.csv' ).waitFor( { timeout: 10000 } );
				await noSideways( `the Saved tab at ${ width } px` );
				await shot( page, `connector-saved-tab-${ width }` );
				await saved.getByRole( 'button', { name: `Use ${ name }` } ).click();
				await importsApp().getByText( /The file is read as CSV, from its extension\. Is that its format\?/ )
					.waitFor( { timeout: 30000 } );
				await importsApp().getByRole( 'cell', { name: 'sku', exact: true } ).waitFor( { timeout: 20000 } );
				const next = importsApp().getByRole( 'button', { name: 'Next: Map' } );
				if ( await next.isEnabled() ) {
					throw new Error( 'Next: Map is offered before the format is confirmed' );
				}
				await importsApp().getByText( 'Confirm the format' ).waitFor( { timeout: 5000 } );
				await noSideways( `the format question at ${ width } px` );
				await shot( page, `connector-confirm-format-${ width }` );
				await importsApp().getByRole( 'button', { name: 'Yes, it is CSV' } ).click();
				await next.click();
				await importsApp().getByRole( 'heading', { level: 2, name: 'Map' } ).waitFor( { timeout: 20000 } );
				await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
				await noSideways( `Map at ${ width } px` );
				await shot( page, `connector-map-${ width }` );
			}
			return `added "${ name }" of kind e2e-files (password stored as ${ secret }), listed it, picked it in the wizard, confirmed CSV and reached Map at ${ widths.join( ' and ' ) } px`;
		} finally {
			await page.setViewportSize( { width: 1500, height: 1100 } );
			const saved = await rest( 'GET', 'sources' );
			for ( const item of ( saved.body?.items ?? [] ).filter( ( i ) => i.name === name ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
				const secret = item.config?.credentials?.password;
				if ( secret ) {
					await rest( 'DELETE', `credentials/${ secret }` );
				}
			}
		}
	} );

	// ------------------------------------------- credentials and the Map step's settings (Task 24c)
	// The Sources tab's Credentials: a header credential added in its dialog (the value never on the page nor in an
	// answer), then a URL source that sends it, fetched (the e2e feed answers 401 without the header). The wizard
	// imports that source with Create missing terms ticked in the Categories row's Details, so the record's category,
	// which the site lacks, is created. Replace sends the new value (the feed then wants only it); Delete names the
	// source that uses it, and the sources' table then says the credential is missing. Pictures at 1280 and 782 px.
	await step( page, 'credentials-and-term-settings', async () => {
		const stamp = Date.now();
		const prefix = `walk-key-${ stamp }`;
		const credential = `e2e-key-${ stamp }`;
		const sourceName = `E2E Keyed Feed ${ stamp }`;
		const category = `E2E Keyed ${ prefix }`;
		// Test values only, never printed: the walk checks they are nowhere on the page or in an answer.
		const values = [ `k1-${ crypto.randomUUID() }`, `k2-${ crypto.randomUUID() }` ];
		const widths = [ 1280, 782 ];
		let postIds = [];
		let termId = null;
		const sourcesTab = async () => {
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=sources`, { waitUntil: 'networkidle' } );
			await importsApp().getByRole( 'region', { name: 'Credentials' } ).getByRole( 'table' )
				.or( importsApp().getByText( 'No credentials yet' ) )
				.waitFor( { timeout: 20000 } );
		};
		const section = () => importsApp().getByRole( 'region', { name: 'Credentials' } );
		const expectKey = async ( value ) => {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&key=${ value }` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the keyed feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
		};
		const noValue = async ( where ) => {
			const html = await page.content();
			const listed = JSON.stringify( ( await rest( 'GET', 'credentials' ) ).body );
			if ( values.some( ( v ) => html.includes( v ) || listed.includes( v ) ) ) {
				throw new Error( `a credential's value shows ${ where }` );
			}
		};
		const fetchNow = async ( said ) => {
			const row = importsApp().getByRole( 'row' ).filter( { hasText: sourceName } );
			await row.getByRole( 'button', { name: `Fetch ${ sourceName } now` } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: said } ).waitFor( { timeout: 60000 } );
		};
		const pictures = async ( name, target ) => {
			for ( const width of widths ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.waitForTimeout( 400 );
				await target().scrollIntoViewIfNeeded();
				await noSideways( `${ name } at ${ width } px` );
				await shot( page, `${ name }-${ width }` );
			}
			await page.setViewportSize( { width: 1280, height: 900 } );
		};
		// A dialog at each width (review Minor 4): it stays open while the window narrows.
		const dialogPictures = async ( name ) => {
			for ( const width of widths ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.waitForTimeout( 400 );
				await noSideways( `${ name } at ${ width } px` );
				await shot( page, `${ name }-${ width }` );
			}
			await page.setViewportSize( { width: 1280, height: 900 } );
		};
		let version = '';
		try {
			await expectKey( values[ 0 ] );
			const bare = await page.request.get( `${ BASE }/?flux_e2e_keyed=${ prefix }` );
			if ( 401 !== bare.status() ) {
				throw new Error( `the keyed feed answered ${ bare.status() } without its header` );
			}

			await page.setViewportSize( { width: 1280, height: 900 } );
			await sourcesTab();
			// The WordPress the pictures show (review Important 1), from the front page's generator tag: an older
			// WordPress's admin footer offers the newer version instead.
			const front = await ( await page.request.get( `${ BASE }/` ) ).text();
			version = `WordPress ${ /<meta name="generator" content="WordPress ([^"]+)"/.exec( front )?.[ 1 ] ?? 'unknown' }`;
			if ( process.env.FLUX_E2E_EXPECT_WP && ! version.includes( process.env.FLUX_E2E_EXPECT_WP ) ) {
				throw new Error( `the site runs ${ version }, not WordPress ${ process.env.FLUX_E2E_EXPECT_WP }` );
			}
			await section().getByRole( 'button', { name: 'Add a credential' } ).click();
			const add = page.getByRole( 'dialog', { name: 'Add a credential' } );
			await add.getByLabel( 'Name', { exact: true } ).fill( credential );
			await add.getByLabel( 'Header', { exact: true } ).fill( 'X-Flux-E2e-Key' );
			await add.getByLabel( 'Value' ).fill( values[ 0 ] );
			if ( 'password' !== ( await add.getByLabel( 'Value' ).getAttribute( 'type' ) ) ) {
				throw new Error( 'the value is typed into a visible input' );
			}
			await dialogPictures( 'credentials-add-dialog' );
			await add.getByRole( 'button', { name: 'Save credential' } ).click();
			await section().getByRole( 'status' ).filter( { hasText: `Saved the credential ${ credential }.` } )
				.waitFor( { timeout: 10000 } );
			await add.waitFor( { state: 'detached', timeout: 5000 } );
			await noValue( 'after it was added' );

			await importsApp().getByRole( 'button', { name: 'Add a source' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'Add a source' } );
			await dialog.getByLabel( 'Name' ).fill( sourceName );
			await dialog.getByLabel( 'Address' ).fill( `${ FEED_BASE }/?flux_e2e_keyed=${ prefix }` );
			await dialog.getByLabel( 'Credential' ).selectOption( credential );
			await dialog.getByRole( 'button', { name: 'Save' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Saved ${ sourceName }.` } ).waitFor( { timeout: 10000 } );
			await fetchNow( `Fetched ${ sourceName }: new content.` );
			await section().getByText( 'Used by 1 source' ).waitFor( { timeout: 10000 } );
			await pictures( 'credentials', section );

			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'tab', { name: 'Saved source' } ).click();
			await importsApp().getByRole( 'button', { name: `Use ${ sourceName }` } ).click();
			await importsApp().getByRole( 'cell', { name: 'category', exact: true } ).waitFor( { timeout: 30000 } );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
			const picked = await importsApp().getByLabel( 'Value for Categories' ).inputValue();
			if ( 'category' !== picked ) {
				throw new Error( `name matching mapped Categories to "${ picked }"` );
			}
			await importsApp().getByRole( 'button', { name: 'Categories', exact: true } ).click();
			const details = importsApp().getByRole( 'region', { name: 'Details: Categories' } );
			await details.getByLabel( 'Create missing terms' ).check();
			await pictures( 'map-term-settings', () => details );
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText( /^Dry run of 1 record\./ ).waitFor( { timeout: 60000 } );
			await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
			await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 60000 } );

			const made = await page.evaluate(
				async ( [ search, name ] ) => {
					const { restUrl, restNonce } = window.__fluxRest();
					const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
					const get = async ( r ) =>
						( await fetch( core + r, { headers: { 'X-WP-Nonce': restNonce } } ) ).json();
					const terms = await get( `categories?search=${ encodeURIComponent( search ) }` );
					const posts = await get( `posts?search=${ encodeURIComponent( search ) }&per_page=10` );
					return {
						term: terms.find( ( t ) => t.name === name ) ?? null,
						posts: posts.map( ( p ) => ( { id: p.id, categories: p.categories } ) ),
					};
				},
				[ prefix, category ]
			);
			termId = made.term?.id ?? null;
			postIds = made.posts.map( ( p ) => p.id );
			if ( null === termId ) {
				throw new Error( `the category "${ category }" was not created` );
			}
			if ( 1 !== made.posts.length || ! made.posts[ 0 ].categories.includes( termId ) ) {
				throw new Error( `the imported posts are ${ JSON.stringify( made.posts ) }, the new category ${ termId }` );
			}

			// Replace: the feed now wants the second value only, so a fetch that works sent it.
			await expectKey( values[ 1 ] );
			await sourcesTab();
			await section().getByRole( 'button', { name: `Replace the credential ${ credential }` } ).click();
			const replace = page.getByRole( 'dialog', { name: `Replace the credential ${ credential }` } );
			if ( '' !== ( await replace.getByLabel( 'Value' ).inputValue() ) ) {
				throw new Error( 'Replace shows a value' );
			}
			await replace.getByLabel( 'Value' ).fill( values[ 1 ] );
			await replace.getByRole( 'button', { name: 'Save credential' } ).click();
			await section().getByRole( 'status' ).filter( { hasText: `Saved the credential ${ credential }.` } )
				.waitFor( { timeout: 10000 } );
			await fetchNow( `Fetched ${ sourceName }: no change since the last fetch.` );
			await noValue( 'after it was replaced' );

			await section().getByRole( 'button', { name: `Delete the credential ${ credential }` } ).click();
			const remove = page.getByRole( 'dialog', { name: `Delete the credential ${ credential }` } );
			await remove.getByText( `Sources that use it: ${ sourceName }.`, { exact: false } ).waitFor( { timeout: 5000 } );
			await dialogPictures( 'credentials-delete-dialog' );
			await remove.getByRole( 'button', { name: 'Delete' } ).click();
			await section().getByRole( 'status' ).filter( { hasText: `Deleted the credential ${ credential }.` } )
				.waitFor( { timeout: 10000 } );
			await importsApp().getByRole( 'row' ).filter( { hasText: sourceName } )
				.getByText( `${ credential } (missing)` ).waitFor( { timeout: 10000 } );
			const left = ( await rest( 'GET', 'credentials' ) ).body.items.map( ( c ) => c.name );
			if ( left.includes( credential ) ) {
				throw new Error( 'the route still lists the deleted credential' );
			}
			return `${ version }: added ${ credential } (never shown), fetched "${ sourceName }" with it, imported 1 post into the new category "${ category }" with Create missing terms, replaced it (the fetch sent the new value) and deleted it (the source named, then shown as missing)`;
		} finally {
			await page.setViewportSize( { width: 1500, height: 1100 } );
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=&delete=1` );
			const saved = await rest( 'GET', 'sources' );
			for ( const item of ( saved.body?.items ?? [] ).filter( ( i ) => i.name === sourceName ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const kept = await rest( 'GET', 'credentials' );
			if ( ( kept.body?.items ?? [] ).some( ( c ) => c.name === credential ) ) {
				await rest( 'DELETE', `credentials/${ credential }?force=true` );
			}
			await page.evaluate(
				async ( [ ids, term ] ) => {
					const { restUrl, restNonce } = window.__fluxRest();
					const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
					const headers = { 'X-WP-Nonce': restNonce };
					for ( const id of ids ) {
						await fetch( `${ core }posts/${ id }?force=true`, { method: 'DELETE', headers } );
					}
					if ( null !== term ) {
						await fetch( `${ core }categories/${ term }?force=true`, { method: 'DELETE', headers } );
					}
				},
				[ postIds, termId ]
			);
		}
	} );

	// ------------------------------------------------------------- the template owner (Task 24c fix round 1)
	// Options → Advanced → Owner: a saved template's owner typed again warns of the clash, a malformed one holds Next,
	// and a new one is saved as `rules.owner` and stamped on the entries the run creates. Loading that template and
	// saving it under yet another owner then says its entries keep the old one. Pictures at 1280 and 782 px.
	await step( page, 'wizard-owner', async () => {
		const stamp = Date.now();
		const prefix = `walk-owner-${ stamp }`;
		const owner = `e2e-owner-${ stamp }`;
		const sourceName = `E2E Owner Feed ${ stamp }`;
		const other = `E2E Owner Other ${ stamp }`;
		const tplName = `E2E Owner ${ stamp }`;
		let made = [];
		const advanced = () => importsApp().getByRole( 'group', { name: 'Advanced' } );
		const ownerInput = () => advanced().getByLabel( 'Owner' );
		const pictures = async ( name ) => {
			for ( const width of [ 1280, 782 ] ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.waitForTimeout( 400 );
				await advanced().scrollIntoViewIfNeeded();
				await noSideways( `${ name } at ${ width } px` );
				await shot( page, `${ name }-${ width }` );
			}
			await page.setViewportSize( { width: 1280, height: 900 } );
		};
		try {
			await page.setViewportSize( { width: 1280, height: 900 } );
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=1,2` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
			const clashing = await rest( 'POST', 'templates', {
				name: other,
				template: {
					version: 1,
					source: { format: 'csv' },
					target: { entity: 'post', postType: 'post' },
					key: { from: 'sku' },
					fields: { post_title: { type: 'text', from: 'name' } },
					rules: { owner },
				},
			} );
			if ( 201 !== clashing.status ) {
				throw new Error( `the other template answered ${ clashing.status }` );
			}

			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'tab', { name: 'From a URL' } ).click();
			await importsApp().getByLabel( 'Address' ).fill( `${ FEED_BASE }/?flux_e2e_feed=${ prefix }` );
			await importsApp().getByLabel( 'Name', { exact: true } ).fill( sourceName );
			await importsApp().getByRole( 'button', { name: 'Fetch' } ).click();
			await importsApp().getByRole( 'cell', { name: 'name', exact: true } ).waitFor( { timeout: 30000 } );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
			if ( 'wizard-post' !== ( await ownerInput().inputValue() ) ) {
				throw new Error( `the owner starts as "${ await ownerInput().inputValue() }"` );
			}

			await ownerInput().fill( owner );
			await advanced().getByText( `The template ${ other } has the same owner`, { exact: false } )
				.waitFor( { timeout: 10000 } );
			await pictures( 'owner-clash' );
			await ownerInput().fill( 'not an owner' );
			await advanced().getByText( 'Use 1 to 100 letters, digits, dots, underscores, colons or hyphens.' )
				.waitFor( { timeout: 5000 } );
			if ( await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).isEnabled() ) {
				throw new Error( 'Next: Preview is offered with a malformed owner' );
			}
			await ownerInput().fill( `${ owner }-b` );
			await advanced().getByText( /has the same owner/ ).waitFor( { state: 'detached', timeout: 5000 } );
			await importsApp().getByLabel( 'Save as template' ).check();
			await importsApp().getByLabel( 'Template name' ).fill( tplName );
			if ( `${ owner }-b` !== ( await ownerInput().inputValue() ) ) {
				throw new Error( 'the typed owner gave way to one derived from the name' );
			}
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText( 'Dry run of 2 records. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
			await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
			await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 60000 } );

			const tpl = ( await rest( 'GET', 'templates' ) ).body.items.find( ( t ) => t.name === tplName );
			if ( `${ owner }-b` !== tpl?.owner ) {
				throw new Error( `the saved template's owner is ${ JSON.stringify( tpl?.owner ) }` );
			}
			const dry = ( await rest( 'GET', 'jobs?dryRun=1' ) ).body.items.find( ( j ) => j.templateId === tpl.id && j.startedAs );
			const records = await rest( 'GET', `jobs/${ dry.startedAs }/records?limit=50` );
			made = ( records.body.items ?? [] ).map( ( r ) => r.entityId ).filter( Boolean );
			const owned = await rest( 'GET', `owners/entries?owner=${ owner }-b&entity=post&postType=post` );
			if ( 2 !== made.length || true !== owned.body?.owned ) {
				throw new Error( `the run created ${ made.length } posts; owners/entries says ${ JSON.stringify( owned.body ) }` );
			}

			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&view=new&template=${ tpl.id }`, { waitUntil: 'networkidle' } );
			await importsApp().getByRole( 'tab', { name: 'Saved source' } ).click();
			await importsApp().getByRole( 'button', { name: `Use ${ sourceName }` } ).click();
			await importsApp().getByRole( 'cell', { name: 'name', exact: true } ).waitFor( { timeout: 30000 } );
			await importsApp().getByRole( 'button', { name: 'Load template' } ).click();
			await importsApp().getByText( /Dry run of 2 records/ ).waitFor( { timeout: 60000 } );
			await importsApp().getByRole( 'button', { name: 'Back to Map' } ).click();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Map' } ).waitFor( { timeout: 20000 } );
			await ownerInput().fill( `${ owner }-c` );
			await importsApp().getByLabel( `Save the changes to ${ tplName }` ).check();
			await advanced()
				.getByText( `The entries earlier imports of ${ tplName } created keep the owner ${ owner }-b.`, { exact: false } )
				.waitFor( { timeout: 10000 } );
			await pictures( 'owner-moved' );
			return `the clash with "${ other }" named, a malformed owner held Next, "${ owner }-b" saved and stamped on 2 posts, and moving it warned that they keep it`;
		} finally {
			await page.setViewportSize( { width: 1500, height: 1100 } );
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=&delete=1` );
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const id of ids ) {
					await fetch( `${ core }posts/${ id }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, made );
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( t ) => [ tplName, other ].includes( t.name ) ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === sourceName ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
		}
	} );

	// ---------------------------------------------------------- create a schedule
	// The walk's template on a source saved through the route, scheduled through the Schedules
	// tab's dialog: daily at 06:00 UTC, so no tick is due while the walk runs. It is paused with
	// its Active switch and deleted through its menu; the source goes in `finally`.
	await step( page, 'schedules-create-a-schedule', async () => {
		const name = `E2E Nightly ${ Date.now() }`;
		const feed = `E2E Schedule Feed ${ Date.now() }`;
		try {
			const source = await rest( 'POST', 'sources', { name: feed, url: 'https://feeds.example.com/e2e-schedule.csv' } );
			if ( 201 !== source.status ) {
				throw new Error( `the source answered ${ source.status }` );
			}
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'heading', { name: 'No schedules yet' } ).waitFor( { timeout: 10000 } );
			await importsApp().getByRole( 'button', { name: 'New schedule' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'New schedule' } );
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await dialog.getByText( 'Enter a name.' ).waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Name' ).fill( name );
			await dialog.getByLabel( 'Template' ).selectOption( { label: NAME } );
			await dialog.getByLabel( 'Source', { exact: true } ).selectOption( { label: feed } );
			await dialog.getByLabel( 'Daily' ).check();
			await dialog.getByLabel( 'Time (UTC)' ).fill( '06:00' );
			await dialog.getByLabel( 'Save them as drafts' ).check();
			await shot( page, 'schedules-new-dialog' );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Created ${ name }.` } ).waitFor( { timeout: 10000 } );

			const listed = await rest( 'GET', 'schedules' );
			const row = listed.body.items.find( ( item ) => item.name === name );
			if ( ! row || '0 6 * * *' !== row.cron || false !== row.publish || ! /T06:00:00\.000Z$/.test( row.nextRunAt ?? '' ) ) {
				throw new Error( `the route does not list the schedule as made: ${ JSON.stringify( listed.body ).slice( 0, 300 ) }` );
			}
			const tableRow = importsApp().locator( 'tbody tr' ).filter( { hasText: name } );
			await tableRow.waitFor( { timeout: 10000 } );
			const text = await tableRow.innerText();
			for ( const part of [ NAME, feed, 'Every day at 06:00 UTC', 'Next:', 'Never launched' ] ) {
				if ( ! text.includes( part ) ) {
					throw new Error( `the row does not show "${ part }": ${ text.replace( /\s+/g, ' ' ) }` );
				}
			}
			const overflow = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( overflow > 0 ) {
				throw new Error( `the Schedules tab scrolls sideways by ${ overflow }px` );
			}
			await shot( page, 'schedules-created' );

			await importsApp().getByLabel( `Active: ${ name }` ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Paused ${ name }.` } ).waitFor( { timeout: 10000 } );
			const paused = await rest( 'GET', `schedules/${ row.id }` );
			if ( false !== paused.body.schedule?.enabled || null !== paused.body.schedule?.nextRunAt ) {
				throw new Error( `the switch did not pause it: ${ JSON.stringify( paused.body ).slice( 0, 200 ) }` );
			}

			await importsApp().getByRole( 'button', { name: `Actions for ${ name }` } ).click();
			await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
			const confirm = page.getByRole( 'dialog', { name: `Delete ${ name }?` } );
			await confirm.getByRole( 'button', { name: 'Delete schedule' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Deleted ${ name }.` } ).waitFor( { timeout: 10000 } );
			const after = await rest( 'GET', 'schedules' );
			if ( after.body.items.some( ( item ) => item.name === name ) ) {
				throw new Error( 'the schedule is still listed after Delete' );
			}
			return `created "${ name }" (0 6 * * *, drafts, next ${ row.nextRunAt }), paused with its switch, deleted`;
		} finally {
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === name ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			const saved = await rest( 'GET', 'sources' );
			for ( const item of ( saved.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				const removed = await rest( 'DELETE', `sources/${ item.id }` );
				if ( 200 !== removed.status ) {
					throw new Error( `the source could not be deleted: ${ removed.status }` );
				}
			}
		}
	} );

	// ---------------------------------------------------------- a schedule's missing setting
	// A template that removes missing entries asks the dialog what a schedule does with them;
	// a lower threshold above the template's is refused before anything is sent.
	await step( page, 'schedules-missing-setting', async () => {
		const stamp = Date.now();
		const name = `E2E Missing ${ stamp }`;
		const feed = `E2E Missing Feed ${ stamp }`;
		const ruled = `${ NAME } schedule missing`;
		try {
			const saved = await rest( 'POST', 'templates', {
				name: ruled,
				template: {
					version: 1,
					source: { format: 'csv' },
					target: { entity: 'post', postType: 'post' },
					key: { from: 'sku' },
					fields: { post_title: { type: 'text', from: 'name' } },
					rules: { owner: `walk-sched-${ stamp }`, missing: { action: 'unpublish', maxPercent: 50 } },
				},
			} );
			const source = await rest( 'POST', 'sources', { name: feed, url: 'https://feeds.example.com/e2e-missing.csv' } );
			if ( 201 !== saved.status || 201 !== source.status ) {
				throw new Error( `the template answered ${ saved.status }, the source ${ source.status }` );
			}
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'New schedule' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'New schedule' } );
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Name' ).fill( name );
			await dialog.getByLabel( 'Template' ).selectOption( { label: NAME } );
			if ( ( await dialog.getByLabel( 'Entries missing from the feed' ).count() ) > 0 ) {
				throw new Error( 'a template without rules.missing asks about missing entries' );
			}
			await dialog.getByLabel( 'Template' ).selectOption( { label: ruled } );
			await dialog.getByLabel( 'Source', { exact: true } ).selectOption( { label: feed } );
			const select = dialog.getByLabel( 'Entries missing from the feed' );
			if ( 'template' !== ( await select.inputValue() ) ) {
				throw new Error( `the setting starts at ${ await select.inputValue() }` );
			}
			await select.selectOption( { label: 'A lower threshold' } );
			const percent = dialog.getByLabel( 'Stop when more than this percent is missing' );
			await percent.fill( '60' );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await dialog.getByText( 'Enter a whole number from 0 to 50.' ).waitFor( { timeout: 5000 } );
			await percent.fill( '10' );
			await shot( page, `schedules-missing-setting-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Created ${ name }.` } ).waitFor( { timeout: 10000 } );
			const listed = await rest( 'GET', 'schedules' );
			const row = listed.body.items.find( ( item ) => item.name === name );
			if ( 10 !== row?.missing?.maxPercent ) {
				throw new Error( `the schedule keeps ${ JSON.stringify( row?.missing ) }` );
			}
			return 'the select shows only for the ruled template; 60 is refused (at most 50); saved with { maxPercent: 10 }';
		} finally {
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === name ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( t ) => t.name === ruled ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ---------------------------------------------------------- a schedule that removes missing entries
	// A schedule over the walk's own feed (tests/e2e/mu-plugins/flux-e2e-feed.php), run with Run now:
	// 4 entries, then 3 (one moved to the Trash), then 1 (too many missing: paused), then none
	// (paused, the feed was empty). A second schedule, saved before its template removed missing
	// entries, is switched on: Edit opens on the missing setting (missing_required), at 390 px.
	await step( page, 'schedules-run-missing', async () => {
		const stamp = Date.now();
		const prefix = `walk-run-${ stamp }`;
		const name = `E2E Run Missing ${ stamp }`;
		const later = `E2E Later Rule ${ stamp }`;
		const feed = `E2E Run Feed ${ stamp }`;
		const ruled = `${ NAME } run missing`;
		const plain = `${ NAME } later rule`;
		const feedUrl = `${ FEED_BASE }/?flux_e2e_feed=${ prefix }`;
		const made = new Set();
		const template = ( owner, missing ) => ( {
			version: 1,
			source: { format: 'csv' },
			target: { entity: 'post', postType: 'post' },
			key: { from: 'sku' },
			fields: { post_title: { type: 'text', from: 'name' } },
			rules: { owner, ...( missing ? { missing } : {} ) },
		} );
		const schedule = async () =>
			( await rest( 'GET', 'schedules' ) ).body.items.find( ( item ) => item.name === name );
		const tableRow = () => importsApp().locator( 'tbody tr' ).filter( { hasText: name } );
		// Run now, then the tick (as WP-Cron would) until the launch's job ends.
		const runNow = async ( expect ) => {
			// The launch's job tells one run from the next (two can start in the same second).
			const before = ( await schedule() ).lastLaunch?.jobId ?? null;
			await tableRow().getByRole( 'button', { name: `Run now ${ name }` } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Queued a run of ${ name }.` } ).waitFor( { timeout: 10000 } );
			let last = null;
			for ( let i = 0; i < 40; i++ ) {
				const ticked = await page.request.get( `${ BASE }/?flux_e2e_tick=1` );
				if ( 'ticked' !== ( await ticked.text() ) ) {
					throw new Error( 'the tick did not run: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
				}
				const s = await schedule();
				last = s;
				if ( s.lastLaunch?.jobId && s.lastLaunch.jobId !== before && null === s.current ) {
					const job = ( await rest( 'GET', `jobs/${ s.lastLaunch.jobId }` ) ).body;
					if ( ! [ 'created', 'running' ].includes( job.status ) ) {
						const records = await rest( 'GET', `jobs/${ job.id }/records?limit=50` );
						( records.body.items ?? [] ).forEach( ( r ) => r.entityId && made.add( r.entityId ) );
						if ( expect && ! expect( job, s ) ) {
							throw new Error( `the run ended as ${ JSON.stringify( { status: job.status, counters: job.counters, missing: job.missing, pause: s.pause } ).slice( 0, 400 ) }` );
						}
						return { job, s };
					}
				}
				await page.waitForTimeout( 500 );
			}
			throw new Error( `the run of ${ name } never ended: ${ JSON.stringify( last ).slice( 0, 500 ) }` );
		};
		// What the feed lists next; its address stays, as a source's must (a changed one pauses the schedule).
		const setFeed = async ( keys, extra = '' ) => {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=${ keys.join( ',' ) }${ extra }` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
		};
		const reload = async () => {
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await tableRow().waitFor( { timeout: 10000 } );
		};
		try {
			const t1 = await rest( 'POST', 'templates', {
				name: ruled,
				template: template( `walk-run-${ stamp }`, { action: 'trash', maxPercent: 50 } ),
			} );
			await setFeed( [ 1, 2, 3, 4 ] );
			const source = await rest( 'POST', 'sources', { name: feed, url: feedUrl } );
			if ( 201 !== t1.status || 201 !== source.status ) {
				throw new Error( `the template answered ${ t1.status }, the source ${ source.status }` );
			}
			const sourceId = source.body.source?.id ?? source.body.id;
			const created = await rest( 'POST', 'schedules', {
				name,
				templateId: t1.body.template.id,
				templateRevision: t1.body.template.revision,
				sourceId,
				cron: '0 6 * * *',
				missing: 'template',
			} );
			if ( 201 !== created.status ) {
				throw new Error( `the schedule answered ${ created.status }: ${ JSON.stringify( created.body ).slice( 0, 200 ) }` );
			}
			await reload();

			await runNow( ( job ) => 'completed' === job.status && 4 === job.counters.created );
			await setFeed( [ 1, 2, 3 ] );
			const second = await runNow(
				( job, s ) => 'completed' === job.status && 1 === job.counters.removed && s.enabled
			);
			await setFeed( [ 1 ] );
			const third = await runNow(
				( job, s ) => 'refused' === job.missing?.verdict && false === s.enabled && 'missing_refused' === s.pause?.reason
			);
			await reload();
			await tableRow().getByText( 'Because too many entries were missing from the feed.' ).waitFor( { timeout: 10000 } );
			if ( ! ( await tableRow().innerText() ).includes( 'Paused' ) ) {
				throw new Error( 'the refused schedule does not read Paused' );
			}
			await shot( page, `schedules-paused-missing-${ SCHEME }` );

			await importsApp().getByLabel( `Active: ${ name }` ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Resumed ${ name }.` } ).waitFor( { timeout: 10000 } );
			await setFeed( [] );
			await runNow( ( job, s ) => false === s.enabled && 'empty_feed' === s.pause?.reason );
			await reload();
			await tableRow().getByText( 'Because the feed was empty.' ).waitFor( { timeout: 10000 } );
			await shot( page, `schedules-paused-empty-${ SCHEME }` );

			// Saved before its template removed missing entries: none chosen.
			const t2 = await rest( 'POST', 'templates', { name: plain, template: template( `walk-later-${ stamp }` ) } );
			const other = await rest( 'POST', 'schedules', {
				name: later,
				templateId: t2.body.template.id,
				templateRevision: t2.body.template.revision,
				sourceId,
				cron: '0 6 * * *',
			} );
			if ( 201 !== t2.status || 201 !== other.status ) {
				throw new Error( `the template answered ${ t2.status }, the schedule ${ other.status }` );
			}
			const off = await rest( 'PATCH', `schedules/${ other.body.schedule.id }`, { revision: other.body.schedule.revision, enabled: false } );
			const ruledNow = await rest( 'PATCH', `templates/${ t2.body.template.id }`, {
				revision: t2.body.template.revision,
				template: template( `walk-later-${ stamp }`, { action: 'unpublish', maxPercent: 30 } ),
			} );
			if ( 200 !== off.status || 200 !== ruledNow.status ) {
				throw new Error( `pausing answered ${ off.status }, the template ${ ruledNow.status }: ${ JSON.stringify( ruledNow.body ).slice( 0, 200 ) }` );
			}
			await page.setViewportSize( { width: 390, height: 900 } );
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByLabel( `Active: ${ later }` ).click();
			const dialog = page.getByRole( 'dialog', { name: `Edit ${ later }` } );
			await dialog.waitFor( { timeout: 10000 } );
			await dialog.getByText( 'This template removes entries missing from the feed, so choose what this schedule does about them, then save and switch the schedule on.' ).waitFor( { timeout: 5000 } );
			const focused = await page.evaluate( () => document.activeElement?.labels?.[ 0 ]?.textContent ?? document.activeElement?.tagName );
			if ( 'Entries missing from the feed' !== focused ) {
				throw new Error( `focus is on "${ focused }", not the missing setting` );
			}
			const over = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( over > 0 ) {
				throw new Error( `at 390 px the page scrolls sideways by ${ over }px with the dialog open` );
			}
			await page.waitForTimeout( 400 );
			await shot( page, `schedules-missing-required-390-${ SCHEME }` );
			await dialog.getByLabel( 'Entries missing from the feed' ).selectOption( { label: 'A lower threshold' } );
			await dialog.getByLabel( 'Stop when more than this percent is missing' ).fill( '20' );
			await shot( page, `schedules-missing-dialog-390-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Save changes' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Saved ${ later }.` } ).waitFor( { timeout: 10000 } );
			await importsApp().getByLabel( `Active: ${ later }` ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Resumed ${ later }.` } ).waitFor( { timeout: 10000 } );
			await page.setViewportSize( { width: 1280, height: 900 } );
			const saved = ( await rest( 'GET', `schedules/${ other.body.schedule.id }` ) ).body.schedule;
			if ( ! saved.enabled || 20 !== saved.missing?.maxPercent || ruledNow.body.template.revision !== saved.templateRevision ) {
				throw new Error( `the schedule keeps ${ JSON.stringify( saved ).slice( 0, 300 ) }` );
			}
			return `4 created; 3 listed: ${ second.job.counters.removed } moved to the Trash; 1 listed: refused `
				+ `(${ third.job.missing.found } of ${ third.job.missing.owned } missing), paused "too many entries were missing"; `
				+ 'resumed, an empty feed paused it ("the feed was empty"); a schedule saved before its template\'s rule: '
				+ 'switching it on opened Edit on the setting (focused, 390 px), saved { maxPercent: 20 }, resumed';
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			await setFeed( [], '&delete=1' );
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === name || i.name === later ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const id of ids ) {
					await fetch( `${ core }posts/${ id }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, [ ...made ] );
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( t ) => t.name === ruled || t.name === plain ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ---------------------------------------------------------- run notifications (Task 27)
	// A schedule over the walk's feed with two addresses and "After every run", set in its dialog
	// (1280 px; Edit at 390 px). Every wp_mail() is kept by tests/e2e/mu-plugins/flux-e2e-mail.php,
	// never sent. A run emails each address its summary, the run log says who was told; then the feed
	// answers 404: the first failed launch alerts each address once, the second alerts no one.
	await step( page, 'schedules-notifications', async () => {
		const stamp = Date.now();
		const prefix = `walk-mail-${ stamp }`;
		const name = `E2E Mail ${ stamp }`;
		const feed = `E2E Mail Feed ${ stamp }`;
		const ruled = `${ NAME } mail`;
		const feedUrl = `${ FEED_BASE }/?flux_e2e_feed=${ prefix }`;
		const to = [ 'walk-ops@example.com', 'walk-owner@example.org' ];
		const made = new Set();
		const mails = async ( clear = false ) => {
			const res = await page.request.get( `${ BASE }/?flux_e2e_mail=${ clear ? 'clear' : '1' }` );
			const text = await res.text();
			try {
				return JSON.parse( text );
			} catch {
				throw new Error( 'the mail was not kept: copy tests/e2e/mu-plugins/flux-e2e-mail.php to wp-content/mu-plugins/' );
			}
		};
		const setFeed = async ( query ) => {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&${ query }` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
		};
		const schedule = async () =>
			( await rest( 'GET', 'schedules' ) ).body.items.find( ( item ) => item.name === name );
		const tableRow = () => importsApp().locator( 'tbody tr' ).filter( { hasText: name } );
		const reload = async () => {
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await tableRow().waitFor( { timeout: 10000 } );
		};
		// Run now, then the tick until the launch is over: its job ended, or it failed with none. Two launches
		// can share a second, so the launch and the failures so far tell one from the next.
		const launchOf = ( s ) => JSON.stringify( [ s.lastLaunch, s.launchFailures ] );
		const runNow = async () => {
			const before = launchOf( await schedule() );
			await tableRow().getByRole( 'button', { name: `Run now ${ name }` } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Queued a run of ${ name }.` } ).waitFor( { timeout: 10000 } );
			let last = null;
			for ( let i = 0; i < 40; i++ ) {
				const ticked = await page.request.get( `${ BASE }/?flux_e2e_tick=1` );
				if ( 'ticked' !== ( await ticked.text() ) ) {
					throw new Error( 'the tick did not run: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
				}
				const s = await schedule();
				last = s;
				if ( s.lastLaunch && launchOf( s ) !== before && null === s.current && ! s.due ) {
					if ( 'failed' === s.lastLaunch.outcome && ! s.lastLaunch.jobId ) {
						return { s, job: null };
					}
					if ( s.lastLaunch.jobId ) {
						const job = ( await rest( 'GET', `jobs/${ s.lastLaunch.jobId }` ) ).body;
						if ( ! [ 'created', 'running' ].includes( job.status ) ) {
							const records = await rest( 'GET', `jobs/${ job.id }/records?limit=50` );
							( records.body.items ?? [] ).forEach( ( r ) => r.entityId && made.add( r.entityId ) );
							return { s, job };
						}
					}
				}
				await page.waitForTimeout( 500 );
			}
			throw new Error( `the run of ${ name } never ended: ${ JSON.stringify( last ).slice( 0, 500 ) }` );
		};
		const noSideways = async ( where ) => {
			const over = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( over > 0 ) {
				throw new Error( `${ where } scrolls sideways by ${ over }px` );
			}
		};
		try {
			const t = await rest( 'POST', 'templates', {
				name: ruled,
				template: {
					version: 1,
					source: { format: 'csv' },
					target: { entity: 'post', postType: 'post' },
					key: { from: 'sku' },
					fields: { post_title: { type: 'text', from: 'name' } },
					rules: { owner: prefix },
				},
			} );
			await setFeed( 'keys=1,2' );
			const source = await rest( 'POST', 'sources', { name: feed, url: feedUrl } );
			if ( 201 !== t.status || 201 !== source.status ) {
				throw new Error( `the template answered ${ t.status }, the source ${ source.status }` );
			}
			await mails( true );

			// The dialog: a bad address is refused in words, then two addresses and every run's summary.
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'New schedule' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'New schedule' } );
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Name' ).fill( name );
			await dialog.getByLabel( 'Template' ).selectOption( { label: ruled } );
			await dialog.getByLabel( 'Source', { exact: true } ).selectOption( { label: feed } );
			const field = dialog.getByLabel( 'Email these addresses' );
			if ( ! ( await dialog.getByLabel( 'Only when something went wrong' ).isChecked() ) ) {
				throw new Error( 'the summary does not start at "Only when something went wrong"' );
			}
			await field.fill( `${ to[ 0 ] }, not-an-address` );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await dialog.getByText( 'not-an-address is not an email address.' ).waitFor( { timeout: 5000 } );
			await field.fill( to.join( ', ' ) );
			await dialog.getByLabel( 'After every run' ).check();
			await dialog.getByRole( 'group', { name: 'Notifications' } ).scrollIntoViewIfNeeded();
			await shot( page, `notify-dialog-1280-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Created ${ name }.` } ).waitFor( { timeout: 10000 } );
			const row = await schedule();
			if ( JSON.stringify( row?.notify ) !== JSON.stringify( { recipients: to, summary: 'always' } ) ) {
				throw new Error( `the schedule keeps notify ${ JSON.stringify( row?.notify ) }` );
			}

			// Edit at 390 px reads the setting back.
			await page.setViewportSize( { width: 390, height: 900 } );
			await reload();
			await importsApp().getByRole( 'button', { name: `Actions for ${ name }` } ).click();
			await page.getByRole( 'menuitem', { name: 'Edit' } ).click();
			const edit = page.getByRole( 'dialog', { name: `Edit ${ name }` } );
			await edit.waitFor( { timeout: 5000 } );
			if ( to.join( ', ' ) !== ( await edit.getByLabel( 'Email these addresses' ).inputValue() ) ) {
				throw new Error( 'Edit does not show the addresses' );
			}
			if ( ! ( await edit.getByLabel( 'After every run' ).isChecked() ) ) {
				throw new Error( 'Edit does not show "After every run"' );
			}
			await edit.getByRole( 'group', { name: 'Notifications' } ).scrollIntoViewIfNeeded();
			await noSideways( 'at 390 px the Edit dialog' );
			await page.waitForTimeout( 400 );
			await shot( page, `notify-dialog-390-${ SCHEME }` );
			await edit.getByRole( 'button', { name: 'Cancel' } ).click();
			await page.setViewportSize( { width: 1280, height: 900 } );
			await reload();

			// A run: each address gets its summary, one plain-text email each.
			const first = await runNow();
			if ( 'completed' !== first.job?.status || 2 !== first.job.counters.created ) {
				throw new Error( `the run ended as ${ JSON.stringify( first.job ).slice( 0, 300 ) }` );
			}
			const sent = await mails();
			const summaries = sent.filter( ( m ) => m.subject.startsWith( `Import report: ${ name } · ` ) );
			if ( 2 !== sent.length || 2 !== summaries.length || to.join() !== summaries.map( ( m ) => m.to ).join() ) {
				throw new Error( `the mail kept ${ JSON.stringify( sent.map( ( m ) => [ m.to, m.subject ] ) ) }` );
			}
			const body = summaries[ 0 ].message;
			for ( const part of [ 'Created: 2', `Source: ${ feed } (localhost)`, `tab=jobs&job=${ first.job.id }` ] ) {
				if ( ! body.includes( part ) ) {
					throw new Error( `the summary does not say "${ part }": ${ body }` );
				}
			}
			if ( body.includes( 'flux_e2e_feed' ) ) {
				throw new Error( `the summary shows the feed's query: ${ body }` );
			}

			// The run log says who was told.
			await importsApp().getByRole( 'button', { name: `Actions for ${ name }` } ).click();
			await page.getByRole( 'menuitem', { name: 'Run log' } ).click();
			const log = page.getByRole( 'dialog', { name: `${ name }: run log` } );
			await log.waitFor( { timeout: 5000 } );
			await log.getByText( `Emailed ${ to.join( ', ' ) }` ).waitFor( { timeout: 10000 } );
			await log.getByText( 'Completed' ).waitFor( { timeout: 5000 } );
			// Parity slice 12: the sentence counts the runs shown (at most the last 10).
			await log.getByText( / · 1 run$/ ).waitFor( { timeout: 5000 } );
			await page.waitForTimeout( 300 );
			await shot( page, `notify-run-log-1280-${ SCHEME }` );

			// Open goes to the run's row on the Jobs tab, whose log downloads as CSV.
			await log.getByRole( 'link', { name: /^Open the import that finished/ } ).click();
			await page.waitForURL( new RegExp( `tab=jobs&job=${ first.job.id }` ), { timeout: 10000 } );
			const jobRow = importsApp().locator( 'tr' ).filter( { has: page.locator( `[data-job="${ first.job.id }"]` ) } );
			await jobRow.waitFor( { timeout: 20000 } );
			const [ csv ] = await Promise.all( [
				page.waitForEvent( 'download' ),
				jobRow.getByRole( 'button', { name: /^Download the log of / } ).click(),
			] );
			const csvText = readFileSync( await csv.path(), 'utf8' );
			const csvLines = csvText.split( '\r\n' );
			if (
				`fluximporter-${ first.job.id }.csv` !== csv.suggestedFilename() ||
				'record,status,source_key,entry_id,action,error_code,error_field,message,warnings,map,parent_key' !==
					csvLines[ 0 ] ||
				3 !== csvLines.length - 1 ||
				! csvLines.slice( 1, 3 ).every( ( l, i ) => l.startsWith( `${ i + 1 },created,` ) ) ||
				'' !== csvLines[ 3 ]
			) {
				throw new Error( `the log CSV ${ csv.suggestedFilename() } reads ${ JSON.stringify( csvText ).slice( 0, 400 ) }` );
			}
			if ( await jobRow.getByRole( 'button', { name: /^Download the failed records of / } ).count() ) {
				throw new Error( 'a run with no failed records offers their log' );
			}
			await page.waitForTimeout( 300 );
			await shot( page, `run-log-csv-jobs-1280-${ SCHEME }` );
			await reload();

			// The feed can't be fetched: one alert to each address, then none for the same failure.
			await setFeed( 'fail=1' );
			const failed = await runNow();
			if ( null !== failed.job || 1 !== failed.s.launchFailures ) {
				throw new Error( `the failing launch ended as ${ JSON.stringify( failed.s.lastLaunch ) }` );
			}
			const alerted = ( await mails() ).slice( 2 );
			if (
				2 !== alerted.length ||
				to.join() !== alerted.map( ( m ) => m.to ).join() ||
				! alerted.every( ( m ) => m.subject.startsWith( `Import problem: ${ name } · ` ) && m.subject.endsWith( ' · the feed could not be fetched' ) )
			) {
				throw new Error( `the first failure sent ${ JSON.stringify( alerted.map( ( m ) => [ m.to, m.subject ] ) ) }` );
			}
			const again = await runNow();
			if ( 2 !== again.s.launchFailures || ! again.s.enabled ) {
				throw new Error( `the second failure left ${ JSON.stringify( again.s ).slice( 0, 300 ) }` );
			}
			const after = await mails();
			if ( 4 !== after.length ) {
				throw new Error( `the same failure emailed again: ${ JSON.stringify( after.slice( 4 ).map( ( m ) => [ m.to, m.subject ] ) ) }` );
			}
			await reload();
			await importsApp().getByRole( 'button', { name: `Actions for ${ name }` } ).click();
			await page.getByRole( 'menuitem', { name: 'Run log' } ).click();
			const log2 = page.getByRole( 'dialog', { name: `${ name }: run log` } );
			await log2.waitFor( { timeout: 5000 } );
			const alerts = log2.getByRole( 'list', { name: "Alerts about runs that didn't start" } );
			await alerts.waitFor( { timeout: 10000 } );
			if ( 1 !== ( await alerts.getByRole( 'listitem' ).count() ) ) {
				throw new Error( 'the run log does not list exactly one alert' );
			}
			await alerts.getByText( "The feed couldn't be fetched" ).waitFor( { timeout: 5000 } );
			await page.setViewportSize( { width: 390, height: 900 } );
			await noSideways( 'at 390 px the run log' );
			await page.waitForTimeout( 400 );
			await shot( page, `notify-run-log-alert-390-${ SCHEME }` );
			await page.setViewportSize( { width: 1280, height: 900 } );
			await log2.getByRole( 'button', { name: 'Close' } ).first().click();
			return `notify { 2 addresses, always } saved and read back at 390 px; the run emailed each its summary `
				+ `(host only, job link); the run log says "Emailed ${ to.join( ', ' ) }" and "1 run", its Open row `
				+ 'downloads the log as fluximporter-<id>.csv (2 created); the feed failing: '
				+ 'one alert to each address, none on the second failure (4 emails in all)';
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			await setFeed( 'keys=&delete=1' );
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === name ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const id of ids ) {
					await fetch( `${ core }posts/${ id }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, [ ...made ] );
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( i ) => i.name === ruled ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
			await mails( true ).catch( () => {} );
		}
	} );

	// ---------------------------------------------------------- too few records (Task 26)
	// A schedule's "Fail the run when the source has fewer than this many records", set in its
	// dialog at 1280 and 390 px: a run of a 3-record feed below 50 fails with the count and writes
	// nothing, and the Jobs tab says why without offering Resume. In the wizard, the same option
	// makes the dry run report it, with Run import held.
	await step( page, 'min-records', async () => {
		const stamp = Date.now();
		const prefix = `walk-min-${ stamp }`;
		const name = `E2E Min Records ${ stamp }`;
		const feed = `E2E Min Feed ${ stamp }`;
		const tpl = `${ NAME } min records`;
		const label = 'Fail the run when the source has fewer than this many records';
		const tooFew = 'The source has 3 records; this import needs at least 50';
		const schedule = async () =>
			( await rest( 'GET', 'schedules' ) ).body.items.find( ( item ) => item.name === name );
		try {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=1,2,3` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
			const saved = await rest( 'POST', 'templates', {
				name: tpl,
				template: {
					version: 1,
					source: { format: 'csv' },
					target: { entity: 'post', postType: 'post' },
					key: { from: 'sku' },
					fields: { post_title: { type: 'text', from: 'name' } },
				},
			} );
			const source = await rest( 'POST', 'sources', { name: feed, url: `${ FEED_BASE }/?flux_e2e_feed=${ prefix }` } );
			if ( 201 !== saved.status || 201 !== source.status ) {
				throw new Error( `the template answered ${ saved.status }, the source ${ source.status }` );
			}

			await page.setViewportSize( { width: 1280, height: 900 } );
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'New schedule' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'New schedule' } );
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'Name' ).fill( name );
			await dialog.getByLabel( 'Template' ).selectOption( { label: tpl } );
			await dialog.getByLabel( 'Source', { exact: true } ).selectOption( { label: feed } );
			const field = dialog.getByLabel( label );
			if ( '' !== ( await field.inputValue() ) ) {
				throw new Error( `the setting starts at "${ await field.inputValue() }"` );
			}
			await dialog.getByText( 'Optional, from 1 to 1,000,000. Below it the run imports and removes nothing.' ).waitFor( { timeout: 5000 } );
			await field.fill( '0' );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await dialog.getByText( 'Enter a whole number from 1 to 1,000,000.' ).waitFor( { timeout: 5000 } );
			await field.fill( '50' );
			await noSideways( 'the schedule dialog at 1280px' );
			await shot( page, `schedules-min-records-${ SCHEME }-1280` );
			await dialog.getByRole( 'button', { name: 'Create schedule' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Created ${ name }.` } ).waitFor( { timeout: 10000 } );
			const created = await schedule();
			if ( 50 !== created?.minRecords ) {
				throw new Error( `the schedule keeps minRecords ${ created?.minRecords }` );
			}

			// Run now, then the tick until the launch's job ends.
			const row = importsApp().locator( 'tbody tr' ).filter( { hasText: name } );
			await row.getByRole( 'button', { name: `Run now ${ name }` } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Queued a run of ${ name }.` } ).waitFor( { timeout: 10000 } );
			let job = null;
			for ( let i = 0; i < 40 && null === job; i++ ) {
				const ticked = await page.request.get( `${ BASE }/?flux_e2e_tick=1` );
				if ( 'ticked' !== ( await ticked.text() ) ) {
					throw new Error( 'the tick did not run' );
				}
				const s = await schedule();
				if ( s.lastLaunch?.jobId && null === s.current ) {
					const read = ( await rest( 'GET', `jobs/${ s.lastLaunch.jobId }` ) ).body;
					job = [ 'created', 'running' ].includes( read.status ) ? null : read;
				}
				if ( null === job ) {
					await page.waitForTimeout( 500 );
				}
			}
			if ( 'failed' !== job?.status || 'TOO_FEW_RECORDS' !== job.error?.code || tooFew !== job.error.message ) {
				throw new Error( `the run ended as ${ JSON.stringify( job ).slice( 0, 300 ) }` );
			}
			const rows = await rest( 'GET', `jobs/${ job.id }/records?limit=50` );
			if ( 0 !== rows.body.total || 0 !== job.read ) {
				throw new Error( `the failed run wrote ${ rows.body.total } rows and read ${ job.read }` );
			}

			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			const jobRow = importsApp().locator( 'tbody tr' ).filter( { has: page.locator( `[data-job="${ job.id }"]` ) } );
			await jobRow.getByText( tooFew ).waitFor( { timeout: 10000 } );
			if ( ( await jobRow.getByRole( 'button', { name: /^Resume/ } ).count() ) > 0 ) {
				throw new Error( 'a run with too few records offers Resume' );
			}
			await shot( page, `jobs-too-few-records-${ SCHEME }` );

			// The dialog at a phone's width: the setting shows, and clearing it removes it.
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: `Actions for ${ name }` } ).click();
			await page.getByRole( 'menuitem', { name: 'Edit' } ).click();
			const edit = page.getByRole( 'dialog', { name: `Edit ${ name }` } );
			await edit.waitFor( { timeout: 10000 } );
			await page.setViewportSize( { width: 390, height: 900 } );
			const phoneField = edit.getByLabel( label );
			await phoneField.scrollIntoViewIfNeeded();
			if ( '50' !== ( await phoneField.inputValue() ) || ! ( await phoneField.isVisible() ) ) {
				throw new Error( `at 390 px the setting reads "${ await phoneField.inputValue() }"` );
			}
			await noSideways( 'the schedule dialog at 390px' );
			await page.waitForTimeout( 400 );
			await shot( page, `schedules-min-records-${ SCHEME }-390` );
			await phoneField.fill( '' );
			await edit.getByRole( 'button', { name: 'Save changes' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Saved ${ name }.` } ).waitFor( { timeout: 10000 } );
			const cleared = await schedule();
			if ( 'minRecords' in cleared ) {
				throw new Error( `clearing the setting kept ${ cleared.minRecords }` );
			}
			await page.setViewportSize( { width: 1280, height: 900 } );

			// The wizard's option: the dry run reports too few records, and Run import is held.
			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await chooseFile( CSV_FIXTURE );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
			// The wizard's field is the run's alone, and says so (follow-up e).
			await importsApp()
				.getByLabel( 'Fail this run when the source has fewer than this many records' )
				.fill( '50' );
			await importsApp().getByText( /for scheduled runs, set it on the schedule/ ).waitFor( { timeout: 5000 } );
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText( tooFew ).waitFor( { timeout: 60000 } );
			await importsApp()
				.getByText( 'The source has fewer records than this import needs, so nothing was imported or removed.' )
				.waitFor( { timeout: 5000 } );
			if ( await importsApp().getByRole( 'button', { name: 'Run import' } ).isEnabled() ) {
				throw new Error( 'Run import is offered after a dry run with too few records' );
			}
			if ( ( await importsApp().getByRole( 'button', { name: 'Try again' } ).count() ) > 0 ) {
				throw new Error( 'Try again is offered for too few records' );
			}
			await bothWidths( 'wizard-too-few-records' );
			return `the dialog took 50 (0 refused) at 1280 px; Run now failed "${ tooFew }" with nothing written, `
				+ 'and Jobs shows it without Resume; at 390 px Edit shows 50 and clearing it removed the setting; '
				+ 'the wizard\'s dry run with 50 reported the same, Run import held';
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=&delete=1` );
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === name ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( t ) => t.name === tpl ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ---------------------------------------------------------- the push trigger (Task 29)
	// The Edit dialog's Webhook trigger at 1280 and 390 px: Create shows the token once and focuses
	// it, Rotate replaces it, Revoke asks first and focuses Create. Then curl, with no WordPress
	// login: a wrong token is 401, the token with a JSON body is 202 and a second call 429 with
	// Retry-After; the tick starts one job. After the minute, a paused schedule is 409
	// schedule_paused, and an unfinished import of its template is 409 schedule_busy, nothing queued.
	await step( page, 'schedules-push-trigger', async () => {
		const stamp = Date.now();
		const prefix = `walk-trig-${ stamp }`;
		const name = `E2E Trigger ${ stamp }`;
		const feed = `E2E Trigger Feed ${ stamp }`;
		const ruled = `${ NAME } trigger`;
		const made = new Set();
		let busyJob = null;
		const setFeed = async ( query ) => {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&${ query }` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
		};
		const schedule = async () =>
			( await rest( 'GET', 'schedules' ) ).body.items.find( ( item ) => item.name === name );
		// A plain curl, as a webhook sender is: no cookie, no nonce.
		const curl = ( url, token, body = '' ) => {
			const args = [ '-s', '-D', '-', '-o', '-', '-X', 'POST', url ];
			if ( null !== token ) {
				args.push( '-H', `X-Flux-Trigger-Token: ${ token }` );
			}
			if ( '' !== body ) {
				args.push( '-H', 'Content-Type: application/json', '--data-binary', body );
			}
			const out = execFileSync( 'curl', args, { encoding: 'utf8' } );
			const [ head, ...rest ] = out.split( /\r?\n\r?\n/ );
			const status = Number( /^HTTP\/[\d.]+ (\d+)/.exec( head )?.[ 1 ] );
			const retry = /^retry-after:\s*(\S+)/im.exec( head )?.[ 1 ] ?? null;
			return { status, retry, body: JSON.parse( rest.join( '\n\n' ) || 'null' ) };
		};
		const openEdit = async () => {
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: `Actions for ${ name }` } ).click();
			await page.getByRole( 'menuitem', { name: 'Edit' } ).click();
			const dialog = page.getByRole( 'dialog', { name: `Edit ${ name }` } );
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.getByText( 'Webhook trigger' ).scrollIntoViewIfNeeded();
			return dialog;
		};
		const tokenShown = async ( dialog ) => {
			const field = dialog.getByLabel( 'Trigger token' );
			await field.waitFor( { timeout: 10000 } );
			const value = await field.inputValue();
			if ( ! /^[A-Za-z0-9_-]{43}$/.test( value ) ) {
				throw new Error( `the token reads "${ value.length }" characters` );
			}
			const focused = await page.evaluate( () => document.activeElement?.value ?? null );
			if ( focused !== value ) {
				throw new Error( 'the new token does not have focus' );
			}
			return value;
		};
		const noSideways = async ( dialog, where ) => {
			const over = await dialog.evaluate( ( el ) => el.scrollWidth - el.clientWidth );
			const doc = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( over > 0 || doc > 0 ) {
				throw new Error( `${ where } scrolls sideways by ${ Math.max( over, doc ) }px` );
			}
		};
		try {
			await setFeed( 'keys=1,2' );
			const t = await rest( 'POST', 'templates', {
				name: ruled,
				template: {
					version: 1,
					source: { format: 'csv' },
					target: { entity: 'post', postType: 'post' },
					key: { from: 'sku' },
					fields: { post_title: { type: 'text', from: 'name' } },
					rules: { owner: prefix },
				},
			} );
			const source = await rest( 'POST', 'sources', { name: feed, url: `${ FEED_BASE }/?flux_e2e_feed=${ prefix }` } );
			const created = await rest( 'POST', 'schedules', {
				name,
				templateId: t.body.template?.id,
				templateRevision: t.body.template?.revision,
				sourceId: source.body.source?.id ?? source.body.id,
				cron: '0 6 * * *',
			} );
			if ( 201 !== created.status ) {
				throw new Error( `the schedule answered ${ created.status }: ${ JSON.stringify( created.body ).slice( 0, 200 ) }` );
			}
			const id = created.body.schedule.id;

			// The dialog at 1280 px: none, Create, Rotate, Revoke after a confirmation.
			await page.setViewportSize( { width: 1280, height: 900 } );
			let dialog = await openEdit();
			await dialog.getByText( 'No webhook can start this schedule yet.' ).waitFor( { timeout: 5000 } );
			await shot( page, `trigger-none-1280-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Create a trigger token' } ).click();
			const first = await tokenShown( dialog );
			const url = await dialog.getByLabel( 'Trigger URL' ).inputValue();
			if ( ! url.includes( `flux-importer/v1/schedules/trigger` ) || ! url.includes( `id=${ id }` ) ) {
				throw new Error( `the URL reads ${ url }` );
			}
			await dialog.getByText( "Copy it now: it's shown only once." ).waitFor();
			await shot( page, `trigger-token-1280-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Rotate the token' } ).click();
			for ( let i = 0; i < 50 && first === ( await dialog.getByLabel( 'Trigger token' ).inputValue() ); i++ ) {
				await page.waitForTimeout( 100 );
			}
			const second = await tokenShown( dialog );
			if ( second === first ) {
				throw new Error( 'Rotate did not show a new token' );
			}
			await dialog.getByRole( 'button', { name: 'Revoke the token' } ).click();
			await dialog.getByText( 'Revoke the token? The service that uses it gets 401 from now on.' ).waitFor();
			await shot( page, `trigger-revoke-confirm-1280-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Yes, revoke it' } ).click();
			const createButton = dialog.getByRole( 'button', { name: 'Create a trigger token' } );
			await createButton.waitFor( { timeout: 10000 } );
			await page.waitForFunction( () => 'Create a trigger token' === document.activeElement?.textContent );
			if ( 401 !== curl( url, second ).status ) {
				throw new Error( 'a revoked token was not refused' );
			}
			await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
			if ( await schedule().then( ( s ) => s.trigger ) ) {
				throw new Error( 'the list still shows a trigger after Revoke' );
			}

			// At 390 px: Create, the token in full width, no sideways scroll; the confirm step.
			await page.setViewportSize( { width: 390, height: 844 } );
			dialog = await openEdit();
			await dialog.getByRole( 'button', { name: 'Create a trigger token' } ).click();
			const token = await tokenShown( dialog );
			await noSideways( dialog, 'at 390 px the Edit dialog' );
			await shot( page, `trigger-token-390-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Revoke the token' } ).click();
			await dialog.getByRole( 'button', { name: 'Keep the token' } ).waitFor();
			await noSideways( dialog, 'at 390 px the confirm step' );
			await shot( page, `trigger-revoke-confirm-390-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Keep the token' } ).click();
			await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
			await page.setViewportSize( { width: 1280, height: 900 } );
			dialog = await openEdit();
			await dialog.getByText( 'A token is set. It was shown once, when it was made; rotate it to get a new one.' ).waitFor();
			if ( url !== await dialog.getByLabel( 'Trigger URL' ).inputValue() ) {
				throw new Error( 'the reopened dialog shows another URL' );
			}
			await shot( page, `trigger-set-1280-${ SCHEME }` );
			await dialog.getByRole( 'button', { name: 'Cancel' } ).click();

			// curl: 401, 202 with a webhook's JSON, then 429 within the minute.
			// Another first character: a token that already starts with "x" (1 in 64) would otherwise be itself.
			const wrong = curl( url, ( 'x' === token[ 0 ] ? 'y' : 'x' ) + token.slice( 1 ) );
			const none = curl( url, null );
			if ( 401 !== wrong.status || 401 !== none.status || JSON.stringify( wrong.body ) !== JSON.stringify( none.body ) ) {
				throw new Error( `a wrong or missing token answered ${ wrong.status } / ${ none.status }` );
			}
			const accepted = curl( url, token, JSON.stringify( { event: 'entry.publish', id: 'other' } ) );
			const acceptedAt = Date.now();
			if ( 202 !== accepted.status || ! accepted.body?.due ) {
				throw new Error( `the trigger answered ${ accepted.status }: ${ JSON.stringify( accepted.body ) }` );
			}
			const again = curl( url, token );
			if ( 429 !== again.status || 'too_many_triggers' !== again.body?.code || ! /^(59|60)$/.test( again.retry ?? '' ) ) {
				throw new Error( `a second trigger answered ${ again.status } ${ again.body?.code }, Retry-After ${ again.retry }` );
			}

			// The tick starts one job, which imports the feed.
			let s = null;
			for ( let i = 0; i < 40; i++ ) {
				const ticked = await page.request.get( `${ BASE }/?flux_e2e_tick=1` );
				if ( 'ticked' !== ( await ticked.text() ) ) {
					throw new Error( 'the tick did not run: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
				}
				s = await schedule();
				if ( s.lastLaunch?.jobId && null === s.current && ! s.due ) {
					break;
				}
				await page.waitForTimeout( 500 );
			}
			const job = ( await rest( 'GET', `jobs/${ s.lastLaunch?.jobId }` ) ).body;
			const records = await rest( 'GET', `jobs/${ job.id }/records?limit=50` );
			( records.body.items ?? [] ).forEach( ( r ) => r.entityId && made.add( r.entityId ) );
			const jobs = ( await rest( 'GET', 'jobs?limit=100' ) ).body.items.filter(
				( j ) => j.templateId === t.body.template.id && ! j.dryRun
			);
			if ( 'completed' !== job.status || 2 !== job.counters?.created || 1 !== jobs.length ) {
				throw new Error( `the trigger's run: ${ job.status }, ${ JSON.stringify( job.counters ) }, ${ jobs.length } job(s)` );
			}

			// Paused: 429 until the minute is over (the interval comes first), then 409. The server's
			// clock decides, so the walk asks again rather than counting the seconds itself.
			let row = await schedule();
			await rest( 'PATCH', `schedules/${ id }`, { revision: row.revision, enabled: false } );
			let paused = curl( url, token );
			while ( 429 === paused.status && Date.now() - acceptedAt < 120000 ) {
				await page.waitForTimeout( 1000 * Math.max( 1, Number( paused.retry ) ) );
				paused = curl( url, token );
			}
			if ( 409 !== paused.status || 'schedule_paused' !== paused.body?.code ) {
				throw new Error( `a paused schedule answered ${ paused.status } ${ paused.body?.code }` );
			}
			row = await schedule();
			const resumed = await rest( 'PATCH', `schedules/${ id }`, { revision: row.revision, enabled: true } );
			if ( 200 !== resumed.status ) {
				throw new Error( `resuming answered ${ resumed.status }: ${ JSON.stringify( resumed.body ).slice( 0, 200 ) }` );
			}
			const file = await page.evaluate( async ( body ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const form = new FormData();
				form.append( 'file', new File( [ body ], 'busy.csv', { type: 'text/csv' } ) );
				const res = await fetch( restUrl + 'files', { method: 'POST', headers: { 'X-WP-Nonce': restNonce }, body: form } );
				return ( await res.json() ).data.id;
			}, `sku,name\n${ prefix }-1,Feed walk 1\n` );
			const dry = await rest( 'POST', 'jobs', { templateId: t.body.template.id, fileId: file, dryRun: true } );
			for ( let i = 0; i < 20 && ( await rest( 'POST', `jobs/${ dry.body.id }/run` ) ).body.more; i++ ) {
				// The dry run steps to its end.
			}
			const real = await rest( 'POST', `jobs/${ dry.body.id }/start` );
			busyJob = real.body.id;
			const busy = curl( url, token );
			const after = await schedule();
			if ( 409 !== busy.status || 'schedule_busy' !== busy.body?.code || after.due || JSON.stringify( busy.body ).includes( String( busyJob ) ) ) {
				throw new Error( `with an import of its template unfinished it answered ${ busy.status } ${ JSON.stringify( busy.body ) }` );
			}
			return `token made, rotated, revoked (after a confirmation) at 1280 and 390 px, focus on the new token and on Create; `
				+ `curl: 401 alike for a wrong and no token, 202 with a JSON body (due ${ accepted.body.due }), 429 Retry-After `
				+ `${ again.retry }; the tick ran job ${ job.id } (2 created, the only job); after the minute 409 schedule_paused, `
				+ `then 409 schedule_busy while job ${ busyJob } was unfinished, nothing queued`;
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			if ( null !== busyJob ) {
				await rest( 'POST', `jobs/${ busyJob }/cancel` );
			}
			await setFeed( 'keys=&delete=1' );
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === name ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const postId of ids ) {
					await fetch( `${ core }posts/${ postId }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, [ ...made ] );
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( i ) => i.name === ruled ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ------------------------------------------- run again on the same file, one record (Task 30)
	// An import of a saved source's fetch offers "Dry run the whole file again" on the Jobs tab (at 1280
	// and 390 px) while that fetch is the source's latest: the dry run reads the staged file, not the
	// feed (which has a fourth record meanwhile), opens in its plan, and Run import imports it. Once the
	// source is fetched again the button goes. Over REST, onlyKey re-imports one record of the new
	// fetch (1 created, nothing else written) and a key no record has fails KEY_NOT_FOUND, which the
	// plan says in words with Run import held.
	await step( page, 'jobs-rerun-and-one-record', async () => {
		const stamp = Date.now();
		const prefix = `walk-rerun-${ stamp }`;
		const tpl = `${ NAME } rerun`;
		const feed = `E2E Rerun Feed ${ stamp }`;
		const button = `Dry run the whole file of ${ tpl } again`;
		const made = new Set();
		const drive = async ( id ) => {
			for ( let i = 0; i < 50; i++ ) {
				const ran = await rest( 'POST', `jobs/${ id }/run` );
				if ( ! ran.body.more ) {
					return ran.body;
				}
			}
			throw new Error( `job ${ id } never ended` );
		};
		const fetchSource = async ( id ) => {
			for ( let i = 0; i < 20; i++ ) {
				const f = await rest( 'POST', `sources/${ id }/fetch` );
				if ( 200 !== f.status ) {
					throw new Error( `the fetch answered ${ f.status } ${ JSON.stringify( f.body ).slice( 0, 200 ) }` );
				}
				if ( f.body.done ) {
					return f.body;
				}
			}
			throw new Error( 'the fetch never ended' );
		};
		const setFeed = async ( keys ) => {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=${ keys }` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
		};
		const keep = async ( id ) => {
			const rows = await rest( 'GET', `jobs/${ id }/records?limit=200` );
			for ( const r of rows.body.items ?? [] ) {
				if ( 'created' === r.status && r.entityId ) {
					made.add( r.entityId );
				}
			}
		};
		const noSideways = async ( where ) => {
			const over = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( over > 0 ) {
				throw new Error( `${ where } scrolls sideways by ${ over }px` );
			}
		};
		const openJobs = async ( width ) => {
			await page.setViewportSize( { width, height: 900 } );
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
		};
		try {
			await setFeed( '1,2,3' );
			const saved = await rest( 'POST', 'templates', {
				name: tpl,
				template: {
					version: 1,
					source: { format: 'csv' },
					target: { entity: 'post', postType: 'post' },
					key: { from: 'sku' },
					fields: { post_title: { type: 'text', from: 'name' } },
				},
			} );
			const source = await rest( 'POST', 'sources', { name: feed, url: `${ FEED_BASE }/?flux_e2e_feed=${ prefix }` } );
			if ( 201 !== saved.status || 201 !== source.status ) {
				throw new Error( `the template answered ${ saved.status }, the source ${ source.status }` );
			}
			const sourceId = source.body.source?.id ?? source.body.id;
			const templateId = saved.body.template?.id ?? saved.body.id;
			await fetchSource( sourceId );
			const first = await rest( 'POST', 'jobs', { templateId, sourceId, dryRun: true, origin: 'wizard' } );
			if ( 201 !== first.status ) {
				throw new Error( `the first dry run answered ${ first.status } ${ JSON.stringify( first.body ).slice( 0, 200 ) }` );
			}
			const firstDry = await drive( first.body.id );
			const firstStart = await rest( 'POST', `jobs/${ firstDry.id }/start` );
			const firstReal = await drive( firstStart.body.id );
			await keep( firstReal.id );
			if ( 'completed' !== firstReal.status || 3 !== firstReal.counters.created ) {
				throw new Error( `the first import ended as ${ JSON.stringify( firstReal ).slice( 0, 300 ) }` );
			}
			// The feed has a fourth record now; the staged file still has three.
			await setFeed( '1,2,3,4' );

			await openJobs( 1280 );
			const row = importsApp().locator( 'tbody tr' ).filter( { has: page.locator( `[data-job="${ firstReal.id }"]` ) } );
			const rerun = row.getByRole( 'button', { name: button } );
			await rerun.waitFor( { timeout: 10000 } );
			await noSideways( 'the Jobs tab at 1280px' );
			await shot( page, `jobs-rerun-${ SCHEME }-1280` );
			await rerun.click();
			const plan = page.getByRole( 'dialog', { name: `Dry run of ${ tpl }` } );
			await plan.waitFor( { timeout: 10000 } );
			await plan.getByText( 'No changes' ).first().waitFor( { timeout: 30000 } );
			const run = plan.getByRole( 'button', { name: 'Run import' } );
			await run.waitFor( { timeout: 10000 } );
			if ( ! ( await run.isEnabled() ) ) {
				throw new Error( 'Run import is held after the re-run' );
			}
			await shot( page, `jobs-rerun-plan-${ SCHEME }-1280` );
			const dryRuns = await rest( 'GET', 'jobs?dryRun=1' );
			const rerunDry = ( dryRuns.body.items ?? [] ).find( ( j ) => j.templateId === templateId && j.id > firstDry.id );
			if ( ! rerunDry || 3 !== rerunDry.read || 3 !== rerunDry.counters.unchanged ) {
				throw new Error( `the re-run dry run is ${ JSON.stringify( rerunDry ).slice( 0, 300 ) }` );
			}
			await run.click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `${ tpl }: Completed.` } ).waitFor( { timeout: 30000 } );
			const rerunReal = ( await rest( 'GET', `jobs/${ rerunDry.id }` ) ).body.startedAs;
			const realJob = ( await rest( 'GET', `jobs/${ rerunReal }` ) ).body;
			if ( rerunDry.id !== realJob.dryRunOf || 'completed' !== realJob.status || 3 !== realJob.counters.unchanged || 0 !== realJob.counters.created ) {
				throw new Error( `the re-run's import is ${ JSON.stringify( realJob ).slice( 0, 300 ) }` );
			}
			await keep( realJob.id );

			// At a phone's width the button shows on the new import's row, with no sideways scroll.
			await openJobs( 390 );
			const phoneRow = importsApp().locator( 'tbody tr' ).filter( { has: page.locator( `[data-job="${ realJob.id }"]` ) } );
			const phoneButton = phoneRow.getByRole( 'button', { name: button } );
			await phoneButton.scrollIntoViewIfNeeded();
			if ( ! ( await phoneButton.isVisible() ) ) {
				throw new Error( 'the button is hidden at 390 px' );
			}
			await noSideways( 'the Jobs tab at 390px' );
			await page.waitForTimeout( 300 );
			await shot( page, `jobs-rerun-${ SCHEME }-390` );

			// A new fetch stages the four records: no import read that file, so none offers the re-run.
			await fetchSource( sourceId );
			await openJobs( 1280 );
			await importsApp().locator( `[data-job="${ realJob.id }"]` ).waitFor( { timeout: 10000 } );
			if ( ( await importsApp().getByRole( 'button', { name: button } ).count() ) > 0 ) {
				throw new Error( 'the re-run is offered after a newer fetch' );
			}

			// One record of the new fetch: only its key is planned and imported.
			const one = await rest( 'POST', 'jobs', { templateId, sourceId, dryRun: true, reuseStaged: true, onlyKey: `${ prefix }-4` } );
			const oneDry = await drive( one.body.id );
			if ( 'completed' !== oneDry.status || 1 !== oneDry.counters.created || 4 !== oneDry.read ) {
				throw new Error( `the one-record dry run is ${ JSON.stringify( oneDry ).slice( 0, 300 ) }` );
			}
			const oneStart = await rest( 'POST', `jobs/${ oneDry.id }/start` );
			const oneReal = await drive( oneStart.body.id );
			await keep( oneReal.id );
			const oneRows = await rest( 'GET', `jobs/${ oneReal.id }/records?limit=50` );
			const keys = ( oneRows.body.items ?? [] ).map( ( r ) => r.sourceKey );
			if ( 'completed' !== oneReal.status || 1 !== oneReal.counters.created || 0 !== oneReal.counters.unchanged || `${ prefix }-4` !== keys.join() ) {
				throw new Error( `the one-record import is ${ JSON.stringify( oneReal ).slice( 0, 300 ) } with rows ${ keys.join() }` );
			}

			// A key no record has: KEY_NOT_FOUND, in words in the plan, with Run import held.
			const none = await rest( 'POST', 'jobs', { templateId, sourceId, dryRun: true, onlyKey: `${ prefix }-99` } );
			const noneDry = await drive( none.body.id );
			if ( 'failed' !== noneDry.status || 'KEY_NOT_FOUND' !== noneDry.error?.code ) {
				throw new Error( `the missing key's dry run is ${ JSON.stringify( noneDry ).slice( 0, 300 ) }` );
			}
			const refused = await rest( 'POST', `jobs/${ noneDry.id }/start` );
			if ( 409 !== refused.status ) {
				throw new Error( `its real run answered ${ refused.status }` );
			}
			const realRun = await rest( 'POST', 'jobs', { templateId, sourceId, dryRun: false, reuseStaged: true } );
			if ( 400 !== realRun.status || 'invalid_options' !== realRun.body.code ) {
				throw new Error( `a real run with reuseStaged answered ${ realRun.status } ${ realRun.body.code }` );
			}
			await openJobs( 1280 );
			await importsApp().getByText( /^Dry runs: / ).click();
			const item = importsApp().locator( '.flux-imports-dry-runs li' ).filter( { has: page.locator( `[data-dry-run="${ noneDry.id }"]` ) } );
			await item.getByRole( 'button', { name: `View plan of ${ tpl }` } ).click();
			const failedPlan = page.getByRole( 'dialog', { name: `Dry run of ${ tpl }` } );
			await failedPlan
				.getByText( 'No record in the file has this key, so nothing was imported. A file from a paged feed may hold only some of its pages.' )
				.waitFor( { timeout: 10000 } );
			if ( await failedPlan.getByRole( 'button', { name: 'Run import' } ).isEnabled() ) {
				throw new Error( 'Run import is offered for KEY_NOT_FOUND' );
			}
			await shot( page, `jobs-key-not-found-${ SCHEME }-1280` );
			await failedPlan.locator( '.flux-imports-dialog__actions' ).getByRole( 'button', { name: 'Close' } ).click();
			return `the re-run read the staged 3 records (feed had 4), Run import imported them (3 unchanged, dryRunOf ${ rerunDry.id }); `
				+ 'the button shows at 1280 and 390 px and goes after a newer fetch; onlyKey imported 1 record (1 created); '
				+ 'KEY_NOT_FOUND shown in the plan with Run import held; reuseStaged on a real run 400';
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=&delete=1` );
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const postId of ids ) {
					await fetch( `${ core }posts/${ postId }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, [ ...made ] );
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( i ) => i.name === tpl ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// WordPress Task 31: a post a template owns shows its import in a meta box, in the block editor
	// and the classic one, and in the Last import column once Settings turns it on for posts. "Re-import
	// this post" dry runs its record alone from the source's last fetch and opens the plan.
	await step( page, 'post-import-info', async () => {
		const stamp = Date.now();
		const prefix = `walk-info-${ stamp }`;
		const tpl = `${ NAME } info <b>`;
		const feed = `E2E Info Feed ${ stamp }`;
		const made = new Set();
		const drive = async ( id ) => {
			for ( let i = 0; i < 50; i++ ) {
				const ran = await rest( 'POST', `jobs/${ id }/run` );
				if ( ! ran.body.more ) {
					return ran.body;
				}
			}
			throw new Error( `job ${ id } never ended` );
		};
		const noSideways = async ( where ) => {
			const over = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( over > 0 ) {
				throw new Error( `${ where } scrolls sideways by ${ over }px` );
			}
		};
		const setColumns = async ( types ) => {
			const saved = await rest( 'PATCH', 'settings', { general: { last_import_columns: types } } );
			if ( 200 !== saved.status ) {
				throw new Error( `the settings answered ${ saved.status }` );
			}
		};
		// The block editor's first-visit guide would cover the screen.
		const quietEditor = async () => {
			await page.locator( '.editor-header, .edit-post-header' ).first().waitFor( { timeout: 30000 } );
			await page.evaluate( () => {
				window.wp?.data?.dispatch( 'core/preferences' )?.set( 'core/edit-post', 'welcomeGuide', false );
			} );
			const guide = page.getByRole( 'dialog', { name: /Welcome to the (block )?editor/i } );
			if ( await guide.isVisible().catch( () => false ) ) {
				await page.keyboard.press( 'Escape' );
			}
		};
		const box = () => page.locator( `#${ 'flux-importer-import' }` );
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer`, { waitUntil: 'networkidle' } );
		try {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=1,2` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-*.php to wp-content/mu-plugins/' );
			}
			const saved = await rest( 'POST', 'templates', {
				name: tpl,
				template: {
					version: 1,
					source: { format: 'csv' },
					target: { entity: 'post', postType: 'post' },
					key: { from: 'sku' },
					rules: { owner: `walk-info-${ stamp }` },
					fields: { post_title: { type: 'text', from: 'name' } },
				},
			} );
			const source = await rest( 'POST', 'sources', { name: feed, url: `${ FEED_BASE }/?flux_e2e_feed=${ prefix }` } );
			if ( 201 !== saved.status || 201 !== source.status ) {
				throw new Error( `the template answered ${ saved.status }, the source ${ source.status }` );
			}
			const sourceId = source.body.source?.id ?? source.body.id;
			const templateId = saved.body.template?.id ?? saved.body.id;
			for ( let i = 0; i < 20; i++ ) {
				const f = await rest( 'POST', `sources/${ sourceId }/fetch` );
				if ( f.body.done ) {
					break;
				}
			}
			const dry = await drive( ( await rest( 'POST', 'jobs', { templateId, sourceId, dryRun: true, origin: 'wizard' } ) ).body.id );
			const real = await drive( ( await rest( 'POST', `jobs/${ dry.id }/start` ) ).body.id );
			const rows = ( await rest( 'GET', `jobs/${ real.id }/records?limit=50` ) ).body.items ?? [];
			for ( const r of rows ) {
				made.add( r.entityId );
			}
			const post = rows.find( ( r ) => r.sourceKey === `${ prefix }-2` )?.entityId;
			if ( 'completed' !== real.status || 2 !== real.counters.created || ! post ) {
				throw new Error( `the import ended as ${ JSON.stringify( real ).slice( 0, 300 ) }` );
			}

			// Settings: the column is off until Posts is ticked.
			await setColumns( [] );
			await page.setViewportSize( { width: 1280, height: 900 } );
			await page.goto( `${ ADMIN }/edit.php`, { waitUntil: 'networkidle' } );
			if ( ( await page.locator( 'th#flux_importer_last_import' ).count() ) > 0 ) {
				throw new Error( 'the column shows before Settings turns it on' );
			}
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, { waitUntil: 'networkidle' } );
			await settingsApp().waitFor( { timeout: 20000 } );
			const columns = settingsApp().getByRole( 'group', { name: 'Show a Last import column' } );
			await columns.getByRole( 'checkbox', { name: 'Posts' } ).check();
			await shot( page, `post-info-settings-${ SCHEME }-1280` );
			await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
			await settingsApp().getByText( 'Settings saved.' ).first().waitFor( { timeout: 10000 } );

			// The list: one cell per post, "<when> · Created", the template in the tooltip.
			const when = /^(Today|Yesterday) \d\d:\d\d UTC · Created$/;
			for ( const width of [ 1280, 782 ] ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.goto( `${ ADMIN }/edit.php`, { waitUntil: 'networkidle' } );
				const cell = page.locator( `#post-${ post } td.column-flux_importer_last_import` );
				if ( width < 783 ) {
					// Narrow lists fold every column but the title under the row's toggle.
					await page.locator( `#post-${ post } button.toggle-row` ).click();
				}
				await cell.waitFor( { timeout: 10000 } );
				const text = ( await cell.innerText() ).replace( /^Last import\s*/, '' ).trim();
				if ( ! when.test( text ) ) {
					throw new Error( `the cell at ${ width } px reads "${ text }"` );
				}
				const title = await cell.locator( 'span[title]' ).getAttribute( 'title' );
				if ( ! title.startsWith( `Imported by ${ tpl }, last run ` ) ) {
					throw new Error( `the tooltip reads "${ title }"` );
				}
				await noSideways( `the posts list at ${ width }px` );
				await shot( page, `post-info-list-${ SCHEME }-${ width }` );
			}

			// The block editor, then the classic one: the box says who imported the post and when.
			const expected = new RegExp( `^Imported by ${ tpl.replace( /[<>]/g, '.' ) }, last run (Today|Yesterday) \\d\\d:\\d\\d UTC · Created$` );
			for ( const [ width, classic ] of [ [ 1280, false ], [ 782, false ], [ 1280, true ] ] ) {
				await page.setViewportSize( { width, height: 1000 } );
				// The block editor keeps polling, so it never goes network-idle.
				await page.goto( `${ ADMIN }/post.php?post=${ post }&action=edit${ classic ? '&flux_e2e_classic=1' : '' }`, { waitUntil: 'load' } );
				if ( ! classic ) {
					await quietEditor();
					if ( ! ( await box().isVisible().catch( () => false ) ) ) {
						// A narrow editor starts with its settings sidebar closed.
						await page.getByRole( 'button', { name: 'Settings', exact: true } ).first().click();
					}
				}
				await box().waitFor( { timeout: 20000 } );
				await box().scrollIntoViewIfNeeded();
				const line = ( await box().locator( 'p' ).first().innerText() ).trim();
				if ( ! expected.test( line ) ) {
					throw new Error( `the box reads "${ line }"` );
				}
				await box().getByText( `${ prefix }-2`, { exact: true } ).waitFor();
				const log = await box().getByRole( 'link', { name: 'Open the run log' } ).getAttribute( 'href' );
				if ( ! log.endsWith( `admin.php?page=flux-importer&tab=jobs&job=${ real.id }` ) ) {
					throw new Error( `the run log link is ${ log }` );
				}
				await page.waitForTimeout( 300 );
				await shot( page, `post-info-${ classic ? 'classic' : 'block' }-editor-${ SCHEME }-${ width }` );
			}

			// Re-import from the block editor: a dry run of this record alone opens in its plan.
			await page.setViewportSize( { width: 1280, height: 1000 } );
			await page.goto( `${ ADMIN }/post.php?post=${ post }&action=edit`, { waitUntil: 'load' } );
			await quietEditor();
			await box().waitFor( { timeout: 20000 } );
			await Promise.all( [
				page.waitForURL( /page=flux-importer&tab=jobs/, { timeout: 30000 } ),
				box().getByRole( 'link', { name: 'Re-import this post' } ).click(),
			] );
			const plan = page.getByRole( 'dialog', { name: `Dry run of ${ tpl }` } );
			await plan.waitFor( { timeout: 20000 } );
			await plan.getByText( 'No changes' ).first().waitFor( { timeout: 30000 } );
			const run = plan.getByRole( 'button', { name: 'Run import' } );
			await run.waitFor( { timeout: 10000 } );
			if ( ! ( await run.isEnabled() ) ) {
				throw new Error( 'Run import is held for the re-import' );
			}
			if ( page.url().includes( 'plan=' ) ) {
				throw new Error( 'the plan link stays in the address' );
			}
			await shot( page, `post-info-reimport-plan-${ SCHEME }-1280` );
			const dryRuns = ( await rest( 'GET', 'jobs?dryRun=1' ) ).body.items ?? [];
			const again = dryRuns.find( ( j ) => j.templateId === templateId && j.id > dry.id );
			if ( ! again || `${ prefix }-2` !== again.onlyKey || 1 !== again.counters.unchanged || 2 !== again.read ) {
				throw new Error( `the re-import dry run is ${ JSON.stringify( again ).slice( 0, 300 ) }` );
			}
			await run.click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `${ tpl }: Completed.` } ).waitFor( { timeout: 30000 } );

			// The box now shows that import.
			await page.goto( `${ ADMIN }/post.php?post=${ post }&action=edit&flux_e2e_classic=1`, { waitUntil: 'load' } );
			await box().waitFor( { timeout: 20000 } );
			const after = ( await box().locator( 'p' ).first().innerText() ).trim();
			if ( ! after.endsWith( '· Unchanged' ) ) {
				throw new Error( `after the re-import the box reads "${ after }"` );
			}
			return `column off by default, on for Posts in Settings; cell "<when> · Created" at 1280 and 782 px; box in the block editor (1280, 782) and the classic editor; re-import dry run ${ again.id } (onlyKey ${ prefix }-2, read 2, 1 unchanged) opened in its plan and imported`;
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			if ( ! page.url().includes( 'page=flux-importer' ) ) {
				await page.goto( `${ ADMIN }/admin.php?page=flux-importer`, { waitUntil: 'networkidle' } );
			}
			await setColumns( [] ).catch( () => {} );
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=&delete=1` );
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const postId of ids ) {
					await fetch( `${ core }posts/${ postId }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, [ ...made ] );
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === feed ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( i ) => i.name === tpl ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// A semicolon feed fetched from a URL in the wizard: the Delimiter chosen there is kept on the
	// saved source, so a schedule of the saved template on that source reads it the same way.
	await step( page, 'wizard-url-semicolon-then-schedule', async () => {
		const stamp = Date.now();
		const prefix = `walk-semi-${ stamp }`;
		const sourceName = `E2E Semicolon Feed ${ stamp }`;
		const tplName = `E2E Semicolon URL ${ stamp }`;
		const schedName = `E2E Semicolon Nightly ${ stamp }`;
		const made = new Set();
		const keep = async ( jobIdOf ) => {
			const records = await rest( 'GET', `jobs/${ jobIdOf }/records?limit=50` );
			( records.body.items ?? [] ).forEach( ( r ) => r.entityId && made.add( r.entityId ) );
		};
		try {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=1,2` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'tab', { name: 'From a URL' } ).click();
			await importsApp().getByLabel( 'Address' ).fill( `${ FEED_BASE }/?flux_e2e_feed=${ prefix }&sep=semicolon` );
			await importsApp().getByLabel( 'Name', { exact: true } ).fill( sourceName );
			await importsApp().getByRole( 'button', { name: 'Fetch' } ).click();
			await importsApp().getByLabel( 'Delimiter' ).waitFor( { timeout: 30000 } );
			await importsApp().getByLabel( 'Delimiter' ).selectOption( ';' );
			await importsApp().getByRole( 'cell', { name: 'name', exact: true } ).waitFor( { timeout: 20000 } );
			let saved = null;
			for ( let i = 0; i < 40; i++ ) {
				saved = ( await rest( 'GET', 'sources' ) ).body.items.find( ( item ) => item.name === sourceName );
				if ( ';' === saved?.delimiter ) {
					break;
				}
				await page.waitForTimeout( 250 );
			}
			if ( ';' !== saved?.delimiter ) {
				throw new Error( `the saved source keeps the delimiter ${ JSON.stringify( saved?.delimiter ) }` );
			}

			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
			await importsApp().getByLabel( 'Save as template' ).check();
			await importsApp().getByLabel( 'Template name' ).fill( tplName );
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText( 'Dry run of 2 records. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
			await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
			await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 60000 } );
			const tpl = ( await rest( 'GET', 'templates' ) ).body.items.find( ( t ) => t.name === tplName );
			const dry = ( await rest( 'GET', 'jobs?dryRun=1' ) ).body.items.find( ( j ) => j.templateId === tpl?.id && j.startedAs );
			if ( ! dry ) {
				throw new Error( 'the wizard\'s import of the saved template is not listed' );
			}
			await keep( dry.startedAs );

			const created = await rest( 'POST', 'schedules', {
				name: schedName,
				templateId: tpl.id,
				templateRevision: tpl.revision,
				sourceId: saved.id,
				cron: '0 6 * * *',
			} );
			if ( 201 !== created.status ) {
				throw new Error( `the schedule answered ${ created.status }: ${ JSON.stringify( created.body ).slice( 0, 200 ) }` );
			}
			const scheduleId = created.body.schedule.id;
			const queued = await rest( 'POST', `schedules/${ scheduleId }/run` );
			if ( queued.status >= 300 ) {
				throw new Error( `Run now answered ${ queued.status }` );
			}
			let job = null;
			for ( let i = 0; i < 40 && ! job; i++ ) {
				await page.request.get( `${ BASE }/?flux_e2e_tick=1` );
				const s = ( await rest( 'GET', `schedules/${ scheduleId }` ) ).body.schedule;
				if ( s.lastLaunch?.jobId && null === s.current ) {
					const j = ( await rest( 'GET', `jobs/${ s.lastLaunch.jobId }` ) ).body;
					if ( ! [ 'created', 'running' ].includes( j.status ) ) {
						job = j;
					}
				}
				if ( ! job ) {
					await page.waitForTimeout( 500 );
				}
			}
			if ( ! job ) {
				throw new Error( 'the scheduled run never ended' );
			}
			await keep( job.id );
			if ( 'completed' !== job.status || 2 !== job.counters?.unchanged || job.counters?.failed ) {
				throw new Error( `the scheduled run ended as ${ JSON.stringify( { status: job.status, counters: job.counters } ) }` );
			}
			return `"${ sourceName }" keeps ";" from the wizard; the wizard created 2; the schedule's run read the same 2 (2 unchanged, none failed)`;
		} finally {
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=&delete=1` );
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === schedName ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const id of ids ) {
					await fetch( `${ core }posts/${ id }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, [ ...made ] );
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === sourceName ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( t ) => t.name === tplName ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ------------------------------------------------------------ paging (Task 28)
	// A JSON API that returns two records a page (`/flux-e2e-pages/<prefix>.json?page=N`): the
	// wizard's Source step offers Pages for the saved source (at 1280 and 390 px), the sample stays
	// page 1, and the dry run and the import read every page. A schedule of the saved template on
	// the source then fetches every page again, the new record included.
	await step( page, 'paging', async () => {
		const stamp = Date.now();
		const prefix = `walk-pages-${ stamp }`;
		const sourceName = `E2E Paged Feed ${ stamp }`;
		const tplName = `E2E Paged ${ stamp }`;
		const schedName = `E2E Paged Nightly ${ stamp }`;
		const made = new Set();
		const keep = async ( jobIdOf ) => {
			const records = await rest( 'GET', `jobs/${ jobIdOf }/records?limit=50` );
			( records.body.items ?? [] ).forEach( ( r ) => r.entityId && made.add( r.entityId ) );
		};
		try {
			const set = await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=1,2,3,4,5` );
			if ( 'set' !== ( await set.text() ) ) {
				throw new Error( 'the feed was not set: copy tests/e2e/mu-plugins/flux-e2e-feed.php to wp-content/mu-plugins/' );
			}
			await page.setViewportSize( { width: 1280, height: 900 } );
			await wizard();
			const source = await rest( 'POST', 'sources', {
				name: sourceName,
				url: `${ FEED_BASE }/flux-e2e-pages/${ prefix }.json`,
			} );
			if ( 201 !== source.status ) {
				throw new Error( `the source answered ${ source.status }` );
			}
			// Again, so the Saved source tab lists it.
			await wizard();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'tab', { name: 'Saved source' } ).click();
			await importsApp().getByRole( 'button', { name: `Use ${ sourceName }` } ).click();
			const records = importsApp().getByLabel( 'Records path' );
			await records.waitFor( { timeout: 30000 } );
			await records.fill( 'items' );
			await records.press( 'Enter' );
			await importsApp().getByRole( 'cell', { name: 'sku', exact: true } ).waitFor( { timeout: 20000 } );
			await importsApp().getByText( '2 records · 2 keys' ).waitFor( { timeout: 10000 } );

			const pages = importsApp().getByRole( 'group', { name: 'Pages' } );
			await pages.getByLabel( 'Next page' ).selectOption( 'page' );
			if ( 'page' !== ( await pages.getByLabel( 'Page parameter' ).inputValue() ) ) {
				throw new Error( 'A page number does not start with the parameter "page"' );
			}
			await pages.getByLabel( 'Most pages' ).fill( '0' );
			await pages.getByLabel( 'Most pages' ).press( 'Enter' );
			await pages.getByText( 'Enter a whole number from 1 to 1,000.' ).waitFor( { timeout: 5000 } );
			await pages.getByLabel( 'Most pages' ).fill( '' );
			await pages.getByLabel( 'Most pages' ).press( 'Enter' );
			await pages.getByText( 'Enter a whole number from 1 to 1,000.' ).waitFor( { state: 'detached', timeout: 5000 } );
			await pages.scrollIntoViewIfNeeded();
			await bothWidths( 'wizard-pages' );
			await page.setViewportSize( { width: 1280, height: 900 } );
			// The sample is page 1 whatever the paging.
			await importsApp().getByText( '2 records · 2 keys' ).waitFor( { timeout: 10000 } );

			// One page at most for a feed of three: the fetch before the dry run says so, named as the
			// fetch (review M4); back on Source, an empty Most pages reads them all.
			await pages.getByLabel( 'Most pages' ).fill( '1' );
			await pages.getByLabel( 'Most pages' ).press( 'Enter' );
			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText(
				'Fetching the pages: The feed has more pages than the template allows. Raise Most pages, or narrow the feed.'
			).waitFor( { timeout: 60000 } );
			await shot( page, `wizard-pages-too-many-${ SCHEME }-1280` );
			await importsApp().getByRole( 'button', { name: 'Back to Map' } ).click();
			await importsApp().getByRole( 'button', { name: 'Back', exact: true } ).click();
			await pages.getByLabel( 'Most pages' ).fill( '' );
			await pages.getByLabel( 'Most pages' ).press( 'Enter' );

			await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
			await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
			await importsApp().getByLabel( 'Save as template' ).check();
			await importsApp().getByLabel( 'Template name' ).fill( tplName );
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText( 'Dry run of 5 records. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
			await bothWidths( 'wizard-pages-preview' );
			await page.setViewportSize( { width: 1280, height: 900 } );
			await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
			await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 60000 } );
			await shot( page, `wizard-pages-run-${ SCHEME }-1280` );
			const tpl = ( await rest( 'GET', 'templates' ) ).body.items.find( ( t ) => t.name === tplName );
			const dry = ( await rest( 'GET', 'jobs?dryRun=1' ) ).body.items.find( ( j ) => j.templateId === tpl?.id && j.startedAs );
			if ( ! dry ) {
				throw new Error( 'the wizard\'s import of the paged template is not listed' );
			}
			await keep( dry.startedAs );
			const real = ( await rest( 'GET', `jobs/${ dry.startedAs }` ) ).body;
			if ( 'completed' !== real.status || 5 !== real.counters?.created ) {
				throw new Error( `the import ended as ${ JSON.stringify( { status: real.status, counters: real.counters } ) }` );
			}
			const fetched = ( await rest( 'GET', `sources/${ source.body.id }` ) ).body.lastFetch;
			if ( 4 !== fetched?.pages || ! fetched?.paged ) {
				throw new Error( `the source's last fetch read ${ fetched?.pages } pages (paged ${ fetched?.paged })` );
			}

			// A schedule on the paged source: a sixth record arrives on page 3.
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=1,2,3,4,5,6` );
			const created = await rest( 'POST', 'schedules', {
				name: schedName,
				templateId: tpl.id,
				templateRevision: tpl.revision,
				sourceId: source.body.id,
				cron: '0 6 * * *',
			} );
			if ( 201 !== created.status ) {
				throw new Error( `the schedule answered ${ created.status }: ${ JSON.stringify( created.body ).slice( 0, 200 ) }` );
			}
			const scheduleId = created.body.schedule.id;
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=schedules`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			const row = importsApp().locator( 'tbody tr' ).filter( { hasText: schedName } );
			await row.getByRole( 'button', { name: `Run now ${ schedName }` } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Queued a run of ${ schedName }.` } ).waitFor( { timeout: 10000 } );
			let job = null;
			for ( let i = 0; i < 40 && ! job; i++ ) {
				await page.request.get( `${ BASE }/?flux_e2e_tick=1` );
				const s = ( await rest( 'GET', `schedules/${ scheduleId }` ) ).body.schedule;
				if ( s.lastLaunch?.jobId && null === s.current ) {
					const j = ( await rest( 'GET', `jobs/${ s.lastLaunch.jobId }` ) ).body;
					if ( ! [ 'created', 'running' ].includes( j.status ) ) {
						job = j;
					}
				}
				if ( ! job ) {
					await page.waitForTimeout( 500 );
				}
			}
			if ( ! job ) {
				throw new Error( 'the scheduled run never ended' );
			}
			await keep( job.id );
			if ( 'completed' !== job.status || 1 !== job.counters?.created || 5 !== job.counters?.unchanged ) {
				throw new Error( `the scheduled run ended as ${ JSON.stringify( { status: job.status, counters: job.counters } ) }` );
			}
			await page.reload( { waitUntil: 'networkidle' } );
			await importsApp().locator( 'tbody tr' ).filter( { hasText: schedName } ).waitFor( { timeout: 20000 } );
			await bothWidths( 'schedules-paged' );
			await page.setViewportSize( { width: 1280, height: 900 } );
			const after = ( await rest( 'GET', `sources/${ source.body.id }` ) ).body.lastFetch;
			return `Pages offered for the saved JSON source (0 Most pages refused; 1 refused by the fetch, named as the fetch), the sample stayed page 1 (2 records); `
				+ `the dry run and import read all 5 over ${ fetched.pages } requests; the schedule's run fetched `
				+ `${ after?.pages } pages and created the new record (1 created, 5 unchanged)`;
		} finally {
			await page.setViewportSize( { width: 1280, height: 900 } );
			await page.request.get( `${ BASE }/?flux_e2e_feed_set=${ prefix }&keys=&delete=1` );
			const left = await rest( 'GET', 'schedules' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === schedName ) ) {
				await rest( 'DELETE', `schedules/${ item.id }?revision=${ item.revision }` );
			}
			await page.evaluate( async ( ids ) => {
				const { restUrl, restNonce } = window.__fluxRest();
				const core = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
				for ( const id of ids ) {
					await fetch( `${ core }posts/${ id }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
				}
			}, [ ...made ] );
			const sources = await rest( 'GET', 'sources' );
			for ( const item of ( sources.body?.items ?? [] ).filter( ( i ) => i.name === sourceName ) ) {
				await rest( 'DELETE', `sources/${ item.id }` );
			}
			const templates = await rest( 'GET', 'templates' );
			for ( const item of ( templates.body?.items ?? [] ).filter( ( t ) => t.name === tplName ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ------------------------------------------------------------ templates as files
	// The walk's template is exported through its menu (the download is read back), then the
	// shared EmDash file is imported through the dialog: it waits to be re-mapped (parity slice 5,
	// T5) and is deleted through its menu; anything left goes in `finally`.
	await step( page, 'templates-export-import-delete', async () => {
		const imported = `E2E From EmDash ${ Date.now() }`;
		const emdash = readFileSync( `${ HERE }/../Fixtures/shared/templates/emdash-posts-csv.json` );
		try {
			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=templates`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: `Actions for ${ NAME }` } ).click();
			const [ download ] = await Promise.all( [
				page.waitForEvent( 'download' ),
				page.getByRole( 'menuitem', { name: 'Export' } ).click(),
			] );
			const file = JSON.parse( readFileSync( await download.path(), 'utf8' ) );
			if ( 'flux-importer' !== file.generator?.plugin || NAME !== file.name || ! file.template?.target ) {
				throw new Error( `the export is not this template's file: ${ JSON.stringify( file ).slice( 0, 200 ) }` );
			}
			await importsApp().getByRole( 'status' ).filter( { hasText: `Exported ${ NAME }.` } ).waitFor( { timeout: 10000 } );

			await importsApp().getByRole( 'button', { name: 'Import a template' } ).click();
			const dialog = page.getByRole( 'dialog', { name: 'Import a template' } );
			await dialog.waitFor( { timeout: 5000 } );
			await dialog.locator( 'input[type="file"]' ).setInputFiles( {
				name: 'emdash-posts-csv.json',
				mimeType: 'application/json',
				buffer: emdash,
			} );
			await dialog.getByText( 'Chosen file: emdash-posts-csv.json' ).waitFor( { timeout: 5000 } );
			await dialog.getByLabel( 'New name (optional)' ).fill( imported );
			await page.waitForTimeout( 500 );
			await shot( page, 'templates-import-dialog' );
			await dialog.getByRole( 'button', { name: 'Import', exact: true } ).click();
			await importsApp()
				.getByRole( 'status' )
				.filter( { hasText: `Imported ${ imported }. It needs re-mapping before it runs.` } )
				.waitFor( { timeout: 10000 } );
			const tableRow = importsApp().locator( 'tbody tr' ).filter( { hasText: imported } );
			await tableRow.waitFor( { timeout: 10000 } );
			const text = await tableRow.innerText();
			for ( const part of [ 'Needs re-mapping', 'No target yet', 'Posts with categories, tags and publish times.' ] ) {
				if ( ! text.includes( part ) ) {
					throw new Error( `the row does not show "${ part }": ${ text.replace( /\s+/g, ' ' ) }` );
				}
			}
			const overflow = await page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth
			);
			if ( overflow > 0 ) {
				throw new Error( `the Templates tab scrolls sideways by ${ overflow }px` );
			}
			await shot( page, 'templates-imported' );

			// Ruling 23: the badge's link opens the wizard on the template; Map asks for each field's
			// WordPress target, and Next saves the answers, which clears needs_remap, then makes the dry run.
			const importedId = ( await rest( 'GET', 'templates' ) ).body.items.find( ( t ) => t.name === imported ).id;
			await tableRow.getByRole( 'link', { name: 'Re-map it in the wizard' } ).click();
			await page.waitForURL( /view=new/, { timeout: 20000 } );
			await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
			const remapCsv =
				'id,title,summary,minutes,featured,body,categories,tags,published\n' +
				`remap-${ Date.now() },Remap walk post,A short summary,5,yes,Some **bold** text,Walk,walk,2026-01-02 10:00\n`;
			await importsApp().locator( 'input[type="file"]' ).setInputFiles( {
				name: 'remap-walk.csv',
				mimeType: 'text/csv',
				buffer: Buffer.from( remapCsv ),
			} );
			await importsApp().getByRole( 'cell', { name: 'published', exact: true } ).waitFor( { timeout: 20000 } );
			const picked = await importsApp().getByLabel( 'Saved template' ).inputValue();
			if ( importedId !== picked ) {
				throw new Error( `the badge's link did not preselect the template: ${ picked }` );
			}
			await importsApp().getByRole( 'button', { name: 'Load template' } ).click();
			await importsApp().getByRole( 'heading', { level: 2, name: 'Map' } ).waitFor( { timeout: 20000 } );
			const remapGroup = importsApp().getByRole( 'group', { name: 'Fields to re-map' } );
			const blocked = importsApp().locator( '.flux-wizard-header__blocked' );
			// EmDash's template names no WordPress target: Import as is asked first, with nothing chosen.
			if ( ! /Choose what each record becomes/.test( await blocked.innerText() ) ) {
				throw new Error( `Next is held by "${ await blocked.innerText() }"` );
			}
			const importAs = remapGroup.getByLabel( 'Import as' );
			if ( '' !== ( await importAs.inputValue() ) || 1 !== ( await importsApp().getByLabel( 'Import as' ).count() ) ) {
				throw new Error( 'Import as is not asked, unanswered, in Fields to re-map' );
			}
			await bothWidths( 'wizard-remap-target' );
			await importAs.selectOption( 'post:post' );
			if ( ! /Choose a WordPress field for title/.test( await blocked.innerText() ) ) {
				throw new Error( `after Import as, Next is held by "${ await blocked.innerText() }"` );
			}
			for ( const [ label, target ] of [
				[ 'title (text)', 'post_title' ],
				[ 'excerpt (text)', 'post_excerpt' ],
				[ 'reading_minutes (number)', 'meta:reading_minutes' ],
				[ 'featured (boolean)', 'meta:featured' ],
				[ 'content (portableText)', 'post_content' ],
			] ) {
				await remapGroup.getByLabel( label ).selectOption( target );
			}
			// EmDash's "tag" is no taxonomy of this site's posts: choosing Import as left it out.
			if ( await importsApp().getByLabel( 'Value for tag', { exact: true } ).count() ) {
				throw new Error( 'the "tag" taxonomy row is still mapped after Import as' );
			}
			await bothWidths( 'wizard-remap-map' );
			await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
			await importsApp().getByText( 'Dry run of 1 record. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
			await bothWidths( 'wizard-remap-preview' );
			const remapped = await rest( 'GET', `templates/${ importedId }` );
			const keys = Object.keys( remapped.body.template.fields ).sort().join( ',' );
			if (
				remapped.body.needsRemap ||
				'meta:featured,meta:reading_minutes,post_content,post_excerpt,post_title' !== keys ||
				'post' !== remapped.body.template.target?.entity
			) {
				throw new Error( `after the re-map: ${ JSON.stringify( remapped.body ).slice( 0, 300 ) }` );
			}

			await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=templates`, { waitUntil: 'networkidle' } );
			await importsApp().waitFor( { timeout: 20000 } );
			await importsApp().getByRole( 'button', { name: `Actions for ${ imported }` } ).click();
			await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
			const confirm = page.getByRole( 'dialog', { name: `Delete ${ imported }`, exact: true } );
			await confirm.getByRole( 'button', { name: 'Delete template' } ).click();
			await importsApp().getByRole( 'status' ).filter( { hasText: `Deleted ${ imported }.` } ).waitFor( { timeout: 10000 } );
			const after = await rest( 'GET', 'templates' );
			if ( after.body.items.some( ( item ) => item.name === imported ) ) {
				throw new Error( 'the imported template is still listed after Delete' );
			}
			return `exported "${ NAME }" (${ download.suggestedFilename() }); imported the EmDash file as "${ imported }", `
				+ 're-mapped it in the wizard (needs_remap cleared, its dry run made); deleted it';
		} finally {
			const left = await rest( 'GET', 'templates' );
			for ( const item of ( left.body?.items ?? [] ).filter( ( i ) => i.name === imported ) ) {
				await rest( 'DELETE', `templates/${ item.id }?revision=${ item.revision }` );
			}
		}
	} );

	// ------------------------------------------------------------ published date
	// Map the Published date from a CSV date column, check it in the dry run and in the post
	// editor, then roll the import back (template-format.md §11).
	await step( page, 'published-date', async () => {
		await page.setViewportSize( { width: 1280, height: 900 } );
		const stamp = Date.now();
		const csv = `${ SHOTS }/published-date-${ stamp }.csv`;
		writeFileSync(
			csv,
			`sku;name;price;date_gmt\nwalk-dated-${ stamp };Dated walk lamp;12;2024-03-01T09:30:00\n`
		);
		await wizard();
		await importsApp().getByRole( 'heading', { level: 2, name: 'Source' } ).waitFor( { timeout: 20000 } );
		await chooseFile( csv );
		await importsApp().getByRole( 'button', { name: 'Next: Map' } ).click();
		await importsApp().getByText( /Suggestions by name matching/ ).waitFor( { timeout: 20000 } );
		const mapped = await importsApp().getByLabel( 'Value for Published date' ).inputValue();
		if ( 'date_gmt' !== mapped ) {
			throw new Error( `name matching chose "${ mapped }" for the Published date` );
		}
		if ( ( await importsApp().getByLabel( 'Value for Date', { exact: true } ).count() ) > 0 ) {
			throw new Error( 'a new template lists the Date (post_date) row' );
		}
		await importsApp().getByRole( 'button', { name: 'Published date', exact: true } ).click();
		const details = importsApp().getByRole( 'region', { name: 'Details: Published date' } );
		const hint = 'These dates have no timezone; they are read as UTC. Choose the source’s timezone.';
		await details.getByText( hint ).waitFor( { timeout: 5000 } );
		await bothWidths( 'published-date-map' );
		await details.getByLabel( 'Timezone' ).selectOption( 'UTC' );
		if ( ( await details.getByText( hint ).count() ) > 0 ) {
			throw new Error( 'the timezone hint stays once UTC is chosen' );
		}

		await importsApp().getByRole( 'button', { name: 'Next: Preview' } ).click();
		await importsApp().getByText( 'Dry run of 1 record. Nothing is written yet.' ).waitFor( { timeout: 60000 } );
		await importsApp()
			.getByText( 'Published date: — → 2024-03-01T09:30:00.000Z' )
			.waitFor( { timeout: 10000 } );
		await bothWidths( 'published-date-preview' );
		await importsApp().getByRole( 'button', { name: 'Run import' } ).click();
		await importsApp().getByText( 'Import complete.' ).waitFor( { timeout: 60000 } );

		// Jobs list newest first: the wizard's dry run, and the import it started.
		const dry = await rest( 'GET', 'jobs?dryRun=1' );
		const started = ( dry.body.items ?? [] ).find( ( j ) => j.startedAs );
		const real = started ? ( await rest( 'GET', `jobs/${ started.startedAs }` ) ).body : null;
		if ( 'wizard' !== real?.origin || 1 !== real?.counters?.created ) {
			throw new Error( `the wizard's import: ${ JSON.stringify( real ).slice( 0, 200 ) }` );
		}
		if ( ( real.warnings ?? [] ).length > 0 ) {
			throw new Error( `the import warned: ${ real.warnings.join( ' ' ) }` );
		}
		const rows = await rest( 'GET', `jobs/${ real.id }/records?limit=10` );
		const post = rows.body.items[ 0 ]?.entityId;
		const core = await page.evaluate( async ( id ) => {
			const { restUrl, restNonce } = window.__fluxRest();
			const base = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
			const res = await fetch( `${ base }posts/${ id }?context=edit`, { headers: { 'X-WP-Nonce': restNonce } } );
			return res.json();
		}, post );
		if ( '2024-03-01T09:30:00' !== core.date_gmt || 'publish' !== core.status ) {
			throw new Error( `the post is ${ core.status }, dated ${ core.date_gmt } UTC` );
		}

		// The classic editor's Publish box shows the date in the site's timezone.
		await page.goto( `${ ADMIN }/post.php?post=${ post }&action=edit&flux_e2e_classic=1`, { waitUntil: 'load' } );
		const shown = {
			year: await page.locator( '#aa' ).inputValue(),
			month: await page.locator( '#mm' ).inputValue(),
			day: await page.locator( '#jj' ).inputValue(),
			hour: await page.locator( '#hh' ).inputValue(),
			minute: await page.locator( '#mn' ).inputValue(),
		};
		const local = core.date; // `yyyy-MM-ddTHH:mm:ss` in the site's timezone.
		const expected = {
			year: local.slice( 0, 4 ),
			month: local.slice( 5, 7 ),
			day: local.slice( 8, 10 ),
			hour: local.slice( 11, 13 ),
			minute: local.slice( 14, 16 ),
		};
		if ( JSON.stringify( shown ) !== JSON.stringify( expected ) ) {
			throw new Error( `the editor shows ${ JSON.stringify( shown ) }, not ${ JSON.stringify( expected ) }` );
		}
		const published = await page.locator( '#timestamp' ).innerText();
		if ( ! /Published on/.test( published ) ) {
			throw new Error( `the Publish box says "${ published }"` );
		}
		await shot( page, 'published-date-editor' );

		await page.goto( `${ ADMIN }/admin.php?page=flux-importer&tab=jobs`, { waitUntil: 'networkidle' } );
		const rollback = await rest( 'POST', `jobs/${ real.id }/rollback` );
		if ( 201 !== rollback.status ) {
			throw new Error( `the rollback answered ${ rollback.status }` );
		}
		let done = null;
		for ( let i = 0; i < 50 && null === done; i++ ) {
			const ran = await rest( 'POST', `jobs/${ rollback.body.id }/run` );
			done = ran.body.more ? null : ran.body;
		}
		if ( 'completed' !== done?.status || 1 !== done?.plan?.toDelete ) {
			throw new Error( `the rollback: ${ JSON.stringify( done ).slice( 0, 300 ) }` );
		}
		const gone = await page.evaluate( async ( id ) => {
			const { restUrl, restNonce } = window.__fluxRest();
			const base = restUrl.replace( /flux-importer\/v1\/?$/, 'wp/v2/' );
			const trashed = await fetch( `${ base }posts/${ id }?context=edit`, { headers: { 'X-WP-Nonce': restNonce } } );
			const status = ( await trashed.json() ).status;
			await fetch( `${ base }posts/${ id }?force=true`, { method: 'DELETE', headers: { 'X-WP-Nonce': restNonce } } );
			return status;
		}, post );
		if ( 'trash' !== gone ) {
			throw new Error( `after the rollback the post is ${ gone }` );
		}
		return `post ${ post } dated 2024-03-01 09:30 UTC (${ local } on the site), rolled back by job ${ rollback.body.id }`;
	} );

	// ---------------------------------------------------------- retired screens
	await step( page, 'retired-screens-are-gone', async () => {
		const menu = await page.locator( '#adminmenu a[href*="page=flux-importer"]' ).allInnerTexts();
		for ( const slug of [ 'flux-importer-create', 'flux-importer-run', 'flux-importer-edit' ] ) {
			await page.goto( `${ ADMIN }/admin.php?page=${ slug }`, { waitUntil: 'domcontentloaded' } );
			if ( ( await page.locator( `#${ slug }` ).count() ) > 0 ) {
				throw new Error( `${ slug } still mounts an app` );
			}
		}
		return `menu: ${ menu.join( ', ' ) }`;
	} );

	// ------------------------------------------------------------ settings reset
	await step( page, 'settings-reset-to-defaults', async () => {
		await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, {
			waitUntil: 'networkidle',
		} );
		await settingsApp().waitFor( { timeout: 20000 } );
		await page.waitForTimeout( 2000 );
		await settingsApp().getByRole( 'tab', { name: 'Advanced' } ).click();
		await page.waitForTimeout( 800 );
		await settingsApp().getByRole( 'button', { name: 'Reset to defaults' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Reset settings?' } );
		await dialog.waitFor( { timeout: 5000 } );
		// The Modal fades in, so waiting for it to attach is not waiting for it to be
		// visible; without this the screenshot catches it mid-fade.
		await page.waitForTimeout( 500 );
		await shot( page, 'settings-reset-dialog' );
		await dialog.getByRole( 'button', { name: 'Reset to defaults' } ).click();
		await page.waitForTimeout( 2500 );
		// Match the notice, not the "Reset to defaults" button that is still on screen.
		const t = await settingsApp().innerText();
		if ( ! /Settings reset to defaults/.test( t ) ) {
			throw new Error( 'no reset notice: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
		await page.reload( { waitUntil: 'networkidle' } );
		await settingsApp().waitFor( { timeout: 20000 } );
		await page.waitForTimeout( 2000 );
		await shot( page, 'settings-after-reset' );
		const posts = settingsApp()
			.getByRole( 'group', { name: 'Show a Last import column' } )
			.getByRole( 'checkbox', { name: 'Posts' } );
		if ( await posts.isChecked() ) {
			throw new Error( 'Posts is still ticked after reset' );
		}
		// The hidden chunk size (Task 24d) is reset with the rest.
		const general = ( await rest( 'GET', 'settings' ) ).body?.data?.values?.general;
		if ( 50 !== general?.chunk_size || 0 !== general?.last_import_columns?.length ) {
			throw new Error( 'general after reset: ' + JSON.stringify( general ) );
		}
		return 'defaults restored';
	} );

} finally {
	await step( page, 'remove-the-walk-posts', removeWalkPosts );
	await step( page, 'disconnect-the-stub-ai', async () => {
		await stubAi( 'off' );
		return 'the stub provider is off again';
	} );
	await browser.close();
}

const report = {
	templateName: NAME,
	templateId,
	jobId,
	steps,
	consoleErrors: [ ...new Set( consoleErrors ) ],
	pageErrors: [ ...new Set( pageErrors ) ],
	failedRequests: [ ...new Set( failedRequests ) ],
};
writeFileSync( `${ HERE }/report.json`, JSON.stringify( report, null, 2 ) );

log( '\n================ SUMMARY ================' );
steps.forEach( ( s ) => log( `${ s.ok ? 'PASS' : 'FAIL' }  ${ s.name }  :: ${ s.detail }` ) );
log( `\nconsole errors : ${ report.consoleErrors.length }` );
report.consoleErrors.slice( 0, 10 ).forEach( ( e ) => log( `  - ${ e.slice( 0, 200 ) }` ) );
log( `page errors    : ${ report.pageErrors.length }` );
report.pageErrors.slice( 0, 10 ).forEach( ( e ) => log( `  - ${ e.slice( 0, 200 ) }` ) );
log( `failed wp-json : ${ report.failedRequests.length }` );
report.failedRequests.slice( 0, 10 ).forEach( ( e ) => log( `  - ${ e.slice( 0, 200 ) }` ) );

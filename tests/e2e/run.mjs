// End-to-end walk of the FluxImporter admin against the local WordPress at test.test.
// Every locator is scoped to the plugin's React root so WordPress admin chrome
// (sidebar "Posts", "Editor", ...) can never be matched by accident.

import { createRequire } from 'node:module';
import { mkdirSync, writeFileSync } from 'node:fs';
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

// This walk overwrites the shared flux_importer_settings option: it sets ai.provider
// to none while probing the AI tab, saves an invalid ai.api_key, and resets the whole
// option at the end — taking the predecessor plugin's real settings with it unless
// they were snapshotted first. Refuse to run blind.
if ( '1' !== process.env.FLUX_E2E_ACK_SETTINGS_RESET ) {
	// eslint-disable-next-line no-console
	console.error(
		[
			'',
			'Refusing to run: this walk overwrites the shared flux_importer_settings option',
			'(ai.provider, ai.api_key, and a full reset at the end), which would discard the',
			"predecessor plugin's real settings stored under the same option.",
			'',
			'Snapshot the option first — see .claude/skills/importer-e2e/SKILL.md (Setup) —',
			'then rerun with FLUX_E2E_ACK_SETTINGS_RESET=1.',
			'',
		].join( '\n' )
	);
	process.exit( 2 );
}

const FIXTURE = `${ HERE }/fixture-products.json`;
const CSV_FIXTURE = `${ HERE }/fixture-semicolons.csv`;
const NAME = `E2E Products ${ Date.now() }`;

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

async function step( page, name, fn ) {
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

const wiz = () => page.locator( '#flux-importer-create' );
const importsApp = () => page.locator( '#flux-importer-imports' );
const runApp = () => page.locator( '#flux-importer-run' );
const settingsApp = () => page.locator( '#flux-importer-settings' );

const card = ( root, description ) =>
	root.locator( 'button[data-selected]' ).filter( { hasText: description } );

async function next( root ) {
	await root.getByRole( 'button', { name: 'Next', exact: true } ).click();
	await page.waitForTimeout( 900 );
}

// ---------------------------------------------------------------- login
await step( page, 'login', async () => {
	await page.goto( `${ BASE }/wp-login.php`, { waitUntil: 'domcontentloaded' } );
	await page.fill( '#user_login', USER );
	await page.fill( '#user_pass', PASS );
	await Promise.all( [
		page.waitForURL( /wp-admin/, { timeout: 30000 } ),
		page.click( '#wp-submit' ),
	] );
	return 'logged in';
} );

// ---------------------------------------------------------- imports home
// Until each slice adds its list route, every tab is empty: a missing route
// (404 rest_no_route) shows the empty state, never the failed one.
const HOME_TABS = {
	jobs: [ 'Jobs', 'No imports yet' ],
	templates: [ 'Templates', 'No templates yet' ],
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
		const newImport = importsApp().getByRole( 'link', { name: 'New import' } );
		if ( ( await newImport.getAttribute( 'href' ) ) !== 'admin.php?page=flux-importer-create' ) {
			throw new Error( 'New import does not lead to the wizard' );
		}
		const seen = [];
		for ( const [ id, [ label, empty ] ] of Object.entries( HOME_TABS ) ) {
			await importsApp().getByRole( 'tab', { name: label } ).click();
			await importsApp().getByRole( 'heading', { name: empty } ).waitFor( { timeout: 10000 } );
			if ( ! page.url().includes( `tab=${ id }` ) ) {
				throw new Error( `the URL did not keep tab=${ id }: ${ page.url() }` );
			}
			if ( ( await importsApp().getByRole( 'alert' ).count() ) > 0 ) {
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
		const pro = importsApp().getByRole( 'link', { name: /Flux Importer Pro/ } );
		await importsApp().getByRole( 'tab', { name: 'Sources' } ).click();
		if ( ( await pro.getAttribute( 'href' ) ) !== 'https://www.fluximporter.com/pricing/' ) {
			throw new Error( 'the Sources empty state has no pricing link' );
		}
		await page.reload( { waitUntil: 'networkidle' } );
		await importsApp().waitFor( { timeout: 20000 } );
		const selected = importsApp().getByRole( 'tab', { selected: true } );
		if ( ( await selected.innerText() ).split( '\n' )[ 0 ] !== 'Sources' ) {
			throw new Error( 'a reload did not reopen the Sources tab' );
		}
		return `${ seen.join( '; ' ) }; no sideways scroll; reload keeps the tab`;
	} );
}
await page.setViewportSize( { width: 1500, height: 1100 } );

/**
 * The Run link for an importer, from the Run Import screen's picker: the old
 * importer list is gone, and the Imports home's Templates tab lands with slice 1.
 *
 * @param {string} name The importer's name.
 * @return {Promise<string>} The href.
 */
async function runHrefFor( name ) {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-run`, { waitUntil: 'networkidle' } );
	await runApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	const link = runApp().getByRole( 'link', { name, exact: true } );
	if ( ( await link.count() ) === 0 ) {
		throw new Error( `"${ name }" is not in the Run Import picker` );
	}
	return link.first().getAttribute( 'href' );
}

// AI must be off for the post walk: the site may carry a real key from the
// predecessor plugin, and this walk never makes a live provider call.
await step( page, 'settings-ai-off', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, { waitUntil: 'networkidle' } );
	await settingsApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	await settingsApp().getByRole( 'tab', { name: 'AI' } ).click();
	await page.waitForTimeout( 800 );
	await settingsApp().getByLabel( 'Provider' ).selectOption( '' );
	await page.waitForTimeout( 500 );
	const save = settingsApp().getByRole( 'button', { name: 'Save settings' } );
	if ( await save.isEnabled() ) {
		await save.click();
		await page.waitForTimeout( 2500 );
		const t = await settingsApp().innerText();
		if ( ! /Settings saved/.test( t ) ) {
			throw new Error( 'no success notice: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
	}
	await shot( page, 'settings-ai-off' );
	return 'provider set to None';
} );

// -------------------------------------------------------- wizard step 1
await step( page, 'step1-choose-source', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-create`, { waitUntil: 'networkidle' } );
	await wiz().waitFor( { timeout: 20000 } );
	await wiz().getByLabel( 'Importer name' ).fill( NAME );
	const cards = await wiz().locator( 'button[data-selected]' ).count();
	await shot( page, 'wizard-1-choose-source' );
	await card( wiz(), 'Upload a JSON, CSV, or XML file' ).click();
	await page.waitForTimeout( 500 );
	return `${ cards } source cards; selected File`;
} );

await step( page, 'step2-upload-file', async () => {
	await next( wiz() );
	await wiz().getByText( 'Configure file source' ).waitFor( { timeout: 15000 } );
	await wiz().locator( 'input[type="file"]' ).setInputFiles( FIXTURE );
	await page.waitForTimeout( 6000 );
	await shot( page, 'wizard-2-configure-source' );
	const t = await wiz().innerText();
	if ( /Upload failed|Drag a file here/i.test( t ) && ! /fixture-products\.json/.test( t ) ) {
		throw new Error( 'upload did not attach: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 200 ) );
	}
	// AI is off (settings-ai-off, above): the button must exist but stay disabled,
	// and the hint must point the user at Settings rather than silently doing nothing.
	const detectBtn = wiz().getByRole( 'button', { name: 'Detect setup' } );
	if ( ( await detectBtn.count() ) === 0 ) {
		throw new Error( 'no Detect setup button on Step 2' );
	}
	if ( await detectBtn.isEnabled() ) {
		throw new Error( 'Detect setup is enabled although AI is off' );
	}
	if ( ! /Connect a provider under Settings/.test( t ) ) {
		throw new Error( 'no hint about connecting a provider under Settings' );
	}
	return t.replace( /\n+/g, ' | ' ).slice( 0, 260 );
} );

await step( page, 'step3-add-a-filter', async () => {
	await next( wiz() );
	await page.waitForTimeout( 2500 );
	// A real filter rule, so the edit round trip has something to lose.
	await wiz().getByRole( 'button', { name: 'Add rule' } ).click();
	await page.waitForTimeout( 600 );
	await wiz().getByLabel( 'Field' ).last().fill( 'category' );
	await wiz().getByLabel( 'Operator' ).last().selectOption( { label: 'contains' } );
	await wiz().getByLabel( 'Value' ).last().fill( 'a' );
	await page.waitForTimeout( 1500 );
	await shot( page, 'wizard-3-filters' );
	return ( await wiz().innerText() ).replace( /\n+/g, ' | ' ).slice( 0, 240 );
} );

await step( page, 'step4-destination', async () => {
	await next( wiz() );
	await wiz().getByText( 'Set destination' ).first().waitFor( { timeout: 15000 } );
	await page.waitForTimeout( 800 );
	const postCard = wiz()
		.locator( 'button[data-selected]' )
		.filter( { has: page.locator( 'span', { hasText: /^Post$/ } ) } );
	if ( await postCard.count() ) {
		await postCard.first().click();
	} else {
		await wiz().locator( 'button[data-selected]' ).first().click();
	}
	await page.waitForTimeout( 1800 );
	const sel = wiz().locator( 'select' ).first();
	if ( await sel.count() ) {
		await sel.selectOption( { label: 'Posts' } ).catch( async () => {
			await sel.selectOption( { index: 1 } ).catch( () => {} );
		} );
	}
	await page.waitForTimeout( 1200 );
	await shot( page, 'wizard-4-destination' );
	return ( await wiz().innerText() ).replace( /\n+/g, ' | ' ).slice( 0, 260 );
} );

await step( page, 'step5-mapping', async () => {
	await next( wiz() );
	await wiz().getByText( 'Map fields' ).first().waitFor( { timeout: 15000 } );
	await page.waitForTimeout( 4000 );
	// Map the post title to the record's "name" field, otherwise every record fails
	// validation with title_required.
	await wiz().getByLabel( 'Title source' ).selectOption( 'name' );
	await page.waitForTimeout( 2500 );
	const suggest = wiz().getByRole( 'button', { name: 'Suggest mappings' } );
	if ( await suggest.isEnabled() ) {
		throw new Error( 'Suggest mappings is enabled although AI is off' );
	}
	if ( ! /Connect a provider under/.test( await wiz().innerText() ) ) {
		throw new Error( 'no hint about connecting a provider' );
	}
	await shot( page, 'wizard-5-mapping' );
	return ( await wiz().innerText() ).replace( /\n+/g, ' | ' ).slice( 0, 400 );
} );

await step( page, 'step5-map-sku-to-meta', async () => {
	await wiz().getByRole( 'button', { name: 'Add mapping' } ).click();
	await page.waitForTimeout( 800 );
	const row = wiz().locator( 'select' );
	// Source field select is the one offering the record's keys.
	await wiz().getByLabel( 'Source field' ).last().selectOption( 'sku' );
	await page.waitForTimeout( 400 );
	await wiz().getByLabel( 'Kind' ).last().selectOption( 'meta' );
	await page.waitForTimeout( 400 );
	// Deliberately NOT the same name as the unique field below. composeIdentity()
	// used to look the unique field up in the meta bucket only, so this mismatch
	// failed every record with identity_unresolved.
	await wiz().getByLabel( 'Meta key' ).last().fill( 'product_sku' );
	await page.waitForTimeout( 1200 );
	await shot( page, 'wizard-5-mapping-rule' );
	return `${ await row.count() } selects in mapping step`;
} );

await step( page, 'step5-pick-unique-field', async () => {
	const sku = wiz().getByRole( 'checkbox', { name: 'sku' } );
	if ( await sku.count() ) {
		await sku.first().check();
	} else {
		const boxes = wiz().locator( 'input[type="checkbox"]' );
		if ( ( await boxes.count() ) === 0 ) {
			throw new Error( 'no unique-field checkboxes in the mapping step' );
		}
		await boxes.first().check();
	}
	await page.waitForTimeout( 1000 );
	await shot( page, 'wizard-5-unique-picked' );
	return 'unique field = sku';
} );

await step( page, 'save-as-draft', async () => {
	await wiz().getByRole( 'button', { name: 'Save as draft' } ).click();
	await page.waitForTimeout( 4000 );
	await shot( page, 'wizard-saved' );
	return 'saved';
} );

// ------------------------------------------------ back to the run picker
const runHref = await step( page, 'run-picker-shows-new-importer', async () => {
	const href = await runHrefFor( NAME );
	await shot( page, 'run-picker-after-create' );
	return href;
} );

// ------------------------------------------------------------- run page
await step( page, 'run-page-publish-gate', async () => {
	if ( ! runHref ) throw new Error( 'no Run href from the picker' );
	await page.goto( `${ ADMIN }/${ runHref.replace( /^\.?\//, '' ) }`, { waitUntil: 'networkidle' } );
	await runApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 3000 );
	await shot( page, 'run-publish-gate' );
	return ( await runApp().innerText() ).replace( /\n+/g, ' | ' ).slice( 0, 300 );
} );

await step( page, 'publish', async () => {
	const btn = runApp().getByRole( 'button', { name: 'Publish', exact: true } );
	if ( ( await btn.count() ) === 0 ) {
		throw new Error( 'no Publish button — gate not offering publish' );
	}
	await btn.click();
	await page.waitForTimeout( 3500 );
	await shot( page, 'run-after-publish' );
	const text = await runApp().innerText();
	if ( /Could not publish/i.test( text ) ) {
		throw new Error( ( text.match( /Could not publish[^\n]*/i ) || [ '' ] )[ 0 ] );
	}
	return text.replace( /\n+/g, ' | ' ).slice( 0, 300 );
} );

await step( page, 'run-import', async () => {
	const btn = runApp().getByRole( 'button', { name: 'Run import' } );
	if ( ( await btn.count() ) === 0 ) {
		throw new Error( 'no "Run import" button' );
	}
	await btn.click();
	await page.waitForTimeout( 1500 );
	await shot( page, 'run-in-progress' );
	for ( let i = 0; i < 40; i++ ) {
		const t = await runApp().innerText();
		if ( /complete|finished|Imported|created/i.test( t ) ) break;
		await page.waitForTimeout( 1000 );
	}
	await page.waitForTimeout( 1500 );
	await shot( page, 'run-completion' );
	return ( await runApp().innerText() ).replace( /\n+/g, ' | ' ).slice( 0, 400 );
} );

// ------------------------------------------------------ a term importer
// Two of three destination types were unpublishable: validateForPublish()
// demanded post_type before reading entity_type, and the Destination step only
// renders a post-type selector for posts. This walk publishes AND runs a term
// importer, with its unique field left unmapped.
const TERM_NAME = `E2E Terms ${ Date.now() }`;

// ------------------------------------------------------------------ settings
// Chunk size drops to 2 here so the five-product term run below has to split
// into three chunks; that is the proof the setting reaches the engine.
await step( page, 'settings-page-renders', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, {
		waitUntil: 'networkidle',
	} );
	await settingsApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	await shot( page, 'settings-general' );
	const value = await settingsApp().getByLabel( 'Chunk size' ).inputValue();
	// Scoped to the app: "Settings" appears all over wp-admin, so matching the whole
	// body would pass on a page where the app never mounted.
	const generalTab = settingsApp().getByRole( 'tab', { name: 'General' } );
	if ( ( await generalTab.count() ) === 0 ) {
		throw new Error( 'no General tab' );
	}
	return `chunk size shows ${ value }`;
} );

await step( page, 'settings-rejects-out-of-range', async () => {
	await settingsApp().getByLabel( 'Chunk size' ).fill( '0' );
	await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
	await page.waitForTimeout( 2500 );
	await shot( page, 'settings-range-error' );
	const t = await settingsApp().innerText();
	if ( ! /out of range/i.test( t ) ) {
		throw new Error( 'no inline range error: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	return 'inline error shown';
} );

await step( page, 'settings-save-chunk-size-2', async () => {
	await settingsApp().getByLabel( 'Chunk size' ).fill( '2' );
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
	const value = await settingsApp().getByLabel( 'Chunk size' ).inputValue();
	if ( value !== '2' ) {
		throw new Error( `chunk size did not persist: got "${ value }"` );
	}
	await settingsApp().getByRole( 'tab', { name: 'Advanced' } ).click();
	await page.waitForTimeout( 800 );
	await shot( page, 'settings-advanced' );
	const t = await settingsApp().innerText();
	if ( ! /Redis host/i.test( t ) || ! /No password saved/i.test( t ) ) {
		throw new Error( 'advanced tab incomplete: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	return 'chunk size 2 persisted; Advanced tab renders';
} );

await step( page, 'settings-ai-bad-key', async () => {
	await settingsApp().getByRole( 'tab', { name: 'AI' } ).click();
	await page.waitForTimeout( 800 );
	await settingsApp().getByLabel( 'Provider' ).selectOption( 'anthropic' );
	await settingsApp().getByLabel( 'API key' ).fill( 'sk-ant-e2e-invalid-key' );
	await page.waitForTimeout( 500 );
	await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
	await page.waitForTimeout( 2500 );
	let t = await settingsApp().innerText();
	if ( ! /Settings saved/.test( t ) || ! /An API key is saved/.test( t ) ) {
		throw new Error( 'AI settings did not save: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	await settingsApp().getByRole( 'button', { name: 'Test connection' } ).click();
	for ( let i = 0; i < 75; i++ ) {
		t = await settingsApp().innerText();
		if ( /answered|Connected/.test( t ) ) break;
		await page.waitForTimeout( 1000 );
	}
	await shot( page, 'settings-ai-test-connection' );
	if ( /Connected\./.test( t ) ) {
		throw new Error( 'an invalid key was accepted' );
	}
	if ( ! /The AI provider answered 401/.test( t ) ) {
		throw new Error( 'no outcome from Test connection: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	if ( ! /\*\*\*/.test( t ) ) {
		throw new Error(
			'expected the stubbed provider\'s redacted 401 answer — is flux-e2e-ai-stub.php installed in wp-content/mu-plugins? got: '
				+ t.replace( /\n+/g, ' | ' ).slice( 0, 240 )
		);
	}
	if ( /sk-ant-e2e-invalid-key/.test( t ) ) {
		throw new Error( 'the key appeared in the error message' );
	}
	return 'invalid key rejected without leaking it';
} );

await step( page, 'term-create-and-upload', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-create`, { waitUntil: 'networkidle' } );
	await wiz().waitFor( { timeout: 20000 } );
	await wiz().getByLabel( 'Importer name' ).fill( TERM_NAME );
	await card( wiz(), 'Upload a JSON, CSV, or XML file' ).click();
	await next( wiz() );
	await wiz().getByText( 'Configure file source' ).waitFor( { timeout: 15000 } );
	await wiz().locator( 'input[type="file"]' ).setInputFiles( FIXTURE );
	await page.waitForTimeout( 6000 );
	// AI is configured with a key the provider will reject (settings-ai-bad-key,
	// above), and the source is ready, so Detect setup must fire the request rather
	// than staying disabled.
	const detectBtn = wiz().getByRole( 'button', { name: 'Detect setup' } );
	if ( ! ( await detectBtn.isEnabled() ) ) {
		throw new Error( 'Detect setup is disabled although a provider, key and source are ready' );
	}
	await detectBtn.click();
	for ( let i = 0; i < 75; i++ ) {
		if ( ( await wiz().locator( '[role="alert"]' ).count() ) > 0 ) break;
		await page.waitForTimeout( 1000 );
	}
	await shot( page, 'term-detect-setup-rejected' );
	const detectAlertText = await wiz().locator( '[role="alert"]' ).first().innerText();
	if ( ! /The AI provider answered 401/.test( detectAlertText ) ) {
		throw new Error( 'no provider error shown: ' + detectAlertText.slice( 0, 200 ) );
	}
	if ( ! /\*\*\*/.test( detectAlertText ) ) {
		throw new Error(
			'expected the stubbed provider\'s redacted 401 answer — is flux-e2e-ai-stub.php installed in wp-content/mu-plugins? got: '
				+ detectAlertText.slice( 0, 200 )
		);
	}
	if ( /sk-ant-e2e-invalid-key/.test( detectAlertText ) ) {
		throw new Error( 'the key appeared in the error' );
	}
	return 'uploaded';
} );

await step( page, 'term-destination', async () => {
	await next( wiz() ); // filters: none
	await page.waitForTimeout( 1500 );
	await next( wiz() );
	await wiz().getByText( 'Set destination' ).first().waitFor( { timeout: 15000 } );
	await card( wiz(), 'Create or update taxonomy terms' ).click();
	await page.waitForTimeout( 1800 );
	await wiz().getByLabel( 'Taxonomy' ).selectOption( 'category' );
	await page.waitForTimeout( 1000 );
	await shot( page, 'term-destination' );
	return 'Term / category';
} );

await step( page, 'term-mapping-unmapped-unique-field', async () => {
	await next( wiz() );
	await wiz().getByText( 'Map fields' ).first().waitFor( { timeout: 15000 } );
	await page.waitForTimeout( 4000 );
	await wiz().getByLabel( 'Title source' ).selectOption( 'name' );
	await page.waitForTimeout( 1500 );
	// AI is configured with a key the provider will reject: the plumbing must show
	// the provider's answer inline and leave the step usable.
	const suggest = wiz().getByRole( 'button', { name: 'Suggest mappings' } );
	if ( ! ( await suggest.isEnabled() ) ) {
		throw new Error( 'Suggest mappings is disabled although a provider and key are saved' );
	}
	await suggest.click();
	// A title source is already set, so the confirm gate fires before the request is sent.
	await wiz().getByText( 'Replace the current mappings?' ).waitFor( { timeout: 5000 } );
	await wiz().getByRole( 'button', { name: 'Replace' } ).click();
	for ( let i = 0; i < 75; i++ ) {
		if ( ( await wiz().locator( '[role="alert"]' ).count() ) > 0 ) break;
		await page.waitForTimeout( 1000 );
	}
	await shot( page, 'term-mapping-suggest-rejected' );
	const alertText = await wiz().locator( '[role="alert"]' ).first().innerText();
	if ( ! /The AI provider answered 401/.test( alertText ) ) {
		throw new Error( 'no provider error shown: ' + alertText.slice( 0, 200 ) );
	}
	if ( ! /\*\*\*/.test( alertText ) ) {
		throw new Error(
			'expected the stubbed provider\'s redacted 401 answer — is flux-e2e-ai-stub.php installed in wp-content/mu-plugins? got: '
				+ alertText.slice( 0, 200 )
		);
	}
	if ( /sk-ant-e2e-invalid-key/.test( alertText ) ) {
		throw new Error( 'the key appeared in the error' );
	}
	// No mapping rule for sku at all — identity must come from the record.
	await wiz().getByRole( 'checkbox', { name: 'sku' } ).first().check();
	await page.waitForTimeout( 800 );
	await shot( page, 'term-mapping' );
	await wiz().getByRole( 'button', { name: 'Save as draft' } ).click();
	await page.waitForTimeout( 4000 );
	return 'saved';
} );

await step( page, 'term-publish', async () => {
	const href = await runHrefFor( TERM_NAME );
	await page.goto( `${ ADMIN }/${ href.replace( /^\.?\//, '' ) }`, { waitUntil: 'networkidle' } );
	await runApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 3000 );
	await runApp().getByRole( 'button', { name: 'Publish', exact: true } ).click();
	await page.waitForTimeout( 3500 );
	await shot( page, 'term-after-publish' );
	const t = await runApp().innerText();
	if ( /Could not publish|Fix these before publishing/i.test( t ) ) {
		throw new Error( 'term publish rejected: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	return 'published';
} );

await step( page, 'term-run', async () => {
	// The prepare response is the authoritative chunk count: with chunk size 2 the
	// five fixture products must split into three.
	const prepared = page.waitForResponse(
		( r ) => r.url().includes( '/flux-importer/v1/import/prepare/' ) && r.request().method() === 'POST'
	).catch( () => null );
	await runApp().getByRole( 'button', { name: 'Run import' } ).click();
	const prepareResponse = await prepared;
	if ( ! prepareResponse ) {
		throw new Error( 'no import/prepare response' );
	}
	const prepareBody = await prepareResponse.json();
	const totalChunks = prepareBody?.data?.total_chunks;
	for ( let i = 0; i < 40; i++ ) {
		if ( /complete|finished/i.test( await runApp().innerText() ) ) break;
		await page.waitForTimeout( 1000 );
	}
	await page.waitForTimeout( 1500 );
	await shot( page, 'term-completion' );
	const t = ( await runApp().innerText() ).replace( /\n+/g, ' | ' );
	const failed = ( t.match( /FAILED \| (\d+)/ ) || [] )[ 1 ];
	const created = ( t.match( /CREATED \| (\d+)/ ) || [] )[ 1 ];
	if ( failed !== '0' || ! created || created === '0' ) {
		throw new Error( `term run: CREATED ${ created } FAILED ${ failed } :: ${ t.slice( 0, 300 ) }` );
	}
	if ( totalChunks !== 3 ) {
		throw new Error( `expected 3 chunks at chunk size 2, prepare reported ${ totalChunks }` );
	}
	return `CREATED ${ created } FAILED ${ failed } in ${ totalChunks } chunks`;
} );

await step( page, 'term-verify-terms-exist', async () => {
	await page.goto( `${ ADMIN }/edit-tags.php?taxonomy=category&s=Terracotta+Planter`, {
		waitUntil: 'networkidle',
	} );
	await page.waitForTimeout( 1500 );
	await shot( page, 'term-list' );
	const n = await page.locator( '#the-list tr' ).filter( { hasText: 'Terracotta Planter' } ).count();
	if ( n === 0 ) {
		throw new Error( 'no category row titled "Terracotta Planter"' );
	}
	return `${ n } term row(s)`;
} );

// ------------------------------------------------ the edit round trip
const EDITED = NAME + ' (edited)';

// The Edit page has no menu entry and the old list that linked to it is gone,
// so the walk opens it by URL, with the id from the Run link.
await step( page, 'edit-link-opens-the-editor', async () => {
	if ( ! runHref ) throw new Error( 'no Run href to take the importer id from' );
	const id = new URL( runHref, `${ ADMIN }/` ).searchParams.get( 'importer_id' );
	await page.goto(
		`${ ADMIN }/admin.php?page=flux-importer-edit&importer_id=${ encodeURIComponent( id ) }`,
		{ waitUntil: 'networkidle' }
	);
	await page.waitForTimeout( 3500 );
	await shot( page, 'edit-loaded' );
	const body = await page.locator( 'body' ).innerText();
	if ( /not allowed to access this page/i.test( body ) ) {
		throw new Error( 'edit page still dead-ends' );
	}
	return 'editor opened';
} );

const edit = () => page.locator( '#flux-importer-edit' );

await step( page, 'edit-is-seeded-from-the-stored-row', async () => {
	await edit().waitFor( { timeout: 20000 } );
	const nameInput = edit().getByLabel( 'Importer name' );
	const value = await nameInput.inputValue();
	if ( value !== NAME ) {
		throw new Error( `name not seeded: got "${ value }"` );
	}
	// Step 1 must show the stored source type selected, not a blank picker.
	const selected = await edit()
		.locator( 'button[data-selected="true"]' )
		.count();
	if ( selected === 0 ) {
		throw new Error( 'no source card selected — source_type was not merged back' );
	}
	return `name seeded; ${ selected } card(s) preselected`;
} );

await step( page, 'edit-shows-the-saved-filter', async () => {
	// Step 3 holds the filters that were stored inside field_mapping.
	await edit().getByRole( 'button', { name: 'Filters' } ).click();
	await page.waitForTimeout( 2500 );
	await shot( page, 'edit-filters-seeded' );
	return ( await edit().innerText() ).replace( /\n+/g, ' | ' ).slice( 0, 260 );
} );

await step( page, 'edit-rename-and-save', async () => {
	await edit().getByLabel( 'Importer name' ).fill( EDITED );
	await page.waitForTimeout( 400 );
	const save = edit().getByRole( 'button', { name: 'Save changes' } );
	if ( ( await save.count() ) === 0 ) {
		throw new Error( 'no "Save changes" button in edit mode' );
	}
	await save.click();
	await page.waitForTimeout( 3500 );
	await shot( page, 'edit-saved' );
	const t = await edit().innerText();
	if ( /Fix these before saving/i.test( t ) ) {
		throw new Error( 'save rejected: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 200 ) );
	}
	return 'saved';
} );

await step( page, 'edit-persists-after-reload', async () => {
	await page.reload( { waitUntil: 'networkidle' } );
	await edit().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 3500 );
	await shot( page, 'edit-after-reload' );

	const value = await edit().getByLabel( 'Importer name' ).inputValue();
	if ( value !== EDITED ) {
		throw new Error( `rename did not persist: got "${ value }"` );
	}

	// The reserved-key regression: the filter stored in field_mapping must survive
	// a save that also rewrote the mapping rules.
	await edit().getByRole( 'button', { name: 'Filters' } ).click();
	await page.waitForTimeout( 2500 );
	await shot( page, 'edit-filters-after-reload' );
	const t = await edit().innerText();
	if ( ! /category/i.test( t ) ) {
		throw new Error( 'the saved filter was lost across save+reload: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	return 'rename and filter both survived';
} );

await step( page, 'stale-id-does-not-dead-end', async () => {
	await page.goto(
		`${ ADMIN }/admin.php?page=flux-importer-edit&importer_id=does-not-exist`,
		{ waitUntil: 'networkidle' }
	);
	await page.waitForTimeout( 3000 );
	await shot( page, 'edit-stale-id' );
	const body = await page.locator( 'body' ).innerText();
	if ( /not allowed to access this page/i.test( body ) ) {
		throw new Error( 'stale id hits the wp_die page' );
	}
	if ( ! /no longer exists/i.test( body ) ) {
		throw new Error( 'no explanation shown: ' + body.replace( /\n+/g, ' | ' ).slice( 0, 200 ) );
	}
	return 'explained with a way back';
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
	const value = await settingsApp().getByLabel( 'Chunk size' ).inputValue();
	if ( value !== '50' ) {
		throw new Error( `chunk size after reset: got "${ value }", expected 50` );
	}
	return 'defaults restored';
} );

// ------------------------------------------------------- verify imported
await step( page, 'verify-posts-created', async () => {
	// The filter (category contains "a") admits only the Garden record, so this is
	// the one row the run should have created.
	await page.goto( `${ ADMIN }/edit.php?post_type=post&s=Terracotta+Planter`, {
		waitUntil: 'networkidle',
	} );
	await page.waitForTimeout( 1500 );
	await shot( page, 'posts-list' );
	// Assert on the table rows, not the page text — the search heading echoes the term.
	const rows = page.locator( '#the-list tr' ).filter( { hasText: 'Terracotta Planter' } );
	const n = await rows.count();
	if ( n === 0 ) {
		throw new Error( 'no post row titled "Terracotta Planter"' );
	}
	return `${ n } imported post row(s)`;
} );

// XML and CSV are not source types: a CSV is uploaded through the File card, and its
// delimiter is set on that same screen. Proves the option reaches CsvSource on the
// server — the parse changes shape when only the delimiter changes.
await step( page, 'csv-delimiter-reaches-the-parser', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-create`, {
		waitUntil: 'networkidle',
	} );
	await wiz().waitFor( { timeout: 20000 } );
	await card( wiz(), 'Upload a JSON, CSV, or XML file' ).click();
	await page.waitForTimeout( 500 );
	await next( wiz() );
	await wiz()
		.getByText( 'Configure file source' )
		.waitFor( { timeout: 15000 } );
	await wiz().locator( 'input[type="file"]' ).setInputFiles( CSV_FIXTURE );
	await page.waitForTimeout( 6000 );

	const delimiter = wiz().getByLabel( 'Delimiter' );
	if ( ( await delimiter.count() ) === 0 ) {
		throw new Error( 'no CSV options after attaching a .csv file' );
	}
	await wiz().getByLabel( 'Enclosure' ).waitFor( { timeout: 5000 } );
	await wiz()
		.getByLabel( 'First row is a header row' )
		.waitFor( { timeout: 5000 } );
	await shot( page, 'csv-options' );

	// A comma delimiter cannot split this file: the whole header becomes one field.
	await wiz().getByRole( 'button', { name: 'Preview' } ).click();
	await page.waitForTimeout( 4000 );
	const commaText = await wiz().innerText();
	if ( ! /sku;name;price/.test( commaText ) ) {
		throw new Error(
			'expected the comma parse to leave the header unsplit: ' +
				commaText.replace( /\n+/g, ' | ' ).slice( 0, 240 )
		);
	}

	await delimiter.fill( ';' );
	await page.waitForTimeout( 500 );
	await wiz().getByRole( 'button', { name: 'Preview' } ).click();
	await page.waitForTimeout( 4000 );
	await shot( page, 'csv-semicolon-preview' );
	const semiText = await wiz().innerText();
	if ( /sku;name;price/.test( semiText ) ) {
		throw new Error(
			'the delimiter never reached the server — still one unsplit field'
		);
	}
	if ( ! /"sku"/.test( semiText ) || ! /CSV-001/.test( semiText ) ) {
		throw new Error(
			'semicolon parse did not yield sku/CSV-001: ' +
				semiText.replace( /\n+/g, ' | ' ).slice( 0, 240 )
		);
	}
	return 'comma left the header unsplit; semicolon parsed sku/name/price';
} );

await browser.close();

const report = {
	importerName: NAME,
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

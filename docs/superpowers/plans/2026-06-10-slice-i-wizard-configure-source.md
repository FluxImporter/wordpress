# Slice I — Wizard Step 2 (Configure Source) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the "Coming soon" stub in Step 2 (Configure data source) with two working source-config forms. `ConfigureSourceStep` becomes a thin orchestrator that picks the variant by `sourceConfig.type`: `'api'` mounts `ApiSourceConfig` (URL / method / headers / body + "Test connection"), `'file'` mounts `FileSourceConfig` (dropzone + summary card + silent auto-detect + "Preview"). `'xml'` / `'csv'` render a "Coming soon" placeholder, and an empty type prompts the user to pick a source in Step 1. Picked values thread into `useCreateImport.sourceConfig` via a single `updateSourceConfig(partial)` merge setter; `saveAsDraft` POSTs the full `source_config` object.

**Architecture:** Three new shared hooks call existing REST routes: `usePreviewRecords` POSTs `preview-records`, `useFileUpload` POSTs multipart to `files`, `useDetectRecordPath` POSTs `detect-record-path`. All three follow Slice H's `usePostTypes` cancellation pattern (`let cancelled = false` in the IIFE, every setter guarded). `restClient` grows a `postMultipart` helper for `FormData` bodies. `useCreateImport` grows `updateSourceConfig(partial)` and modifies `setSourceType` to reset sibling sourceConfig fields. Headers are stored as `Array<{key, value}>` in state and converted to a record map at the wizard boundary inside `ApiSourceConfig`.

**Tech Stack:** Pure JS slice — no PHP changes. JS toolchain from Slices F/G/H: `@wordpress/scripts` ^27, Jest with `@testing-library/react` ^14 + `@testing-library/jest-dom` ^6 + `@wordpress/{element,i18n,data,notices}` as devDeps. PHP suite stays at 408 tests; Jest grows from ~92 → ~125.

**Reference spec:** `docs/superpowers/specs/2026-06-10-slice-i-wizard-configure-source-design.md`

**Important global rules for every commit in this plan:**
- **Never** add `Co-Authored-By: Claude` or any AI-attribution trailer to commits.
- **Never** add a `Generated with Claude Code` footer to PR bodies.
- Use the Write tool to create `/tmp/flux-commit-msg.txt` for every commit message — HEREDOC corrupts commits with `cat -n` line-number prefixes in this environment. Then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- Always `nvm use 20` before any `npm` command (system Node 16 fails @wordpress/scripts engine constraint).
- After Prettier auto-fix via `npm run lint:js -- --fix`, verify tests still pass — formatting should NEVER change behavior.
- Use `useId()` + sibling `<label htmlFor>` / `<input id>` for `jsx-a11y/label-has-associated-control` compliance (NOT wrapped `<label><span>...</span><input /></label>` — Slice H's lint hit this).
- Place `/* translators: */` comments as **real JS line comments inside `sprintf()` directly above the `__()` call** — NOT as JSX `{ /* ... */ }` blocks. Slice H's lint hit this twice.
- Anchor card-matching regex in tests (e.g., `/^API$/i`, not `/api/i`) to avoid matching the description text. Slice H's `DestinationStep` test hit this.

---

## File Structure

### Created — JS source

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/shared/usePreviewRecords.js` | Hook: POSTs `preview-records`; returns `{records, isLoading, error, run}` (lazy) |
| `assets/admin/js/shared/useFileUpload.js` | Hook: multipart POSTs to `files`; returns `{result, isUploading, error, upload, reset}` |
| `assets/admin/js/shared/useDetectRecordPath.js` | Hook: POSTs `detect-record-path`; returns `{detected, isDetecting, error, run}` |
| `assets/admin/js/create-import/components/HeadersEditor.jsx` | Add/remove rows of `{key, value}`; controlled by parent |
| `assets/admin/js/create-import/components/RecordPreview.jsx` | Renders loading / error / "Found N records" + first record JSON |
| `assets/admin/js/create-import/components/ApiSourceConfig.jsx` | API form: URL / method / headers / body + "Test connection" |
| `assets/admin/js/create-import/components/FileSourceConfig.jsx` | File form: dropzone + summary card + "Preview" |

### Created — Jest tests

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/__tests__/usePreviewRecords.test.js` | Loading/error/data; correct POST path + payload |
| `assets/admin/js/__tests__/useFileUpload.test.js` | Multipart POST to `files`; loading/error/data; reset() |
| `assets/admin/js/__tests__/useDetectRecordPath.test.js` | POST path + payload; returns detected path |
| `assets/admin/js/__tests__/HeadersEditor.test.jsx` | Render rows, Add appends, Remove fires, edits fire onChange |
| `assets/admin/js/__tests__/RecordPreview.test.jsx` | Loading / error / populated / empty states |
| `assets/admin/js/__tests__/ApiSourceConfig.test.jsx` | URL/method/headers/body wiring; Test-connection invokes preview hook |
| `assets/admin/js/__tests__/FileSourceConfig.test.jsx` | Dropzone, summary card, Remove, Preview wiring |
| `assets/admin/js/__tests__/ConfigureSourceStep.test.jsx` | Variant selection by `sourceConfig.type` |

### Modified

| Path | Change |
|------|--------|
| `assets/admin/js/shared/restClient.js` | Add `postMultipart(path, formData)` |
| `assets/admin/js/__tests__/restClient.test.js` | Test multipart POST behavior |
| `assets/admin/js/create-import/hooks/useCreateImport.js` | Add `updateSourceConfig`; reset sourceConfig in `setSourceType`; send `source_config` in `saveAsDraft` |
| `assets/admin/js/__tests__/useCreateImport.test.js` | New assertions for `updateSourceConfig`, reset, payload |
| `assets/admin/js/create-import/CreateImportPage.jsx` | Step 2 prop bag in `propsForStep`: `{sourceConfig, updateSourceConfig, fileId}` |
| `assets/admin/js/__tests__/CreateImportPage.test.jsx` | Assert Step 2 receives the prop bag |
| `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx` | Replace stub with orchestrator |

---

## Task 1: `restClient.postMultipart` helper — TDD

Add a multipart POST that lets the browser set the `Content-Type` boundary. Used by `useFileUpload` for `POST /files`.

**Files:**
- Modify: `assets/admin/js/shared/restClient.js`
- Modify: `assets/admin/js/__tests__/restClient.test.js`

- [ ] **Step 1: Read the existing restClient test file to find the right `describe` block**

Run: `nvm use 20 && cat assets/admin/js/__tests__/restClient.test.js | head -40`

You'll see the existing pattern: tests import `apiFetch` from `@wordpress/api-fetch` (mocked at the top) and call `restClient.get`/`restClient.post` directly.

- [ ] **Step 2: Append failing tests inside the existing `describe( 'restClient', ... )` block**

```js
it( 'postMultipart sends FormData without setting Content-Type', async () => {
	apiFetch.mockResolvedValue( { success: true, data: { id: 42 } } );
	const fd = new FormData();
	fd.append( 'file', new Blob( [ 'x' ] ), 'sample.json' );

	await restClient.postMultipart( 'files', fd );

	expect( apiFetch ).toHaveBeenCalledWith( {
		path: '/wp/v2/fluximporter/files',
		method: 'POST',
		body: fd,
	} );
} );

it( 'postMultipart unwraps the envelope like other helpers', async () => {
	apiFetch.mockResolvedValue( {
		success: true,
		data: { id: 7, name: 'a.json' },
	} );
	const fd = new FormData();
	await expect( restClient.postMultipart( 'files', fd ) ).resolves.toEqual( {
		id: 7,
		name: 'a.json',
	} );
} );

it( 'postMultipart normalizes errors like other helpers', async () => {
	apiFetch.mockRejectedValue( {
		code: 'invalid_type',
		message: 'bad',
		data: { status: 400 },
	} );
	const fd = new FormData();
	await expect( restClient.postMultipart( 'files', fd ) ).rejects.toEqual( {
		code: 'invalid_type',
		message: 'bad',
		status: 400,
	} );
} );
```

- [ ] **Step 3: Run to verify failure**

Run: `nvm use 20 && npm test -- restClient 2>&1 | tail -15`
Expected: 3 tests fail with `postMultipart is not a function`.

- [ ] **Step 4: Implement `postMultipart` in `assets/admin/js/shared/restClient.js`**

Find the `request` function and add a new `requestMultipart` function below it (sharing `initialize` + `normalizeError`):

```js
async function requestMultipart( path, formData ) {
	initialize();
	const options = {
		path: `/wp/v2/fluximporter/${ path }`.replace( /\/{2,}/g, '/' ),
		method: 'POST',
		body: formData,
	};
	try {
		const response = await apiFetch( options );
		if (
			response &&
			typeof response === 'object' &&
			response.success === true &&
			'data' in response
		) {
			return response.data;
		}
		return response;
	} catch ( error ) {
		throw normalizeError( error );
	}
}
```

Then extend the exported object:

```js
export const restClient = {
	get: ( path ) => request( path, 'GET' ),
	post: ( path, body ) => request( path, 'POST', body ),
	put: ( path, body ) => request( path, 'PUT', body ),
	delete: ( path ) => request( path, 'DELETE' ),
	postMultipart: ( path, formData ) => requestMultipart( path, formData ),
};
```

Critically, the multipart options object has NO `data` field and NO `Content-Type` header — `apiFetch` forwards `FormData` to the underlying `fetch`, which auto-sets `Content-Type: multipart/form-data; boundary=...` based on the `FormData` instance.

- [ ] **Step 5: Run to verify the new tests pass**

Run: `nvm use 20 && npm test -- restClient 2>&1 | tail -10`
Expected: `Tests: 10 passed` (7 prior + 3 new). If "10" is off by one, count what the file actually has — the prior Slice H added the 3 unwrap tests so the baseline is 7 today.

- [ ] **Step 6: Lint + full suite**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` (use `-- --fix` if Prettier wants reflow).
Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~95 passed (~92 prior + 3 new).

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt` via Write tool:

```
feat(slice-i): add postMultipart to restClient for file uploads

POST /files expects multipart form-data with a "file" field, but
restClient.post JSON-encodes the body. postMultipart skips JSON
serialization so apiFetch forwards the FormData directly and the
browser sets Content-Type: multipart/form-data; boundary=... based
on the FormData instance. Existing envelope unwrap and error
normalization still apply.
```

```bash
git add assets/admin/js/shared/restClient.js assets/admin/js/__tests__/restClient.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 2: `usePreviewRecords` hook — TDD

Lazy POST to `preview-records`. The user triggers it explicitly via `run({type, config, limit})`.

**Files:**
- Create: `assets/admin/js/shared/usePreviewRecords.js`
- Create: `assets/admin/js/__tests__/usePreviewRecords.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/usePreviewRecords.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';

describe( 'usePreviewRecords', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle with empty records', () => {
		const { result } = renderHook( () => usePreviewRecords() );
		expect( result.current.records ).toEqual( [] );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs to preview-records and populates records', async () => {
		restClient.post.mockResolvedValue( {
			records: [ { id: 1, title: 'A' }, { id: 2, title: 'B' } ],
		} );
		const { result } = renderHook( () => usePreviewRecords() );

		act( () => {
			result.current.run( {
				type: 'api',
				config: { url: 'https://x' },
				limit: 3,
			} );
		} );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () =>
			expect( result.current.isLoading ).toBe( false )
		);

		expect( restClient.post ).toHaveBeenCalledWith( 'preview-records', {
			type: 'api',
			config: { url: 'https://x' },
			limit: 3,
		} );
		expect( result.current.records ).toEqual( [
			{ id: 1, title: 'A' },
			{ id: 2, title: 'B' },
		] );
		expect( result.current.error ).toBeNull();
	} );

	it( 'accepts a plain array response shape', async () => {
		restClient.post.mockResolvedValue( [ { id: 1 } ] );
		const { result } = renderHook( () => usePreviewRecords() );

		await act( async () => {
			await result.current.run( {
				type: 'file',
				config: { file_id: 9 },
				limit: 3,
			} );
		} );

		expect( result.current.records ).toEqual( [ { id: 1 } ] );
	} );

	it( 'exposes error and empty records on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'bad_url',
			message: 'nope',
			status: 400,
		} );
		const { result } = renderHook( () => usePreviewRecords() );

		await act( async () => {
			await result.current.run( {
				type: 'api',
				config: { url: 'bad' },
				limit: 3,
			} );
		} );

		expect( result.current.records ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'bad_url',
			message: 'nope',
			status: 400,
		} );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- usePreviewRecords 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/usePreviewRecords.js`**

```js
import { useCallback, useRef, useState, useEffect } from '@wordpress/element';
import { restClient } from './restClient.js';

export function usePreviewRecords() {
	const [ records, setRecords ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( { type, config, limit } ) => {
		setIsLoading( true );
		setError( null );
		try {
			const response = await restClient.post( 'preview-records', {
				type,
				config,
				limit,
			} );
			if ( cancelledRef.current ) {
				return;
			}
			const next = Array.isArray( response )
				? response
				: Array.isArray( response?.records )
					? response.records
					: [];
			setRecords( next );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setRecords( [] );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	return { records, isLoading, error, run };
}
```

The `useRef` cancellation flag survives across `run` invocations within the same mount and flips true on unmount. Inside `run`, every setter checks it.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- usePreviewRecords 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~99 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add usePreviewRecords hook

Lazy hook that POSTs to /preview-records with {type, config, limit}.
Accepts both the response-records-array envelope ({records: [...]})
and the raw-array shape so callers don't have to care which endpoint
shape the source layer uses. Cancellation flag via useRef survives
across run() invocations and flips on unmount to guard every setter.
```

```bash
git add assets/admin/js/shared/usePreviewRecords.js assets/admin/js/__tests__/usePreviewRecords.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: `useFileUpload` hook — TDD

Multipart POST to `files`. Exposes `upload(File)` and `reset()`.

**Files:**
- Create: `assets/admin/js/shared/useFileUpload.js`
- Create: `assets/admin/js/__tests__/useFileUpload.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useFileUpload.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		postMultipart: jest.fn(),
		delete: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useFileUpload } from '../shared/useFileUpload.js';

describe( 'useFileUpload', () => {
	beforeEach( () => {
		restClient.postMultipart.mockReset();
		restClient.delete.mockReset();
	} );

	it( 'starts idle', () => {
		const { result } = renderHook( () => useFileUpload() );
		expect( result.current.result ).toBeNull();
		expect( result.current.isUploading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'upload() POSTs multipart and stores the result', async () => {
		restClient.postMultipart.mockResolvedValue( {
			id: 42,
			name: 'data.json',
			type: 'application/json',
			size: 12,
		} );
		const { result } = renderHook( () => useFileUpload() );
		const file = new File( [ '{}' ], 'data.json', {
			type: 'application/json',
		} );

		act( () => {
			result.current.upload( file );
		} );
		expect( result.current.isUploading ).toBe( true );

		await waitFor( () =>
			expect( result.current.isUploading ).toBe( false )
		);

		expect( restClient.postMultipart ).toHaveBeenCalledTimes( 1 );
		const [ path, fd ] = restClient.postMultipart.mock.calls[ 0 ];
		expect( path ).toBe( 'files' );
		expect( fd ).toBeInstanceOf( FormData );
		expect( fd.get( 'file' ) ).toBe( file );

		expect( result.current.result ).toEqual( {
			id: 42,
			name: 'data.json',
			type: 'application/json',
			size: 12,
		} );
		expect( result.current.error ).toBeNull();
	} );

	it( 'exposes error and null result on failure', async () => {
		restClient.postMultipart.mockRejectedValue( {
			code: 'invalid_type',
			message: 'nope',
			status: 400,
		} );
		const { result } = renderHook( () => useFileUpload() );
		const file = new File( [ 'x' ], 'bad.txt', { type: 'text/plain' } );

		await act( async () => {
			await result.current.upload( file );
		} );

		expect( result.current.error ).toEqual( {
			code: 'invalid_type',
			message: 'nope',
			status: 400,
		} );
		expect( result.current.result ).toBeNull();
	} );

	it( 'reset() clears result and error', async () => {
		restClient.postMultipart.mockResolvedValue( {
			id: 1,
			name: 'a',
			type: 'application/json',
			size: 1,
		} );
		const { result } = renderHook( () => useFileUpload() );
		const file = new File( [ 'x' ], 'a', { type: 'application/json' } );

		await act( async () => {
			await result.current.upload( file );
		} );
		expect( result.current.result ).not.toBeNull();

		act( () => {
			result.current.reset();
		} );

		expect( result.current.result ).toBeNull();
		expect( result.current.error ).toBeNull();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useFileUpload 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/useFileUpload.js`**

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useFileUpload() {
	const [ result, setResult ] = useState( null );
	const [ isUploading, setIsUploading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const upload = useCallback( async ( file ) => {
		setIsUploading( true );
		setError( null );
		try {
			const formData = new FormData();
			formData.append( 'file', file );
			const response = await restClient.postMultipart(
				'files',
				formData
			);
			if ( cancelledRef.current ) {
				return;
			}
			setResult( response );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setResult( null );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsUploading( false );
			}
		}
	}, [] );

	const reset = useCallback( () => {
		setResult( null );
		setError( null );
	}, [] );

	return { result, isUploading, error, upload, reset };
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useFileUpload 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~103 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add useFileUpload hook

Hook that builds a FormData with a single "file" field and POSTs it
to /files via restClient.postMultipart. Returns {result, isUploading,
error, upload, reset}. reset() clears local state without calling
DELETE — the consumer fires DELETE separately if the file has already
been persisted server-side. Cancellation flag prevents stale state
writes after unmount.
```

```bash
git add assets/admin/js/shared/useFileUpload.js assets/admin/js/__tests__/useFileUpload.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: `useDetectRecordPath` hook — TDD

Lazy POST to `detect-record-path`. Same pattern as `usePreviewRecords`; smaller surface.

**Files:**
- Create: `assets/admin/js/shared/useDetectRecordPath.js`
- Create: `assets/admin/js/__tests__/useDetectRecordPath.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useDetectRecordPath.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useDetectRecordPath } from '../shared/useDetectRecordPath.js';

describe( 'useDetectRecordPath', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle', () => {
		const { result } = renderHook( () => useDetectRecordPath() );
		expect( result.current.detected ).toBe( '' );
		expect( result.current.isDetecting ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs and stores the detected path string', async () => {
		restClient.post.mockResolvedValue( { path: 'products.product' } );
		const { result } = renderHook( () => useDetectRecordPath() );

		act( () => {
			result.current.run( {
				type: 'file',
				config: { file_id: 9 },
			} );
		} );

		await waitFor( () =>
			expect( result.current.isDetecting ).toBe( false )
		);

		expect( restClient.post ).toHaveBeenCalledWith(
			'detect-record-path',
			{ type: 'file', config: { file_id: 9 } }
		);
		expect( result.current.detected ).toBe( 'products.product' );
		expect( result.current.error ).toBeNull();
	} );

	it( 'tolerates a bare-string response shape', async () => {
		restClient.post.mockResolvedValue( 'data.items' );
		const { result } = renderHook( () => useDetectRecordPath() );

		await act( async () => {
			await result.current.run( {
				type: 'file',
				config: { file_id: 1 },
			} );
		} );

		expect( result.current.detected ).toBe( 'data.items' );
	} );

	it( 'leaves detected empty and stores error on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'not_found',
			message: 'gone',
			status: 404,
		} );
		const { result } = renderHook( () => useDetectRecordPath() );

		await act( async () => {
			await result.current.run( {
				type: 'file',
				config: { file_id: 1 },
			} );
		} );

		expect( result.current.detected ).toBe( '' );
		expect( result.current.error ).toEqual( {
			code: 'not_found',
			message: 'gone',
			status: 404,
		} );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useDetectRecordPath 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/useDetectRecordPath.js`**

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useDetectRecordPath() {
	const [ detected, setDetected ] = useState( '' );
	const [ isDetecting, setIsDetecting ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( { type, config } ) => {
		setIsDetecting( true );
		setError( null );
		try {
			const response = await restClient.post( 'detect-record-path', {
				type,
				config,
			} );
			if ( cancelledRef.current ) {
				return;
			}
			const path =
				typeof response === 'string'
					? response
					: typeof response?.path === 'string'
						? response.path
						: '';
			setDetected( path );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setDetected( '' );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsDetecting( false );
			}
		}
	}, [] );

	return { detected, isDetecting, error, run };
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useDetectRecordPath 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~107 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add useDetectRecordPath hook

Lazy hook that POSTs to /detect-record-path with {type, config} and
stores the suggested record path. Tolerates both response shapes the
endpoint can return (bare-string vs {path: string}) so callers don't
need to know. Same cancellation pattern as usePreviewRecords.
```

```bash
git add assets/admin/js/shared/useDetectRecordPath.js assets/admin/js/__tests__/useDetectRecordPath.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: Extend `useCreateImport` — TDD

Add `updateSourceConfig(partial)` merge setter. Make `setSourceType` reset sibling sourceConfig fields. Extend `saveAsDraft` to POST `source_config`.

**Files:**
- Modify: `assets/admin/js/create-import/hooks/useCreateImport.js`
- Modify: `assets/admin/js/__tests__/useCreateImport.test.js`

- [ ] **Step 1: Add failing tests inside the existing `describe( 'useCreateImport', ... )` block**

Append to `assets/admin/js/__tests__/useCreateImport.test.js`:

```js
it( 'updateSourceConfig merges partials into sourceConfig', () => {
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setSourceType( 'api' ) );
	act( () =>
		result.current.updateSourceConfig( {
			url: 'https://example.com',
			method: 'GET',
		} )
	);

	expect( result.current.sourceConfig ).toEqual( {
		type: 'api',
		url: 'https://example.com',
		method: 'GET',
	} );

	act( () =>
		result.current.updateSourceConfig( { method: 'POST', body: '{}' } )
	);

	expect( result.current.sourceConfig ).toEqual( {
		type: 'api',
		url: 'https://example.com',
		method: 'POST',
		body: '{}',
	} );
} );

it( 'setSourceType resets sibling sourceConfig fields', () => {
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setSourceType( 'api' ) );
	act( () =>
		result.current.updateSourceConfig( { url: 'https://x', body: '{}' } )
	);

	expect( result.current.sourceConfig ).toEqual( {
		type: 'api',
		url: 'https://x',
		body: '{}',
	} );

	act( () => result.current.setSourceType( 'file' ) );

	expect( result.current.sourceConfig ).toEqual( { type: 'file' } );
} );

it( 'saveAsDraft includes source_config in the payload', async () => {
	restClient.post.mockResolvedValue( { id: 'imp-new' } );
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setName( 'P' ) );
	act( () => result.current.setSourceType( 'api' ) );
	act( () =>
		result.current.updateSourceConfig( {
			url: 'https://x',
			method: 'GET',
			headers: { Authorization: 'Bearer abc' },
			body: '',
		} )
	);
	act( () => result.current.setDestinationType( 'post' ) );

	await act( async () => {
		await result.current.saveAsDraft();
	} );

	expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
		name: 'P',
		description: '',
		status: 'draft',
		source_type: 'api',
		source_config: {
			type: 'api',
			url: 'https://x',
			method: 'GET',
			headers: { Authorization: 'Bearer abc' },
			body: '',
		},
		entity_type: 'post',
		post_type: '',
		settings: {},
	} );
} );
```

Also update the **existing** three `saveAsDraft POSTs to importers...` / `saveAsDraft sends source_type...` / `saveAsDraft sends settings.taxonomy...` / `saveAsDraft defaults entity_type...` tests so their `toHaveBeenCalledWith` arguments include `source_config: { type: '' | 'api' }` matching the new payload shape. Specifically:

For the "POSTs to importers and resolves with the new id" test (the very first saveAsDraft test), update the expected payload to:

```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Products',
	description: 'Legacy API products',
	status: 'draft',
	source_type: '',
	source_config: { type: '' },
	entity_type: 'post',
	post_type: '',
	settings: {},
} );
```

For "saveAsDraft sends source_type + entity_type + post_type for post destinations":

```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Products',
	description: '',
	status: 'draft',
	source_type: 'api',
	source_config: { type: 'api' },
	entity_type: 'post',
	post_type: 'page',
	settings: {},
} );
```

For "saveAsDraft sends settings.taxonomy for term destinations":

```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Genres',
	description: '',
	status: 'draft',
	source_type: 'api',
	source_config: { type: 'api' },
	entity_type: 'term',
	post_type: '',
	settings: { taxonomy: 'category' },
} );
```

For "saveAsDraft defaults entity_type to 'post' when destinationType is empty":

```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'X',
	description: '',
	status: 'draft',
	source_type: '',
	source_config: { type: '' },
	entity_type: 'post',
	post_type: '',
	settings: {},
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -15`
Expected: the 3 new tests fail (`updateSourceConfig is not a function`, then the reset-on-setSourceType fails because the current implementation merges instead of replaces); the 4 modified tests fail because `source_config` isn't in the payload yet.

- [ ] **Step 3: Implement the hook changes in `assets/admin/js/create-import/hooks/useCreateImport.js`**

Replace the `setSourceType` definition (currently `setSourceConfig((prev) => ({...prev, type}))`) with a reset:

```js
const setSourceType = useCallback( ( type ) => {
	setSourceConfig( { type } );
}, [] );
```

Add an `updateSourceConfig` merge setter immediately after `setSourceType`:

```js
const updateSourceConfig = useCallback( ( partial ) => {
	setSourceConfig( ( prev ) => ( { ...prev, ...partial } ) );
}, [] );
```

Extend the `saveAsDraft` payload to include `source_config`. Inside the `try` block, before `restClient.post`, change the `payload` const to:

```js
const payload = {
	name,
	description,
	status: 'draft',
	source_type: sourceConfig.type || '',
	source_config: sourceConfig,
	entity_type: entityType,
	post_type: 'post' === entityType ? postType || '' : '',
	settings: 'term' === entityType && taxonomy ? { taxonomy } : {},
};
```

Add `updateSourceConfig` to the returned object:

```js
return {
	name,
	description,
	currentStep,
	status,
	isSaving,
	error,
	sourceConfig,
	destinationType,
	postType,
	taxonomy,
	setName,
	setDescription,
	goToStep,
	setSourceType,
	updateSourceConfig,
	setDestinationType,
	setPostType,
	setTaxonomy,
	saveAsDraft,
};
```

- [ ] **Step 4: Run to verify the tests pass**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -10`
Expected: all useCreateImport tests pass (10 → 13).

- [ ] **Step 5: Run the full Jest suite**

Run: `nvm use 20 && npm test 2>&1 | tail -10`
Expected: ~110 passed (~107 + 3 new). **NOTE:** Some `CreateImportPage.test.jsx` tests may now break because their saveAsDraft assertions expect the old payload shape — that's expected red, fixed in **Task 11**. If you see CreateImportPage failures, leave them; Task 11 rewrites them.

- [ ] **Step 6: Lint**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add updateSourceConfig merge setter + extend payload

Adds updateSourceConfig(partial) that functional-setter-merges into
sourceConfig — Step 2 variants will call it to set url / method /
headers / body / file_id without needing per-field setters. Changes
setSourceType to fully replace sourceConfig with {type} so toggling
source type doesn't leave stale fields from the previous variant.
saveAsDraft now sends the full source_config object alongside
source_type so the importer row preserves the user's config.
```

```bash
git add assets/admin/js/create-import/hooks/useCreateImport.js assets/admin/js/__tests__/useCreateImport.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: `HeadersEditor` component — TDD

Controlled list of `{key, value}` rows with Add / Remove. Used inside `ApiSourceConfig`.

**Files:**
- Create: `assets/admin/js/create-import/components/HeadersEditor.jsx`
- Create: `assets/admin/js/__tests__/HeadersEditor.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/HeadersEditor.test.jsx`:

```jsx
import { render, screen, fireEvent } from '@testing-library/react';
import { HeadersEditor } from '../create-import/components/HeadersEditor.jsx';

describe( 'HeadersEditor', () => {
	it( 'renders existing rows', () => {
		render(
			<HeadersEditor
				value={ [
					{ key: 'Authorization', value: 'Bearer abc' },
					{ key: 'X-Trace', value: '42' },
				] }
				onChange={ () => {} }
			/>
		);
		expect( screen.getByDisplayValue( 'Authorization' ) ).toBeInTheDocument();
		expect( screen.getByDisplayValue( 'Bearer abc' ) ).toBeInTheDocument();
		expect( screen.getByDisplayValue( 'X-Trace' ) ).toBeInTheDocument();
		expect( screen.getByDisplayValue( '42' ) ).toBeInTheDocument();
	} );

	it( 'Add header appends a blank row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [ { key: 'A', value: '1' } ] }
				onChange={ onChange }
			/>
		);
		fireEvent.click( screen.getByRole( 'button', { name: /add header/i } ) );
		expect( onChange ).toHaveBeenCalledWith( [
			{ key: 'A', value: '1' },
			{ key: '', value: '' },
		] );
	} );

	it( 'editing key fires onChange with updated row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [ { key: 'A', value: '1' } ] }
				onChange={ onChange }
			/>
		);
		fireEvent.change( screen.getByDisplayValue( 'A' ), {
			target: { value: 'Authorization' },
		} );
		expect( onChange ).toHaveBeenCalledWith( [
			{ key: 'Authorization', value: '1' },
		] );
	} );

	it( 'editing value fires onChange with updated row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [ { key: 'A', value: '1' } ] }
				onChange={ onChange }
			/>
		);
		fireEvent.change( screen.getByDisplayValue( '1' ), {
			target: { value: '2' },
		} );
		expect( onChange ).toHaveBeenCalledWith( [
			{ key: 'A', value: '2' },
		] );
	} );

	it( 'Remove fires onChange dropping the row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [
					{ key: 'A', value: '1' },
					{ key: 'B', value: '2' },
				] }
				onChange={ onChange }
			/>
		);
		const removeButtons = screen.getAllByRole( 'button', {
			name: /remove header/i,
		} );
		fireEvent.click( removeButtons[ 0 ] );
		expect( onChange ).toHaveBeenCalledWith( [
			{ key: 'B', value: '2' },
		] );
	} );

	it( 'renders Add header even when value is empty', () => {
		render( <HeadersEditor value={ [] } onChange={ () => {} } /> );
		expect(
			screen.getByRole( 'button', { name: /add header/i } )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- HeadersEditor 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/HeadersEditor.jsx`**

```jsx
import { __ } from '@wordpress/i18n';

export function HeadersEditor( { value, onChange } ) {
	const rows = Array.isArray( value ) ? value : [];

	const updateRow = ( index, patch ) => {
		const next = rows.map( ( row, i ) =>
			i === index ? { ...row, ...patch } : row
		);
		onChange( next );
	};

	const removeRow = ( index ) => {
		onChange( rows.filter( ( _, i ) => i !== index ) );
	};

	const addRow = () => {
		onChange( [ ...rows, { key: '', value: '' } ] );
	};

	return (
		<div className="mt-4">
			<div className="mb-1 text-sm font-medium text-gray-700">
				{ __( 'Headers', 'flux-importer' ) }
			</div>
			<ul className="space-y-2">
				{ rows.map( ( row, index ) => (
					<li
						key={ index }
						className="flex items-center gap-2"
					>
						<input
							type="text"
							value={ row.key }
							onChange={ ( e ) =>
								updateRow( index, { key: e.target.value } )
							}
							placeholder={ __( 'Header name', 'flux-importer' ) }
							className="flex-1 rounded border border-gray-300 px-3 py-2"
							aria-label={ __( 'Header name', 'flux-importer' ) }
						/>
						<input
							type="text"
							value={ row.value }
							onChange={ ( e ) =>
								updateRow( index, { value: e.target.value } )
							}
							placeholder={ __( 'Header value', 'flux-importer' ) }
							className="flex-1 rounded border border-gray-300 px-3 py-2"
							aria-label={ __( 'Header value', 'flux-importer' ) }
						/>
						<button
							type="button"
							onClick={ () => removeRow( index ) }
							className="rounded border border-red-300 px-3 py-2 text-red-700 hover:bg-red-50"
						>
							{ __( 'Remove header', 'flux-importer' ) }
						</button>
					</li>
				) ) }
			</ul>
			<button
				type="button"
				onClick={ addRow }
				className="mt-2 rounded border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50"
			>
				{ __( 'Add header', 'flux-importer' ) }
			</button>
		</div>
	);
}
```

The `aria-label` on each `<input>` satisfies `jsx-a11y/control-has-associated-label`. The `key={index}` on each row is acceptable because the array is short and rows don't reorder.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- HeadersEditor 2>&1 | tail -10`
Expected: `Tests: 6 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~116 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add HeadersEditor component

Controlled add/remove/edit rows of {key, value} pairs. Used by
ApiSourceConfig. Stored as an array in state because the user can
add empty rows mid-edit; ApiSourceConfig converts the array to a
record map before sending to the source layer.
```

```bash
git add assets/admin/js/create-import/components/HeadersEditor.jsx assets/admin/js/__tests__/HeadersEditor.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: `RecordPreview` component — TDD

Renders `{records, isLoading, error}` as loading / alert / "Found N records" + first-record JSON.

**Files:**
- Create: `assets/admin/js/create-import/components/RecordPreview.jsx`
- Create: `assets/admin/js/__tests__/RecordPreview.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/RecordPreview.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { RecordPreview } from '../create-import/components/RecordPreview.jsx';

describe( 'RecordPreview', () => {
	it( 'shows the empty hint when no records and no loading / error', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ false }
			/>
		);
		expect(
			screen.getByText( /click to fetch a sample/i )
		).toBeInTheDocument();
	} );

	it( 'shows the loading state', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ true }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /fetching/i ) ).toBeInTheDocument();
	} );

	it( 'shows the error alert', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ false }
				error={ { message: 'nope' } }
				hasRun={ true }
			/>
		);
		const alert = screen.getByRole( 'alert' );
		expect( alert ).toHaveTextContent( /nope/i );
	} );

	it( 'shows the result count and first record JSON when populated', () => {
		render(
			<RecordPreview
				records={ [
					{ id: 1, title: 'A' },
					{ id: 2, title: 'B' },
				] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /found 2 records/i ) ).toBeInTheDocument();
		const pre = screen.getByTestId( 'record-preview-json' );
		expect( pre.textContent ).toContain( '"title": "A"' );
	} );

	it( 'shows "Found 0 records" when run returned an empty array', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /found 0 records/i ) ).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- RecordPreview 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/RecordPreview.jsx`**

```jsx
import { __, sprintf } from '@wordpress/i18n';

export function RecordPreview( { records, isLoading, error, hasRun } ) {
	if ( error ) {
		return (
			<div
				role="alert"
				className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ error.message || __( 'Request failed.', 'flux-importer' ) }
			</div>
		);
	}

	if ( isLoading ) {
		return (
			<p className="mt-4 text-sm text-gray-600">
				{ __( 'Fetching sample…', 'flux-importer' ) }
			</p>
		);
	}

	if ( ! hasRun ) {
		return (
			<p className="mt-4 text-sm text-gray-500">
				{ __( 'Click to fetch a sample.', 'flux-importer' ) }
			</p>
		);
	}

	const count = records.length;
	const countLabel = sprintf(
		// translators: %d: number of records returned by the preview endpoint.
		__( 'Found %d records', 'flux-importer' ),
		count
	);

	return (
		<div className="mt-4">
			<p className="text-sm font-medium text-gray-700">{ countLabel }</p>
			{ count > 0 && (
				<pre
					data-testid="record-preview-json"
					className="mt-2 overflow-auto rounded border border-gray-200 bg-gray-50 p-3 text-xs"
				>
					{ JSON.stringify( records[ 0 ], null, 2 ) }
				</pre>
			) }
		</div>
	);
}
```

The translators comment is a real JS line comment inside `sprintf()` directly above the `__()` call — Slice H's lint required this exact placement.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- RecordPreview 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~121 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add RecordPreview component

Renders the inline result panel for Test connection / Preview
buttons. Four states: empty (before any run), loading (spinner
text), error (role=alert), or "Found N records" + first record
JSON in a pre. Shared by ApiSourceConfig and FileSourceConfig.
```

```bash
git add assets/admin/js/create-import/components/RecordPreview.jsx assets/admin/js/__tests__/RecordPreview.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: `ApiSourceConfig` component — TDD

URL / method / headers (via `HeadersEditor`) / body + "Test connection" button. Converts headers array to record map before calling `usePreviewRecords.run`.

**Files:**
- Create: `assets/admin/js/create-import/components/ApiSourceConfig.jsx`
- Create: `assets/admin/js/__tests__/ApiSourceConfig.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/ApiSourceConfig.test.jsx`:

```jsx
jest.mock( '../shared/usePreviewRecords.js', () => ( {
	__esModule: true,
	usePreviewRecords: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';
import { ApiSourceConfig } from '../create-import/components/ApiSourceConfig.jsx';

describe( 'ApiSourceConfig', () => {
	let runMock;

	beforeEach( () => {
		runMock = jest.fn();
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: null,
			run: runMock,
		} );
	} );

	const renderIt = ( sourceConfig, update = jest.fn() ) =>
		render(
			<ApiSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ update }
			/>
		);

	it( 'renders URL / method / body inputs prefilled from sourceConfig', () => {
		renderIt( {
			type: 'api',
			url: 'https://example.com',
			method: 'POST',
			body: '{"q":1}',
			headers: [],
		} );

		expect( screen.getByLabelText( /url/i ) ).toHaveValue(
			'https://example.com'
		);
		expect( screen.getByLabelText( /method/i ) ).toHaveValue( 'POST' );
		expect( screen.getByLabelText( /body/i ) ).toHaveValue( '{"q":1}' );
	} );

	it( 'typing URL fires updateSourceConfig({url})', () => {
		const update = jest.fn();
		renderIt( { type: 'api' }, update );

		fireEvent.change( screen.getByLabelText( /url/i ), {
			target: { value: 'https://x' },
		} );

		expect( update ).toHaveBeenCalledWith( { url: 'https://x' } );
	} );

	it( 'changing method fires updateSourceConfig({method})', () => {
		const update = jest.fn();
		renderIt( { type: 'api', method: 'GET' }, update );

		fireEvent.change( screen.getByLabelText( /method/i ), {
			target: { value: 'POST' },
		} );

		expect( update ).toHaveBeenCalledWith( { method: 'POST' } );
	} );

	it( 'body textarea is disabled when method is GET', () => {
		renderIt( { type: 'api', method: 'GET' } );
		expect( screen.getByLabelText( /body/i ) ).toBeDisabled();
	} );

	it( 'body textarea is enabled when method is POST', () => {
		renderIt( { type: 'api', method: 'POST' } );
		expect( screen.getByLabelText( /body/i ) ).not.toBeDisabled();
	} );

	it( 'editing headers fires updateSourceConfig({headers})', () => {
		const update = jest.fn();
		renderIt(
			{
				type: 'api',
				headers: [ { key: 'A', value: '1' } ],
			},
			update
		);

		fireEvent.click(
			screen.getByRole( 'button', { name: /add header/i } )
		);
		expect( update ).toHaveBeenCalledWith( {
			headers: [
				{ key: 'A', value: '1' },
				{ key: '', value: '' },
			],
		} );
	} );

	it( 'Test connection button calls run() with headers as record map', () => {
		renderIt( {
			type: 'api',
			url: 'https://x',
			method: 'GET',
			headers: [
				{ key: 'Authorization', value: 'Bearer abc' },
				{ key: '', value: '' },
				{ key: 'X-Trace', value: '42' },
			],
			body: '',
		} );

		fireEvent.click(
			screen.getByRole( 'button', { name: /test connection/i } )
		);

		expect( runMock ).toHaveBeenCalledWith( {
			type: 'api',
			config: {
				url: 'https://x',
				method: 'GET',
				headers: {
					Authorization: 'Bearer abc',
					'X-Trace': '42',
				},
				body: '',
			},
			limit: 3,
		} );
	} );

	it( 'Test connection button is disabled while preview is loading', () => {
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: true,
			error: null,
			run: runMock,
		} );
		renderIt( { type: 'api', url: 'https://x', method: 'GET' } );
		expect(
			screen.getByRole( 'button', { name: /test connection/i } )
		).toBeDisabled();
	} );

	it( 'renders the RecordPreview area with the hook state', () => {
		usePreviewRecords.mockReturnValue( {
			records: [ { id: 1, title: 'A' } ],
			isLoading: false,
			error: null,
			run: runMock,
		} );
		renderIt( { type: 'api', url: 'https://x', method: 'GET' } );

		fireEvent.click(
			screen.getByRole( 'button', { name: /test connection/i } )
		);
		expect( screen.getByText( /found 1 records/i ) ).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- ApiSourceConfig 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/ApiSourceConfig.jsx`**

```jsx
import { useId, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { HeadersEditor } from './HeadersEditor.jsx';
import { RecordPreview } from './RecordPreview.jsx';
import { usePreviewRecords } from '../../shared/usePreviewRecords.js';

const METHODS = [ 'GET', 'POST' ];

function headersArrayToMap( arr ) {
	return Object.fromEntries(
		( Array.isArray( arr ) ? arr : [] )
			.filter( ( h ) => h.key && h.key.trim() !== '' )
			.map( ( h ) => [ h.key, h.value ] )
	);
}

export function ApiSourceConfig( { sourceConfig, updateSourceConfig } ) {
	const urlId = useId();
	const methodId = useId();
	const bodyId = useId();
	const { records, isLoading, error, run } = usePreviewRecords();
	const [ hasRun, setHasRun ] = useState( false );

	const url = sourceConfig.url ?? '';
	const method = sourceConfig.method ?? 'GET';
	const body = sourceConfig.body ?? '';
	const headers = Array.isArray( sourceConfig.headers )
		? sourceConfig.headers
		: [];

	const handleTest = () => {
		setHasRun( true );
		run( {
			type: 'api',
			config: {
				url,
				method,
				headers: headersArrayToMap( headers ),
				body,
			},
			limit: 3,
		} );
	};

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure API source', 'flux-importer' ) }
			</h2>

			<div className="mt-4">
				<label
					htmlFor={ urlId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'URL', 'flux-importer' ) }
				</label>
				<input
					id={ urlId }
					type="url"
					value={ url }
					onChange={ ( e ) =>
						updateSourceConfig( { url: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				/>
			</div>

			<div className="mt-4">
				<label
					htmlFor={ methodId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'Method', 'flux-importer' ) }
				</label>
				<select
					id={ methodId }
					value={ method }
					onChange={ ( e ) =>
						updateSourceConfig( { method: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					{ METHODS.map( ( m ) => (
						<option key={ m } value={ m }>
							{ m }
						</option>
					) ) }
				</select>
			</div>

			<HeadersEditor
				value={ headers }
				onChange={ ( next ) => updateSourceConfig( { headers: next } ) }
			/>

			<div className="mt-4">
				<label
					htmlFor={ bodyId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'Body', 'flux-importer' ) }
				</label>
				<textarea
					id={ bodyId }
					value={ body }
					onChange={ ( e ) =>
						updateSourceConfig( { body: e.target.value } )
					}
					disabled={ method === 'GET' }
					rows={ 4 }
					className="block w-full rounded border border-gray-300 px-3 py-2 font-mono text-sm disabled:bg-gray-100 disabled:opacity-50"
				/>
			</div>

			<div className="mt-4">
				<button
					type="button"
					onClick={ handleTest }
					disabled={ isLoading }
					className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700 disabled:opacity-50"
				>
					{ __( 'Test connection', 'flux-importer' ) }
				</button>
			</div>

			<RecordPreview
				records={ records }
				isLoading={ isLoading }
				error={ error }
				hasRun={ hasRun }
			/>
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- ApiSourceConfig 2>&1 | tail -10`
Expected: `Tests: 9 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~130 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add ApiSourceConfig component

Form for the API source variant: URL / method / headers (via
HeadersEditor) / body textarea. Body is disabled when method is GET.
"Test connection" button converts the headers array to a record map
at the wizard boundary and calls usePreviewRecords.run with the full
config. Result renders in the shared RecordPreview area below.
```

```bash
git add assets/admin/js/create-import/components/ApiSourceConfig.jsx assets/admin/js/__tests__/ApiSourceConfig.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 9: `FileSourceConfig` component — TDD

Dropzone + summary card + Remove + "Preview" button. Auto-detects record path on upload (silent).

**Files:**
- Create: `assets/admin/js/create-import/components/FileSourceConfig.jsx`
- Create: `assets/admin/js/__tests__/FileSourceConfig.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/FileSourceConfig.test.jsx`:

```jsx
jest.mock( '../shared/useFileUpload.js', () => ( {
	__esModule: true,
	useFileUpload: jest.fn(),
} ) );
jest.mock( '../shared/usePreviewRecords.js', () => ( {
	__esModule: true,
	usePreviewRecords: jest.fn(),
} ) );
jest.mock( '../shared/useDetectRecordPath.js', () => ( {
	__esModule: true,
	useDetectRecordPath: jest.fn(),
} ) );
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		delete: jest.fn(),
	},
} ) );

import { render, screen, fireEvent, act, waitFor } from '@testing-library/react';
import { useFileUpload } from '../shared/useFileUpload.js';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';
import { useDetectRecordPath } from '../shared/useDetectRecordPath.js';
import { restClient } from '../shared/restClient.js';
import { FileSourceConfig } from '../create-import/components/FileSourceConfig.jsx';

describe( 'FileSourceConfig', () => {
	let uploadMock;
	let resetMock;
	let runPreviewMock;
	let runDetectMock;

	beforeEach( () => {
		uploadMock = jest.fn();
		resetMock = jest.fn();
		runPreviewMock = jest.fn();
		runDetectMock = jest.fn();
		restClient.delete.mockReset();

		useFileUpload.mockReturnValue( {
			result: null,
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		useDetectRecordPath.mockReturnValue( {
			detected: '',
			isDetecting: false,
			error: null,
			run: runDetectMock,
		} );
	} );

	const renderIt = ( sourceConfig = { type: 'file' }, update = jest.fn() ) =>
		render(
			<FileSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ update }
			/>
		);

	it( 'renders the dropzone when no file uploaded', () => {
		renderIt();
		expect(
			screen.getByText( /drag a file/i )
		).toBeInTheDocument();
	} );

	it( 'selecting a file via input invokes upload()', async () => {
		renderIt();
		const file = new File( [ '{}' ], 'data.json', {
			type: 'application/json',
		} );
		const input = screen.getByLabelText( /upload file/i );
		await act( async () => {
			fireEvent.change( input, { target: { files: [ file ] } } );
		} );
		expect( uploadMock ).toHaveBeenCalledWith( file );
	} );

	it( 'after upload resolves, updateSourceConfig stores file_id + file_type', async () => {
		const update = jest.fn();
		useFileUpload.mockReturnValue( {
			result: {
				id: 42,
				name: 'data.json',
				type: 'application/json',
				size: 12,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );

		renderIt( { type: 'file' }, update );

		await waitFor( () =>
			expect( update ).toHaveBeenCalledWith( {
				file_id: 42,
				file_type: 'json',
			} )
		);
	} );

	it( 'after upload resolves, useDetectRecordPath.run fires', async () => {
		useFileUpload.mockReturnValue( {
			result: {
				id: 42,
				name: 'data.xml',
				type: 'application/xml',
				size: 12,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );

		renderIt( { type: 'file' } );

		await waitFor( () =>
			expect( runDetectMock ).toHaveBeenCalledWith( {
				type: 'file',
				config: { file_id: 42, file_type: 'xml' },
			} )
		);
	} );

	it( 'when detect resolves, updateSourceConfig stores element_path (xml)', async () => {
		const update = jest.fn();
		useFileUpload.mockReturnValue( {
			result: { id: 1, name: 'a.xml', type: 'application/xml', size: 1 },
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		useDetectRecordPath.mockReturnValue( {
			detected: 'product',
			isDetecting: false,
			error: null,
			run: runDetectMock,
		} );

		renderIt( { type: 'file', file_id: 1, file_type: 'xml' }, update );

		await waitFor( () =>
			expect( update ).toHaveBeenCalledWith( { element_path: 'product' } )
		);
	} );

	it( 'when detect resolves, updateSourceConfig stores data_path (json)', async () => {
		const update = jest.fn();
		useFileUpload.mockReturnValue( {
			result: { id: 1, name: 'a.json', type: 'application/json', size: 1 },
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		useDetectRecordPath.mockReturnValue( {
			detected: 'data.items',
			isDetecting: false,
			error: null,
			run: runDetectMock,
		} );

		renderIt( { type: 'file', file_id: 1, file_type: 'json' }, update );

		await waitFor( () =>
			expect( update ).toHaveBeenCalledWith( { data_path: 'data.items' } )
		);
	} );

	it( 'shows the file summary card when sourceConfig.file_id is set', () => {
		useFileUpload.mockReturnValue( {
			result: { id: 42, name: 'data.json', type: 'application/json', size: 1234 },
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt( { type: 'file', file_id: 42, file_type: 'json' } );

		expect( screen.getByText( 'data.json' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /^remove$/i } )
		).toBeInTheDocument();
	} );

	it( 'Remove button DELETEs the file and clears sourceConfig keys', async () => {
		const update = jest.fn();
		restClient.delete.mockResolvedValue( { success: true } );
		useFileUpload.mockReturnValue( {
			result: { id: 42, name: 'data.json', type: 'application/json', size: 1 },
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt(
			{
				type: 'file',
				file_id: 42,
				file_type: 'json',
				data_path: 'x',
			},
			update
		);

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: /^remove$/i } )
			);
		} );

		expect( restClient.delete ).toHaveBeenCalledWith( 'files/42' );
		expect( resetMock ).toHaveBeenCalled();
		expect( update ).toHaveBeenCalledWith( {
			file_id: undefined,
			file_type: undefined,
			data_path: undefined,
			element_path: undefined,
		} );
	} );

	it( 'Preview button calls usePreviewRecords.run with file config', () => {
		useFileUpload.mockReturnValue( {
			result: { id: 42, name: 'data.json', type: 'application/json', size: 1 },
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt( {
			type: 'file',
			file_id: 42,
			file_type: 'json',
			data_path: 'data.items',
		} );

		fireEvent.click( screen.getByRole( 'button', { name: /^preview$/i } ) );

		expect( runPreviewMock ).toHaveBeenCalledWith( {
			type: 'file',
			config: {
				type: 'file',
				file_id: 42,
				file_type: 'json',
				data_path: 'data.items',
			},
			limit: 3,
		} );
	} );

	it( 'shows upload error in alert', () => {
		useFileUpload.mockReturnValue( {
			result: null,
			isUploading: false,
			error: { message: 'too big' },
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /too big/i );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- FileSourceConfig 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/FileSourceConfig.jsx`**

```jsx
import { useEffect, useId, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { RecordPreview } from './RecordPreview.jsx';
import { useFileUpload } from '../../shared/useFileUpload.js';
import { usePreviewRecords } from '../../shared/usePreviewRecords.js';
import { useDetectRecordPath } from '../../shared/useDetectRecordPath.js';
import { restClient } from '../../shared/restClient.js';

function extensionFor( name ) {
	const ext = ( name || '' ).split( '.' ).pop()?.toLowerCase();
	if ( ext === 'json' || ext === 'xml' || ext === 'csv' ) {
		return ext;
	}
	return '';
}

function pathKeyFor( fileType ) {
	if ( fileType === 'xml' ) {
		return 'element_path';
	}
	return 'data_path';
}

export function FileSourceConfig( { sourceConfig, updateSourceConfig } ) {
	const inputId = useId();
	const upload = useFileUpload();
	const preview = usePreviewRecords();
	const detect = useDetectRecordPath();
	const lastDetectedRef = useRef( '' );
	const lastResultIdRef = useRef( null );

	const fileId = sourceConfig.file_id ?? null;
	const fileType = sourceConfig.file_type ?? '';

	// When upload resolves, write file_id + file_type into sourceConfig and trigger detect.
	useEffect( () => {
		if ( upload.result && upload.result.id !== lastResultIdRef.current ) {
			lastResultIdRef.current = upload.result.id;
			const ext = extensionFor( upload.result.name );
			updateSourceConfig( {
				file_id: upload.result.id,
				file_type: ext,
			} );
			detect.run( {
				type: 'file',
				config: { file_id: upload.result.id, file_type: ext },
			} );
		}
	}, [ upload.result, updateSourceConfig, detect ] );

	// When detect resolves with a non-empty path, store it under the right key.
	useEffect( () => {
		if ( detect.detected && detect.detected !== lastDetectedRef.current ) {
			lastDetectedRef.current = detect.detected;
			updateSourceConfig( {
				[ pathKeyFor( fileType ) ]: detect.detected,
			} );
		}
	}, [ detect.detected, fileType, updateSourceConfig ] );

	const handleFileChange = ( e ) => {
		const file = e.target.files?.[ 0 ];
		if ( file ) {
			upload.upload( file );
		}
	};

	const handleRemove = async () => {
		if ( fileId ) {
			try {
				await restClient.delete( `files/${ fileId }` );
			} catch ( err ) {
				// non-fatal — backend may have already lost the row.
			}
		}
		upload.reset();
		lastResultIdRef.current = null;
		lastDetectedRef.current = '';
		updateSourceConfig( {
			file_id: undefined,
			file_type: undefined,
			data_path: undefined,
			element_path: undefined,
		} );
	};

	const handlePreview = () => {
		preview.run( {
			type: 'file',
			config: sourceConfig,
			limit: 3,
		} );
	};

	const hasFile = !! fileId;

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure file source', 'flux-importer' ) }
			</h2>

			{ ! hasFile && (
				<div className="mt-4 rounded border-2 border-dashed border-gray-300 p-6 text-center">
					<label
						htmlFor={ inputId }
						className="mb-2 block text-sm font-medium text-gray-700"
					>
						{ __( 'Upload file', 'flux-importer' ) }
					</label>
					<p className="mb-2 text-sm text-gray-600">
						{ __(
							'Drag a file here or click to select.',
							'flux-importer'
						) }
					</p>
					<input
						id={ inputId }
						type="file"
						accept=".json,.xml,.csv"
						onChange={ handleFileChange }
						disabled={ upload.isUploading }
						className="block w-full text-sm"
					/>
					{ upload.isUploading && (
						<p className="mt-2 text-sm text-gray-600">
							{ __( 'Uploading…', 'flux-importer' ) }
						</p>
					) }
				</div>
			) }

			{ upload.error && (
				<div
					role="alert"
					className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ upload.error.message ||
						__( 'Upload failed.', 'flux-importer' ) }
				</div>
			) }

			{ hasFile && upload.result && (
				<div className="mt-4 rounded border border-gray-200 bg-gray-50 p-3">
					<p className="font-medium">{ upload.result.name }</p>
					<p className="text-sm text-gray-600">
						{ sprintf(
							// translators: 1: file size in bytes, 2: file MIME type.
							__( '%1$d bytes · %2$s', 'flux-importer' ),
							upload.result.size,
							upload.result.type
						) }
					</p>
					<button
						type="button"
						onClick={ handleRemove }
						className="mt-2 rounded border border-red-300 px-3 py-1 text-sm text-red-700 hover:bg-red-50"
					>
						{ __( 'Remove', 'flux-importer' ) }
					</button>
				</div>
			) }

			{ hasFile && (
				<div className="mt-4">
					<button
						type="button"
						onClick={ handlePreview }
						disabled={ preview.isLoading }
						className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700 disabled:opacity-50"
					>
						{ __( 'Preview', 'flux-importer' ) }
					</button>
				</div>
			) }

			<RecordPreview
				records={ preview.records }
				isLoading={ preview.isLoading }
				error={ preview.error }
				hasRun={
					preview.records.length > 0 ||
					preview.isLoading ||
					!! preview.error
				}
			/>
		</div>
	);
}
```

The two `useEffect`s use refs to gate the side effects so the `updateSourceConfig` calls don't fire repeatedly when the parent re-renders. `pathKeyFor` switches between `element_path` (XML) and `data_path` (JSON / default) per `FileSource`'s dual-config aliases.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- FileSourceConfig 2>&1 | tail -10`
Expected: `Tests: 10 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~140 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): add FileSourceConfig component

Dropzone uploads to /files via useFileUpload. On success the upload
result writes file_id + file_type into sourceConfig and fires
useDetectRecordPath which writes the detected path under
element_path (xml) or data_path (json) silently. Summary card shows
filename / size / type with a Remove button that DELETEs the file
and clears every file-related sourceConfig key. Preview button
fetches a sample via usePreviewRecords and renders the result in
the shared RecordPreview area.
```

```bash
git add assets/admin/js/create-import/components/FileSourceConfig.jsx assets/admin/js/__tests__/FileSourceConfig.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 10: `ConfigureSourceStep` orchestrator — TDD

Replace the "Coming soon" stub with the variant-picking shell.

**Files:**
- Modify: `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx`
- Create: `assets/admin/js/__tests__/ConfigureSourceStep.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/ConfigureSourceStep.test.jsx`:

```jsx
jest.mock( '../create-import/components/ApiSourceConfig.jsx', () => ( {
	__esModule: true,
	ApiSourceConfig: jest.fn( () => <div>api-form</div> ),
} ) );
jest.mock( '../create-import/components/FileSourceConfig.jsx', () => ( {
	__esModule: true,
	FileSourceConfig: jest.fn( () => <div>file-form</div> ),
} ) );

import { render, screen } from '@testing-library/react';
import { ConfigureSourceStep } from '../create-import/steps/ConfigureSourceStep.jsx';
import { ApiSourceConfig } from '../create-import/components/ApiSourceConfig.jsx';
import { FileSourceConfig } from '../create-import/components/FileSourceConfig.jsx';

describe( 'ConfigureSourceStep', () => {
	beforeEach( () => {
		ApiSourceConfig.mockClear();
		FileSourceConfig.mockClear();
	} );

	it( 'renders the "pick a source" hint when type is empty', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: '' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /pick a source type in step 1/i )
		).toBeInTheDocument();
	} );

	it( 'renders ApiSourceConfig when type is "api"', () => {
		const update = jest.fn();
		const cfg = { type: 'api', url: 'https://x' };
		render(
			<ConfigureSourceStep
				sourceConfig={ cfg }
				updateSourceConfig={ update }
			/>
		);
		expect( screen.getByText( 'api-form' ) ).toBeInTheDocument();
		expect( ApiSourceConfig ).toHaveBeenCalled();
		const lastProps =
			ApiSourceConfig.mock.calls[ ApiSourceConfig.mock.calls.length - 1 ][ 0 ];
		expect( lastProps.sourceConfig ).toBe( cfg );
		expect( lastProps.updateSourceConfig ).toBe( update );
	} );

	it( 'renders FileSourceConfig when type is "file"', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: 'file' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'file-form' ) ).toBeInTheDocument();
		expect( FileSourceConfig ).toHaveBeenCalled();
	} );

	it( 'renders the "coming soon" placeholder for xml', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: 'xml' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /coming soon/i )
		).toBeInTheDocument();
	} );

	it( 'renders the "coming soon" placeholder for csv', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: 'csv' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /coming soon/i )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- ConfigureSourceStep 2>&1 | tail -10`
Expected: 4 of 5 tests fail (the current stub renders only "Coming soon" so the placeholder tests may accidentally pass — but the variant tests will definitely fail).

- [ ] **Step 3: Replace `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx`**

```jsx
import { __ } from '@wordpress/i18n';
import { ApiSourceConfig } from '../components/ApiSourceConfig.jsx';
import { FileSourceConfig } from '../components/FileSourceConfig.jsx';

export function ConfigureSourceStep( { sourceConfig, updateSourceConfig } ) {
	const type = sourceConfig?.type ?? '';

	if ( ! type ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Configure source', 'flux-importer' ) }
				</h2>
				<p className="text-gray-600">
					{ __(
						'Pick a source type in Step 1 first.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}

	if ( type === 'api' ) {
		return (
			<ApiSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ updateSourceConfig }
			/>
		);
	}

	if ( type === 'file' ) {
		return (
			<FileSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ updateSourceConfig }
			/>
		);
	}

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure source', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ __(
					'Coming soon — choose API or File for now.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- ConfigureSourceStep 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~145 passed (modulo CreateImportPage breakage from Task 5, fixed next).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): ConfigureSourceStep picks variant by sourceConfig.type

Replaces the "Coming soon" stub. Empty type prompts the user to
pick a source in Step 1. "api" mounts ApiSourceConfig. "file"
mounts FileSourceConfig. "xml" / "csv" render the deferred-variant
placeholder. The orchestrator just forwards sourceConfig +
updateSourceConfig — variants own their own field set.
```

```bash
git add assets/admin/js/create-import/steps/ConfigureSourceStep.jsx assets/admin/js/__tests__/ConfigureSourceStep.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 11: Thread Step 2 props through `CreateImportPage` — TDD

Extend `propsForStep(1, wizard)` to return `{sourceConfig, updateSourceConfig}`. Fix the existing CreateImportPage tests that broke from Task 5's payload change.

**Files:**
- Modify: `assets/admin/js/create-import/CreateImportPage.jsx`
- Modify: `assets/admin/js/__tests__/CreateImportPage.test.jsx`

- [ ] **Step 1: Read the existing test file to understand the prop-plumbing assertions Slice H established**

Run: `nvm use 20 && cat assets/admin/js/__tests__/CreateImportPage.test.jsx | head -60`

You'll see tests that assert which props are passed to ActiveStep at each step (the pattern Slice H established). Step 2 currently asserts no props.

- [ ] **Step 2: Add or update the Step 2 test inside `CreateImportPage.test.jsx`**

Replace any existing "Step 2 receives no props" or equivalent assertion with one that asserts the new prop bag. Add (or update) a test like:

```jsx
it( 'Step 2 receives sourceConfig + updateSourceConfig', async () => {
	render( <CreateImportPage /> );

	// Click the "Choose source" Next button (we should already be on step 0).
	// Navigate to step 1 via the step indicator.
	const indicatorButtons = screen.getAllByRole( 'button', {
		name: /^configure source$/i,
	} );
	await act( async () => fireEvent.click( indicatorButtons[ 0 ] ) );

	// ConfigureSourceStep is mocked at the top of this file; assert it
	// received the wizard state.
	expect( ConfigureSourceStep ).toHaveBeenCalled();
	const lastProps =
		ConfigureSourceStep.mock.calls[
			ConfigureSourceStep.mock.calls.length - 1
		][ 0 ];
	expect( lastProps.sourceConfig ).toBeDefined();
	expect( typeof lastProps.updateSourceConfig ).toBe( 'function' );
} );
```

If `ConfigureSourceStep` isn't already mocked at the top of the file, mock it (matching Slice H's mocking pattern for the other steps):

```jsx
jest.mock( '../create-import/steps/ConfigureSourceStep.jsx', () => ( {
	__esModule: true,
	ConfigureSourceStep: jest.fn( () => <div>configure-source-stub</div> ),
} ) );
// ...and import it:
import { ConfigureSourceStep } from '../create-import/steps/ConfigureSourceStep.jsx';
// ...and reset it in beforeEach:
beforeEach( () => {
	ConfigureSourceStep.mockClear();
} );
```

If the existing test file already mocks ConfigureSourceStep with a different name or shape, conform to its pattern. The goal is the same: assert that `ConfigureSourceStep` is called with `{sourceConfig, updateSourceConfig}`.

Also: any existing `saveAsDraft` test in CreateImportPage that asserts the POST payload via `restClient.post.toHaveBeenCalledWith` needs to add `source_config: {type: ''}` (matching Task 5's payload change). Search the file for `toHaveBeenCalledWith` and patch each expected payload to include the new field.

- [ ] **Step 3: Run to verify failure**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -15`
Expected: the new Step 2 test fails (`sourceConfig` is undefined); any saveAsDraft tests that didn't patch their payload also fail.

- [ ] **Step 4: Update `propsForStep` in `assets/admin/js/create-import/CreateImportPage.jsx`**

Extend the existing `propsForStep` function:

```js
function propsForStep( index, wizard ) {
	if ( 0 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			onSelect: wizard.setSourceType,
		};
	}
	if ( 1 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			updateSourceConfig: wizard.updateSourceConfig,
		};
	}
	if ( 3 === index ) {
		return {
			destinationType: wizard.destinationType,
			postType: wizard.postType,
			taxonomy: wizard.taxonomy,
			onDestinationTypeChange: wizard.setDestinationType,
			onPostTypeChange: wizard.setPostType,
			onTaxonomyChange: wizard.setTaxonomy,
		};
	}
	return {};
}
```

No other CreateImportPage changes needed — `useCreateImport` already returns `updateSourceConfig` from Task 5.

- [ ] **Step 5: Run to verify passes**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -15`
Expected: all CreateImportPage tests pass.

- [ ] **Step 6: Full suite + lint + build**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~150 passed (all green).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → successful; check `build/create-import.asset.php` and `build/create-import.css` are emitted.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-i): thread sourceConfig + updateSourceConfig to Step 2

CreateImportPage.propsForStep now returns the Step 2 prop bag
{sourceConfig, updateSourceConfig}, so the ConfigureSourceStep
orchestrator and its variants can read state and write back
through the merge setter. Existing saveAsDraft tests updated to
assert the new source_config payload key.
```

```bash
git add assets/admin/js/create-import/CreateImportPage.jsx assets/admin/js/__tests__/CreateImportPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 12: Final gate + PR

Final verification across the whole branch before PR.

- [ ] **Step 1: PHP gates (no PHP changed; just confirming no regression)**

Run: `composer test 2>&1 | tail -5` → 408 PHP tests green.
Run: `composer phpstan 2>&1 | tail -5` → clean.
Run: `composer style:check 2>&1 | tail -5` → clean.

- [ ] **Step 2: JS gates**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → all green; expect roughly 92 (prior) + ~55 (new) = ~147 tests passing. The exact count depends on whether existing CreateImportPage tests were rewritten in Task 11 — count what you actually have.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → bundles emit.

Run: `cat build/create-import.asset.php` → confirm `'wp-element', 'wp-i18n'` are in the dependencies list.

- [ ] **Step 3: Sanity-grep for AI-attribution leftovers**

Run: `git log slice-i-wizard-configure-source --not main --format='%B' | grep -iE 'co-authored-by|claude code' && echo "VIOLATION" || echo "ok"`
Expected: `ok` (nothing matched).

- [ ] **Step 4: Push the branch**

Run: `git push -u origin slice-i-wizard-configure-source 2>&1 | tail -10`
Expected: branch pushed.

If SSH fails with "Permission denied (publickey)", fall back to:
`git -c credential.helper='!gh auth git-credential' push -u origin slice-i-wizard-configure-source`

- [ ] **Step 5: Open the PR**

Write the body to `/tmp/flux-pr-body.md` via the Write tool:

```
## Summary

- Replaces the "Coming soon" stub in Step 2 (Configure data source) with two working source-config forms. ConfigureSourceStep picks the variant from sourceConfig.type: `api` mounts ApiSourceConfig (URL / method / headers / body + Test connection), `file` mounts FileSourceConfig (dropzone + summary card + Remove + Preview). XML / CSV variants render a "Coming soon — choose API or File for now" placeholder; an empty type prompts the user to pick a source in Step 1.
- Adds three shared hooks: usePreviewRecords (POST preview-records), useFileUpload (multipart POST files), useDetectRecordPath (POST detect-record-path). All three follow Slice H's cancellation pattern.
- Adds restClient.postMultipart for FormData bodies (no Content-Type so the browser sets the boundary).
- Adds HeadersEditor (add/remove rows of {key, value}) and RecordPreview (loading / error / "Found N records" + first record JSON) as shared building blocks.
- Extends useCreateImport with updateSourceConfig(partial) merge setter. setSourceType now resets sourceConfig to {type} only to avoid stale fields across variants. saveAsDraft sends the full source_config object alongside source_type.
- File-source workflow: drop a .json/.xml/.csv file, dropzone POSTs to /files, the result writes file_id + file_type into sourceConfig, useDetectRecordPath fires and silently stores element_path (xml) or data_path (json), then Preview hits /preview-records.

## Test plan

- [x] `composer test` - 408 PHP tests green (no PHP changes)
- [x] `composer phpstan` / `composer style:check` - clean
- [x] `npm test` - ~150 Jest tests green
- [x] `npm run lint:js` / `lint:css` - silent
- [x] `npm run build` - emits all three bundles; create-import.asset.php still declares wp-element + wp-i18n
- [x] Tailwind utilities stay scoped to `.flux-importer-app`
- [x] No regression: Slice H Step 1 + Step 4 pickers still work; useImporters list still populates from the unwrapped envelope
```

Run:

```bash
gh pr create --base main --head slice-i-wizard-configure-source --title "feat(slice-i): wizard Step 2 (Configure Source) — API + File variants" --body-file /tmp/flux-pr-body.md
```

Expected: PR URL returned. Print it.

- [ ] **Step 6: Verify the PR body doesn't have AI attribution**

Run: `gh pr view <PR_NUMBER> --json body --jq .body | grep -iE 'generated with claude|co-authored-by' && echo "VIOLATION" || echo "ok"`
Expected: `ok`.

---

## Self-Review Notes

This plan covers all spec sections:

- **`ConfigureSourceStep` orchestrator** — Task 10.
- **`ApiSourceConfig` (URL / method / headers / body + Test connection)** — Task 8.
- **`FileSourceConfig` (dropzone + summary + Remove + Preview + auto-detect)** — Task 9.
- **`HeadersEditor`** — Task 6.
- **`RecordPreview`** — Task 7.
- **`usePreviewRecords` / `useFileUpload` / `useDetectRecordPath` hooks** — Tasks 2 / 3 / 4.
- **`restClient.postMultipart`** — Task 1.
- **`useCreateImport.updateSourceConfig` + setSourceType reset + extended payload** — Task 5.
- **`CreateImportPage.propsForStep` Step 2 entry** — Task 11.
- **Headers array→map conversion at boundary** — handled inside `ApiSourceConfig` (Task 8 step 3).
- **Auto-detect silent storage under `element_path` / `data_path`** — handled inside `FileSourceConfig` (Task 9 step 3).
- **Free navigation preserved** — no step-level validation added.
- **XML / CSV deferral** — covered by the placeholder branch in Task 10.
- **Final gates + PR** — Task 12.

Type / name consistency double-checked: every hook returns the same field names its tests assert (`{records, isLoading, error, run}`, `{result, isUploading, error, upload, reset}`, `{detected, isDetecting, error, run}`). `updateSourceConfig` is named consistently across hook, propsForStep, and component prop. `pathKeyFor`/`element_path`/`data_path` consistent with `FileSource`'s dual-config aliases.

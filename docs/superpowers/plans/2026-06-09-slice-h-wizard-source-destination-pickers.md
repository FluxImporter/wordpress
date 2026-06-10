# Slice H — Wizard Step 1 (Choose Source) + Step 4 (Destination) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the "Coming soon" stubs in Step 1 (Choose Source) and Step 4 (Destination) of the wizard with working pickers. Step 1 = 4 source-type cards (api / file / xml / csv). Step 4 = 3 entity-type cards (post / user / term) plus a conditional sub-selector (post-type dropdown when "post", taxonomy dropdown when "term", nothing when "user"). Picked values thread into `useCreateImport` state and the Save-as-Draft POST payload. Also centralizes the `restClient` envelope unwrap so all hooks consume raw `data` (fixes a Slice F production bug).

**Architecture:** Two new selector hooks (`usePostTypes`, `useTaxonomies`) call the existing `destinations/post-types` and `destinations/taxonomies` REST routes from Slice E. A generic `SelectableCard` component is reused by both pickers. `useCreateImport` grows four new state keys (`sourceConfig.type`, `destinationType`, `postType`, `taxonomy`) with their setters; `saveAsDraft`'s payload extends to carry them. `restClient.js` learns to unwrap `{success: true, data: X}` envelopes centrally so each hook stays one-liner-simple.

**Tech Stack:** Pure JS slice — no PHP changes. JS toolchain established in Slices F + G: `@wordpress/scripts` ^27, Jest with `@testing-library/react` ^14 + `@testing-library/jest-dom` ^6 + `@wordpress/{element,i18n,data,notices}` as devDeps. PHP suite stays at 408 tests; Jest grows from 56 → ~80.

**Reference spec:** `docs/superpowers/specs/2026-06-09-slice-h-wizard-source-destination-pickers-design.md`

**Important global rules for every commit in this plan:**
- **Never** add `Co-Authored-By: Claude` or any AI-attribution trailer to commits.
- **Never** add a `Generated with Claude Code` footer to PR bodies.
- Use the Write tool to create `/tmp/flux-commit-msg.txt` for every commit message — HEREDOC corrupts commits with `cat -n` line-number prefixes in this environment. Then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- Always `nvm use 20` before any `npm` command (system Node 16 fails @wordpress/scripts engine constraint).
- After Prettier auto-fix via `npm run lint:js -- --fix`, verify tests still pass — formatting should NEVER change behavior.

---

## File Structure

### Created — JS source

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/shared/usePostTypes.js` | Hook: GETs `destinations/post-types`; returns `{postTypes, isLoading, error}` |
| `assets/admin/js/shared/useTaxonomies.js` | Hook: GETs `destinations/taxonomies`; returns `{taxonomies, isLoading, error}` |
| `assets/admin/js/create-import/components/SelectableCard.jsx` | Clickable card with title/description + selected state |
| `assets/admin/js/create-import/components/PostTypeSelector.jsx` | `<select>` over `usePostTypes` |
| `assets/admin/js/create-import/components/TaxonomySelector.jsx` | `<select>` over `useTaxonomies` |

### Created — Jest tests

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/__tests__/usePostTypes.test.js` | Loading/error/data; correct GET path |
| `assets/admin/js/__tests__/useTaxonomies.test.js` | Same shape |
| `assets/admin/js/__tests__/SelectableCard.test.jsx` | Renders, selected state, click fires onClick |
| `assets/admin/js/__tests__/PostTypeSelector.test.jsx` | Options render, change fires onChange |
| `assets/admin/js/__tests__/TaxonomySelector.test.jsx` | Same shape |
| `assets/admin/js/__tests__/ChooseSourceStep.test.jsx` | 4 cards, click fires onSelect, selected state |
| `assets/admin/js/__tests__/DestinationStep.test.jsx` | 3 cards, conditional sub-selector mount per pick |

### Modified

| Path | Change |
|------|--------|
| `assets/admin/js/shared/restClient.js` | Unwrap `{success: true, data: X}` envelopes to return `X`; raw passthrough otherwise |
| `assets/admin/js/create-import/hooks/useCreateImport.js` | Add `sourceConfig`/`destinationType`/`postType`/`taxonomy` state + 4 setters; extend `saveAsDraft` payload |
| `assets/admin/js/create-import/CreateImportPage.jsx` | Thread step-specific state + setters as props to `<ActiveStep>` |
| `assets/admin/js/create-import/steps/ChooseSourceStep.jsx` | Replace stub with 4-card picker |
| `assets/admin/js/create-import/steps/DestinationStep.jsx` | Replace stub with 3-card picker + conditional sub-selector |
| `assets/admin/js/__tests__/restClient.test.js` | Add unwrap behavior assertions |
| `assets/admin/js/__tests__/useCreateImport.test.js` | Add setter + extended-payload assertions |
| `assets/admin/js/__tests__/CreateImportPage.test.jsx` | Update for new step-props plumbing (or rewrite affected tests) |

---

## Task 1: restClient response-envelope unwrap — TDD

Centralize the `{success: true, data: X}` → `X` unwrap so all hooks consume raw payloads. Slice F's `useImporters` test masks this gap by mocking the unwrapped form; here we make it real.

**Files:**
- Modify: `assets/admin/js/shared/restClient.js`
- Modify: `assets/admin/js/__tests__/restClient.test.js`

- [ ] **Step 1: Add failing tests to the existing test file**

Append inside the existing `describe( 'restClient', ... )` block in `assets/admin/js/__tests__/restClient.test.js`:

```js
it( 'unwraps {success: true, data: X} envelopes', async () => {
	apiFetch.mockResolvedValue( { success: true, data: [ { id: 'a' } ] } );
	await expect( restClient.get( 'importers' ) ).resolves.toEqual( [
		{ id: 'a' },
	] );
} );

it( 'returns raw response when not envelope-shaped', async () => {
	apiFetch.mockResolvedValue( [ { id: 'a' } ] );
	await expect( restClient.get( 'importers' ) ).resolves.toEqual( [
		{ id: 'a' },
	] );
} );

it( 'returns response unchanged when success is not strictly true', async () => {
	apiFetch.mockResolvedValue( {
		success: 'partial',
		data: { partial: true },
		warnings: [ 'x' ],
	} );
	await expect( restClient.get( 'importers' ) ).resolves.toEqual( {
		success: 'partial',
		data: { partial: true },
		warnings: [ 'x' ],
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- restClient 2>&1 | tail -15`
Expected: 1 of the 3 new tests fails (the unwrap-envelope assertion). The other two (raw passthrough, non-strict-success passthrough) already pass against the unmodified code — they're regression guards locking in the `=== true` strictness and the non-object fallback after the fix lands.

- [ ] **Step 3: Implement the unwrap in `assets/admin/js/shared/restClient.js`**

Find the `try { return await apiFetch( options ); }` block in the `request` function and replace it with:

```js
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
```

The strict `response.success === true` check avoids unwrapping `{success: 'partial', ...}` shapes that don't exist today but could.

- [ ] **Step 4: Run to verify the new tests pass**

Run: `nvm use 20 && npm test -- restClient 2>&1 | tail -10`
Expected: `Tests: 7 passed` (4 prior + 3 new).

- [ ] **Step 5: Run the full Jest suite**

Run: `nvm use 20 && npm test 2>&1 | tail -10`
Expected: 59 passed (56 prior + 3 new). `useImporters` tests still pass because they already mock the unwrapped form.

- [ ] **Step 6: Lint + build**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent (with `-- --fix` if Prettier complains).
Run: `nvm use 20 && npm run build 2>&1 | tail -10` → successful.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt` via Write tool:

```
fix(slice-h): unwrap {success, data} envelope in restClient

BaseEndpoint::success() wraps every REST response in
{success: true, data: X}, but every JS hook so far reads the raw X.
Slice F's useImporters Jest mock returned unwrapped data so the bug
was invisible; in production MainPage's list was always empty.

Centralize the unwrap in restClient.request: when response is
strictly {success: true, data: X}, return X. Anything else passes
through unchanged so future {success: 'partial', ...} shapes don't
silently lose their wrapper.
```

```bash
git add assets/admin/js/shared/restClient.js assets/admin/js/__tests__/restClient.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 2: `usePostTypes` hook — TDD

Lazy GETs `destinations/post-types` once on mount. Returns `{postTypes, isLoading, error}`.

**Files:**
- Create: `assets/admin/js/shared/usePostTypes.js`
- Create: `assets/admin/js/__tests__/usePostTypes.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/usePostTypes.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { usePostTypes } from '../shared/usePostTypes.js';

describe( 'usePostTypes', () => {
	beforeEach( () => {
		restClient.get.mockReset();
	} );

	it( 'loads post types on mount', async () => {
		restClient.get.mockResolvedValue( [
			{ slug: 'post', label: 'Posts', hierarchical: false },
			{ slug: 'page', label: 'Pages', hierarchical: true },
		] );
		const { result } = renderHook( () => usePostTypes() );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.postTypes ).toEqual( [
			{ slug: 'post', label: 'Posts', hierarchical: false },
			{ slug: 'page', label: 'Pages', hierarchical: true },
		] );
		expect( result.current.error ).toBeNull();
		expect( restClient.get ).toHaveBeenCalledWith(
			'destinations/post-types'
		);
	} );

	it( 'exposes error and empty list on failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
		const { result } = renderHook( () => usePostTypes() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.postTypes ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- usePostTypes 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/usePostTypes.js`**

```js
import { useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function usePostTypes() {
	const [ postTypes, setPostTypes ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let cancelled = false;
		( async () => {
			try {
				const data = await restClient.get( 'destinations/post-types' );
				if ( cancelled ) {
					return;
				}
				setPostTypes( Array.isArray( data ) ? data : [] );
				setError( null );
			} catch ( err ) {
				if ( cancelled ) {
					return;
				}
				setError( err );
				setPostTypes( [] );
			} finally {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			}
		} )();
		return () => {
			cancelled = true;
		};
	}, [] );

	return { postTypes, isLoading, error };
}
```

The `cancelled` flag prevents state updates after unmount (avoids the React 18 dev warning if the consumer unmounts mid-fetch).

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- usePostTypes 2>&1 | tail -10`
Expected: `Tests: 2 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 61 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent (`-- --fix` if needed).

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): add usePostTypes hook

Lazy fetches the public post types from /destinations/post-types
once on mount. Returns {postTypes, isLoading, error}. Cancellation
flag prevents state writes after unmount so a quickly-toggled
destination card doesn't trip React's "set state on unmounted
component" guard.
```

```bash
git add assets/admin/js/shared/usePostTypes.js assets/admin/js/__tests__/usePostTypes.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: `useTaxonomies` hook — TDD

Same shape as `usePostTypes` but against `destinations/taxonomies`.

**Files:**
- Create: `assets/admin/js/shared/useTaxonomies.js`
- Create: `assets/admin/js/__tests__/useTaxonomies.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useTaxonomies.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useTaxonomies } from '../shared/useTaxonomies.js';

describe( 'useTaxonomies', () => {
	beforeEach( () => {
		restClient.get.mockReset();
	} );

	it( 'loads taxonomies on mount', async () => {
		restClient.get.mockResolvedValue( [
			{
				slug: 'category',
				label: 'Categories',
				hierarchical: true,
				post_types: [ 'post' ],
			},
			{
				slug: 'post_tag',
				label: 'Tags',
				hierarchical: false,
				post_types: [ 'post' ],
			},
		] );
		const { result } = renderHook( () => useTaxonomies() );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.taxonomies ).toEqual( [
			{
				slug: 'category',
				label: 'Categories',
				hierarchical: true,
				post_types: [ 'post' ],
			},
			{
				slug: 'post_tag',
				label: 'Tags',
				hierarchical: false,
				post_types: [ 'post' ],
			},
		] );
		expect( result.current.error ).toBeNull();
		expect( restClient.get ).toHaveBeenCalledWith(
			'destinations/taxonomies'
		);
	} );

	it( 'exposes error and empty list on failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
		const { result } = renderHook( () => useTaxonomies() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.taxonomies ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useTaxonomies 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/useTaxonomies.js`**

```js
import { useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useTaxonomies() {
	const [ taxonomies, setTaxonomies ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let cancelled = false;
		( async () => {
			try {
				const data = await restClient.get( 'destinations/taxonomies' );
				if ( cancelled ) {
					return;
				}
				setTaxonomies( Array.isArray( data ) ? data : [] );
				setError( null );
			} catch ( err ) {
				if ( cancelled ) {
					return;
				}
				setError( err );
				setTaxonomies( [] );
			} finally {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			}
		} )();
		return () => {
			cancelled = true;
		};
	}, [] );

	return { taxonomies, isLoading, error };
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useTaxonomies 2>&1 | tail -10`
Expected: `Tests: 2 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 63 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): add useTaxonomies hook

Mirror of usePostTypes against /destinations/taxonomies. Returns
{taxonomies, isLoading, error}. Lazy fetch + cancellation flag.
```

```bash
git add assets/admin/js/shared/useTaxonomies.js assets/admin/js/__tests__/useTaxonomies.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: `SelectableCard` component — TDD

Generic clickable card used by both step pickers. Shows title + description, applies selected styling when `isSelected` is true, calls `onClick` on click. Renders as a `<button type="button">` for keyboard accessibility.

**Files:**
- Create: `assets/admin/js/create-import/components/SelectableCard.jsx`
- Create: `assets/admin/js/__tests__/SelectableCard.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/SelectableCard.test.jsx`:

```js
import { render, screen, fireEvent } from '@testing-library/react';
import { SelectableCard } from '../create-import/components/SelectableCard.jsx';

describe( 'SelectableCard', () => {
	it( 'renders title and description', () => {
		render(
			<SelectableCard
				title="API"
				description="Pull records from an HTTP endpoint"
				isSelected={ false }
				onClick={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'API' ) ).toBeInTheDocument();
		expect(
			screen.getByText( /pull records from an http endpoint/i )
		).toBeInTheDocument();
	} );

	it( 'reflects selected state via data-selected attribute', () => {
		const { rerender } = render(
			<SelectableCard
				title="API"
				description="x"
				isSelected={ false }
				onClick={ jest.fn() }
			/>
		);
		expect( screen.getByRole( 'button' ) ).toHaveAttribute(
			'data-selected',
			'false'
		);

		rerender(
			<SelectableCard
				title="API"
				description="x"
				isSelected={ true }
				onClick={ jest.fn() }
			/>
		);
		expect( screen.getByRole( 'button' ) ).toHaveAttribute(
			'data-selected',
			'true'
		);
	} );

	it( 'fires onClick when clicked', () => {
		const onClick = jest.fn();
		render(
			<SelectableCard
				title="API"
				description="x"
				isSelected={ false }
				onClick={ onClick }
			/>
		);
		fireEvent.click( screen.getByRole( 'button' ) );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- SelectableCard 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/SelectableCard.jsx`**

```jsx
export function SelectableCard( { title, description, isSelected, onClick } ) {
	return (
		<button
			type="button"
			onClick={ onClick }
			data-selected={ isSelected ? 'true' : 'false' }
			className={ cardClasses( isSelected ) }
		>
			<span className="block text-base font-semibold text-gray-900">
				{ title }
			</span>
			<span className="mt-1 block text-sm text-gray-600">
				{ description }
			</span>
		</button>
	);
}

function cardClasses( isSelected ) {
	const base =
		'flex flex-col items-start rounded-lg border p-4 text-left transition';
	if ( isSelected ) {
		return `${ base } border-blue-500 bg-blue-50 ring-2 ring-blue-500`;
	}
	return `${ base } border-gray-200 bg-white hover:border-gray-300 hover:bg-gray-50`;
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- SelectableCard 2>&1 | tail -10`
Expected: `Tests: 3 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 66 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): add SelectableCard component

Generic clickable card used by both Step 1 and Step 4 pickers. Renders
as a <button type="button"> so keyboard activation works for free.
Selected state surfaces via data-selected (for tests) and Tailwind
ring + blue tint.
```

```bash
git add assets/admin/js/create-import/components/SelectableCard.jsx assets/admin/js/__tests__/SelectableCard.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: `PostTypeSelector` component — TDD

`<select>` over the `usePostTypes` hook. Disabled with a "Loading…" option during fetch; renders real options after load.

**Files:**
- Create: `assets/admin/js/create-import/components/PostTypeSelector.jsx`
- Create: `assets/admin/js/__tests__/PostTypeSelector.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/PostTypeSelector.test.jsx`:

```js
jest.mock( '../shared/usePostTypes.js', () => ( {
	__esModule: true,
	usePostTypes: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { usePostTypes } from '../shared/usePostTypes.js';
import { PostTypeSelector } from '../create-import/components/PostTypeSelector.jsx';

describe( 'PostTypeSelector', () => {
	beforeEach( () => {
		usePostTypes.mockReset();
	} );

	it( 'shows a disabled loading option while fetching', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [],
			isLoading: true,
			error: null,
		} );
		render( <PostTypeSelector value="" onChange={ jest.fn() } /> );
		const select = screen.getByRole( 'combobox' );
		expect( select ).toBeDisabled();
		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	} );

	it( 'renders options from the hook after load', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [
				{ slug: 'post', label: 'Posts', hierarchical: false },
				{ slug: 'page', label: 'Pages', hierarchical: true },
			],
			isLoading: false,
			error: null,
		} );
		render( <PostTypeSelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'combobox' ) ).toBeEnabled();
		expect( screen.getByRole( 'option', { name: 'Posts' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'option', { name: 'Pages' } ) ).toBeInTheDocument();
	} );

	it( 'fires onChange with the selected slug', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [
				{ slug: 'post', label: 'Posts', hierarchical: false },
				{ slug: 'page', label: 'Pages', hierarchical: true },
			],
			isLoading: false,
			error: null,
		} );
		const onChange = jest.fn();
		render( <PostTypeSelector value="" onChange={ onChange } /> );

		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: 'page' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'page' );
	} );

	it( 'renders an error message when the hook reports an error', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [],
			isLoading: false,
			error: { code: 'fail', message: 'nope', status: 500 },
		} );
		render( <PostTypeSelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /nope/i );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- PostTypeSelector 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/PostTypeSelector.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { usePostTypes } from '../../shared/usePostTypes.js';

export function PostTypeSelector( { value, onChange } ) {
	const { postTypes, isLoading, error } = usePostTypes();
	const selectId = useId();

	if ( error ) {
		const message = sprintf(
			// translators: %s: error message returned by the REST API.
			__( 'Could not load post types: %s', 'flux-importer' ),
			error.message
		);
		return (
			<div
				role="alert"
				className="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ message }
			</div>
		);
	}

	return (
		<div className="mt-4">
			<label
				htmlFor={ selectId }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Post type', 'flux-importer' ) }
			</label>
			<select
				id={ selectId }
				value={ value }
				onChange={ ( e ) => onChange( e.target.value ) }
				disabled={ isLoading }
				className="block w-full rounded border border-gray-300 px-3 py-2 disabled:opacity-50"
			>
				{ isLoading ? (
					<option>{ __( 'Loading…', 'flux-importer' ) }</option>
				) : (
					<>
						<option value="">
							{ __( '— Select —', 'flux-importer' ) }
						</option>
						{ postTypes.map( ( type ) => (
							<option key={ type.slug } value={ type.slug }>
								{ type.label }
							</option>
						) ) }
					</>
				) }
			</select>
		</div>
	);
}
```

Two lint-rule notes embedded above:

1. **`useId()` + sibling `<label htmlFor>` / `<select id>`**: the wrapping `<label>` form fails `jsx-a11y/label-has-associated-control` under the WP ESLint preset. The sibling form with `useId()` creates a real DOM association so the future `getByLabelText(/post type/i)` query in DestinationStep resolves correctly.
2. **Real JS `// translators:` comment immediately above `sprintf`**: the WP preset's `@wordpress/i18n-translator-comments` rule rejects JSX-expression comments (`{ /* translators: ... */ }`); only line/block JS comments adjacent to the `__()`/`sprintf()` call qualify. Hoisting the message into a `const` keeps the JSX flat.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- PostTypeSelector 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 70 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): add PostTypeSelector

<select> over usePostTypes with disabled "Loading…" placeholder
during fetch, a "— Select —" prompt option after load, and a red
alert card when the hook reports an error. onChange fires with the
selected post-type slug.
```

```bash
git add assets/admin/js/create-import/components/PostTypeSelector.jsx assets/admin/js/__tests__/PostTypeSelector.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: `TaxonomySelector` component — TDD

Mirror of `PostTypeSelector` against `useTaxonomies`.

**Files:**
- Create: `assets/admin/js/create-import/components/TaxonomySelector.jsx`
- Create: `assets/admin/js/__tests__/TaxonomySelector.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/TaxonomySelector.test.jsx`:

```js
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { useTaxonomies } from '../shared/useTaxonomies.js';
import { TaxonomySelector } from '../create-import/components/TaxonomySelector.jsx';

describe( 'TaxonomySelector', () => {
	beforeEach( () => {
		useTaxonomies.mockReset();
	} );

	it( 'shows a disabled loading option while fetching', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [],
			isLoading: true,
			error: null,
		} );
		render( <TaxonomySelector value="" onChange={ jest.fn() } /> );
		const select = screen.getByRole( 'combobox' );
		expect( select ).toBeDisabled();
		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	} );

	it( 'renders options from the hook after load', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [
				{
					slug: 'category',
					label: 'Categories',
					hierarchical: true,
					post_types: [ 'post' ],
				},
				{
					slug: 'post_tag',
					label: 'Tags',
					hierarchical: false,
					post_types: [ 'post' ],
				},
			],
			isLoading: false,
			error: null,
		} );
		render( <TaxonomySelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'combobox' ) ).toBeEnabled();
		expect( screen.getByRole( 'option', { name: 'Categories' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'option', { name: 'Tags' } ) ).toBeInTheDocument();
	} );

	it( 'fires onChange with the selected slug', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [
				{
					slug: 'category',
					label: 'Categories',
					hierarchical: true,
					post_types: [ 'post' ],
				},
			],
			isLoading: false,
			error: null,
		} );
		const onChange = jest.fn();
		render( <TaxonomySelector value="" onChange={ onChange } /> );

		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: 'category' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'category' );
	} );

	it( 'renders an error message when the hook reports an error', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [],
			isLoading: false,
			error: { code: 'fail', message: 'nope', status: 500 },
		} );
		render( <TaxonomySelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /nope/i );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- TaxonomySelector 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/TaxonomySelector.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useTaxonomies } from '../../shared/useTaxonomies.js';

export function TaxonomySelector( { value, onChange } ) {
	const { taxonomies, isLoading, error } = useTaxonomies();
	const selectId = useId();

	if ( error ) {
		const message = sprintf(
			// translators: %s: error message returned by the REST API.
			__( 'Could not load taxonomies: %s', 'flux-importer' ),
			error.message
		);
		return (
			<div
				role="alert"
				className="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ message }
			</div>
		);
	}

	return (
		<div className="mt-4">
			<label
				htmlFor={ selectId }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Taxonomy', 'flux-importer' ) }
			</label>
			<select
				id={ selectId }
				value={ value }
				onChange={ ( e ) => onChange( e.target.value ) }
				disabled={ isLoading }
				className="block w-full rounded border border-gray-300 px-3 py-2 disabled:opacity-50"
			>
				{ isLoading ? (
					<option>{ __( 'Loading…', 'flux-importer' ) }</option>
				) : (
					<>
						<option value="">
							{ __( '— Select —', 'flux-importer' ) }
						</option>
						{ taxonomies.map( ( tax ) => (
							<option key={ tax.slug } value={ tax.slug }>
								{ tax.label }
							</option>
						) ) }
					</>
				) }
			</select>
		</div>
	);
}
```

Same two lint-rule notes apply as PostTypeSelector (Task 5): `useId()` + sibling `<label htmlFor>` for `jsx-a11y/label-has-associated-control`; real JS `// translators:` comment for `@wordpress/i18n-translator-comments`.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- TaxonomySelector 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 74 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): add TaxonomySelector

Mirror of PostTypeSelector against useTaxonomies. Same loading,
prompt, options, and error states. onChange fires with the
selected taxonomy slug.
```

```bash
git add assets/admin/js/create-import/components/TaxonomySelector.jsx assets/admin/js/__tests__/TaxonomySelector.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: `ChooseSourceStep` — TDD

Replace the "Coming soon" stub with a 4-card picker (api / file / xml / csv). Source list is hardcoded in JS (deferred extensibility per spec).

**Files:**
- Modify: `assets/admin/js/create-import/steps/ChooseSourceStep.jsx`
- Create: `assets/admin/js/__tests__/ChooseSourceStep.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/ChooseSourceStep.test.jsx`:

```js
import { render, screen, fireEvent } from '@testing-library/react';
import { ChooseSourceStep } from '../create-import/steps/ChooseSourceStep.jsx';

describe( 'ChooseSourceStep', () => {
	it( 'renders four source-type cards', () => {
		render(
			<ChooseSourceStep sourceConfig={ { type: '' } } onSelect={ jest.fn() } />
		);
		expect( screen.getByText( 'API' ) ).toBeInTheDocument();
		expect( screen.getByText( 'File' ) ).toBeInTheDocument();
		expect( screen.getByText( 'XML' ) ).toBeInTheDocument();
		expect( screen.getByText( 'CSV' ) ).toBeInTheDocument();
	} );

	it( 'marks the selected card with data-selected="true"', () => {
		render(
			<ChooseSourceStep
				sourceConfig={ { type: 'api' } }
				onSelect={ jest.fn() }
			/>
		);
		const apiCard = screen.getByText( 'API' ).closest( 'button' );
		expect( apiCard ).toHaveAttribute( 'data-selected', 'true' );

		const fileCard = screen.getByText( 'File' ).closest( 'button' );
		expect( fileCard ).toHaveAttribute( 'data-selected', 'false' );
	} );

	it( 'fires onSelect with the source-type id when a card is clicked', () => {
		const onSelect = jest.fn();
		render(
			<ChooseSourceStep sourceConfig={ { type: '' } } onSelect={ onSelect } />
		);

		fireEvent.click( screen.getByText( 'File' ).closest( 'button' ) );
		expect( onSelect ).toHaveBeenCalledWith( 'file' );

		fireEvent.click( screen.getByText( 'XML' ).closest( 'button' ) );
		expect( onSelect ).toHaveBeenCalledWith( 'xml' );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- ChooseSourceStep 2>&1 | tail -10`
Expected: existing stub renders "Coming soon" — tests fail because no "API" / "File" / "XML" / "CSV" text yet.

- [ ] **Step 3: Replace `assets/admin/js/create-import/steps/ChooseSourceStep.jsx`**

```jsx
import { __ } from '@wordpress/i18n';
import { SelectableCard } from '../components/SelectableCard.jsx';

const SOURCE_TYPES = [
	{
		id: 'api',
		title: __( 'API', 'flux-importer' ),
		description: __(
			'Pull records from an HTTP endpoint (REST or GraphQL).',
			'flux-importer'
		),
	},
	{
		id: 'file',
		title: __( 'File', 'flux-importer' ),
		description: __(
			'Upload a JSON, CSV, or XML file from your computer.',
			'flux-importer'
		),
	},
	{
		id: 'xml',
		title: __( 'XML', 'flux-importer' ),
		description: __(
			'Point at an XML feed and pick an XPath for records.',
			'flux-importer'
		),
	},
	{
		id: 'csv',
		title: __( 'CSV', 'flux-importer' ),
		description: __(
			'Point at a CSV file and choose its delimiter and header row.',
			'flux-importer'
		),
	},
];

export function ChooseSourceStep( { sourceConfig, onSelect } ) {
	return (
		<div>
			<h2 className="mb-4 text-lg font-semibold">
				{ __( 'Choose data source', 'flux-importer' ) }
			</h2>
			<div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
				{ SOURCE_TYPES.map( ( source ) => (
					<SelectableCard
						key={ source.id }
						title={ source.title }
						description={ source.description }
						isSelected={ sourceConfig.type === source.id }
						onClick={ () => onSelect( source.id ) }
					/>
				) ) }
			</div>
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- ChooseSourceStep 2>&1 | tail -10`
Expected: `Tests: 3 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -10` → **expected intermediate red**: 72 passed + 5 failed (= 77 total). All five failures are in `CreateImportPage.test.jsx` — the page renders `<ChooseSourceStep />` with no `sourceConfig` prop, so the new component throws `TypeError: Cannot read properties of undefined (reading 'type')`. Task 10 (prop threading) fixes this. Verify the failures are ONLY in `CreateImportPage.test.jsx`; any other regression is a real problem.

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): replace ChooseSourceStep stub with 4-card picker

Hardcoded SOURCE_TYPES list of api/file/xml/csv (deferred
extensibility via fluxImporterSources to a future slice). Each card
is a SelectableCard; selected state derives from sourceConfig.type.
Clicks fire onSelect with the source-type id.
```

```bash
git add assets/admin/js/create-import/steps/ChooseSourceStep.jsx assets/admin/js/__tests__/ChooseSourceStep.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: `DestinationStep` — TDD

Replace the "Coming soon" stub with a 3-card picker (post / user / term) + conditional sub-selector.

**Files:**
- Modify: `assets/admin/js/create-import/steps/DestinationStep.jsx`
- Create: `assets/admin/js/__tests__/DestinationStep.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/DestinationStep.test.jsx`:

```js
jest.mock( '../shared/usePostTypes.js', () => ( {
	__esModule: true,
	usePostTypes: () => ( { postTypes: [], isLoading: false, error: null } ),
} ) );
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( { taxonomies: [], isLoading: false, error: null } ),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { DestinationStep } from '../create-import/steps/DestinationStep.jsx';

function makeProps( overrides = {} ) {
	return {
		destinationType: '',
		postType: '',
		taxonomy: '',
		onDestinationTypeChange: jest.fn(),
		onPostTypeChange: jest.fn(),
		onTaxonomyChange: jest.fn(),
		...overrides,
	};
}

describe( 'DestinationStep', () => {
	it( 'renders three destination-type cards', () => {
		render( <DestinationStep { ...makeProps() } /> );
		// Anchor each regex with ^...$ so it matches only the title <span>,
		// not the description spans which also contain "Posts" / "user
		// accounts" / "terms" and would trigger getByText's
		// multiple-matches error.
		expect( screen.getByText( /^post$/i ) ).toBeInTheDocument();
		expect( screen.getByText( /^user$/i ) ).toBeInTheDocument();
		expect( screen.getByText( /^term$/i ) ).toBeInTheDocument();
	} );

	it( 'fires onDestinationTypeChange when a card is clicked', () => {
		const onDestinationTypeChange = jest.fn();
		render( <DestinationStep { ...makeProps( { onDestinationTypeChange } ) } /> );

		fireEvent.click( screen.getByText( /^post$/i ).closest( 'button' ) );
		expect( onDestinationTypeChange ).toHaveBeenCalledWith( 'post' );
	} );

	it( 'mounts the PostTypeSelector when destinationType is "post"', () => {
		render( <DestinationStep { ...makeProps( { destinationType: 'post' } ) } /> );
		expect(
			screen.getByLabelText( /post type/i )
		).toBeInTheDocument();
		expect( screen.queryByLabelText( /taxonomy/i ) ).not.toBeInTheDocument();
	} );

	it( 'mounts the TaxonomySelector when destinationType is "term"', () => {
		render( <DestinationStep { ...makeProps( { destinationType: 'term' } ) } /> );
		expect(
			screen.getByLabelText( /taxonomy/i )
		).toBeInTheDocument();
		expect( screen.queryByLabelText( /post type/i ) ).not.toBeInTheDocument();
	} );

	it( 'renders neither sub-selector when destinationType is "user"', () => {
		render( <DestinationStep { ...makeProps( { destinationType: 'user' } ) } /> );
		expect( screen.queryByLabelText( /post type/i ) ).not.toBeInTheDocument();
		expect( screen.queryByLabelText( /taxonomy/i ) ).not.toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- DestinationStep 2>&1 | tail -10`
Expected: tests fail because the existing stub renders "Coming soon".

- [ ] **Step 3: Replace `assets/admin/js/create-import/steps/DestinationStep.jsx`**

```jsx
import { __ } from '@wordpress/i18n';
import { SelectableCard } from '../components/SelectableCard.jsx';
import { PostTypeSelector } from '../components/PostTypeSelector.jsx';
import { TaxonomySelector } from '../components/TaxonomySelector.jsx';

const DESTINATION_TYPES = [
	{
		id: 'post',
		title: __( 'Post', 'flux-importer' ),
		description: __(
			'Create or update posts (blog posts, pages, or any custom post type).',
			'flux-importer'
		),
	},
	{
		id: 'user',
		title: __( 'User', 'flux-importer' ),
		description: __(
			'Create or update user accounts.',
			'flux-importer'
		),
	},
	{
		id: 'term',
		title: __( 'Term', 'flux-importer' ),
		description: __(
			'Create or update taxonomy terms (categories, tags, custom taxonomies).',
			'flux-importer'
		),
	},
];

export function DestinationStep( {
	destinationType,
	postType,
	taxonomy,
	onDestinationTypeChange,
	onPostTypeChange,
	onTaxonomyChange,
} ) {
	return (
		<div>
			<h2 className="mb-4 text-lg font-semibold">
				{ __( 'Set destination', 'flux-importer' ) }
			</h2>
			<div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
				{ DESTINATION_TYPES.map( ( type ) => (
					<SelectableCard
						key={ type.id }
						title={ type.title }
						description={ type.description }
						isSelected={ destinationType === type.id }
						onClick={ () => onDestinationTypeChange( type.id ) }
					/>
				) ) }
			</div>
			{ destinationType === 'post' && (
				<PostTypeSelector value={ postType } onChange={ onPostTypeChange } />
			) }
			{ destinationType === 'term' && (
				<TaxonomySelector value={ taxonomy } onChange={ onTaxonomyChange } />
			) }
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- DestinationStep 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -10` → **expected intermediate red grows by 1**: 76 passed + 6 failed (= 82 total). The 5 prop-threading failures from Task 7 persist, AND one additional `CreateImportPage.test.jsx` assertion (`renders the current step body based on hook state` at `currentStep: 3`) now fails because it asserted on the old DestinationStep stub text "post, user, or term" which Task 8 just removed. Task 10 rewrites that assertion as part of the prop-threading update.

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): replace DestinationStep stub with picker + sub-selector

Three destination cards (post/user/term). Picking "post" mounts
PostTypeSelector; picking "term" mounts TaxonomySelector; "user"
renders neither. The sub-selectors lazy-fetch their options via the
respective hooks; their values flow through onPostTypeChange /
onTaxonomyChange props back to the wizard state.
```

```bash
git add assets/admin/js/create-import/steps/DestinationStep.jsx assets/admin/js/__tests__/DestinationStep.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 9: Extend `useCreateImport` with step state + payload — TDD

Add 4 new state keys (`sourceConfig`, `destinationType`, `postType`, `taxonomy`), 4 setters, and extend `saveAsDraft` to send the values.

**Files:**
- Modify: `assets/admin/js/create-import/hooks/useCreateImport.js`
- Modify: `assets/admin/js/__tests__/useCreateImport.test.js`

- [ ] **Step 1: Add failing assertions to `useCreateImport.test.js`**

First, update the pre-existing `saveAsDraft POSTs to importers and resolves with the new id` test (from Task 6, around line 65 of the test file) to expect the EXTENDED payload. Without this update, the existing test fails Task 9's Step 4 because `toHaveBeenCalledWith` is a strict deep-equality check and the new code emits four additional payload keys. Replace its assertion block with:

```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Products',
	description: 'Legacy API products',
	status: 'draft',
	source_type: '',
	entity_type: 'post',
	post_type: '',
	settings: {},
} );
```

Then, inside the existing `describe( 'useCreateImport', ... )` block, append:

```js
it( 'initializes new step state with empty values', () => {
	const { result } = renderHook( () => useCreateImport() );
	expect( result.current.sourceConfig ).toEqual( { type: '' } );
	expect( result.current.destinationType ).toBe( '' );
	expect( result.current.postType ).toBe( '' );
	expect( result.current.taxonomy ).toBe( '' );
} );

it( 'setSourceType updates sourceConfig.type', () => {
	const { result } = renderHook( () => useCreateImport() );
	act( () => result.current.setSourceType( 'api' ) );
	expect( result.current.sourceConfig ).toEqual( { type: 'api' } );
} );

it( 'setDestinationType updates destinationType', () => {
	const { result } = renderHook( () => useCreateImport() );
	act( () => result.current.setDestinationType( 'user' ) );
	expect( result.current.destinationType ).toBe( 'user' );
} );

it( 'setPostType updates postType', () => {
	const { result } = renderHook( () => useCreateImport() );
	act( () => result.current.setPostType( 'page' ) );
	expect( result.current.postType ).toBe( 'page' );
} );

it( 'setTaxonomy updates taxonomy', () => {
	const { result } = renderHook( () => useCreateImport() );
	act( () => result.current.setTaxonomy( 'category' ) );
	expect( result.current.taxonomy ).toBe( 'category' );
} );

it( 'saveAsDraft sends source_type + entity_type + post_type for post destinations', async () => {
	restClient.post.mockResolvedValue( { id: 'imp-new' } );
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setName( 'Products' ) );
	act( () => result.current.setSourceType( 'api' ) );
	act( () => result.current.setDestinationType( 'post' ) );
	act( () => result.current.setPostType( 'page' ) );

	await act( async () => {
		await result.current.saveAsDraft();
	} );

	expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
		name: 'Products',
		description: '',
		status: 'draft',
		source_type: 'api',
		entity_type: 'post',
		post_type: 'page',
		settings: {},
	} );
} );

it( 'saveAsDraft sends settings.taxonomy for term destinations', async () => {
	restClient.post.mockResolvedValue( { id: 'imp-new' } );
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setName( 'Genres' ) );
	act( () => result.current.setSourceType( 'api' ) );
	act( () => result.current.setDestinationType( 'term' ) );
	act( () => result.current.setTaxonomy( 'category' ) );

	await act( async () => {
		await result.current.saveAsDraft();
	} );

	expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
		name: 'Genres',
		description: '',
		status: 'draft',
		source_type: 'api',
		entity_type: 'term',
		post_type: '',
		settings: { taxonomy: 'category' },
	} );
} );

it( 'saveAsDraft defaults entity_type to "post" when destinationType is empty', async () => {
	restClient.post.mockResolvedValue( { id: 'imp-new' } );
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setName( 'X' ) );

	await act( async () => {
		await result.current.saveAsDraft();
	} );

	expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
		name: 'X',
		description: '',
		status: 'draft',
		source_type: '',
		entity_type: 'post',
		post_type: '',
		settings: {},
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -15`
Expected: the 8 new tests fail (state keys not defined, setters missing, payload shape mismatched).

- [ ] **Step 3: Update `assets/admin/js/create-import/hooks/useCreateImport.js`**

Replace the file body with:

```js
import { useCallback, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

const FIRST_STEP = 0;
const LAST_STEP = 4;

export function useCreateImport() {
	const [ name, setName ] = useState( '' );
	const [ description, setDescription ] = useState( '' );
	const [ currentStep, setCurrentStep ] = useState( FIRST_STEP );
	const [ status ] = useState( 'draft' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ sourceConfig, setSourceConfig ] = useState( { type: '' } );
	const [ destinationType, setDestinationType ] = useState( '' );
	const [ postType, setPostType ] = useState( '' );
	const [ taxonomy, setTaxonomy ] = useState( '' );

	const goToStep = useCallback( ( target ) => {
		const clamped = Math.min(
			LAST_STEP,
			Math.max( FIRST_STEP, Number( target ) )
		);
		setCurrentStep( clamped );
	}, [] );

	const setSourceType = useCallback( ( type ) => {
		setSourceConfig( ( prev ) => ( { ...prev, type } ) );
	}, [] );

	const saveAsDraft = useCallback( async () => {
		setIsSaving( true );
		setError( null );
		try {
			const entityType = destinationType || 'post';
			const payload = {
				name,
				description,
				status: 'draft',
				source_type: sourceConfig.type || '',
				entity_type: entityType,
				post_type: 'post' === entityType ? postType || '' : '',
				settings:
					'term' === entityType && taxonomy
						? { taxonomy }
						: {},
			};
			const created = await restClient.post( 'importers', payload );
			return created?.id ?? null;
		} catch ( err ) {
			setError( err );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [ name, description, sourceConfig, destinationType, postType, taxonomy ] );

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
		setDestinationType,
		setPostType,
		setTaxonomy,
		saveAsDraft,
	};
}
```

- [ ] **Step 4: Run to verify the new tests pass**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -10`
Expected: 14 passed (6 prior + 8 new).

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -10` → **expected intermediate red still present**: 84 passed + 6 failed (= 90 total). The 6 `CreateImportPage.test.jsx` failures persist (5 from Task 7's propless step components + 1 from Task 8's removed stub text). Task 10 (the very next task) fixes all 6. Confirm no NEW failures introduced.

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): extend useCreateImport with source + destination state

Adds sourceConfig (object), destinationType, postType, taxonomy state
plus the four setters. setSourceType merges into the sourceConfig
object so Slice I can add nested keys (url/method/etc.) without
clobbering the type. saveAsDraft now sends source_type, entity_type
(defaults to "post"), post_type (only for post destinations), and
settings.taxonomy (only for term destinations) in the payload.
```

```bash
git add assets/admin/js/create-import/hooks/useCreateImport.js assets/admin/js/__tests__/useCreateImport.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 10: Thread step props through `CreateImportPage` — TDD

The current `<ActiveStep />` in `CreateImportPage` takes no props. Now Step 1 needs `sourceConfig` + `setSourceType`, and Step 4 needs `destinationType` / `postType` / `taxonomy` + three setters. Refactor the page to pass a per-step prop bag built from the wizard hook.

**Files:**
- Modify: `assets/admin/js/create-import/CreateImportPage.jsx`
- Modify: `assets/admin/js/__tests__/CreateImportPage.test.jsx`

- [ ] **Step 1: Update `CreateImportPage.test.jsx`'s mock helper to include the new hook keys + add two new assertions**

In the existing `mockHook( overrides )` helper, add the new state defaults:

```js
function mockHook( overrides = {} ) {
	useCreateImport.mockReturnValue( {
		name: '',
		description: '',
		currentStep: 0,
		status: 'draft',
		isSaving: false,
		error: null,
		sourceConfig: { type: '' },
		destinationType: '',
		postType: '',
		taxonomy: '',
		setName: jest.fn(),
		setDescription: jest.fn(),
		goToStep: jest.fn(),
		setSourceType: jest.fn(),
		setDestinationType: jest.fn(),
		setPostType: jest.fn(),
		setTaxonomy: jest.fn(),
		saveAsDraft: jest.fn().mockResolvedValue( 'imp-new' ),
		...overrides,
	} );
}
```

Append two new tests inside the existing `describe( 'CreateImportPage', ... )` block:

```js
it( 'Step 1 renders the source picker with the wizard sourceConfig', () => {
	mockHook( { currentStep: 0, sourceConfig: { type: 'api' } } );
	render( <CreateImportPage /> );
	// ChooseSourceStep is real now: it renders the four source-type cards.
	const apiCard = screen.getByText( 'API' ).closest( 'button' );
	expect( apiCard ).toHaveAttribute( 'data-selected', 'true' );
} );

it( 'Step 4 renders the destination picker with PostTypeSelector for post', () => {
	mockHook( { currentStep: 3, destinationType: 'post' } );
	render( <CreateImportPage /> );
	expect( screen.getByLabelText( /post type/i ) ).toBeInTheDocument();
} );
```

These rely on the real `ChooseSourceStep` / `DestinationStep` mounting under `<CreateImportPage>` rather than being mocked, so they're integration-style assertions. The `usePostTypes` import inside `PostTypeSelector` needs to be mocked at the test-file top level (same pattern as `DestinationStep.test.jsx`):

```js
jest.mock( '../shared/usePostTypes.js', () => ( {
	__esModule: true,
	usePostTypes: () => ( { postTypes: [], isLoading: false, error: null } ),
} ) );
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( { taxonomies: [], isLoading: false, error: null } ),
} ) );
```

Add these mock declarations to the existing top-of-file `jest.mock` block (alongside the `useCreateImport.js` mock).

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -15`
Expected: the two new tests fail. The page currently passes no props to `<ActiveStep />`, so `ChooseSourceStep`'s `sourceConfig` prop is `undefined` → crash on `sourceConfig.type === source.id`.

- [ ] **Step 3: Update `CreateImportPage.jsx` to build a per-step prop bag**

Replace the `CreateImportPage` function body:

```jsx
export function CreateImportPage() {
	const wizard = useCreateImport();
	const ActiveStep = STEPS[ wizard.currentStep ].component;
	const stepProps = propsForStep( wizard.currentStep, wizard );

	const handleSaveDraft = async () => {
		try {
			const id = await wizard.saveAsDraft();
			if ( id ) {
				window.location.href =
					'admin.php?page=flux-importer&created=' +
					encodeURIComponent( id );
			}
		} catch ( err ) {
			// Error already on wizard.error; redirect skipped intentionally.
		}
	};

	return (
		<div className="p-6">
			<PageHeader
				name={ wizard.name }
				description={ wizard.description }
				status={ wizard.status }
				isSaving={ wizard.isSaving }
				onNameChange={ wizard.setName }
				onDescriptionChange={ wizard.setDescription }
				onSaveDraft={ handleSaveDraft }
			/>
			<WizardLayout
				indicator={
					<StepIndicator
						steps={ STEPS }
						currentStep={ wizard.currentStep }
						onGoToStep={ wizard.goToStep }
					/>
				}
				content={
					<>
						<ActiveStep { ...stepProps } />
						<StepNavigation
							currentStep={ wizard.currentStep }
							lastStep={ LAST_STEP }
							onPrev={ () =>
								wizard.goToStep( wizard.currentStep - 1 )
							}
							onNext={ () =>
								wizard.goToStep( wizard.currentStep + 1 )
							}
						/>
					</>
				}
			/>
		</div>
	);
}

function propsForStep( index, wizard ) {
	if ( 0 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			onSelect: wizard.setSourceType,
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

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -10`
Expected: 8 passed (6 prior + 2 new).

- [ ] **Step 5: Full suite + lint + build**

Run: `nvm use 20 && npm test 2>&1 | tail -10` → 92 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -10` → successful.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-h): thread per-step props from useCreateImport to ActiveStep

CreateImportPage now derives a per-step prop bag from wizard state.
Step 1 receives {sourceConfig, onSelect=setSourceType}; Step 4
receives {destinationType, postType, taxonomy} plus three setters.
Other steps still receive no props (still "Coming soon" stubs).
Centralizing this in propsForStep keeps the JSX flat and makes
future-slice additions one-line edits.
```

```bash
git add assets/admin/js/create-import/CreateImportPage.jsx assets/admin/js/__tests__/CreateImportPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 11: Final gate + PR

- [ ] **Step 1: Run the full PHP suite (sanity)**

Run: `composer test 2>&1 | tail -5`
Expected: 408 PHP tests green (no PHP changes this slice).

- [ ] **Step 2: PHPStan + PHPCS**

Run: `composer phpstan 2>&1 | tail -3` → `[OK] No errors`.
Run: `composer style:check 2>&1 | tail -3` → silent.

- [ ] **Step 3: Run the full Jest suite**

Run: `nvm use 20 && npm test 2>&1 | tail -10`
Expected: 92 passed across ~15 suites (the new suites: restClient extension, usePostTypes, useTaxonomies, SelectableCard, PostTypeSelector, TaxonomySelector, ChooseSourceStep, DestinationStep, plus extended useCreateImport + CreateImportPage).

- [ ] **Step 4: JS lints + build**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → emits all three bundles successfully.
Run: `cat build/create-import.asset.php` → deps include `react`, `wp-api-fetch`, `wp-element`, `wp-i18n` (no new externals needed; api-fetch was already pulled in via the shared restClient).

- [ ] **Step 5: Tailwind sanity**

Run: `grep -c "\.flux-importer-app" build/create-import.css || true` → expect `>= 1`.
Run: `grep -c "\.bg-blue-50" build/create-import.css || true` → expect `>= 1` (SelectableCard's selected state).

- [ ] **Step 6: If any gate fails**

Fix inline, re-run only the failing gate, then re-run the suite that depends on it. Commit each fix as its own `fix(slice-h): <what>` commit. Never amend an earlier commit.

- [ ] **Step 7: Push branch**

Try SSH first; fall back to the `gh auth git-credential` HTTPS path if SSH agent isn't authed:

```bash
git push -u origin slice-h-wizard-source-destination-pickers 2>&1 | tail -10
```

If `Permission denied (publickey)`:

```bash
git -c credential.helper='!gh auth git-credential' push -u origin slice-h-wizard-source-destination-pickers 2>&1 | tail -10
```

- [ ] **Step 8: Open the PR**

Write `/tmp/flux-pr-body.md` via the Write tool with this body (NO `Generated with Claude Code` footer per global rule):

```markdown
## Summary

- Replaces the "Coming soon" stub in Step 1 (Choose Source) with a 4-card picker: API / File / XML / CSV. Source list is hardcoded in JS for now; future slice can switch to `fluxImporterSources` for third-party extensibility.
- Replaces the "Coming soon" stub in Step 4 (Set Destination) with a 3-card picker (post / user / term) plus a conditional sub-selector: PostTypeSelector (lazy `GET destinations/post-types`) for "post", TaxonomySelector (lazy `GET destinations/taxonomies`) for "term", nothing for "user".
- Adds two shared hooks (`usePostTypes`, `useTaxonomies`), a generic `SelectableCard`, and `PostTypeSelector` / `TaxonomySelector` components.
- Extends `useCreateImport` with `sourceConfig` / `destinationType` / `postType` / `taxonomy` state and their setters. `saveAsDraft` now sends `source_type`, `entity_type` (defaults to `'post'`), `post_type` (only for post destinations), and `settings.taxonomy` (only for term destinations) in the POST payload.
- Centralizes the `{success: true, data: X}` → `X` envelope unwrap in `restClient.js`. Fixes a Slice F production bug where MainPage's list was always empty (Jest mocks returned the unwrapped form, masking the issue).
- Threads per-step prop bags from `useCreateImport` to `<ActiveStep>` via a small `propsForStep` helper in `CreateImportPage`.

## Test plan

- [x] `composer test` — 408 PHP tests green (no PHP changes)
- [x] `composer phpstan` / `composer style:check` — clean
- [x] `npm test` — Jest 92 tests green
- [x] `npm run lint:js` / `lint:css` — silent
- [x] `npm run build` — emits all three bundles
- [x] `build/create-import.asset.php` includes `wp-element` and `wp-i18n`
- [x] Tailwind utilities scoped to `.flux-importer-app` in the new bundle
- [x] `useImporters` (Slice F) tests still pass after the restClient unwrap (the mocks already returned unwrapped arrays, so they're now accurate)
- [x] No regression: Slice D / E integration tests pass unchanged
```

```bash
gh pr create --base main --title "Slice H: Wizard Step 1 (Source) + Step 4 (Destination) Pickers" --body-file /tmp/flux-pr-body.md 2>&1
```

(Per global rule: PR body has no "Generated with Claude Code" footer.)

---

## Summary

11 tasks. The slice ships:

- 5 new JS files (2 hooks + 3 components)
- 7 new Jest spec files
- 5 modified JS files (restClient unwrap, useCreateImport extension, CreateImportPage prop threading, 2 step body replacements)
- 3 modified Jest spec files (restClient extension, useCreateImport extension, CreateImportPage prop threading)
- ~36 new Jest assertions (Jest 56 → 92)
- No PHP changes; PHP suite stays at 408

## Self-Review Notes

- **Spec coverage:** Every bullet in the spec's "New files" / "Modified" lists maps to at least one task. restClient unwrap → Task 1. usePostTypes → Task 2. useTaxonomies → Task 3. SelectableCard → Task 4. PostTypeSelector → Task 5. TaxonomySelector → Task 6. ChooseSourceStep → Task 7. DestinationStep → Task 8. useCreateImport state + payload → Task 9. CreateImportPage threading → Task 10. Final gate → Task 11.
- **Type consistency:** `usePostTypes` returns `{postTypes, isLoading, error}` consistently across Tasks 2, 5, 10. `useTaxonomies` returns `{taxonomies, isLoading, error}` across Tasks 3, 6, 10. `SelectableCard` props (`title, description, isSelected, onClick`) match across Tasks 4, 7, 8. `ChooseSourceStep` accepts `{sourceConfig, onSelect}` consistently in Tasks 7 + 10. `DestinationStep` accepts `{destinationType, postType, taxonomy, onDestinationTypeChange, onPostTypeChange, onTaxonomyChange}` consistently in Tasks 8 + 10. The `saveAsDraft` payload shape in Task 9 matches the spec's "Save-as-Draft payload shape" decision section.
- **No placeholders:** Every step has either a complete code block or an exact shell command + expected output.
- **Ordering rationale:** restClient unwrap (Task 1) lands first so the new hooks in Tasks 2/3 can rely on unwrapped responses. Hooks (Tasks 2, 3) precede components that use them (Tasks 5, 6). Generic SelectableCard (Task 4) precedes consumers (Tasks 7, 8). Step components (Tasks 7, 8) land before the prop-threading change (Task 10) so the integration test in Task 10 can render real bodies. useCreateImport extension (Task 9) lands before Task 10's prop threading because the threading depends on the new state keys.
- **Risks acknowledged:** Slice F's MainPage starts working in production after the restClient unwrap — if a real test reveals additional bugs (column missing, format mismatch), those land as `fix(slice-h): ...` commits. Lazy-load fetch storm on rapid destinationType toggling is acceptable. `setSourceType` produces a new `sourceConfig` object each call (intentional — merges via `(prev) => ({...prev, type})` so Slice I can keep its own keys when adding url/method/etc.).

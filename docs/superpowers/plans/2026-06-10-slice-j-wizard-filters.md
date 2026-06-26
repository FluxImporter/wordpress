# Slice J — Wizard Step 3 (Filters) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the "Coming soon" stub in Step 3 (Filters) with a working filter editor: dynamic list of `{field, operator, value}` rules, AND/OR toggle, all 15 operators from §11, and a debounced live preview that calls `POST /filter-records` against a 25-record sample. Preview pane shows "N of M records pass" + first 3 passing records as JSON. Rule values thread into `useCreateImport.filters[]` + `filterLogic`; `saveAsDraft` POSTs them as `filters` + `filter_logic` at the top level.

**Architecture:** `FiltersStep` becomes a thin orchestrator. Empty-state branch when `sourceConfig` isn't runnable (`type` is `''`/`xml`/`csv`, or `url`/`file_id` missing). Otherwise mounts `FilterRulesEditor` (handles its own array via a single `onChange(nextRules)` callback — mirrors Slice I's `HeadersEditor`) and `FilterPreview`. Sample comes from Slice I's `usePreviewRecords` with `limit: 25`, auto-fetched once on mount. A new shared `useFilterRecords` hook (stateless / Slice H cancellation pattern) wraps `POST /filter-records`. 300ms debounce lives in `FiltersStep`'s `useEffect`. `useCreateImport` grows `filters[]` (default `[]`) + `filterLogic` (default `'AND'`) + `updateFilters` + `setFilterLogic`.

**Tech Stack:** Pure JS slice — no PHP changes. JS toolchain from Slices F–I: `@wordpress/scripts` ^27, Jest with `@testing-library/react` ^14 + `@testing-library/jest-dom` ^6 + `@wordpress/{element,i18n,data,notices}` as devDeps. PHP suite stays at 408 tests; Jest grows from 146 → ~180.

**Reference spec:** `docs/superpowers/specs/2026-06-10-slice-j-wizard-filters-design.md`

**Important global rules for every commit in this plan:**
- **Never** add `Co-Authored-By: Claude` or any AI-attribution trailer to commits.
- **Never** add a `Generated with Claude Code` footer to PR bodies.
- Use the Write tool to create `/tmp/flux-commit-msg.txt` for every commit message — HEREDOC corrupts commits with `cat -n` line-number prefixes in this environment. Then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- Always `nvm use 20` before any `npm` command (system Node 16 fails the @wordpress/scripts engine constraint).
- After Prettier auto-fix via `npm run lint:js -- --fix`, verify tests still pass — formatting should NEVER change behavior.
- Use `useId()` + sibling `<label htmlFor>` / `<input id>` for `jsx-a11y/label-has-associated-control` compliance (NOT wrapped `<label><span>...<input /></label>`).
- Place `/* translators: */` comments as **real JS line comments inside `sprintf()` directly above the `__()` call** — NOT as JSX `{ /* ... */ }` blocks.
- For ternary chains that ESLint's `no-nested-ternary` rejects, refactor to `if / else if / else`.
- Anchor card / button-matching regex in tests (e.g., `/^add rule$/i`) to avoid accidental description matches.

---

## File Structure

### Created — JS source

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/shared/useFilterRecords.js` | Lazy POST to `filter-records`; returns `{filtered, isLoading, error, run}` |
| `assets/admin/js/create-import/components/FilterRuleRow.jsx` | Single rule row: field/operator/value controlled inputs; value hidden for `is_empty` / `is_not_empty` |
| `assets/admin/js/create-import/components/FilterRulesEditor.jsx` | Array of rows + Add + AND/OR `<select>` |
| `assets/admin/js/create-import/components/FilterPreview.jsx` | Empty / loading / error / populated states for "N of M records pass" + sample |

### Created — Jest tests

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/__tests__/useFilterRecords.test.js` | Loading/error/data; POST path + payload |
| `assets/admin/js/__tests__/FilterRuleRow.test.jsx` | Render, all 15 operators selectable, value hidden for `is_empty`/`is_not_empty`, field/op/value wiring |
| `assets/admin/js/__tests__/FilterRulesEditor.test.jsx` | Render rows, Add appends, Remove drops, AND/OR change fires onLogicChange |
| `assets/admin/js/__tests__/FilterPreview.test.jsx` | Empty / loading / error / populated states |
| `assets/admin/js/__tests__/FiltersStep.test.jsx` | Empty-state when sourceConfig invalid; sample fetch on mount; debounced filter-records call after rule change |

### Modified

| Path | Change |
|------|--------|
| `assets/admin/js/create-import/hooks/useCreateImport.js` | Add `filters`/`filterLogic` state + `updateFilters`/`setFilterLogic`; extend `saveAsDraft` payload |
| `assets/admin/js/__tests__/useCreateImport.test.js` | New assertions for setters + extended payload; patch existing saveAsDraft expectations |
| `assets/admin/js/create-import/CreateImportPage.jsx` | `propsForStep(2, wizard)` returns the Step 3 prop bag |
| `assets/admin/js/__tests__/CreateImportPage.test.jsx` | Mock FiltersStep; assert Step 3 receives the prop bag |
| `assets/admin/js/create-import/steps/FiltersStep.jsx` | Replace stub with orchestrator |

---

## Task 1: `useFilterRecords` hook — TDD

Lazy POST to `filter-records`. Stateless — the consumer triggers via `run({records, filters, logic})`. Slice H cancellation pattern.

**Files:**
- Create: `assets/admin/js/shared/useFilterRecords.js`
- Create: `assets/admin/js/__tests__/useFilterRecords.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useFilterRecords.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useFilterRecords } from '../shared/useFilterRecords.js';

describe( 'useFilterRecords', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle with empty filtered list', () => {
		const { result } = renderHook( () => useFilterRecords() );
		expect( result.current.filtered ).toEqual( [] );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs to filter-records and stores the filtered list', async () => {
		restClient.post.mockResolvedValue( [
			{ id: 1, status: 'published' },
		] );
		const { result } = renderHook( () => useFilterRecords() );

		act( () => {
			result.current.run( {
				records: [
					{ id: 1, status: 'published' },
					{ id: 2, status: 'draft' },
				],
				filters: [
					{ field: 'status', operator: 'equals', value: 'published' },
				],
				logic: 'AND',
			} );
		} );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () =>
			expect( result.current.isLoading ).toBe( false )
		);

		expect( restClient.post ).toHaveBeenCalledWith( 'filter-records', {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			filters: [
				{ field: 'status', operator: 'equals', value: 'published' },
			],
			logic: 'AND',
		} );
		expect( result.current.filtered ).toEqual( [
			{ id: 1, status: 'published' },
		] );
		expect( result.current.error ).toBeNull();
	} );

	it( 'tolerates a non-array response by falling back to []', async () => {
		restClient.post.mockResolvedValue( null );
		const { result } = renderHook( () => useFilterRecords() );

		await act( async () => {
			await result.current.run( {
				records: [],
				filters: [],
				logic: 'AND',
			} );
		} );

		expect( result.current.filtered ).toEqual( [] );
	} );

	it( 'exposes error and empty filtered list on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'invalid_filters',
			message: 'bad',
			status: 422,
		} );
		const { result } = renderHook( () => useFilterRecords() );

		await act( async () => {
			await result.current.run( {
				records: [ { id: 1 } ],
				filters: [
					{ field: 'status', operator: 'equals', value: 'x' },
				],
				logic: 'AND',
			} );
		} );

		expect( result.current.filtered ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'invalid_filters',
			message: 'bad',
			status: 422,
		} );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useFilterRecords 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/useFilterRecords.js`**

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useFilterRecords() {
	const [ filtered, setFiltered ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( { records, filters, logic } ) => {
		setIsLoading( true );
		setError( null );
		try {
			const response = await restClient.post( 'filter-records', {
				records,
				filters,
				logic,
			} );
			if ( cancelledRef.current ) {
				return;
			}
			setFiltered( Array.isArray( response ) ? response : [] );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setFiltered( [] );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	return { filtered, isLoading, error, run };
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useFilterRecords 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~150 passed (146 prior + 4 new).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent (use `-- --fix` if Prettier wants reflow).

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt` via Write tool (NOT HEREDOC):

```
feat(slice-j): add useFilterRecords hook

Lazy hook that POSTs to /filter-records with {records, filters,
logic}. Returns {filtered, isLoading, error, run}. Non-array
responses fall back to []. Same cancellation pattern as
usePreviewRecords / useFileUpload / useDetectRecordPath: useRef
flag set on unmount, every setter guarded after the await.
```

```bash
git add assets/admin/js/shared/useFilterRecords.js assets/admin/js/__tests__/useFilterRecords.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 2: `FilterRuleRow` component — TDD

Single rule row: field text input, operator `<select>` (all 15 from §11), value text input. Value input is hidden when operator is `is_empty` / `is_not_empty`. Controlled by parent: `{value: rule, onChange(nextRule), onRemove()}`.

**Files:**
- Create: `assets/admin/js/create-import/components/FilterRuleRow.jsx`
- Create: `assets/admin/js/__tests__/FilterRuleRow.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/FilterRuleRow.test.jsx`:

```jsx
import { render, screen, fireEvent } from '@testing-library/react';
import { FilterRuleRow } from '../create-import/components/FilterRuleRow.jsx';

const baseRule = { field: 'status', operator: 'equals', value: 'published' };

describe( 'FilterRuleRow', () => {
	it( 'renders inputs prefilled from value', () => {
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect( screen.getByLabelText( /field/i ) ).toHaveValue( 'status' );
		expect( screen.getByLabelText( /operator/i ) ).toHaveValue( 'equals' );
		expect( screen.getByLabelText( /value/i ) ).toHaveValue( 'published' );
	} );

	it( 'typing field fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /field/i ), {
			target: { value: 'category' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			field: 'category',
			operator: 'equals',
			value: 'published',
		} );
	} );

	it( 'changing operator fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /operator/i ), {
			target: { value: 'not_equals' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			field: 'status',
			operator: 'not_equals',
			value: 'published',
		} );
	} );

	it( 'typing value fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /value/i ), {
			target: { value: 'draft' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			field: 'status',
			operator: 'equals',
			value: 'draft',
		} );
	} );

	it( 'all 15 operators are selectable', () => {
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		const select = screen.getByLabelText( /operator/i );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [
			'equals',
			'not_equals',
			'contains',
			'not_contains',
			'starts_with',
			'ends_with',
			'greater_than',
			'less_than',
			'greater_or_equal',
			'less_or_equal',
			'is_empty',
			'is_not_empty',
			'in_list',
			'not_in_list',
			'regex',
		] );
	} );

	it( 'hides the value input when operator is is_empty', () => {
		render(
			<FilterRuleRow
				value={ { field: 'meta', operator: 'is_empty', value: '' } }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect( screen.queryByLabelText( /value/i ) ).not.toBeInTheDocument();
	} );

	it( 'hides the value input when operator is is_not_empty', () => {
		render(
			<FilterRuleRow
				value={ { field: 'meta', operator: 'is_not_empty', value: '' } }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect( screen.queryByLabelText( /value/i ) ).not.toBeInTheDocument();
	} );

	it( 'Remove fires onRemove', () => {
		const onRemove = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ () => {} }
				onRemove={ onRemove }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^remove rule$/i } )
		);
		expect( onRemove ).toHaveBeenCalled();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- FilterRuleRow 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/FilterRuleRow.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const OPERATORS = [
	{ id: 'equals', label: 'equals' },
	{ id: 'not_equals', label: 'not equals' },
	{ id: 'contains', label: 'contains' },
	{ id: 'not_contains', label: 'not contains' },
	{ id: 'starts_with', label: 'starts with' },
	{ id: 'ends_with', label: 'ends with' },
	{ id: 'greater_than', label: 'greater than' },
	{ id: 'less_than', label: 'less than' },
	{ id: 'greater_or_equal', label: 'greater or equal' },
	{ id: 'less_or_equal', label: 'less or equal' },
	{ id: 'is_empty', label: 'is empty' },
	{ id: 'is_not_empty', label: 'is not empty' },
	{ id: 'in_list', label: 'in list (comma-separated)' },
	{ id: 'not_in_list', label: 'not in list (comma-separated)' },
	{ id: 'regex', label: 'matches regex' },
];

const VALUELESS = new Set( [ 'is_empty', 'is_not_empty' ] );

export function FilterRuleRow( { value, onChange, onRemove } ) {
	const fieldId = useId();
	const operatorId = useId();
	const valueId = useId();

	const valueless = VALUELESS.has( value.operator );

	return (
		<li className="flex items-end gap-2">
			<div className="flex-1">
				<label
					htmlFor={ fieldId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Field', 'flux-importer' ) }
				</label>
				<input
					id={ fieldId }
					type="text"
					value={ value.field }
					onChange={ ( e ) =>
						onChange( { ...value, field: e.target.value } )
					}
					placeholder={ __( 'e.g. status', 'flux-importer' ) }
					className="block w-full rounded border border-gray-300 px-3 py-2"
				/>
			</div>

			<div className="flex-1">
				<label
					htmlFor={ operatorId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Operator', 'flux-importer' ) }
				</label>
				<select
					id={ operatorId }
					value={ value.operator }
					onChange={ ( e ) =>
						onChange( { ...value, operator: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					{ OPERATORS.map( ( op ) => (
						<option key={ op.id } value={ op.id }>
							{ op.label }
						</option>
					) ) }
				</select>
			</div>

			{ ! valueless && (
				<div className="flex-1">
					<label
						htmlFor={ valueId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Value', 'flux-importer' ) }
					</label>
					<input
						id={ valueId }
						type="text"
						value={ value.value }
						onChange={ ( e ) =>
							onChange( { ...value, value: e.target.value } )
						}
						className="block w-full rounded border border-gray-300 px-3 py-2"
					/>
				</div>
			) }

			<button
				type="button"
				onClick={ onRemove }
				className="rounded border border-red-300 px-3 py-2 text-sm text-red-700 hover:bg-red-50"
			>
				{ __( 'Remove rule', 'flux-importer' ) }
			</button>
		</li>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- FilterRuleRow 2>&1 | tail -10`
Expected: `Tests: 8 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~158 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-j): add FilterRuleRow component

Single rule row: field text input, operator <select> covering all
15 operators from §11, value text input. Value input is hidden
(not disabled) when operator is is_empty / is_not_empty — those
operators don't take a comparison value. Controlled by parent via
{value, onChange(nextRule), onRemove}. useId() + sibling
<label htmlFor> for jsx-a11y compliance.
```

```bash
git add assets/admin/js/create-import/components/FilterRuleRow.jsx assets/admin/js/__tests__/FilterRuleRow.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: `FilterRulesEditor` component — TDD

Wraps an array of `FilterRuleRow` + the AND/OR `<select>` + Add Rule button. Controlled by parent: `{value: rules[], onChange(nextRules), logic, onLogicChange(nextLogic)}`. Handles Add / Remove / per-row patching internally.

**Files:**
- Create: `assets/admin/js/create-import/components/FilterRulesEditor.jsx`
- Create: `assets/admin/js/__tests__/FilterRulesEditor.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/FilterRulesEditor.test.jsx`:

```jsx
import { render, screen, fireEvent } from '@testing-library/react';
import { FilterRulesEditor } from '../create-import/components/FilterRulesEditor.jsx';

describe( 'FilterRulesEditor', () => {
	it( 'renders one row per rule', () => {
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'published' },
					{ field: 'type', operator: 'not_equals', value: 'draft' },
				] }
				onChange={ () => {} }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		expect( screen.getByDisplayValue( 'status' ) ).toBeInTheDocument();
		expect( screen.getByDisplayValue( 'type' ) ).toBeInTheDocument();
	} );

	it( 'Add rule appends a default rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'a' },
				] }
				onChange={ onChange }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		fireEvent.click( screen.getByRole( 'button', { name: /^add rule$/i } ) );
		expect( onChange ).toHaveBeenCalledWith( [
			{ field: 'status', operator: 'equals', value: 'a' },
			{ field: '', operator: 'equals', value: '' },
		] );
	} );

	it( 'editing a row fires onChange with the patched array', () => {
		const onChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'a' },
					{ field: 'type', operator: 'equals', value: 'b' },
				] }
				onChange={ onChange }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		const fields = screen.getAllByLabelText( /field/i );
		fireEvent.change( fields[ 0 ], { target: { value: 'category' } } );
		expect( onChange ).toHaveBeenCalledWith( [
			{ field: 'category', operator: 'equals', value: 'a' },
			{ field: 'type', operator: 'equals', value: 'b' },
		] );
	} );

	it( 'Remove rule drops the row at that index', () => {
		const onChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'a' },
					{ field: 'type', operator: 'equals', value: 'b' },
				] }
				onChange={ onChange }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		const removeButtons = screen.getAllByRole( 'button', {
			name: /^remove rule$/i,
		} );
		fireEvent.click( removeButtons[ 0 ] );
		expect( onChange ).toHaveBeenCalledWith( [
			{ field: 'type', operator: 'equals', value: 'b' },
		] );
	} );

	it( 'AND/OR <select> renders the current logic and fires onLogicChange', () => {
		const onLogicChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [] }
				onChange={ () => {} }
				logic="OR"
				onLogicChange={ onLogicChange }
			/>
		);
		const select = screen.getByLabelText( /match logic/i );
		expect( select ).toHaveValue( 'OR' );
		fireEvent.change( select, { target: { value: 'AND' } } );
		expect( onLogicChange ).toHaveBeenCalledWith( 'AND' );
	} );

	it( 'renders Add rule even when value is empty', () => {
		render(
			<FilterRulesEditor
				value={ [] }
				onChange={ () => {} }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: /^add rule$/i } )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- FilterRulesEditor 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/FilterRulesEditor.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FilterRuleRow } from './FilterRuleRow.jsx';

const DEFAULT_RULE = { field: '', operator: 'equals', value: '' };

export function FilterRulesEditor( {
	value,
	onChange,
	logic,
	onLogicChange,
} ) {
	const logicId = useId();
	const rules = Array.isArray( value ) ? value : [];

	const patchRow = ( index, nextRule ) => {
		onChange(
			rules.map( ( rule, i ) => ( i === index ? nextRule : rule ) )
		);
	};

	const removeRow = ( index ) => {
		onChange( rules.filter( ( _, i ) => i !== index ) );
	};

	const addRow = () => {
		onChange( [ ...rules, DEFAULT_RULE ] );
	};

	return (
		<div className="mt-4">
			<div className="mb-3">
				<label
					htmlFor={ logicId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'Match logic', 'flux-importer' ) }
				</label>
				<select
					id={ logicId }
					value={ logic }
					onChange={ ( e ) => onLogicChange( e.target.value ) }
					className="block rounded border border-gray-300 px-3 py-2"
				>
					<option value="AND">
						{ __( 'AND — every rule must match', 'flux-importer' ) }
					</option>
					<option value="OR">
						{ __( 'OR — any rule must match', 'flux-importer' ) }
					</option>
				</select>
			</div>

			<ul className="space-y-3">
				{ rules.map( ( rule, index ) => (
					<FilterRuleRow
						key={ index }
						value={ rule }
						onChange={ ( nextRule ) => patchRow( index, nextRule ) }
						onRemove={ () => removeRow( index ) }
					/>
				) ) }
			</ul>

			<button
				type="button"
				onClick={ addRow }
				className="mt-3 rounded border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50"
			>
				{ __( 'Add rule', 'flux-importer' ) }
			</button>
		</div>
	);
}
```

The `key={index}` is acceptable here because rows don't reorder.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- FilterRulesEditor 2>&1 | tail -10`
Expected: `Tests: 6 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~164 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-j): add FilterRulesEditor component

Wraps an array of FilterRuleRow + an AND/OR <select> + an Add rule
button. Controlled by parent via {value, onChange(nextRules), logic,
onLogicChange(nextLogic)} — single onChange that emits the whole
array up (mirrors Slice I's HeadersEditor). The editor handles Add /
Remove / per-row patching internally so the parent (FiltersStep)
doesn't have to know the row shape.
```

```bash
git add assets/admin/js/create-import/components/FilterRulesEditor.jsx assets/admin/js/__tests__/FilterRulesEditor.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: `FilterPreview` component — TDD

Renders the live preview pane. Props: `{total, filtered, isLoading, error, hasRun}`. States:
- error → `role="alert"` with the message
- isLoading → "Filtering sample…"
- !hasRun → "Add a rule to see what passes." (hint state)
- populated → "N of M records pass" + `<pre>` JSON of the first passing record (or empty list note)

**Files:**
- Create: `assets/admin/js/create-import/components/FilterPreview.jsx`
- Create: `assets/admin/js/__tests__/FilterPreview.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/FilterPreview.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { FilterPreview } from '../create-import/components/FilterPreview.jsx';

describe( 'FilterPreview', () => {
	it( 'shows the hint when no rules have run yet', () => {
		render(
			<FilterPreview
				total={ 10 }
				filtered={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ false }
			/>
		);
		expect( screen.getByText( /add a rule to see/i ) ).toBeInTheDocument();
	} );

	it( 'shows the loading state', () => {
		render(
			<FilterPreview
				total={ 10 }
				filtered={ [] }
				isLoading={ true }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /filtering sample/i ) ).toBeInTheDocument();
	} );

	it( 'shows the error alert', () => {
		render(
			<FilterPreview
				total={ 10 }
				filtered={ [] }
				isLoading={ false }
				error={ { message: 'bad regex' } }
				hasRun={ true }
			/>
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /bad regex/i );
	} );

	it( 'shows "N of M records pass" + first record JSON when populated', () => {
		render(
			<FilterPreview
				total={ 5 }
				filtered={ [
					{ id: 1, title: 'A' },
					{ id: 2, title: 'B' },
				] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect(
			screen.getByText( /2 of 5 records pass/i )
		).toBeInTheDocument();
		const pre = screen.getByTestId( 'filter-preview-json' );
		expect( pre.textContent ).toContain( '"title": "A"' );
	} );

	it( 'shows "0 of M records pass" when filtered is empty', () => {
		render(
			<FilterPreview
				total={ 5 }
				filtered={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect(
			screen.getByText( /0 of 5 records pass/i )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- FilterPreview 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/FilterPreview.jsx`**

```jsx
import { __, sprintf } from '@wordpress/i18n';

export function FilterPreview( { total, filtered, isLoading, error, hasRun } ) {
	if ( error ) {
		return (
			<div
				role="alert"
				className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ error.message || __( 'Filtering failed.', 'flux-importer' ) }
			</div>
		);
	}

	if ( isLoading ) {
		return (
			<p className="mt-4 text-sm text-gray-600">
				{ __( 'Filtering sample…', 'flux-importer' ) }
			</p>
		);
	}

	if ( ! hasRun ) {
		return (
			<p className="mt-4 text-sm text-gray-500">
				{ __(
					'Add a rule to see what passes.',
					'flux-importer'
				) }
			</p>
		);
	}

	const countLabel = sprintf(
		// translators: 1: number of records that pass, 2: total sample size.
		__( '%1$d of %2$d records pass', 'flux-importer' ),
		filtered.length,
		total
	);

	return (
		<div className="mt-4">
			<p className="text-sm font-medium text-gray-700">{ countLabel }</p>
			{ filtered.length > 0 && (
				<pre
					data-testid="filter-preview-json"
					className="mt-2 overflow-auto rounded border border-gray-200 bg-gray-50 p-3 text-xs"
				>
					{ JSON.stringify( filtered[ 0 ], null, 2 ) }
				</pre>
			) }
		</div>
	);
}
```

The `// translators:` comment is a real JS line comment inside `sprintf()` directly above `__()` — Slice H's lint required this exact placement.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- FilterPreview 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~169 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-j): add FilterPreview component

Renders the live preview pane. Four states: hint (no rules run yet),
loading (filtering sample), error (role=alert), or populated
("N of M records pass" + first passing record as pretty-printed JSON
in a pre). Translators comment is a real JS line comment inside
sprintf() above __() — matches the Slice H lint contract.
```

```bash
git add assets/admin/js/create-import/components/FilterPreview.jsx assets/admin/js/__tests__/FilterPreview.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: Extend `useCreateImport` — TDD

Add `filters: []`, `filterLogic: 'AND'`, `updateFilters(next)`, `setFilterLogic(next)`. Extend `saveAsDraft` payload to include `filters` + `filter_logic` at top level.

**Files:**
- Modify: `assets/admin/js/create-import/hooks/useCreateImport.js`
- Modify: `assets/admin/js/__tests__/useCreateImport.test.js`

- [ ] **Step 1: Add failing tests inside the existing `describe( 'useCreateImport', ... )` block**

Append these new tests to `assets/admin/js/__tests__/useCreateImport.test.js`:

```js
it( 'initializes filters as empty array and filterLogic as AND', () => {
	const { result } = renderHook( () => useCreateImport() );
	expect( result.current.filters ).toEqual( [] );
	expect( result.current.filterLogic ).toBe( 'AND' );
} );

it( 'updateFilters replaces the filters array', () => {
	const { result } = renderHook( () => useCreateImport() );
	const next = [
		{ field: 'status', operator: 'equals', value: 'published' },
	];
	act( () => result.current.updateFilters( next ) );
	expect( result.current.filters ).toEqual( next );
} );

it( 'setFilterLogic updates the logic', () => {
	const { result } = renderHook( () => useCreateImport() );
	act( () => result.current.setFilterLogic( 'OR' ) );
	expect( result.current.filterLogic ).toBe( 'OR' );
} );

it( 'saveAsDraft includes filters and filter_logic in the payload', async () => {
	restClient.post.mockResolvedValue( { id: 'imp-new' } );
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setName( 'P' ) );
	act( () => result.current.setSourceType( 'api' ) );
	act( () =>
		result.current.updateFilters( [
			{ field: 'status', operator: 'equals', value: 'published' },
		] )
	);
	act( () => result.current.setFilterLogic( 'OR' ) );

	await act( async () => {
		await result.current.saveAsDraft();
	} );

	expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
		name: 'P',
		description: '',
		status: 'draft',
		source_type: 'api',
		source_config: { type: 'api' },
		filters: [
			{ field: 'status', operator: 'equals', value: 'published' },
		],
		filter_logic: 'OR',
		entity_type: 'post',
		post_type: '',
		settings: {},
	} );
} );
```

Also patch every **existing** `saveAsDraft` test that asserts the POST payload with `toHaveBeenCalledWith`. Currently there are four such tests; they need `filters: []` and `filter_logic: 'AND'` added to their expected payloads. The four tests to patch:

**Test 1**: "saveAsDraft POSTs to importers and resolves with the new id" — add fields:
```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Products',
	description: 'Legacy API products',
	status: 'draft',
	source_type: '',
	source_config: { type: '' },
	filters: [],
	filter_logic: 'AND',
	entity_type: 'post',
	post_type: '',
	settings: {},
} );
```

**Test 2**: "saveAsDraft sends source_type + entity_type + post_type for post destinations":
```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Products',
	description: '',
	status: 'draft',
	source_type: 'api',
	source_config: { type: 'api' },
	filters: [],
	filter_logic: 'AND',
	entity_type: 'post',
	post_type: 'page',
	settings: {},
} );
```

**Test 3**: "saveAsDraft sends settings.taxonomy for term destinations":
```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Genres',
	description: '',
	status: 'draft',
	source_type: 'api',
	source_config: { type: 'api' },
	filters: [],
	filter_logic: 'AND',
	entity_type: 'term',
	post_type: '',
	settings: { taxonomy: 'category' },
} );
```

**Test 4**: "saveAsDraft defaults entity_type to 'post' when destinationType is empty":
```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'X',
	description: '',
	status: 'draft',
	source_type: '',
	source_config: { type: '' },
	filters: [],
	filter_logic: 'AND',
	entity_type: 'post',
	post_type: '',
	settings: {},
} );
```

There may also be a Slice I "saveAsDraft includes source_config" test; if that test's expected payload doesn't already include `filters` / `filter_logic`, add them too.

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -25`
Expected: 8 failures total — the 4 new tests fail (`filters undefined`, `filterLogic undefined`, `updateFilters is not a function`, `filter_logic missing in payload`); the 4 modified existing tests fail because `filters` / `filter_logic` aren't in the payload yet.

- [ ] **Step 3: Implement the hook changes in `assets/admin/js/create-import/hooks/useCreateImport.js`**

Add the two new `useState` declarations after the existing `taxonomy` state (around line 17):

```js
const [ filters, setFilters ] = useState( [] );
const [ filterLogic, setFilterLogic ] = useState( 'AND' );
```

Add the `updateFilters` callback after `updateSourceConfig`:

```js
const updateFilters = useCallback( ( next ) => {
	setFilters( Array.isArray( next ) ? next : [] );
}, [] );
```

(No new `setFilterLogic` callback needed — the bare `useState` setter is exposed directly.)

Extend the `saveAsDraft` payload to include `filters` + `filter_logic`. The full payload becomes:

```js
const payload = {
	name,
	description,
	status: 'draft',
	source_type: sourceConfig.type || '',
	source_config: sourceConfig,
	filters,
	filter_logic: filterLogic,
	entity_type: entityType,
	post_type: 'post' === entityType ? postType || '' : '',
	settings: 'term' === entityType && taxonomy ? { taxonomy } : {},
};
```

Update the `useCallback` deps for `saveAsDraft` to include `filters` and `filterLogic`:

```js
}, [
	name,
	description,
	sourceConfig,
	filters,
	filterLogic,
	destinationType,
	postType,
	taxonomy,
] );
```

Add `filters`, `filterLogic`, `updateFilters`, `setFilterLogic` to the returned object:

```js
return {
	name,
	description,
	currentStep,
	status,
	isSaving,
	error,
	sourceConfig,
	filters,
	filterLogic,
	destinationType,
	postType,
	taxonomy,
	setName,
	setDescription,
	goToStep,
	setSourceType,
	updateSourceConfig,
	updateFilters,
	setFilterLogic,
	setDestinationType,
	setPostType,
	setTaxonomy,
	saveAsDraft,
};
```

- [ ] **Step 4: Run to verify the new + modified tests pass**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -10`
Expected: all useCreateImport tests pass.

- [ ] **Step 5: Run the full Jest suite**

Run: `nvm use 20 && npm test 2>&1 | tail -10`
Expected: ~173 passed. **NOTE:** Some `CreateImportPage.test.jsx` tests may break if they assert the `mockHook` default doesn't include the new keys. Slice I's experience: those tests use `mockHook({ ...overrides })` which spreads the new defaults from the helper, so they should stay green. If they fail, you can patch the `mockHook` helper to include `filters: []` and `filterLogic: 'AND'` defaults. Don't add the new keys to other tests' overrides — just the helper.

- [ ] **Step 6: Lint**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-j): add filters + filterLogic state and payload

useCreateImport gains filters[] (default []), filterLogic (default
'AND'), updateFilters(next), and exposes the bare setFilterLogic
setter. saveAsDraft sends filters + filter_logic at the top level
of the importer payload (matching §10's record format).
```

```bash
git add assets/admin/js/create-import/hooks/useCreateImport.js assets/admin/js/__tests__/useCreateImport.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: `FiltersStep` orchestrator — TDD

Replace the "Coming soon" stub with the orchestrator: empty-state branch when source isn't runnable; otherwise fetch sample via `usePreviewRecords` (limit 25), mount `<FilterRulesEditor>` + `<FilterPreview>`, debounce filter-records calls 300ms.

**Files:**
- Modify: `assets/admin/js/create-import/steps/FiltersStep.jsx`
- Create: `assets/admin/js/__tests__/FiltersStep.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/FiltersStep.test.jsx`:

```jsx
jest.mock( '../shared/usePreviewRecords.js', () => ( {
	__esModule: true,
	usePreviewRecords: jest.fn(),
} ) );
jest.mock( '../shared/useFilterRecords.js', () => ( {
	__esModule: true,
	useFilterRecords: jest.fn(),
} ) );

import { render, screen, act } from '@testing-library/react';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';
import { useFilterRecords } from '../shared/useFilterRecords.js';
import { FiltersStep } from '../create-import/steps/FiltersStep.jsx';

describe( 'FiltersStep', () => {
	let runPreviewMock;
	let runFilterMock;

	beforeEach( () => {
		runPreviewMock = jest.fn();
		runFilterMock = jest.fn();
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		useFilterRecords.mockReturnValue( {
			filtered: [],
			isLoading: false,
			error: null,
			run: runFilterMock,
		} );
	} );

	const renderIt = ( props = {} ) =>
		render(
			<FiltersStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				updateFilters={ jest.fn() }
				setFilterLogic={ jest.fn() }
				{ ...props }
			/>
		);

	it( 'shows empty-state when sourceConfig.type is empty', () => {
		renderIt( { sourceConfig: { type: '' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when sourceConfig.type is xml', () => {
		renderIt( { sourceConfig: { type: 'xml' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when sourceConfig.type is csv', () => {
		renderIt( { sourceConfig: { type: 'csv' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when api sourceConfig has no url', () => {
		renderIt( { sourceConfig: { type: 'api' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when file sourceConfig has no file_id', () => {
		renderIt( { sourceConfig: { type: 'file' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'fetches a 25-record sample on mount when sourceConfig is runnable (api)', () => {
		renderIt( {
			sourceConfig: { type: 'api', url: 'https://x', method: 'GET' },
		} );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );
		expect( runPreviewMock ).toHaveBeenCalledWith( {
			type: 'api',
			config: { type: 'api', url: 'https://x', method: 'GET' },
			limit: 25,
		} );
	} );

	it( 'fetches a 25-record sample on mount when sourceConfig is runnable (file)', () => {
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 7,
				file_type: 'json',
			},
		} );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );
		expect( runPreviewMock ).toHaveBeenCalledWith( {
			type: 'file',
			config: { type: 'file', file_id: 7, file_type: 'json' },
			limit: 25,
		} );
	} );

	it( 'shows the editor + preview when sample is loaded', () => {
		usePreviewRecords.mockReturnValue( {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		renderIt();
		expect(
			screen.getByRole( 'button', { name: /^add rule$/i } )
		).toBeInTheDocument();
		expect( screen.getByLabelText( /match logic/i ) ).toBeInTheDocument();
		expect( screen.getByText( /add a rule to see/i ) ).toBeInTheDocument();
	} );

	it( 'shows the sample-fetch error in role=alert', () => {
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: { message: 'sample failed' },
			run: runPreviewMock,
		} );
		renderIt();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			/sample failed/i
		);
	} );

	it( 'debounces filter-records calls 300ms after a rule change', () => {
		jest.useFakeTimers();
		usePreviewRecords.mockReturnValue( {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		const { rerender } = render(
			<FiltersStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [
					{ field: 'status', operator: 'equals', value: 'a' },
				] }
				filterLogic="AND"
				updateFilters={ jest.fn() }
				setFilterLogic={ jest.fn() }
			/>
		);

		// First render: filter-records called once after debounce settles.
		act( () => jest.advanceTimersByTime( 300 ) );
		expect( runFilterMock ).toHaveBeenCalledTimes( 1 );
		runFilterMock.mockClear();

		// Filter change: re-render with new filters; debounce again.
		rerender(
			<FiltersStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [
					{ field: 'status', operator: 'equals', value: 'b' },
				] }
				filterLogic="AND"
				updateFilters={ jest.fn() }
				setFilterLogic={ jest.fn() }
			/>
		);
		// Within the debounce window, no call yet.
		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runFilterMock ).not.toHaveBeenCalled();
		// Past the debounce window, call fires.
		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runFilterMock ).toHaveBeenCalledTimes( 1 );
		expect( runFilterMock ).toHaveBeenCalledWith( {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			filters: [
				{ field: 'status', operator: 'equals', value: 'b' },
			],
			logic: 'AND',
		} );

		jest.useRealTimers();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- FiltersStep 2>&1 | tail -15`
Expected: all 10 tests fail. The current stub renders "Coming soon — narrow records before they reach the destination." and doesn't accept the new props.

- [ ] **Step 3: Replace `assets/admin/js/create-import/steps/FiltersStep.jsx`**

```jsx
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FilterRulesEditor } from '../components/FilterRulesEditor.jsx';
import { FilterPreview } from '../components/FilterPreview.jsx';
import { usePreviewRecords } from '../../shared/usePreviewRecords.js';
import { useFilterRecords } from '../../shared/useFilterRecords.js';

const DEBOUNCE_MS = 300;

function isRunnable( sourceConfig ) {
	const type = sourceConfig?.type ?? '';
	if ( type === 'api' ) {
		return !! sourceConfig.url;
	}
	if ( type === 'file' ) {
		return !! sourceConfig.file_id;
	}
	return false;
}

export function FiltersStep( {
	sourceConfig,
	filters,
	filterLogic,
	updateFilters,
	setFilterLogic,
} ) {
	const preview = usePreviewRecords();
	const filter = useFilterRecords();

	const canFetch = isRunnable( sourceConfig );

	// Fetch the sample once on mount when source is runnable.
	useEffect( () => {
		if ( canFetch ) {
			preview.run( {
				type: sourceConfig.type,
				config: sourceConfig,
				limit: 25,
			} );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ canFetch ] );

	// Debounced filter-records call whenever filters / logic / sample change.
	useEffect( () => {
		if ( ! canFetch || preview.records.length === 0 ) {
			return undefined;
		}
		const handle = setTimeout( () => {
			filter.run( {
				records: preview.records,
				filters,
				logic: filterLogic,
			} );
		}, DEBOUNCE_MS );
		return () => clearTimeout( handle );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ preview.records, filters, filterLogic ] );

	if ( ! canFetch ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Filters', 'flux-importer' ) }
				</h2>
				<p className="text-gray-600">
					{ __(
						'Configure your source first. Go back to Step 2 to set up the data source you want to filter.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}

	if ( preview.error ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Filters', 'flux-importer' ) }
				</h2>
				<div
					role="alert"
					className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ preview.error.message ||
						__( 'Could not load sample.', 'flux-importer' ) }
				</div>
			</div>
		);
	}

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Filters', 'flux-importer' ) }
			</h2>
			<p className="text-sm text-gray-600">
				{ __(
					'Add rules to narrow which records will be imported. Sample of 25 records used for preview.',
					'flux-importer'
				) }
			</p>

			<FilterRulesEditor
				value={ filters }
				onChange={ updateFilters }
				logic={ filterLogic }
				onLogicChange={ setFilterLogic }
			/>

			<FilterPreview
				total={ preview.records.length }
				filtered={ filter.filtered }
				isLoading={ filter.isLoading }
				error={ filter.error }
				hasRun={
					filters.length > 0 ||
					filter.isLoading ||
					!! filter.error ||
					filter.filtered.length > 0
				}
			/>
		</div>
	);
}
```

The `// eslint-disable-next-line react-hooks/exhaustive-deps` lines are required: the sample-fetch effect must NOT re-fire when `sourceConfig` mutates (only on `canFetch` becoming true), and the debounce effect intentionally omits `filter.run` from deps (it's stable but Jest's `useFilterRecords` mock changes identity each call).

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- FiltersStep 2>&1 | tail -10`
Expected: `Tests: 10 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -10`
Expected: ~183 passed (modulo CreateImportPage which Task 7 addresses).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-j): FiltersStep orchestrator with live preview

Replaces the "Coming soon" stub. Empty-state branch when source
isn't runnable (type empty/xml/csv, or missing url for api / file_id
for file) — Configure source first hint, no preview fetch.
Otherwise auto-fetches a 25-record sample via usePreviewRecords on
mount, then runs FilterRulesEditor + FilterPreview side by side.
Rule / logic / sample changes trigger a 300ms-debounced
filter-records call. Sample-fetch errors render as role=alert.
```

```bash
git add assets/admin/js/create-import/steps/FiltersStep.jsx assets/admin/js/__tests__/FiltersStep.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: Thread Step 3 props through `CreateImportPage` — TDD

Extend `propsForStep(2, wizard)` to return `{sourceConfig, filters, filterLogic, updateFilters, setFilterLogic}`. Mirror Slice I's pattern for asserting prop forwarding.

**Files:**
- Modify: `assets/admin/js/create-import/CreateImportPage.jsx`
- Modify: `assets/admin/js/__tests__/CreateImportPage.test.jsx`

- [ ] **Step 1: Mock `FiltersStep` and update the test fixture**

In `assets/admin/js/__tests__/CreateImportPage.test.jsx`, add a `jest.mock` for FiltersStep alongside the existing ConfigureSourceStep mock (search the file for the `ConfigureSourceStep` mock block):

```jsx
jest.mock( '../create-import/steps/FiltersStep.jsx', () => ( {
	__esModule: true,
	FiltersStep: jest.fn( () => <div>filters-stub</div> ),
} ) );
```

Add the import near the existing step imports:

```jsx
import { FiltersStep } from '../create-import/steps/FiltersStep.jsx';
```

In the `beforeEach` block, add `FiltersStep.mockClear();` after the existing `ConfigureSourceStep.mockClear();` line.

Patch the `mockHook` helper's return value to include the new wizard keys. Find this object inside `mockHook`:

```js
useCreateImport.mockReturnValue( {
	name: '',
	description: '',
	currentStep: 0,
	...
} );
```

Add the two new state keys and two new setters:

```js
useCreateImport.mockReturnValue( {
	name: '',
	description: '',
	currentStep: 0,
	status: 'draft',
	isSaving: false,
	error: null,
	sourceConfig: { type: '' },
	filters: [],
	filterLogic: 'AND',
	destinationType: '',
	postType: '',
	taxonomy: '',
	setName: jest.fn(),
	setDescription: jest.fn(),
	goToStep: jest.fn(),
	setSourceType: jest.fn(),
	updateSourceConfig: jest.fn(),
	updateFilters: jest.fn(),
	setFilterLogic: jest.fn(),
	setDestinationType: jest.fn(),
	setPostType: jest.fn(),
	setTaxonomy: jest.fn(),
	saveAsDraft: jest.fn().mockResolvedValue( 'imp-new' ),
	...overrides,
} );
```

- [ ] **Step 2: Add the new Step 3 prop-bag test**

Mirror the Step 1 / Step 2 / Step 4 tests in the same file. Add this `it()` block to the same describe:

```jsx
it( 'Step 3 receives sourceConfig + filters + filterLogic + setters', () => {
	mockHook( {
		currentStep: 2,
		sourceConfig: { type: 'api', url: 'https://x' },
		filters: [
			{ field: 'status', operator: 'equals', value: 'published' },
		],
		filterLogic: 'AND',
	} );
	render( <CreateImportPage /> );

	expect( FiltersStep ).toHaveBeenCalled();
	const lastProps =
		FiltersStep.mock.calls[ FiltersStep.mock.calls.length - 1 ][ 0 ];
	expect( lastProps.sourceConfig ).toEqual( {
		type: 'api',
		url: 'https://x',
	} );
	expect( lastProps.filters ).toEqual( [
		{ field: 'status', operator: 'equals', value: 'published' },
	] );
	expect( lastProps.filterLogic ).toBe( 'AND' );
	expect( typeof lastProps.updateFilters ).toBe( 'function' );
	expect( typeof lastProps.setFilterLogic ).toBe( 'function' );
} );
```

- [ ] **Step 3: Run to verify failure**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -15`
Expected: the new Step 3 test fails — `lastProps.sourceConfig` is undefined because `propsForStep(2, ...)` currently returns `{}`. Other CreateImportPage tests should stay green because the mockHook helper now provides defaults for the new keys.

- [ ] **Step 4: Update `propsForStep` in `assets/admin/js/create-import/CreateImportPage.jsx`**

Add the Step 3 branch between the existing Step 2 and Step 4 branches:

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
	if ( 2 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			filters: wizard.filters,
			filterLogic: wizard.filterLogic,
			updateFilters: wizard.updateFilters,
			setFilterLogic: wizard.setFilterLogic,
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

- [ ] **Step 5: Run to verify passes**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -15`
Expected: all CreateImportPage tests pass.

- [ ] **Step 6: Full suite + lint + build**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~184 passed (all green).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → successful. Then verify the wizard bundle still declares the right deps:
```bash
cat build/create-import.asset.php
```
Expected: `'react', 'wp-api-fetch', 'wp-element', 'wp-i18n'`.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-j): thread filters + filterLogic props to Step 3

CreateImportPage.propsForStep returns the Step 3 prop bag
{sourceConfig, filters, filterLogic, updateFilters, setFilterLogic}.
FiltersStep can now read state and write back through the two
setters. Test fixture extended to mock FiltersStep and the
mockHook default to expose the new wizard keys.
```

```bash
git add assets/admin/js/create-import/CreateImportPage.jsx assets/admin/js/__tests__/CreateImportPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: Final gate + PR

Final verification across the whole branch before PR.

- [ ] **Step 1: PHP gates (no PHP changed; just confirming no regression)**

Run: `composer test 2>&1 | tail -5` → 408 PHP tests green. If you hit the term-importer integration flake from Slice I, re-run once — it's a known random-seed test-ordering flake on `main`, not a Slice J regression.
Run: `composer phpstan 2>&1 | tail -5` → clean.
Run: `composer style:check 2>&1 | tail -5` → clean.

- [ ] **Step 2: JS gates**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → all green; expect ~184 tests passing (146 prior + ~38 new).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → bundles emit.

Run: `cat build/create-import.asset.php` → confirm `'wp-element'` and `'wp-i18n'` are declared.

- [ ] **Step 3: Sanity-grep for AI-attribution leftovers**

Run: `git log slice-j-wizard-filters --not main --format='%B' | grep -iE 'co-authored-by|claude code' && echo "VIOLATION" || echo "ok"`
Expected: `ok` (nothing matched).

- [ ] **Step 4: Push the branch**

Run: `git push -u origin slice-j-wizard-filters 2>&1 | tail -10`
Expected: branch pushed.

If SSH fails with "Permission denied (publickey)", fall back to:
`git -c credential.helper='!gh auth git-credential' push -u origin slice-j-wizard-filters`

- [ ] **Step 5: Open the PR**

Write the body to `/tmp/flux-pr-body.md` via the Write tool:

```
## Summary

- Replaces the "Coming soon" stub in Step 3 (Filters) with a working filter editor: dynamic list of {field, operator, value} rules, AND/OR toggle, all 15 operators from §11, and a debounced live preview that calls POST /filter-records against a 25-record sample. Preview pane shows "N of M records pass" + first passing record as JSON.
- Adds `useFilterRecords` shared hook (Slice H cancellation pattern).
- Adds `FilterRuleRow`, `FilterRulesEditor`, `FilterPreview` components. Rules editor follows the Slice I HeadersEditor pattern (single onChange emitting the whole next array).
- Extends `useCreateImport` with `filters[]` (default `[]`) + `filterLogic` (default `'AND'`) + `updateFilters` + `setFilterLogic`. `saveAsDraft` POSTs `filters` + `filter_logic` at the top level, matching §10's importer-record format.
- Empty-state branch when source isn't runnable (sourceConfig.type empty / xml / csv, or missing url for api / file_id for file). No preview fetch in that case.
- 300ms debounce on rule changes lives in FiltersStep's useEffect so useFilterRecords stays stateless and reusable.

## Test plan

- [x] `composer test` — 408 PHP tests green (no PHP changes)
- [x] `composer phpstan` / `composer style:check` — clean
- [x] `npm test` — ~184 Jest tests green
- [x] `npm run lint:js` / `lint:css` — silent
- [x] `npm run build` — emits all three bundles; create-import.asset.php still declares wp-element + wp-i18n
- [x] Tailwind utilities stay scoped to `.flux-importer-app`
- [x] No regression: Slices F–I (MainPage list, wizard Steps 1/2/4) still work
```

Run:

```bash
gh pr create --base main --head slice-j-wizard-filters --title "feat(slice-j): wizard Step 3 (Filters) — debounced live preview" --body-file /tmp/flux-pr-body.md
```

Expected: PR URL returned. Print it.

- [ ] **Step 6: Verify the PR body doesn't have AI attribution**

Run: `gh pr view <PR_NUMBER> --json body --jq .body | grep -iE 'generated with claude|co-authored-by' && echo "VIOLATION" || echo "ok"`
Expected: `ok`.

---

## Self-Review Notes

This plan covers all spec sections:

- **`useFilterRecords` hook** — Task 1.
- **`FilterRuleRow` (15 operators, value hidden for valueless ops, jsx-a11y)** — Task 2.
- **`FilterRulesEditor` (Add/Remove/AND/OR, single onChange array emit)** — Task 3.
- **`FilterPreview` (empty / loading / error / populated)** — Task 4.
- **`useCreateImport.filters / filterLogic / updateFilters / setFilterLogic + payload`** — Task 5.
- **`FiltersStep` orchestrator (empty-state, sample fetch, 300ms debounce)** — Task 6.
- **`propsForStep(2, wizard)`** — Task 7.
- **Final gates + PR** — Task 8.

Type / name consistency double-checked: every hook returns the same field names its tests assert (`{filtered, isLoading, error, run}`). `updateFilters` / `setFilterLogic` named consistently across hook return, propsForStep, FiltersStep prop, and FilterRulesEditor's `onChange` / `onLogicChange` props. `filter_logic` (snake) used only in the saveAsDraft payload; `filterLogic` (camel) everywhere else. The 15 operator IDs in `FilterRuleRow.OPERATORS` match `RecordFilter::OPERATORS` exactly.

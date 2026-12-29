jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { useReducer } from '@wordpress/element';
import { WizardContext } from '../../context.js';
import { PublishWarning } from '../PublishWarning.jsx';
import {
	initialState,
	publishWarningOf,
	publishWarningShown,
	reducer,
} from '../../state.js';
import { DRAFT_MODE, PUBLISH_GUARDS } from '../../../publishWarning.js';

const WORDPRESS_FILTER = PUBLISH_GUARDS.wordpress[ '*' ].filter;

/**
 * The WordPress publish warning (`connectors.md` §2.18.5, D43): for a `wordpress` source the wizard
 * offers the filter and the unpublish rule, shows the warning while the job publishes without them,
 * lets the admin dismiss it for the template, and lets the record lapse when the filter is edited.
 */

const WARNING =
	"This job publishes WordPress posts. Posts that are private, protected or drafts at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).";

/** The `wordpress` preset's template as `presets/apply` gives it on WordPress. */
const PRESET_TEMPLATE = {
	version: 1,
	source: { format: 'jsonl' },
	target: { entity: 'post', postType: 'post' },
	key: { from: '_id' },
	fields: {
		post_title: { type: 'text', from: 'title' },
		post_status: {
			type: 'text',
			expr: "protected = true or status = 'future' ? 'draft' : status",
		},
	},
	publishedAt: { expr: "status = 'future' ? null : date_gmt" },
	rules: { mode: 'upsert' },
};

const WORDPRESS_SOURCE = {
	kind: 'saved',
	id: 's1',
	label: 'Blog',
	sourceKind: 'wordpress',
};

function show( patch = {} ) {
	const out = {};
	function Harness() {
		const [ state, dispatch ] = useReducer( reducer, {
			...initialState,
			source: WORDPRESS_SOURCE,
			template: PRESET_TEMPLATE,
			...patch,
		} );
		out.state = state;
		out.dispatch = ( action ) => act( () => dispatch( action ) );
		return (
			<WizardContext.Provider value={ { state, dispatch } }>
				<PublishWarning />
			</WizardContext.Provider>
		);
	}
	render( <Harness /> );
	return out;
}

describe( 'The WordPress publish warning', () => {
	it( 'warns a wordpress source’s job that publishes, and offers the filter and unpublish rule', () => {
		const out = show( { save: { kind: 'new', name: 'Blog posts' } } );
		expect( screen.getByText( WARNING ) ).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		);

		expect( out.state.template.source ).toEqual( {
			format: 'jsonl',
			filter: WORDPRESS_FILTER,
		} );
		expect( out.state.template.rules ).toEqual( {
			mode: 'upsert',
			missing: { action: 'unpublish', maxPercent: 25 },
		} );
		expect( screen.queryByText( WARNING ) ).toBeNull();
		expect(
			screen.getByText( /Only posts that are public at the source/ )
		).toBeInTheDocument();
		expect( publishWarningOf( out.state ) ).toEqual( {
			insertedFilter: WORDPRESS_FILTER,
			dismissed: false,
		} );
	} );

	it( 'keeps warning a one-off run, which finds nothing missing, and says to save the template', () => {
		show();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		);

		expect( screen.getByText( WARNING ) ).toBeInTheDocument();
		expect(
			screen.getByText(
				'The unpublish rule runs only for a saved template: save this one as a template below.'
			)
		).toBeInTheDocument();
	} );

	it( 'lets the inserted filter lapse once the filter is edited, even back to the same text', () => {
		const out = show( { save: { kind: 'new', name: 'Blog posts' } } );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		);
		const edit = ( filter ) =>
			out.dispatch( {
				type: 'sourceBlockChanged',
				sourceBlock: { format: 'jsonl', filter },
			} );

		edit( "status = 'publish'" );
		expect( publishWarningShown( out.state ) ).toBe( true );
		edit( WORDPRESS_FILTER );
		expect( publishWarningShown( out.state ) ).toBe( true );
		expect( publishWarningOf( out.state ).insertedFilter ).toBeNull();
	} );

	it( 'is dismissed for the template, which the save keeps beside it', () => {
		const out = show( { save: { kind: 'new', name: 'Blog posts' } } );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Dismiss for this template' } )
		);

		expect( screen.queryByText( WARNING ) ).toBeNull();
		expect( publishWarningOf( out.state ) ).toEqual( {
			insertedFilter: null,
			dismissed: true,
		} );
	} );

	it( 'reads the record and the dismissal from a saved template', () => {
		const template = {
			...PRESET_TEMPLATE,
			source: { format: 'jsonl', filter: WORDPRESS_FILTER },
			rules: { mode: 'upsert', missing: { action: 'unpublish' } },
		};
		const out = show();
		out.dispatch( {
			type: 'templateLoaded',
			base: {
				id: 't1',
				name: 'Blog posts',
				revision: 2,
				template,
				needsRemap: false,
				remap: null,
				publishWarning: { filterInserted: true, dismissed: false },
			},
		} );
		expect( publishWarningShown( out.state ) ).toBe( false );

		out.dispatch( {
			type: 'templateLoaded',
			base: {
				id: 't1',
				name: 'Blog posts',
				revision: 2,
				template,
				needsRemap: false,
				remap: null,
				publishWarning: { filterInserted: false, dismissed: false },
			},
		} );
		// The same text, found by matching, never counts.
		expect( publishWarningShown( out.state ) ).toBe( true );
	} );

	it( 'says nothing for a job that writes drafts, or for another source', () => {
		const drafts = {
			...PRESET_TEMPLATE,
			fields: {
				post_title: { type: 'text', from: 'title' },
				post_status: { type: 'text', expr: "'draft'" },
			},
		};
		const a = show( { template: drafts } );
		expect( publishWarningShown( a.state ) ).toBe( false );
		expect( screen.queryByText( WARNING ) ).toBeNull();

		const noStatus = {
			...PRESET_TEMPLATE,
			fields: { post_title: { type: 'text', from: 'title' } },
		};
		expect(
			publishWarningShown( {
				...a.state,
				template: noStatus,
				publish: false,
			} )
		).toBe( false );
		expect(
			publishWarningShown( {
				...a.state,
				template: noStatus,
				publish: true,
			} )
		).toBe( true );
		expect(
			publishWarningShown( {
				...a.state,
				source: { kind: 'saved', id: 's2', sourceKind: 'url' },
			} )
		).toBe( false );
		expect(
			publishWarningOf( {
				...a.state,
				source: { kind: 'upload', id: 3 },
			} )
		).toBeUndefined();
	} );
} );

describe( 'The WordPress publish warning, kept with its template', () => {
	const SAVED = {
		id: 't1',
		name: 'Blog posts',
		revision: 2,
		template: PRESET_TEMPLATE,
		needsRemap: false,
		remap: null,
		publishWarning: { filterInserted: false, dismissed: false },
	};

	beforeEach( () => apiFetch.mockReset() );

	it( 'saves a dismissal of a loaded template the run doesn’t save at once, beside it, at the same revision', async () => {
		apiFetch.mockResolvedValueOnce( {
			template: {
				...SAVED,
				publishWarning: { filterInserted: false, dismissed: true },
			},
			check: { problems: [], warnings: [] },
		} );
		const out = show();
		out.dispatch( { type: 'templateLoaded', base: SAVED } );
		expect( out.state.save.kind ).toBe( 'none' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Dismiss for this template' } )
		);

		await waitFor( () =>
			expect( out.state.base.publishWarning.dismissed ).toBe( true )
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/templates/t1',
			method: 'PATCH',
			data: { revision: 2, publishWarning: { dismissed: true } },
		} );
		expect( out.state.base.revision ).toBe( 2 );
		expect( out.state.publishGuard.dismissed ).toBe( true );
		expect( screen.queryByText( WARNING ) ).toBeNull();
		// The draft is as loaded: nothing to save.
		expect( out.state.template ).toEqual( SAVED.template );
	} );

	it( 'keeps the warning, and says why, when the dismissal can’t be saved', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'template_changed',
			message: 'Template t1 is at revision 5, not 2; read it again',
		} );
		const out = show();
		out.dispatch( { type: 'templateLoaded', base: SAVED } );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Dismiss for this template' } )
		);

		expect(
			await screen.findByText(
				'Template t1 is at revision 5, not 2; read it again'
			)
		).toBeInTheDocument();
		expect( screen.getByText( WARNING ) ).toBeInTheDocument();
		expect( out.state.publishGuard.dismissed ).toBe( false );
	} );

	it( 'offers no dismissal on a one-off run, which has no template to keep it', () => {
		show();
		expect( screen.getByText( WARNING ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', {
				name: 'Dismiss for this template',
			} )
		).toBeNull();
	} );

	it( 'keeps a filter already there, combined with the guard, and says so', () => {
		const out = show( {
			save: { kind: 'new', name: 'Blog posts' },
			template: {
				...PRESET_TEMPLATE,
				source: { format: 'jsonl', filter: "category = 'news'" },
			},
		} );

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		);

		const combined = `(category = 'news') and ${ WORDPRESS_FILTER }`;
		expect( out.state.template.source.filter ).toBe( combined );
		expect( publishWarningOf( out.state ).insertedFilter ).toBe( combined );
		expect( publishWarningShown( out.state ) ).toBe( false );
		expect(
			screen.getByText(
				`Your filter was kept and combined with the guard: ${ combined }`
			)
		).toBeInTheDocument();
	} );
} );

describe( 'The publish warning for a store source (connectors.md D50)', () => {
	const ADVICE =
		"Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).";
	const ARTICLES = `This job publishes Shopify articles. Articles that are hidden at the source, now or later, can be published here. ${ ADVICE }`;
	const PRODUCTS = `This job publishes WooCommerce products. Products that are private, drafts or pending at the source, now or later, can be published here. ${ ADVICE }`;
	const store = ( sourceKind, sourceResource ) => ( {
		source: {
			kind: 'saved',
			id: 's2',
			label: 'Store',
			sourceKind,
			...( sourceResource ? { sourceResource } : {} ),
		},
		save: { kind: 'new', name: 'Store' },
	} );

	it( 'warns in the articles’ words, and inserts the articles’ filter', () => {
		const out = show( store( 'shopify', 'articles' ) );
		expect( screen.getByText( ARTICLES ) ).toBeInTheDocument();
		expect( screen.queryByText( WARNING ) ).toBeNull();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		);

		expect( out.state.template.source.filter ).toBe( 'isPublished = true' );
		expect( screen.queryByText( ARTICLES ) ).toBeNull();
		expect(
			screen.getByText( /Only articles that are visible at the source/ )
		).toBeInTheDocument();
	} );

	it( 'reads a WooCommerce source without a resource as products', () => {
		const out = show( store( 'woocommerce' ) );
		expect( screen.getByText( PRODUCTS ) ).toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		);
		expect( out.state.template.source.filter ).toBe( "status = 'publish'" );
	} );

	it( 'says nothing for Shopify collections, which have no status at the source', () => {
		show( store( 'shopify', 'collections' ) );
		expect( screen.queryByText( /This job publishes/ ) ).toBeNull();
		expect(
			screen.queryByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		).toBeNull();
	} );

	it( 'counts a filter inserted for another resource as no guard', () => {
		const out = show( {
			...store( 'shopify', 'articles' ),
			template: {
				...PRESET_TEMPLATE,
				source: { format: 'jsonl', filter: "status = 'ACTIVE'" },
				rules: { mode: 'upsert', missing: { action: 'unpublish' } },
			},
			publishGuard: { inserted: "status = 'ACTIVE'", dismissed: false },
		} );
		expect( publishWarningShown( out.state ) ).toBe( true );
		// No note about the other resource's guard, and the offer stays.
		expect( screen.queryByText( /Your filter was kept/ ) ).toBeNull();
		expect(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		).toBeInTheDocument();
	} );

	it( 'replaces another resource’s inserted guard rather than combining with it', () => {
		const inserted = "(vendor = 'Acme') and status = 'ACTIVE'";
		const out = show( {
			...store( 'shopify', 'articles' ),
			template: {
				...PRESET_TEMPLATE,
				source: { format: 'jsonl', filter: "status = 'ACTIVE'" },
			},
			publishGuard: { inserted: "status = 'ACTIVE'", dismissed: false },
		} );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		);
		// Articles have no status: combining would import nothing.
		expect( out.state.template.source.filter ).toBe( 'isPublished = true' );
		expect( publishWarningShown( out.state ) ).toBe( false );
		expect( screen.queryByText( /Your filter was kept/ ) ).toBeNull();

		// A filter the admin kept before that guard stays, combined with this one.
		const kept = show( {
			...store( 'shopify', 'articles' ),
			template: {
				...PRESET_TEMPLATE,
				source: { format: 'jsonl', filter: inserted },
			},
			publishGuard: { inserted, dismissed: false },
		} );
		fireEvent.click(
			screen.getAllByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )[ 0 ]
		);
		expect( kept.state.template.source.filter ).toBe(
			"(vendor = 'Acme') and isPublished = true"
		);
	} );
} );

describe( 'The publish warning for a source in a draft mode (connectors.md D72)', () => {
	const SANITY =
		'This job publishes Sanity documents read with drafts. Drafts and unpublished changes at the source can be published here. Keep publish off, or read published documents only.';
	const sanity = ( sourceResource ) => ( {
		source: {
			kind: 'saved',
			id: 's3',
			label: 'Studio',
			sourceKind: 'sanity',
			sourceResource,
		},
		template: {
			...PRESET_TEMPLATE,
			fields: { post_title: PRESET_TEMPLATE.fields.post_title },
		},
		save: { kind: 'new', name: 'Studio' },
	} );

	it( 'warns in the mode’s words, with no filter to add, and can be dismissed', () => {
		const out = show( sanity( DRAFT_MODE ) );
		expect( screen.getByText( SANITY ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', {
				name: 'Add the filter and unpublish rule',
			} )
		).toBeNull();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Dismiss for this template' } )
		);
		expect( screen.queryByText( SANITY ) ).toBeNull();
		expect( publishWarningOf( out.state ) ).toEqual( {
			insertedFilter: null,
			dismissed: true,
		} );
	} );

	it( 'goes once the job writes drafts', () => {
		const out = show( sanity( DRAFT_MODE ) );
		out.dispatch( { type: 'publishChanged', publish: false } );
		expect( screen.queryByText( SANITY ) ).toBeNull();
	} );

	it( 'says nothing for the published perspective', () => {
		show( sanity( 'products' ) );
		expect( screen.queryByText( /This job publishes/ ) ).toBeNull();
	} );

	it( 'keeps warning a template with no filter, or another guard’s inserted filter, and the unpublish rule', () => {
		// No filter: nothing can match a guard that has none.
		const inline = show( {
			...sanity( DRAFT_MODE ),
			template: {
				...sanity( DRAFT_MODE ).template,
				rules: { mode: 'upsert', missing: { action: 'unpublish' } },
			},
			publishGuard: { inserted: null, dismissed: false },
		} );
		expect( publishWarningShown( inline.state ) ).toBe( true );
		expect( publishWarningOf( inline.state ).insertedFilter ).toBeNull();

		const recorded = show( {
			...sanity( DRAFT_MODE ),
			template: {
				...sanity( DRAFT_MODE ).template,
				source: { format: 'jsonl', filter: WORDPRESS_FILTER },
				rules: { mode: 'upsert', missing: { action: 'unpublish' } },
			},
			publishGuard: { inserted: WORDPRESS_FILTER, dismissed: false },
		} );
		expect( publishWarningShown( recorded.state ) ).toBe( true );
		expect( publishWarningOf( recorded.state ).insertedFilter ).toBeNull();
		expect( screen.getAllByText( SANITY ) ).toHaveLength( 2 );
		expect( screen.queryByText( /Your filter was kept/ ) ).toBeNull();
	} );
} );

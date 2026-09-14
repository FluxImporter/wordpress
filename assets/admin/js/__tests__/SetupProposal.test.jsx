import { fireEvent, render, screen } from '@testing-library/react';
import { SetupProposal } from '../create-import/components/SetupProposal.jsx';

const POST_TYPES = [
	{ slug: 'post', label: 'Posts', hierarchical: false },
	{ slug: 'product', label: 'Products', hierarchical: false },
];

const TAXONOMIES = [
	{
		slug: 'category',
		label: 'Categories',
		hierarchical: true,
		post_types: [ 'post' ],
	},
];

describe( 'SetupProposal', () => {
	it( 'renders nothing without a result', () => {
		const { container } = render(
			<SetupProposal
				result={ null }
				currentPath=""
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'names a post destination using the post type label', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: 'Each record has a sku and a price.',
					dropped: [],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Post → Products' ) ).toBeInTheDocument();
	} );

	it( 'falls back to the slug when no label is known', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'widget',
					taxonomy: '',
					record_path: '',
					unique_fields: [],
					confidence: 0.5,
					reasoning: '',
					dropped: [],
				} }
				currentPath=""
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Post → widget' ) ).toBeInTheDocument();
	} );

	it( 'names a bare post destination with no dangling arrow when the post type was dropped', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: '',
					taxonomy: '',
					record_path: '',
					unique_fields: [],
					confidence: 0.4,
					reasoning: '',
					dropped: [
						{
							field: 'post_type',
							value: 'attachment',
							reason: 'unknown_post_type',
						},
					],
				} }
				currentPath=""
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Post' ) ).toBeInTheDocument();
		expect( screen.queryByText( /Post →/ ) ).not.toBeInTheDocument();
	} );

	it( 'names a term destination using the taxonomy label', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'term',
					post_type: '',
					taxonomy: 'category',
					record_path: '',
					unique_fields: [ 'name' ],
					confidence: 0.6,
					reasoning: 'Looks like a taxonomy feed.',
					dropped: [],
				} }
				currentPath=""
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Term → Categories' ) ).toBeInTheDocument();
	} );

	it( 'names a user destination in plain words', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'user',
					post_type: '',
					taxonomy: '',
					record_path: '',
					unique_fields: [ 'email' ],
					confidence: 0.9,
					reasoning: '',
					dropped: [],
				} }
				currentPath=""
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'User' ) ).toBeInTheDocument();
	} );

	it( 'lists each unique field', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku', 'gtin' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Unique fields:' ) ).toBeInTheDocument();
		expect( screen.getByText( 'sku' ) ).toBeInTheDocument();
		expect( screen.getByText( 'gtin' ) ).toBeInTheDocument();
	} );

	it( 'labels a single unique field in the singular', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Unique field:' ) ).toBeInTheDocument();
	} );

	it( 'shows the record path row only when it differs from the current path', () => {
		const { rerender } = render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [],
				} }
				currentPath="items"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.getByText( /products/ ) ).toBeInTheDocument();

		rerender(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.queryByText( /Record path/ ) ).not.toBeInTheDocument();
	} );

	it( 'omits the record path row when the proposal itself left it empty', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: '',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect( screen.queryByText( /Record path/ ) ).not.toBeInTheDocument();
	} );

	it( 'treats an undefined current path as absent rather than crashing', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [],
				} }
				currentPath={ undefined }
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( 'Record path: products' )
		).toBeInTheDocument();
	} );

	it( 'renders the confidence chip and the reasoning', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: 'Each record has a sku and a price.',
					dropped: [],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( 'High confidence (82%)' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Each record has a sku and a price.' )
		).toBeInTheDocument();
	} );

	it( 'reports the dropped count with the plural form', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [
						{
							field: 'post_type',
							value: 'attachment',
							reason: 'unknown_post_type',
						},
						{
							field: 'post_type',
							value: 'nav_menu_item',
							reason: 'unknown_post_type',
						},
					],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( '2 proposed details were not applied.' )
		).toBeInTheDocument();
	} );

	it( 'reports the dropped count with the singular form', () => {
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [
						{
							field: 'post_type',
							value: 'attachment',
							reason: 'unknown_post_type',
						},
					],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ jest.fn() }
				onDismiss={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( '1 proposed detail was not applied.' )
		).toBeInTheDocument();
	} );

	it( 'calls onApply and onDismiss from its buttons', () => {
		const onApply = jest.fn();
		const onDismiss = jest.fn();
		render(
			<SetupProposal
				result={ {
					entity_type: 'post',
					post_type: 'product',
					taxonomy: '',
					record_path: 'products',
					unique_fields: [ 'sku' ],
					confidence: 0.82,
					reasoning: '',
					dropped: [],
				} }
				currentPath="products"
				postTypes={ POST_TYPES }
				taxonomies={ TAXONOMIES }
				onApply={ onApply }
				onDismiss={ onDismiss }
			/>
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );
		expect( onApply ).toHaveBeenCalledTimes( 1 );
		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );
} );

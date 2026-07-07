jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { useTaxonomies } from '../shared/useTaxonomies.js';
import { DestinationFieldPicker } from '../create-import/components/DestinationFieldPicker.jsx';

describe( 'DestinationFieldPicker', () => {
	beforeEach( () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [
				{ slug: 'category', label: 'Categories' },
				{ slug: 'post_tag', label: 'Tags' },
			],
			isLoading: false,
			error: null,
		} );
	} );

	it( 'renders kind select with Core / Custom meta / Taxonomy for post entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		const kind = screen.getByLabelText( /kind/i );
		const options = Array.from( kind.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ 'core', 'meta', 'tax' ] );
	} );

	it( 'omits Taxonomy option for user entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="user"
				postType=""
			/>
		);
		const kind = screen.getByLabelText( /kind/i );
		const options = Array.from( kind.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ 'core', 'meta' ] );
	} );

	it( 'renders post core fields for post entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		const core = screen.getByLabelText( /core field/i );
		const options = Array.from( core.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toContain( 'post_title' );
		expect( options ).toContain( 'post_content' );
		expect( options ).toContain( 'post_status' );
	} );

	it( 'renders user core fields for user entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="user"
				postType=""
			/>
		);
		const core = screen.getByLabelText( /core field/i );
		const options = Array.from( core.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toContain( 'user_login' );
		expect( options ).toContain( 'user_email' );
	} );

	it( 'emits prefixed core value on core field change', () => {
		const onChange = jest.fn();
		render(
			<DestinationFieldPicker
				value=""
				onChange={ onChange }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /core field/i ), {
			target: { value: 'post_title' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'post_title' );
	} );

	it( 'switching kind to meta reveals the free-input meta key', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'meta' },
		} );
		expect( screen.getByLabelText( /meta key/i ) ).toBeInTheDocument();
	} );

	it( 'typing a meta key emits meta_-prefixed value', () => {
		const onChange = jest.fn();
		render(
			<DestinationFieldPicker
				value=""
				onChange={ onChange }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'meta' },
		} );
		fireEvent.change( screen.getByLabelText( /meta key/i ), {
			target: { value: 'sku' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'meta_sku' );
	} );

	it( 'switching kind to tax reveals taxonomy select with post taxonomies', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'tax' },
		} );
		const tax = screen.getByLabelText( /taxonomy/i );
		const options = Array.from( tax.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toContain( 'category' );
		expect( options ).toContain( 'post_tag' );
	} );

	it( 'picking a taxonomy emits tax_-prefixed value', () => {
		const onChange = jest.fn();
		render(
			<DestinationFieldPicker
				value=""
				onChange={ onChange }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'tax' },
		} );
		fireEvent.change( screen.getByLabelText( /taxonomy/i ), {
			target: { value: 'category' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'tax_category' );
	} );

	it( 'parses meta_ prefix in value to select meta kind', () => {
		render(
			<DestinationFieldPicker
				value="meta_sku"
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		expect( screen.getByLabelText( /kind/i ) ).toHaveValue( 'meta' );
		expect( screen.getByLabelText( /meta key/i ) ).toHaveValue( 'sku' );
	} );

	it( 'parses tax_ prefix in value to select tax kind', () => {
		render(
			<DestinationFieldPicker
				value="tax_category"
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		expect( screen.getByLabelText( /kind/i ) ).toHaveValue( 'tax' );
		expect( screen.getByLabelText( /taxonomy/i ) ).toHaveValue(
			'category'
		);
	} );

	it( 'parses core prefix in value to select core kind', () => {
		render(
			<DestinationFieldPicker
				value="post_title"
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		expect( screen.getByLabelText( /kind/i ) ).toHaveValue( 'core' );
		expect( screen.getByLabelText( /core field/i ) ).toHaveValue(
			'post_title'
		);
	} );
} );

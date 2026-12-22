jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

import { speak } from '@wordpress/a11y';
import { fireEvent, render, screen } from '@testing-library/react';
import {
	FieldSettings,
	isBaseUrl,
	namesNoTimezone,
	parseTokens,
	PublishedAtSettings,
	sampleTexts,
	TaxonomySettings,
} from '../Settings.jsx';

/**
 * Each control of the Details panel writes exactly the template key the format defines
 * (`template-format.md`, `TemplateValidator::fieldMapping` and `taxonomies`), and choosing the
 * engine's default removes the key, so a template round-trips unchanged.
 */

/**
 * Renders a field's settings and records each `set( key, value )`.
 *
 * @param {string} type    The mapping type.
 * @param {Object} mapping The mapping.
 * @param {Object} more    `name`, `entity`, `values`, `keys`.
 * @return {Array[]} The calls.
 */
function field( type, mapping = {}, more = {} ) {
	const calls = [];
	render(
		<FieldSettings
			type={ type }
			name={ more.name ?? 'meta:x' }
			entity={ more.entity ?? 'post' }
			mapping={ { type, from: 'col', ...mapping } }
			values={ more.values ?? [] }
			keys={ more.keys ?? [ 'col', 'alt' ] }
			set={ ( key, value ) => calls.push( [ key, value ] ) }
		/>
	);
	return calls;
}

function enter( label, text ) {
	const input = screen.getByRole( 'textbox', { name: label } );
	fireEvent.change( input, { target: { value: text } } );
	fireEvent.blur( input );
	return input;
}

function choose( label, value ) {
	fireEvent.change( screen.getByRole( 'combobox', { name: label } ), {
		target: { value },
	} );
}

describe( 'Taxonomy settings', () => {
	function taxonomy( mapping = {}, hierarchical = true ) {
		const calls = [];
		render(
			<TaxonomySettings
				mapping={ { from: 'cats', ...mapping } }
				hierarchical={ hierarchical }
				set={ ( key, value ) => calls.push( [ key, value ] ) }
			/>
		);
		return calls;
	}

	it( 'writes create: true when Create missing terms is ticked, and removes it when unticked', () => {
		const calls = taxonomy();
		const box = screen.getByRole( 'checkbox', {
			name: 'Create missing terms',
		} );
		expect( box ).not.toBeChecked();
		fireEvent.click( box );
		expect( calls ).toEqual( [ [ 'create', true ] ] );
	} );

	it( 'unticking a saved create removes the key', () => {
		const calls = taxonomy( { create: true } );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Create missing terms' } )
		);
		expect( calls ).toEqual( [ [ 'create', undefined ] ] );
	} );

	it( 'writes match label for Name and removes it for Slug', () => {
		const calls = taxonomy( { match: 'label' } );
		const select = screen.getByRole( 'combobox', {
			name: 'Match terms by',
		} );
		expect( select ).toHaveValue( 'label' );
		choose( 'Match terms by', 'slug' );
		choose( 'Match terms by', 'label' );
		expect( calls ).toEqual( [
			[ 'match', undefined ],
			[ 'match', 'label' ],
		] );
	} );

	it( 'writes the separators on blur and refuses equal ones', () => {
		const calls = taxonomy();
		enter( 'Term separator', ';' );
		enter( 'Path separator', '>' );
		expect( calls ).toEqual( [
			[ 'separator', ';' ],
			[ 'hierarchy', '>' ],
		] );

		// The default path character is /: a term separator of / is refused and not written.
		const input = enter( 'Term separator', '/' );
		expect( calls ).toHaveLength( 2 );
		expect( input ).toHaveAttribute( 'aria-invalid', 'true' );
		expect(
			screen.getByText(
				'The term separator must differ from the path separator.'
			)
		).toBeInTheDocument();
	} );

	it( 'removes a saved separator when it is emptied', () => {
		const calls = taxonomy( { separator: ';' } );
		enter( 'Term separator', '' );
		expect( calls ).toEqual( [ [ 'separator', undefined ] ] );
	} );

	it( 'shows no path separator for a flat taxonomy, and still refuses its path character', () => {
		const calls = taxonomy( {}, false );
		expect(
			screen.queryByRole( 'textbox', { name: 'Path separator' } )
		).toBeNull();
		enter( 'Term separator', '/' );
		expect( calls ).toEqual( [] );
		expect(
			screen.getByText(
				'The term separator cannot be /, the path character.'
			)
		).toBeInTheDocument();
	} );
} );

describe( 'Field settings', () => {
	it( 'number: decimal and thousands separators, never equal', () => {
		const calls = field( 'number' );
		choose( 'Decimal separator', ',' );
		choose( 'Thousands separator', ' ' );
		choose( 'Thousands separator', '' );
		expect( calls ).toEqual( [
			[ 'decimal', ',' ],
			[ 'thousands', ' ' ],
			[ 'thousands', undefined ],
		] );
		// The decimal separator is still `.` in the mapping, so `.` as thousands is refused.
		choose( 'Thousands separator', '.' );
		expect( calls ).toHaveLength( 3 );
		expect(
			screen.getByText(
				'The thousands separator must differ from the decimal separator.'
			)
		).toBeInTheDocument();
		choose( 'Decimal separator', '.' );
		expect( calls[ 3 ] ).toEqual( [ 'decimal', undefined ] );
	} );

	it( 'date: format, timezone and, for a meta target, the output format', () => {
		const calls = field( 'date', { tz: 'Europe/Bucharest' } );
		expect(
			screen.getByRole( 'combobox', { name: 'Timezone' } )
		).toHaveValue( 'Europe/Bucharest' );
		enter( 'Date format', 'dd/MM/yyyy' );
		choose( 'Timezone', 'site' );
		choose( 'Timezone', 'UTC' );
		enter( 'Output format', 'yyyyMMdd' );
		expect( calls ).toEqual( [
			[ 'format', 'dd/MM/yyyy' ],
			[ 'tz', 'site' ],
			[ 'tz', undefined ],
			[ 'output', 'yyyyMMdd' ],
		] );
	} );

	it( 'date: the post date takes no output format', () => {
		field( 'date', {}, { name: 'post_date' } );
		expect(
			screen.queryByRole( 'textbox', { name: 'Output format' } )
		).toBeNull();
	} );

	it( 'boolean: the yes and no values as lists, refusing one in both', () => {
		const calls = field( 'boolean', { false: [ 'nein' ] } );
		expect(
			screen.getByRole( 'textbox', { name: 'Values read as no' } )
		).toHaveValue( 'nein' );
		enter( 'Values read as yes', 'ja, si ,  ' );
		expect( calls ).toEqual( [ [ 'true', [ 'ja', 'si' ] ] ] );
		enter( 'Values read as yes', 'ja, NEIN' );
		expect( calls ).toHaveLength( 1 );
		expect(
			screen.getByText( '“nein” is both a yes and a no value.' )
		).toBeInTheDocument();
	} );

	it( 'boolean: an emptied list goes back to the usual values', () => {
		const calls = field( 'boolean', { true: [ 'ja' ] } );
		enter( 'Values read as yes', '' );
		expect( calls ).toEqual( [ [ 'true', undefined ] ] );
	} );

	it( 'multiSelect: a value written as typed, case, and the separator', () => {
		const calls = field(
			'multiSelect',
			{ map: { blue: 'Blue' } },
			{ values: [ 'red, green', 'red' ] }
		);
		// Each sampled value once, split by the separator, and the saved entry.
		expect( screen.getByRole( 'textbox', { name: 'blue' } ) ).toHaveValue(
			'Blue'
		);
		enter( 'red', 'Red' );
		expect( calls ).toEqual( [ [ 'map', { blue: 'Blue', red: 'Red' } ] ] );
		// The props still hold only blue: emptied, the map has nothing left and goes.
		enter( 'blue', '' );
		expect( calls[ 1 ] ).toEqual( [ 'map', undefined ] );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Ignore case' } )
		);
		enter( 'Separator', '|' );
		expect( calls.slice( 2 ) ).toEqual( [
			[ 'ignoreCase', false ],
			[ 'separator', '|' ],
		] );
	} );

	it( 'multiSelect: a value the sample lacks can be added', () => {
		const calls = field( 'multiSelect' );
		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Add a value' } ),
			{
				target: { value: 'teal' },
			}
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Add' } ) );
		enter( 'teal', 'Teal' );
		expect( calls ).toEqual( [ [ 'map', { teal: 'Teal' } ] ] );
	} );

	it( 'json: parsing is on unless unticked', () => {
		const calls = field( 'json' );
		const box = screen.getByRole( 'checkbox', {
			name: 'Parse text as JSON',
		} );
		expect( box ).toBeChecked();
		fireEvent.click( box );
		expect( calls ).toEqual( [ [ 'parse', false ] ] );
	} );

	it( 'reference: match and, except for a parent, the separator', () => {
		const calls = field( 'reference', { match: 'key' } );
		choose( 'Match by', 'slug' );
		choose( 'Match by', 'id' );
		enter( 'Separator', ';' );
		expect( calls ).toEqual( [
			[ 'match', 'slug' ],
			[ 'match', undefined ],
			[ 'separator', ';' ],
		] );
	} );

	it( 'reference: a post parent has no separator', () => {
		field( 'reference', {}, { name: 'post_parent' } );
		expect(
			screen.queryByRole( 'textbox', { name: 'Separator' } )
		).toBeNull();
	} );

	it( 'image: alt text from a key or an expression, none removes it, and refresh', () => {
		const calls = field( 'image' );
		fireEvent.click( screen.getByRole( 'radio', { name: 'Source key' } ) );
		choose( 'Alt text key', 'alt' );
		fireEvent.click( screen.getByRole( 'radio', { name: 'Expression' } ) );
		enter( 'Alt text expression', 'name & " photo"' );
		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Download the file again on every run',
			} )
		);
		expect( calls ).toEqual( [
			[ 'alt', { from: 'alt' } ],
			[ 'alt', { expr: 'name & " photo"' } ],
			[ 'refresh', true ],
		] );
	} );

	it( 'image: None removes a saved alt', () => {
		const calls = field( 'image', { alt: { from: 'alt' } } );
		expect(
			screen.getByRole( 'combobox', { name: 'Alt text key' } )
		).toHaveValue( 'alt' );
		fireEvent.click( screen.getByRole( 'radio', { name: 'None' } ) );
		expect( calls ).toEqual( [ [ 'alt', undefined ] ] );
	} );

	it( 'file: refresh only', () => {
		const calls = field( 'file', { refresh: true } );
		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Download the file again on every run',
			} )
		);
		expect( calls ).toEqual( [ [ 'refresh', undefined ] ] );
	} );

	it( 'rich text: format, base URL, images and the failures', () => {
		const calls = field( 'portableText', { format: 'html' } );
		choose( 'Source format', 'markdown' );
		const base = enter(
			'Base URL for relative links',
			'ftp://example.com'
		);
		expect( base ).toHaveAttribute( 'aria-invalid', 'true' );
		enter( 'Base URL for relative links', 'https://shop.example.com/' );
		choose( 'Images', 'skip' );
		choose( 'When an image cannot be imported', 'fail' );
		choose( 'Markup WordPress removes', 'fail' );
		choose( 'Images', 'import' );
		expect( calls ).toEqual( [
			[ 'format', 'markdown' ],
			[ 'baseUrl', 'https://shop.example.com/' ],
			[ 'images', 'skip' ],
			[ 'imageErrors', 'fail' ],
			[ 'unknownMarkup', 'fail' ],
			[ 'images', undefined ],
		] );
	} );

	it( 'text and slug have no settings', () => {
		const { container } = render(
			<FieldSettings
				type="text"
				name="post_title"
				entity="post"
				mapping={ { type: 'text', from: 'col' } }
				values={ [] }
				keys={ [] }
				set={ () => {} }
			/>
		);
		expect( container ).toBeEmptyDOMElement();
	} );
} );

describe( 'Setting helpers', () => {
	it( 'parses comma lists, dropping blanks', () => {
		expect( parseTokens( ' a, ,b ' ) ).toEqual( [ 'a', 'b' ] );
		expect( parseTokens( ' , ' ) ).toBeUndefined();
	} );

	it( 'reads the sampled values once each, split, scalars only', () => {
		expect(
			sampleTexts( [ 'a;b', 'b', [ 'c', 'a' ], { x: 1 }, 3, '' ], ';' )
		).toEqual( [ 'a', 'b', 'c', '3' ] );
	} );

	it( 'takes only absolute http(s) base URLs without credentials', () => {
		expect( isBaseUrl( 'https://example.com/a/' ) ).toBe( true );
		expect( isBaseUrl( 'http://example.com' ) ).toBe( true );
		expect( isBaseUrl( '/relative' ) ).toBe( false );
		expect( isBaseUrl( 'https://u:p@example.com/' ) ).toBe( false );
		expect( isBaseUrl( 'ftp://example.com/' ) ).toBe( false );
	} );
} );

describe( 'Refusals', () => {
	it( 'are said aloud, since focus has already left the field', () => {
		speak.mockClear();
		render(
			<TaxonomySettings
				mapping={ { from: 'cats' } }
				hierarchical
				set={ () => {} }
			/>
		);
		enter( 'Term separator', '/' );
		expect( speak ).toHaveBeenCalledWith(
			'The term separator must differ from the path separator.',
			'assertive'
		);
	} );
} );

describe( 'Published date settings', () => {
	const HINT =
		'These dates have no timezone; they are read as UTC. Choose the source’s timezone.';

	function publishedAt( mapping = {}, values = [] ) {
		const calls = [];
		render(
			<PublishedAtSettings
				mapping={ { from: 'date', ...mapping } }
				values={ values }
				set={ ( key, value ) => calls.push( [ key, value ] ) }
			/>
		);
		return calls;
	}

	it( 'has the date format and timezone, and no output format', () => {
		publishedAt();
		expect(
			screen.getByRole( 'textbox', { name: 'Date format' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'combobox', { name: 'Timezone' } )
		).toHaveValue( '' );
		expect(
			screen.queryByRole( 'textbox', { name: 'Output format' } )
		).not.toBeInTheDocument();
	} );

	it( 'writes an explicit UTC, and unset removes tz', () => {
		const calls = publishedAt();
		choose( 'Timezone', 'UTC' );
		choose( 'Timezone', 'site' );
		choose( 'Timezone', '' );
		expect( calls ).toEqual( [
			[ 'tz', 'UTC' ],
			[ 'tz', 'site' ],
			[ 'tz', undefined ],
		] );
	} );

	it( 'hints when the sample names no timezone and the timezone is unset', () => {
		publishedAt( {}, [ '2024-03-01T09:30:00', '2024-03-02T10:00:00Z' ] );
		expect( screen.getByText( HINT ) ).toBeInTheDocument();
	} );

	it( 'gives no hint for values with a timezone, or with a timezone chosen', () => {
		publishedAt( {}, [
			'2024-03-01T09:30:00Z',
			'2024-03-01T10:30:00+01:00',
		] );
		expect( screen.queryByText( HINT ) ).not.toBeInTheDocument();
	} );

	it( 'gives no hint once UTC is chosen', () => {
		publishedAt( { tz: 'UTC' }, [ '2024-03-01T09:30:00' ] );
		expect( screen.queryByText( HINT ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'combobox', { name: 'Timezone' } )
		).toHaveValue( 'UTC' );
	} );

	it( 'reads timezones as the job warning does', () => {
		expect( namesNoTimezone( '2024-03-01T09:30:00', undefined ) ).toBe(
			true
		);
		expect( namesNoTimezone( '2024-03-01', undefined ) ).toBe( true );
		expect( namesNoTimezone( '2024-03-01T09:30:00Z', undefined ) ).toBe(
			false
		);
		expect(
			namesNoTimezone( '2024-03-01T09:30:00-05:00', undefined )
		).toBe( false );
		expect(
			namesNoTimezone( '2024-03-01 09:30:00', 'yyyy-MM-dd HH:mm:ss' )
		).toBe( true );
		expect(
			namesNoTimezone(
				'Fri, 01 Mar 2024 09:30:00 +0000',
				'EEE, dd MMM yyyy HH:mm:ss ZZZ'
			)
		).toBe( false );
		expect( namesNoTimezone( '2024-03-01 Z', "yyyy-MM-dd 'Z'" ) ).toBe(
			true
		);
		expect( namesNoTimezone( '1709285400', 'unix' ) ).toBe( false );
		expect( namesNoTimezone( '0000-00-00 00:00:00', undefined ) ).toBe(
			false
		);
		expect( namesNoTimezone( '', undefined ) ).toBe( false );
	} );

	it( 'reads an RFC 2822 date as naming a timezone only when it ends in a zone', () => {
		expect(
			namesNoTimezone( 'Fri, 01 Mar 2024 09:30:00', 'rfc2822' )
		).toBe( true );
		expect(
			namesNoTimezone( ' 1 Mar 2024 09:30 (local time) ', 'rfc2822' )
		).toBe( true );
		expect(
			namesNoTimezone( 'Fri, 01 Mar 2024 09:30:00 GMT', 'rfc2822' )
		).toBe( false );
		expect(
			namesNoTimezone( 'Fri, 01 Mar 2024 09:30:00 +0200', 'rfc2822' )
		).toBe( false );
		expect(
			namesNoTimezone( 'Fri, 01 Mar 2024 09:30 pdt (Pacific)', 'rfc2822' )
		).toBe( false );
		expect(
			namesNoTimezone( 'Fri, 01 Mar 2024 09:30 (open GMT', 'rfc2822' )
		).toBe( false );
		// Only a space is trimmed, as the engine trims only space, tab, CR and LF.
		expect(
			namesNoTimezone( 'Fri, 01 Mar 2024 09:30:00 GMT\u00a0', 'rfc2822' )
		).toBe( true );
		expect(
			namesNoTimezone( 'Fri, 01 Mar 2024 09:30:00 GMT\t', 'rfc2822' )
		).toBe( false );
	} );
} );

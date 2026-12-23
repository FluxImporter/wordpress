import { fireEvent, render, screen, within } from '@testing-library/react';
import { useReducer } from '@wordpress/element';
import { WizardContext } from '../../context.js';
import { ChildRecords } from '../ChildRecords.jsx';
import {
	arrayPaths,
	childBlocker,
	childColumns,
	mapName,
	newChildMap,
	proposedKey,
} from '../children.js';

/**
 * Map's Child records section (`template-format.md` §13, EmDash Task 42): a child map is added from an
 * array path the sample has, asks for the post type, key and parent link, and writes exactly the
 * `children` the format defines.
 */

const RECORDS = [
	{
		id: 'C-101',
		title: 'First aid',
		sessions: [
			{ id: '1', starts: '2027-02-01', seats: 12 },
			{ id: '2', starts: '2027-03-01', seats: 12 },
		],
		details: { tutors: [ { name: 'Ann' } ] },
		tags: [ 'a', 'b' ],
	},
];

const POST_TYPES = [
	{ slug: 'course', label: 'Courses' },
	{ slug: 'session', label: 'Sessions' },
	{ slug: 'tutor', label: 'Tutors' },
];

const TEMPLATE = {
	version: 1,
	source: { format: 'json', records: 'courses' },
	target: { entity: 'post', postType: 'course' },
	key: { from: 'id' },
	fields: { post_title: { type: 'text', from: 'title' } },
};

function reducer( state, action ) {
	if ( 'childrenChanged' !== action.type ) {
		return state;
	}
	const template = { ...state.template, children: action.children };
	if ( undefined === action.children ) {
		delete template.children;
	}
	return { ...state, template };
}

/**
 * Renders the section over a state of its own; `out.state` is the latest.
 *
 * @param {Object} template The template.
 * @return {Object} `{ state }`, kept current.
 */
function show( template = TEMPLATE ) {
	const out = {};
	function Harness() {
		const [ state, dispatch ] = useReducer( reducer, {
			template,
			sample: { records: RECORDS },
		} );
		out.state = state;
		return (
			<WizardContext.Provider
				value={ {
					state,
					dispatch,
					destinations: { postTypes: POST_TYPES, taxonomies: [] },
				} }
			>
				<ChildRecords />
			</WizardContext.Provider>
		);
	}
	render( <Harness /> );
	return out;
}

function choose( label, value, scope = screen ) {
	fireEvent.change( scope.getByRole( 'combobox', { name: label } ), {
		target: { value },
	} );
}

describe( 'Child records', () => {
	it( 'adds a child map from an array path the sample has', () => {
		const out = show();

		choose( 'Add child records from', 'sessions' );

		expect( out.state.template.children.sessions.from ).toBe( 'sessions' );
		expect( out.state.template.children.sessions ).toEqual( {
			from: 'sessions',
			target: { entity: 'post', postType: 'session' },
			key: { expr: "$parent.id & '-' & id" },
			fields: {
				'meta:id': { type: 'text', from: 'id' },
				'meta:starts': { type: 'text', from: 'starts' },
				'meta:seats': { type: 'number', from: 'seats' },
			},
			parent: 'meta:_course_id',
		} );
	} );

	it( 'asks for the child post type, key and parent link', () => {
		const out = show();
		choose( 'Add child records from', 'sessions' );

		expect(
			screen.getByRole( 'combobox', {
				name: 'Link to the parent through',
			} )
		).toBeVisible();
		choose( 'Link to the parent through', 'post_parent' );
		choose( 'Child key', 'from:id' );
		choose( 'Import children as', 'tutor' );
		choose( 'When a child leaves its record', 'trash' );
		choose( 'Field starts writes', 'post_title' );

		const map = out.state.template.children.sessions;
		expect( map.parent ).toBe( 'post_parent' );
		expect( map.key ).toEqual( { from: 'id' } );
		expect( map.target ).toEqual( { entity: 'post', postType: 'tutor' } );
		expect( map.missing ).toBe( 'trash' );
		expect( map.fields.post_title ).toEqual( {
			type: 'text',
			from: 'starts',
		} );
		expect( map.fields[ 'meta:starts' ] ).toBeUndefined();

		choose( 'When a child leaves its record', 'leave' );
		expect( out.state.template.children.sessions.missing ).toBeUndefined();
	} );

	it( 'proposes a child key built with the parent key', () => {
		const out = show();
		choose( 'Add child records from', 'sessions' );

		expect( out.state.template.children.sessions.key.expr ).toBe(
			"$parent.id & '-' & id"
		);
	} );

	it( 'offers no post type the template or another map writes, and at most two maps', () => {
		const out = show();
		choose( 'Add child records from', 'sessions' );
		choose( 'Add child records from', 'details.tutors' );

		expect( Object.keys( out.state.template.children ) ).toEqual( [
			'sessions',
			'tutors',
		] );
		expect( out.state.template.children.tutors.target.postType ).toBe(
			'tutor'
		);
		const tutors = screen.getByRole( 'group', {
			name: 'tutors, from details.tutors',
		} );
		const options = within(
			within( tutors ).getByRole( 'combobox', {
				name: 'Import children as',
			} )
		)
			.getAllByRole( 'option' )
			.map( ( o ) => o.value );
		expect( options ).toEqual( [ '', 'tutor' ] );
		expect(
			screen.queryByRole( 'combobox', { name: 'Add child records from' } )
		).not.toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove sessions' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove tutors' } )
		);
		expect( out.state.template.children ).toBeUndefined();
	} );

	it( 'drops the children of a template that can’t have them', () => {
		const out = show( {
			...TEMPLATE,
			source: { format: 'csv' },
			children: { sessions: { from: 'sessions' } },
		} );

		expect(
			screen.queryByRole( 'group', { name: 'Child records' } )
		).not.toBeInTheDocument();
		expect( out.state.template.children ).toBeUndefined();
	} );
} );

describe( 'Child record helpers', () => {
	it( 'finds the arrays of objects a record holds, and their columns', () => {
		expect( arrayPaths( RECORDS ) ).toEqual( [
			'sessions',
			'details.tutors',
		] );
		expect(
			childColumns( RECORDS, 'sessions' ).map( ( c ) => c.key )
		).toEqual( [ 'id', 'starts', 'seats' ] );
		expect( childColumns( [ { one: { name: 'x' } } ], 'one' ) ).toEqual( [
			{ key: 'name', value: 'x' },
		] );
	} );

	it( 'names a map in the form a map name takes', () => {
		expect( mapName( 'details.Tutor-List' ) ).toBe( 'tutor_list' );
		expect( mapName( 'sessions', [ 'sessions' ] ) ).toBe( 'sessions_2' );
		expect( mapName( '123' ) ).toBe( 'children' );
	} );

	it( 'joins the parent key only when it is a plain path', () => {
		expect( proposedKey( { from: 'id' }, [ 'starts', 'code' ] ) ).toEqual( {
			expr: "$parent.id & '-' & code",
		} );
		expect( proposedKey( { expr: 'sku & 1' }, [ 'starts' ] ) ).toEqual( {
			from: 'starts',
		} );
		expect( proposedKey( { from: 'id' }, [] ) ).toBeNull();
	} );

	it( 'maps a title column to the title', () => {
		const { map } = newChildMap(
			TEMPLATE,
			'details.tutors',
			RECORDS,
			POST_TYPES
		);
		expect( map.fields ).toEqual( {
			post_title: { type: 'text', from: 'name' },
		} );
		expect( map.key ).toEqual( { expr: "$parent.id & '-' & name" } );
	} );

	it( 'blocks Map until each map has a post type', () => {
		expect( childBlocker( TEMPLATE ) ).toBeNull();
		expect(
			childBlocker( {
				...TEMPLATE,
				children: {
					sessions: { target: { entity: 'post', postType: '' } },
				},
			} )
		).toBe( 'Choose a post type for the child records sessions' );
	} );
} );

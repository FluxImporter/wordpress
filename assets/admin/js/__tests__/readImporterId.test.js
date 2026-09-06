import { readImporterId } from '../shared/readImporterId.js';

describe( 'readImporterId', () => {
	const original = window.location;

	afterEach( () => {
		Object.defineProperty( window, 'location', {
			configurable: true,
			value: original,
		} );
	} );

	function setSearch( search ) {
		Object.defineProperty( window, 'location', {
			configurable: true,
			value: { search },
		} );
	}

	it( 'reads importer_id from the query string', () => {
		setSearch( '?page=flux-importer-edit&importer_id=abc-123' );
		expect( readImporterId() ).toBe( 'abc-123' );
	} );

	it( 'returns an empty string when absent', () => {
		setSearch( '?page=flux-importer-edit' );
		expect( readImporterId() ).toBe( '' );
	} );
} );

import { render, screen, fireEvent } from '@testing-library/react';
import { ImporterRow } from '../main/components/ImporterRow.jsx';

const SAMPLE = {
	id: 'imp-1',
	name: 'Products',
	description: 'Pulls products from the legacy API',
	source_type: 'api',
	entity_type: 'post',
	status: 'published',
};

function renderRow( ui ) {
	return render(
		<table>
			<tbody>{ ui }</tbody>
		</table>
	);
}

describe( 'ImporterRow', () => {
	it( 'renders the name and description', () => {
		renderRow( <ImporterRow importer={ SAMPLE } onDelete={ jest.fn() } /> );
		expect( screen.getByText( 'Products' ) ).toBeInTheDocument();
		expect( screen.getByText( /legacy api/i ) ).toBeInTheDocument();
	} );

	it( 'renders source / entity / status chips with formatted labels', () => {
		renderRow( <ImporterRow importer={ SAMPLE } onDelete={ jest.fn() } /> );
		expect( screen.getByText( 'API' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Post' ) ).toBeInTheDocument();
		expect( screen.getByText( /published/i ) ).toBeInTheDocument();
	} );

	it( 'renders Run and Edit links targeting the respective stub slugs', () => {
		renderRow( <ImporterRow importer={ SAMPLE } onDelete={ jest.fn() } /> );
		expect( screen.getByRole( 'link', { name: /run/i } ) ).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer-run&importer_id=imp-1'
		);
		expect( screen.getByRole( 'link', { name: /edit/i } ) ).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer-edit&importer_id=imp-1'
		);
	} );

	it( 'invokes onDelete with the importer id when Delete is clicked', () => {
		const onDelete = jest.fn();
		renderRow( <ImporterRow importer={ SAMPLE } onDelete={ onDelete } /> );
		fireEvent.click( screen.getByRole( 'button', { name: /delete/i } ) );
		expect( onDelete ).toHaveBeenCalledWith( SAMPLE );
	} );
} );

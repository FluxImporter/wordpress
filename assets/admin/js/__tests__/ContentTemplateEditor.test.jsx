import { render, screen, fireEvent } from '@testing-library/react';
import { ContentTemplateEditor } from '../create-import/components/ContentTemplateEditor.jsx';

describe( 'ContentTemplateEditor', () => {
	it( 'renders the textarea with current value', () => {
		render(
			<ContentTemplateEditor
				value="Hi {{name}}"
				onChange={ () => {} }
				fields={ [ 'name' ] }
			/>
		);
		expect( screen.getByLabelText( /content template/i ) ).toHaveValue(
			'Hi {{name}}'
		);
	} );

	it( 'fires onChange as user types', () => {
		const onChange = jest.fn();
		render(
			<ContentTemplateEditor
				value=""
				onChange={ onChange }
				fields={ [ 'name' ] }
			/>
		);
		fireEvent.change( screen.getByLabelText( /content template/i ), {
			target: { value: 'Hello' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'Hello' );
	} );

	it( 'lists discovered fields as {{ path }} placeholders in helper text', () => {
		render(
			<ContentTemplateEditor
				value=""
				onChange={ () => {} }
				fields={ [ 'name', 'author.email' ] }
			/>
		);
		expect( screen.getByText( /\{\{name\}\}/ ) ).toBeInTheDocument();
		expect(
			screen.getByText( /\{\{author.email\}\}/ )
		).toBeInTheDocument();
	} );

	it( 'renders empty helper text when no fields discovered', () => {
		render(
			<ContentTemplateEditor
				value=""
				onChange={ () => {} }
				fields={ [] }
			/>
		);
		expect( screen.getByText( /discovered yet/i ) ).toBeInTheDocument();
	} );
} );

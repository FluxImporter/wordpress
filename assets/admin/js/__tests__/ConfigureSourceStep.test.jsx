jest.mock( '../create-import/components/ApiSourceConfig.jsx', () => ( {
	__esModule: true,
	ApiSourceConfig: jest.fn( () => <div>api-form</div> ),
} ) );
jest.mock( '../create-import/components/FileSourceConfig.jsx', () => ( {
	__esModule: true,
	FileSourceConfig: jest.fn( () => <div>file-form</div> ),
} ) );

import { render, screen } from '@testing-library/react';
import { ConfigureSourceStep } from '../create-import/steps/ConfigureSourceStep.jsx';
import { ApiSourceConfig } from '../create-import/components/ApiSourceConfig.jsx';
import { FileSourceConfig } from '../create-import/components/FileSourceConfig.jsx';

describe( 'ConfigureSourceStep', () => {
	beforeEach( () => {
		ApiSourceConfig.mockClear();
		FileSourceConfig.mockClear();
	} );

	it( 'renders the "pick a source" hint when type is empty', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: '' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /pick a source type in step 1/i )
		).toBeInTheDocument();
	} );

	it( 'renders ApiSourceConfig when type is "api"', () => {
		const update = jest.fn();
		const cfg = { type: 'api', url: 'https://x' };
		render(
			<ConfigureSourceStep
				sourceConfig={ cfg }
				updateSourceConfig={ update }
			/>
		);
		expect( screen.getByText( 'api-form' ) ).toBeInTheDocument();
		expect( ApiSourceConfig ).toHaveBeenCalled();
		const lastProps =
			ApiSourceConfig.mock.calls[
				ApiSourceConfig.mock.calls.length - 1
			][ 0 ];
		expect( lastProps.sourceConfig ).toBe( cfg );
		expect( lastProps.updateSourceConfig ).toBe( update );
	} );

	it( 'renders FileSourceConfig when type is "file"', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: 'file' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'file-form' ) ).toBeInTheDocument();
		expect( FileSourceConfig ).toHaveBeenCalled();
	} );

	it( 'renders the "coming soon" placeholder for xml', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: 'xml' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect( screen.getByText( /coming soon/i ) ).toBeInTheDocument();
	} );

	it( 'renders the "coming soon" placeholder for csv', () => {
		render(
			<ConfigureSourceStep
				sourceConfig={ { type: 'csv' } }
				updateSourceConfig={ jest.fn() }
			/>
		);
		expect( screen.getByText( /coming soon/i ) ).toBeInTheDocument();
	} );
} );

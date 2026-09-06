jest.mock( '../run-import/hooks/useImportRun.js', () => {
	const actual = jest.requireActual( '../run-import/hooks/useImportRun.js' );
	return {
		__esModule: true,
		RUN_PHASES: actual.RUN_PHASES,
		useImportRun: jest.fn(),
	};
} );

jest.mock( '../run-import/components/ImporterPicker.jsx', () => ( {
	__esModule: true,
	ImporterPicker: () => <div>importer picker</div>,
} ) );

import { fireEvent, render, screen } from '@testing-library/react';
import { RunImportPage } from '../run-import/RunImportPage.jsx';
import { RUN_PHASES, useImportRun } from '../run-import/hooks/useImportRun.js';

const IMPORTER = {
	id: 'imp-1',
	name: 'Products',
	source_type: 'api',
	entity_type: 'post',
	status: 'published',
};

function mockRun( overrides = {} ) {
	useImportRun.mockReturnValue( {
		phase: RUN_PHASES.IDLE,
		importer: IMPORTER,
		stats: null,
		totalRecords: 0,
		totalChunks: 0,
		reconciliation: null,
		throttle: null,
		error: null,
		validationErrors: [],
		canResume: false,
		isPublishing: false,
		publish: jest.fn(),
		start: jest.fn(),
		pause: jest.fn(),
		resume: jest.fn(),
		cancel: jest.fn(),
		...overrides,
	} );
}

describe( 'RunImportPage', () => {
	beforeEach( () => {
		useImportRun.mockReset();
		window.history.replaceState(
			{},
			'',
			'?page=flux-importer-run&importer_id=imp-1'
		);
	} );

	it( 'renders a level-1 heading', () => {
		mockRun();
		render( <RunImportPage /> );
		expect(
			screen.getByRole( 'heading', { level: 1, name: /run import/i } )
		).toBeInTheDocument();
	} );

	it( 'passes the importer_id from the query string to the hook', () => {
		mockRun();
		render( <RunImportPage /> );
		expect( useImportRun ).toHaveBeenCalledWith( 'imp-1' );
	} );

	it( 'shows the picker when no importer is selected', () => {
		window.history.replaceState( {}, '', '?page=flux-importer-run' );
		mockRun( { phase: RUN_PHASES.NO_IMPORTER, importer: null } );
		render( <RunImportPage /> );
		expect( screen.getByText( /importer picker/i ) ).toBeInTheDocument();
	} );

	it( 'shows a loading message while resolving', () => {
		mockRun( { phase: RUN_PHASES.LOADING, importer: null } );
		render( <RunImportPage /> );
		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	} );

	it( 'links back to the list when the importer is missing', () => {
		mockRun( { phase: RUN_PHASES.NOT_FOUND, importer: null } );
		render( <RunImportPage /> );
		expect(
			screen.getByRole( 'link', { name: /importers/i } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer' );
	} );

	it( 'shows the publish gate for a draft', () => {
		mockRun( {
			phase: RUN_PHASES.DRAFT,
			importer: { ...IMPORTER, status: 'draft' },
		} );
		render( <RunImportPage /> );
		expect(
			screen.getByRole( 'button', { name: /^publish$/i } )
		).toBeInTheDocument();
	} );

	it( 'shows the preparing copy instead of an empty progress panel', () => {
		mockRun( { phase: RUN_PHASES.PREPARING, totalRecords: 0 } );
		render( <RunImportPage /> );
		expect(
			screen.getByText( /preparing the import/i )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'progressbar' ) ).not.toBeInTheDocument();
	} );

	it( 'omits the progress panel under a failed-prepare error with nothing to show', () => {
		mockRun( {
			phase: RUN_PHASES.ERROR,
			error: {
				code: 'source_fetch_failed',
				message: 'Could not reach the remote source',
				status: 502,
				data: null,
			},
			totalRecords: 0,
		} );
		render( <RunImportPage /> );
		expect( screen.queryByRole( 'progressbar' ) ).not.toBeInTheDocument();
	} );

	it( 'shows progress and controls while running', () => {
		mockRun( {
			phase: RUN_PHASES.RUNNING,
			stats: { processed: 10, created: 10 },
			totalRecords: 100,
		} );
		render( <RunImportPage /> );
		expect( screen.getByRole( 'progressbar' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /^pause$/i } )
		).toBeInTheDocument();
	} );

	it( 'shows accumulated errors mid-run, not only at the end', () => {
		mockRun( {
			phase: RUN_PHASES.RUNNING,
			stats: {
				processed: 10,
				failed: 1,
				errors: [ 'title_required' ],
			},
			totalRecords: 100,
		} );
		render( <RunImportPage /> );
		expect( screen.getByText( 'title_required' ) ).toBeInTheDocument();
	} );

	it( 'shows the completion summary when finished', () => {
		mockRun( {
			phase: RUN_PHASES.COMPLETED,
			stats: { processed: 100, created: 100 },
			totalRecords: 100,
		} );
		render( <RunImportPage /> );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( /complete/i );
	} );

	it( 'surfaces a run error inline', () => {
		mockRun( {
			phase: RUN_PHASES.ERROR,
			error: {
				code: 'network_error',
				message: 'offline',
				status: 0,
				data: null,
			},
		} );
		render( <RunImportPage /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /offline/i );
	} );

	it( 'confirms before cancelling', () => {
		const cancel = jest.fn();
		mockRun( { phase: RUN_PHASES.RUNNING, cancel, totalRecords: 100 } );
		render( <RunImportPage /> );

		fireEvent.click( screen.getByRole( 'button', { name: /^cancel$/i } ) );
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( cancel ).not.toHaveBeenCalled();

		fireEvent.click(
			screen.getByRole( 'button', { name: /^cancel run$/i } )
		);
		expect( cancel ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'dismisses the cancel dialog without cancelling', () => {
		const cancel = jest.fn();
		mockRun( { phase: RUN_PHASES.RUNNING, cancel, totalRecords: 100 } );
		render( <RunImportPage /> );

		fireEvent.click( screen.getByRole( 'button', { name: /^cancel$/i } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: /^keep running$/i } )
		);
		expect( cancel ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );
} );

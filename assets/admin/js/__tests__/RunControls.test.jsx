import { fireEvent, render, screen } from '@testing-library/react';
import { RunControls } from '../run-import/components/RunControls.jsx';
import { RUN_PHASES } from '../run-import/hooks/useImportRun.js';

function setup( overrides = {} ) {
	const props = {
		phase: RUN_PHASES.IDLE,
		canResume: false,
		onStart: jest.fn(),
		onPause: jest.fn(),
		onResume: jest.fn(),
		onCancelRequest: jest.fn(),
		...overrides,
	};
	render( <RunControls { ...props } /> );
	return props;
}

describe( 'RunControls', () => {
	it( 'offers only Run when idle', () => {
		setup( { phase: RUN_PHASES.IDLE } );
		expect(
			screen.getByRole( 'button', { name: /^run import$/i } )
		).toBeEnabled();
		expect(
			screen.queryByRole( 'button', { name: /^pause$/i } )
		).not.toBeInTheDocument();
	} );

	it( 'offers Pause and Cancel while running', () => {
		setup( { phase: RUN_PHASES.RUNNING } );
		expect(
			screen.getByRole( 'button', { name: /^pause$/i } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: /^cancel$/i } )
		).toBeEnabled();
		expect(
			screen.queryByRole( 'button', { name: /^run import$/i } )
		).not.toBeInTheDocument();
	} );

	it( 'offers Resume and Cancel when paused', () => {
		setup( { phase: RUN_PHASES.PAUSED } );
		expect(
			screen.getByRole( 'button', { name: /^resume$/i } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: /^cancel$/i } )
		).toBeEnabled();
	} );

	it( 'offers Resume and Cancel for a recovered run', () => {
		setup( { phase: RUN_PHASES.RECOVERED } );
		expect(
			screen.getByRole( 'button', { name: /^resume$/i } )
		).toBeEnabled();
	} );

	it( 'offers Resume after an error only when a cursor survives', () => {
		setup( { phase: RUN_PHASES.ERROR, canResume: true } );
		expect(
			screen.getByRole( 'button', { name: /^resume$/i } )
		).toBeEnabled();
	} );

	it( 'omits Resume after an error with no cursor', () => {
		setup( { phase: RUN_PHASES.ERROR, canResume: false } );
		expect(
			screen.queryByRole( 'button', { name: /^resume$/i } )
		).not.toBeInTheDocument();
	} );

	it( 'offers Run to retry after an error, even with no cursor to resume', () => {
		setup( { phase: RUN_PHASES.ERROR, canResume: false } );
		expect(
			screen.getByRole( 'button', { name: /^run import$/i } )
		).toBeEnabled();
	} );

	it( 'offers both Run and Resume after an error when a cursor survives', () => {
		setup( { phase: RUN_PHASES.ERROR, canResume: true } );
		expect(
			screen.getByRole( 'button', { name: /^run import$/i } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: /^resume$/i } )
		).toBeEnabled();
	} );

	it( 'offers a re-run once the run has finished', () => {
		setup( { phase: RUN_PHASES.COMPLETED } );
		expect(
			screen.getByRole( 'button', { name: /^run import$/i } )
		).toBeEnabled();
	} );

	it( 'shows no actions while preparing', () => {
		setup( { phase: RUN_PHASES.PREPARING } );
		expect( screen.queryAllByRole( 'button' ) ).toHaveLength( 0 );
	} );

	it( 'wires each control to its handler', () => {
		const running = setup( { phase: RUN_PHASES.RUNNING } );
		fireEvent.click( screen.getByRole( 'button', { name: /^pause$/i } ) );
		expect( running.onPause ).toHaveBeenCalledTimes( 1 );
		fireEvent.click( screen.getByRole( 'button', { name: /^cancel$/i } ) );
		expect( running.onCancelRequest ).toHaveBeenCalledTimes( 1 );
	} );
} );

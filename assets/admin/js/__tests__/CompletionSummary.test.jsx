import { render, screen } from '@testing-library/react';
import { CompletionSummary } from '../run-import/components/CompletionSummary.jsx';
import { RUN_PHASES } from '../run-import/hooks/useImportRun.js';

const stats = { processed: 100, created: 60, updated: 40, failed: 0 };

describe( 'CompletionSummary', () => {
	it( 'reports a finished run', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.COMPLETED }
				stats={ stats }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( /complete/i );
	} );

	it( 'warns when a run ended early', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.TRUNCATED }
				stats={ { ...stats, processed: 30 } }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		const alert = screen.getByRole( 'alert' );
		expect( alert ).toHaveTextContent( /ended early/i );
		expect( alert ).toHaveTextContent( '30' );
		expect( alert ).toHaveTextContent( '100' );
	} );

	it( 'reports a cancelled run and keeps its counters', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.CANCELLED }
				stats={ { ...stats, processed: 25, created: 25 } }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		expect( screen.getByText( /cancelled/i ) ).toBeInTheDocument();
		expect( screen.getAllByText( '25' ).length ).toBeGreaterThan( 0 );
	} );

	it( 'announces a cancelled run to screen readers', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.CANCELLED }
				stats={ stats }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			/cancelled/i
		);
	} );

	it( 'reports reconciliation without saying deleted', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.COMPLETED }
				stats={ stats }
				totalRecords={ 100 }
				reconciliation={ { removed: 3, restored: 1 } }
			/>
		);
		expect( screen.getByText( /removed/i ) ).toBeInTheDocument();
		expect( screen.getByText( /restored/i ) ).toBeInTheDocument();
		expect( screen.queryByText( /deleted/i ) ).not.toBeInTheDocument();
	} );

	it( 'omits reconciliation when the run reported none', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.COMPLETED }
				stats={ stats }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		expect( screen.queryByText( /removed/i ) ).not.toBeInTheDocument();
	} );
} );

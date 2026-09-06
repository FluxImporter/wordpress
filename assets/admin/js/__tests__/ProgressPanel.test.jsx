import { render, screen } from '@testing-library/react';
import { ProgressPanel } from '../run-import/components/ProgressPanel.jsx';

const stats = { processed: 40, created: 30, updated: 10, failed: 0 };

describe( 'ProgressPanel', () => {
	it( 'exposes progress as an accessible progressbar', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		const bar = screen.getByRole( 'progressbar' );
		expect( bar ).toHaveAttribute( 'aria-valuenow', '40' );
		expect( bar ).toHaveAttribute( 'aria-valuemin', '0' );
		expect( bar ).toHaveAttribute( 'aria-valuemax', '100' );
	} );

	it( 'renders the counters the pipeline actually produces', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		const region = screen.getByRole( 'status' );
		expect( region ).toHaveTextContent( /created/i );
		expect( region ).toHaveTextContent( /updated/i );
		expect( region ).toHaveTextContent( /failed/i );
	} );

	it( 'omits the structurally-dead skipped counter', () => {
		render(
			<ProgressPanel
				stats={ { ...stats, skipped: 0 } }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		expect( screen.queryByText( /skipped/i ) ).not.toBeInTheDocument();
	} );

	it( 'shows the throttle note while auto-continuing', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ { reason: 'time', atRecord: 40 } }
			/>
		);
		expect( screen.getByText( /throttled/i ) ).toBeInTheDocument();
	} );

	it( 'hides the throttle note when not throttled', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		expect( screen.queryByText( /throttled/i ) ).not.toBeInTheDocument();
	} );

	it( 'reports zero progress before any stats arrive', () => {
		render(
			<ProgressPanel
				stats={ null }
				totalRecords={ 0 }
				totalChunks={ 0 }
				throttle={ null }
			/>
		);
		expect( screen.getByRole( 'progressbar' ) ).toHaveAttribute(
			'aria-valuenow',
			'0'
		);
	} );
} );

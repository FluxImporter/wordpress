import { fireEvent, render, screen } from '@testing-library/react';
import { AdvancedTab } from '../settings/components/AdvancedTab.jsx';

const DRAFT = {
	queue: { redis_host: 'redis.local', redis_port: 6379 },
};

function renderTab( overrides = {} ) {
	const props = {
		draft: DRAFT,
		locked: [],
		secrets: { 'queue.redis_password': true },
		fieldErrors: {},
		onChange: jest.fn(),
		onResetRequest: jest.fn(),
		...overrides,
	};
	render( <AdvancedTab { ...props } /> );
	return props;
}

describe( 'AdvancedTab', () => {
	it( 'offers no Redis queue: nothing queues imports in Redis', () => {
		renderTab();
		expect( screen.queryByText( 'Redis queue' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByLabelText( 'Redis host' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByLabelText( 'Redis password' )
		).not.toBeInTheDocument();
		expect( screen.queryByText( /Redis/ ) ).not.toBeInTheDocument();
	} );

	it( 'says what Reset does, with no AI key to remove', () => {
		renderTab();
		expect(
			screen.getByText( 'Restore every setting to its default.' )
		).toBeInTheDocument();
		expect( screen.queryByText( /API key/ ) ).not.toBeInTheDocument();
	} );

	it( 'asks the page to open the reset dialog', () => {
		const { onResetRequest } = renderTab();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Reset to defaults' } )
		);
		expect( onResetRequest ).toHaveBeenCalledTimes( 1 );
	} );
} );

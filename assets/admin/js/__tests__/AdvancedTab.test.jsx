import { fireEvent, render, screen } from '@testing-library/react';
import { AdvancedTab } from '../settings/components/AdvancedTab.jsx';

const DRAFT = {
	queue: { redis_host: 'redis.local', redis_port: 6379 },
};

function renderTab( overrides = {} ) {
	const props = {
		draft: DRAFT,
		locked: [],
		secrets: { 'queue.redis_password': false },
		fieldErrors: {},
		onChange: jest.fn(),
		onResetRequest: jest.fn(),
		...overrides,
	};
	render( <AdvancedTab { ...props } /> );
	return props;
}

describe( 'AdvancedTab', () => {
	it( 'renders the Redis fields from the draft', () => {
		renderTab();
		expect( screen.getByLabelText( 'Redis host' ) ).toHaveValue(
			'redis.local'
		);
		expect( screen.getByLabelText( 'Redis port' ) ).toHaveValue( 6379 );
		expect( screen.getByLabelText( 'Redis password' ) ).toHaveValue( '' );
		expect( screen.getByText( 'No password saved.' ) ).toBeInTheDocument();
	} );

	it( 'reports changes with section and name', () => {
		const { onChange } = renderTab();

		fireEvent.change( screen.getByLabelText( 'Redis host' ), {
			target: { value: 'other' },
		} );
		fireEvent.change( screen.getByLabelText( 'Redis port' ), {
			target: { value: '6380' },
		} );
		fireEvent.change( screen.getByLabelText( 'Redis password' ), {
			target: { value: 'pw' },
		} );

		expect( onChange ).toHaveBeenCalledWith(
			'queue',
			'redis_host',
			'other'
		);
		expect( onChange ).toHaveBeenCalledWith(
			'queue',
			'redis_port',
			'6380'
		);
		expect( onChange ).toHaveBeenCalledWith(
			'queue',
			'redis_password',
			'pw'
		);
	} );

	it( 'disables a locked field and says why', () => {
		renderTab( { locked: [ 'queue.redis_host' ] } );
		expect( screen.getByLabelText( 'Redis host' ) ).toBeDisabled();
		expect( screen.getByLabelText( 'Redis port' ) ).not.toBeDisabled();
		expect(
			screen.getAllByText( 'Defined in wp-config.php.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'shows inline errors under the fields they name', () => {
		renderTab( {
			fieldErrors: {
				'queue.redis_port': 'range',
				'queue.redis_host': 'invalid',
			},
		} );
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getAllByText( 'Enter a valid value.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'asks the page to open the reset dialog', () => {
		const { onResetRequest } = renderTab();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Reset to defaults' } )
		);
		expect( onResetRequest ).toHaveBeenCalledTimes( 1 );
	} );
} );

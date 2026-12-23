import { render } from '@testing-library/react';
import { setLocaleData } from '@wordpress/i18n';
import { RecordCounts } from '../RecordCounts.jsx';

describe( 'RecordCounts', () => {
	it( 'hides zeros and reads No changes', () => {
		const { container, rerender } = render(
			<RecordCounts counts={ { created: 0, updated: 10, failed: 0 } } />
		);
		expect( container ).toHaveTextContent( /^10 updated$/ );

		rerender(
			<RecordCounts counts={ { created: 0, updated: 0, failed: 0 } } />
		);
		expect( container ).toHaveTextContent( /^No changes$/ );

		rerender( <RecordCounts counts={ {} } /> );
		expect( container ).toHaveTextContent( /^No changes$/ );
	} );

	it( 'reads the counts in order, with failures marked', () => {
		const { container } = render(
			<RecordCounts counts={ { failed: 1, updated: 10, created: 2 } } />
		);
		expect( container ).toHaveTextContent(
			'2 created · 10 updated · 1 failed'
		);
		expect( container.querySelector( '.is-error' ) ).toHaveTextContent(
			'1 failed'
		);
	} );

	it( 'shows quiet counts only when nothing else changed', () => {
		const { container, rerender } = render(
			<RecordCounts
				counts={ { unchanged: 8, updated: 2 } }
				quiet={ [ 'unchanged' ] }
			/>
		);
		expect( container ).toHaveTextContent( /^2 updated$/ );

		rerender(
			<RecordCounts
				counts={ { unchanged: 8 } }
				quiet={ [ 'unchanged' ] }
			/>
		);
		expect( container ).toHaveTextContent( /^8 unchanged$/ );
	} );

	it( 'shows child counts in the run summary', () => {
		const { container } = render(
			<RecordCounts
				counts={ {
					created: 1,
					childrenCreated: 4,
					childrenUpdated: 1,
					childrenRemoved: 2,
				} }
			/>
		);
		expect( container ).toHaveTextContent(
			'1 created · 4 children created · 1 child updated · 2 children removed'
		);
	} );

	it( 'uses plural forms', () => {
		const { container } = render(
			<RecordCounts counts={ { conflict: 1 } } />
		);
		expect( container ).toHaveTextContent( /^1 conflict$/ );
		const { container: many } = render(
			<RecordCounts counts={ { conflict: 1200 } } />
		);
		expect( many ).toHaveTextContent( /^1,200 conflicts$/ );
	} );

	it( 'reads what an import removed apart from what a rollback deleted', () => {
		const { container } = render(
			<RecordCounts counts={ { updated: 2, removed: 3, deleted: 1 } } />
		);
		expect( container ).toHaveTextContent(
			'2 updated · 1 deleted · 3 removed'
		);
	} );

	it( 'translates "failed" in the records context, apart from the imports one', () => {
		setLocaleData(
			{
				'records\u0004%s failed': [
					'%s Datensatz fehlgeschlagen',
					'%s Datensätze fehlgeschlagen',
				],
				'imports\u0004%s failed': [
					'%s Import fehlgeschlagen',
					'%s Importe fehlgeschlagen',
				],
			},
			'flux-importer'
		);
		const { container } = render(
			<RecordCounts counts={ { failed: 2 } } />
		);
		expect( container ).toHaveTextContent( '2 Datensätze fehlgeschlagen' );
		setLocaleData( {}, 'flux-importer' );
	} );
} );

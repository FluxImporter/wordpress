import { __, sprintf } from '@wordpress/i18n';
import { EmptyState } from './EmptyState.jsx';
import { ImporterTable } from './ImporterTable.jsx';

export function ImporterList( {
	importers,
	isLoading,
	error,
	onDelete,
	onRetry,
} ) {
	if ( isLoading ) {
		return <p>{ __( 'Loading importers…', 'flux-importer' ) }</p>;
	}
	if ( error ) {
		return (
			<div
				role="alert"
				className="rounded border border-red-200 bg-red-50 p-4 text-red-700"
			>
				<p>
					{ sprintf(
						/* translators: %s: error message returned by the REST API. */
						__( 'Could not load importers: %s', 'flux-importer' ),
						error.message
					) }
				</p>
				<button
					type="button"
					onClick={ onRetry }
					className="mt-2 underline"
				>
					{ __( 'Retry', 'flux-importer' ) }
				</button>
			</div>
		);
	}
	if ( importers.length === 0 ) {
		return <EmptyState />;
	}
	return <ImporterTable importers={ importers } onDelete={ onDelete } />;
}

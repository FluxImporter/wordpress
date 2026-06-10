import { useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { __, sprintf } from '@wordpress/i18n';
import { useImporters } from '../shared/useImporters.js';
import { PageHeader } from './components/PageHeader.jsx';
import { ImporterList } from './components/ImporterList.jsx';
import { DeleteConfirmDialog } from './components/DeleteConfirmDialog.jsx';

export function MainPage() {
	const { importers, isLoading, error, deleteImporter, refetch } =
		useImporters();
	const [ deleteTarget, setDeleteTarget ] = useState( null );
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );

	const handleConfirm = async ( target ) => {
		setDeleteTarget( null );
		try {
			await deleteImporter( target.id );
			createSuccessNotice(
				sprintf(
					/* translators: %s: importer name that was deleted. */
					__( 'Deleted "%s".', 'flux-importer' ),
					target.name
				),
				{ type: 'snackbar' }
			);
		} catch ( err ) {
			createErrorNotice(
				sprintf(
					/* translators: 1: importer name, 2: error message. */
					__( 'Could not delete "%1$s": %2$s', 'flux-importer' ),
					target.name,
					err.message
				),
				{ type: 'snackbar' }
			);
		}
	};

	return (
		<div className="p-6">
			<PageHeader />
			<ImporterList
				importers={ importers }
				isLoading={ isLoading }
				error={ error }
				onDelete={ setDeleteTarget }
				onRetry={ refetch }
			/>
			<DeleteConfirmDialog
				target={ deleteTarget }
				onConfirm={ handleConfirm }
				onCancel={ () => setDeleteTarget( null ) }
			/>
		</div>
	);
}

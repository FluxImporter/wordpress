import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

export function DeleteConfirmDialog( { target, onConfirm, onCancel } ) {
	const [ typed, setTyped ] = useState( '' );

	useEffect( () => {
		setTyped( '' );
	}, [ target ] );

	if ( ! target ) {
		return null;
	}

	const matches = typed === target.name;

	return (
		<div
			role="dialog"
			aria-modal="true"
			className="fixed inset-0 z-50 flex items-center justify-center bg-black/50"
		>
			<div className="w-full max-w-md rounded-lg bg-white p-6 shadow-xl">
				<h2 className="text-lg font-semibold">
					{ __( 'Delete importer', 'flux-importer' ) }
				</h2>
				<p className="mt-2 text-sm text-gray-600">
					{ sprintf(
						/* translators: %s: importer name to type for confirmation. */
						__(
							'Type the importer name (%s) to confirm. This cannot be undone.',
							'flux-importer'
						),
						target.name
					) }
				</p>
				<input
					type="text"
					aria-label={ __(
						'Importer name confirmation',
						'flux-importer'
					) }
					value={ typed }
					onChange={ ( e ) => setTyped( e.target.value ) }
					className="mt-3 w-full rounded border border-gray-300 px-3 py-2"
				/>
				<div className="mt-4 flex justify-end gap-2">
					<button
						type="button"
						onClick={ onCancel }
						className="rounded border border-gray-300 px-4 py-2"
					>
						{ __( 'Cancel', 'flux-importer' ) }
					</button>
					<button
						type="button"
						disabled={ ! matches }
						onClick={ () => onConfirm( target ) }
						className="rounded bg-red-600 px-4 py-2 text-white disabled:opacity-50"
					>
						{ __( 'Delete', 'flux-importer' ) }
					</button>
				</div>
			</div>
		</div>
	);
}

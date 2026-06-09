import { __ } from '@wordpress/i18n';

export function PageHeader( {
	name,
	description,
	status,
	isSaving,
	onNameChange,
	onDescriptionChange,
	onSaveDraft,
} ) {
	const canSave = name.trim().length > 0 && ! isSaving;
	return (
		<header className="mb-6 flex flex-col gap-3 border-b border-gray-200 pb-4">
			<div className="flex items-center gap-3">
				<input
					type="text"
					aria-label={ __( 'Importer name', 'flux-importer' ) }
					value={ name }
					onChange={ ( e ) => onNameChange( e.target.value ) }
					placeholder={ __( 'Untitled importer', 'flux-importer' ) }
					className="flex-1 rounded border border-gray-300 px-3 py-2 text-lg font-semibold"
				/>
				<span className="rounded bg-yellow-50 px-2 py-1 text-xs font-medium text-yellow-600">
					{ status }
				</span>
			</div>
			<textarea
				aria-label={ __( 'Description', 'flux-importer' ) }
				value={ description }
				onChange={ ( e ) => onDescriptionChange( e.target.value ) }
				placeholder={ __( 'Optional description', 'flux-importer' ) }
				rows={ 2 }
				className="rounded border border-gray-300 px-3 py-2 text-sm"
			/>
			<div className="flex items-center justify-end gap-2">
				<button
					type="button"
					disabled
					title={ __(
						'Complete all steps before publishing',
						'flux-importer'
					) }
					className="rounded border border-gray-300 px-4 py-2 text-sm disabled:opacity-50"
				>
					{ __( 'Save & run', 'flux-importer' ) }
				</button>
				<button
					type="button"
					onClick={ onSaveDraft }
					disabled={ ! canSave }
					className="rounded bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50"
				>
					{ isSaving
						? __( 'Saving…', 'flux-importer' )
						: __( 'Save as draft', 'flux-importer' ) }
				</button>
			</div>
		</header>
	);
}

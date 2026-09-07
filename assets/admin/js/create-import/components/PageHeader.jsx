import { __ } from '@wordpress/i18n';

/**
 * Title, description and the save controls that sit above the wizard.
 *
 * @param {Object}   props                     Component props.
 * @param {string}   props.name                Importer name.
 * @param {string}   props.description         Importer description.
 * @param {string}   props.status              Stored status, shown as a badge.
 * @param {boolean}  props.isSaving            True while a save is in flight.
 * @param {boolean}  props.isEditing           True when an existing importer is open.
 * @param {string[]} props.validationErrors    Server-side reasons the save was refused.
 * @param {Function} props.onNameChange        Called with the new name.
 * @param {Function} props.onDescriptionChange Called with the new description.
 * @param {Function} props.onSave              Called when the save button is pressed.
 * @param {string}   props.saveError           Error message if save failed.
 * @return {JSX.Element} The header.
 */
export function PageHeader( {
	name,
	description,
	status,
	isSaving,
	isEditing = false,
	validationErrors = [],
	saveError = null,
	onNameChange,
	onDescriptionChange,
	onSave,
} ) {
	const canSave = name.trim().length > 0 && ! isSaving;
	const saveLabel = isEditing
		? __( 'Save changes', 'flux-importer' )
		: __( 'Save as draft', 'flux-importer' );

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
			{ saveError && 0 === validationErrors.length && (
				<div
					role="alert"
					className="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ saveError.message ||
						__(
							'Could not save. Please try again.',
							'flux-importer'
						) }
				</div>
			) }

			{ validationErrors.length > 0 && (
				<div
					role="alert"
					className="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					<p className="mb-1 font-medium">
						{ __( 'Fix these before saving:', 'flux-importer' ) }
					</p>
					<ul className="list-inside list-disc">
						{ validationErrors.map( ( line ) => (
							<li key={ line }>{ line }</li>
						) ) }
					</ul>
				</div>
			) }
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
					onClick={ onSave }
					disabled={ ! canSave }
					className="rounded bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50"
				>
					{ isSaving ? __( 'Saving…', 'flux-importer' ) : saveLabel }
				</button>
			</div>
		</header>
	);
}

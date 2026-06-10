import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useTaxonomies } from '../../shared/useTaxonomies.js';

export function TaxonomySelector( { value, onChange } ) {
	const { taxonomies, isLoading, error } = useTaxonomies();
	const selectId = useId();

	if ( error ) {
		const message = sprintf(
			// translators: %s: error message returned by the REST API.
			__( 'Could not load taxonomies: %s', 'flux-importer' ),
			error.message
		);
		return (
			<div
				role="alert"
				className="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ message }
			</div>
		);
	}

	return (
		<div className="mt-4">
			<label
				htmlFor={ selectId }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Taxonomy', 'flux-importer' ) }
			</label>
			<select
				id={ selectId }
				value={ value }
				onChange={ ( e ) => onChange( e.target.value ) }
				disabled={ isLoading }
				className="block w-full rounded border border-gray-300 px-3 py-2 disabled:opacity-50"
			>
				{ isLoading ? (
					<option>{ __( 'Loading…', 'flux-importer' ) }</option>
				) : (
					<>
						<option value="">
							{ __( '— Select —', 'flux-importer' ) }
						</option>
						{ taxonomies.map( ( tax ) => (
							<option key={ tax.slug } value={ tax.slug }>
								{ tax.label }
							</option>
						) ) }
					</>
				) }
			</select>
		</div>
	);
}

import { __ } from '@wordpress/i18n';

export function MappingPreview( { preview, isLoading, error } ) {
	if ( error ) {
		return (
			<div
				role="alert"
				className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ error.message || __( 'Preview failed.', 'flux-importer' ) }
			</div>
		);
	}

	if ( isLoading ) {
		return (
			<p className="mt-4 text-sm text-gray-600">
				{ __( 'Rendering preview…', 'flux-importer' ) }
			</p>
		);
	}

	const items = Array.isArray( preview ) ? preview : [];
	if ( items.length === 0 ) {
		return (
			<p className="mt-4 text-sm text-gray-500">
				{ __( 'Add a mapping to see a preview.', 'flux-importer' ) }
			</p>
		);
	}

	return (
		<div className="mt-4 space-y-4">
			{ items.map( ( item, index ) => (
				<div
					key={ index }
					className="rounded border border-gray-200 p-3"
				>
					<div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
						<div>
							<p className="mb-1 text-xs font-medium text-gray-700">
								{ __( 'Source record', 'flux-importer' ) }
							</p>
							<pre
								data-testid={ `mapping-preview-record-${ index }` }
								className="overflow-auto rounded border border-gray-200 bg-gray-50 p-2 text-xs"
							>
								{ JSON.stringify( item.record, null, 2 ) }
							</pre>
						</div>
						<div>
							<p className="mb-1 text-xs font-medium text-gray-700">
								{ __( 'Mapped output', 'flux-importer' ) }
							</p>
							<pre
								data-testid={ `mapping-preview-mapped-${ index }` }
								className="overflow-auto rounded border border-gray-200 bg-gray-50 p-2 text-xs"
							>
								{ JSON.stringify(
									{
										core: item.mapped.core,
										meta: item.mapped.meta,
										tax: item.mapped.tax,
										title: item.mapped.title,
										content: item.mapped.content,
									},
									null,
									2
								) }
							</pre>
						</div>
					</div>
					{ Array.isArray( item.mapped?.warnings ) &&
						item.mapped.warnings.length > 0 && (
							<ul className="mt-2 space-y-1 text-xs text-amber-700">
								{ item.mapped.warnings.map( ( warning ) => (
									<li key={ warning }>
										<code>{ warning }</code>
									</li>
								) ) }
							</ul>
						) }
				</div>
			) ) }
		</div>
	);
}

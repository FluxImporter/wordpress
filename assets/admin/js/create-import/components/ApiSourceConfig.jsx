import { useId, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { HeadersEditor } from './HeadersEditor.jsx';
import { RecordPreview } from './RecordPreview.jsx';
import { usePreviewRecords } from '../../shared/usePreviewRecords.js';

const METHODS = [ 'GET', 'POST' ];

function headersArrayToMap( arr ) {
	return Object.fromEntries(
		( Array.isArray( arr ) ? arr : [] )
			.filter( ( h ) => h.key && h.key.trim() !== '' )
			.map( ( h ) => [ h.key, h.value ] )
	);
}

export function ApiSourceConfig( { sourceConfig, updateSourceConfig } ) {
	const urlId = useId();
	const methodId = useId();
	const bodyId = useId();
	const { records, isLoading, error, run } = usePreviewRecords();
	const [ hasRun, setHasRun ] = useState( false );

	const url = sourceConfig.url ?? '';
	const method = sourceConfig.method ?? 'GET';
	const body = sourceConfig.body ?? '';
	const headers = Array.isArray( sourceConfig.headers )
		? sourceConfig.headers
		: [];

	const handleTest = () => {
		setHasRun( true );
		run( {
			type: 'api',
			config: {
				url,
				method,
				headers: headersArrayToMap( headers ),
				body,
			},
			limit: 3,
		} );
	};

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure API source', 'flux-importer' ) }
			</h2>

			<div className="mt-4">
				<label
					htmlFor={ urlId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'URL', 'flux-importer' ) }
				</label>
				<input
					id={ urlId }
					type="url"
					value={ url }
					onChange={ ( e ) =>
						updateSourceConfig( { url: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				/>
			</div>

			<div className="mt-4">
				<label
					htmlFor={ methodId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'Method', 'flux-importer' ) }
				</label>
				<select
					id={ methodId }
					value={ method }
					onChange={ ( e ) =>
						updateSourceConfig( { method: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					{ METHODS.map( ( m ) => (
						<option key={ m } value={ m }>
							{ m }
						</option>
					) ) }
				</select>
			</div>

			<HeadersEditor
				value={ headers }
				onChange={ ( next ) => updateSourceConfig( { headers: next } ) }
			/>

			<div className="mt-4">
				<label
					htmlFor={ bodyId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'Body', 'flux-importer' ) }
				</label>
				<textarea
					id={ bodyId }
					value={ body }
					onChange={ ( e ) =>
						updateSourceConfig( { body: e.target.value } )
					}
					disabled={ method === 'GET' }
					rows={ 4 }
					className="block w-full rounded border border-gray-300 px-3 py-2 font-mono text-sm disabled:bg-gray-100 disabled:opacity-50"
				/>
			</div>

			<div className="mt-4">
				<button
					type="button"
					onClick={ handleTest }
					disabled={ isLoading }
					className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700 disabled:opacity-50"
				>
					{ __( 'Test connection', 'flux-importer' ) }
				</button>
			</div>

			<RecordPreview
				records={ records }
				isLoading={ isLoading }
				error={ error }
				hasRun={ hasRun }
			/>
		</div>
	);
}

import { useEffect, useId, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { RecordPreview } from './RecordPreview.jsx';
import { useFileUpload } from '../../shared/useFileUpload.js';
import { usePreviewRecords } from '../../shared/usePreviewRecords.js';
import { useDetectRecordPath } from '../../shared/useDetectRecordPath.js';
import { restClient } from '../../shared/restClient.js';

function extensionFor( name ) {
	const ext = ( name || '' ).split( '.' ).pop()?.toLowerCase();
	if ( ext === 'json' || ext === 'xml' || ext === 'csv' ) {
		return ext;
	}
	return '';
}

/**
 * The source_config key a record path is stored under, keyed by file type.
 *
 * Exported so `ConfigureSourceStep` can write to the same key when applying a
 * detected setup — a drifted key here writes a config value no source reads,
 * and does so with no error at all.
 *
 * @param {string} fileType One of 'json', 'xml', 'csv', or '' when unknown.
 * @return {string} 'element_path' for XML, 'data_path' otherwise.
 */
export function pathKeyFor( fileType ) {
	if ( fileType === 'xml' ) {
		return 'element_path';
	}
	return 'data_path';
}

export function FileSourceConfig( { sourceConfig, updateSourceConfig } ) {
	const inputId = useId();
	const csvId = useId();
	const upload = useFileUpload();
	const preview = usePreviewRecords();
	const detect = useDetectRecordPath();
	const lastDetectedRef = useRef( '' );
	const lastResultIdRef = useRef( null );

	const fileId = sourceConfig.file_id ?? null;
	const fileType = sourceConfig.file_type ?? '';

	// When upload resolves, write file_id + file_type into sourceConfig and trigger detect.
	useEffect( () => {
		if ( upload.result && upload.result.id !== lastResultIdRef.current ) {
			lastResultIdRef.current = upload.result.id;
			const ext = extensionFor( upload.result.name );
			updateSourceConfig( {
				file_id: upload.result.id,
				file_type: ext,
			} );
			detect.run( {
				type: 'file',
				config: { file_id: upload.result.id, file_type: ext },
			} );
		}
	}, [ upload.result, updateSourceConfig, detect ] );

	// When detect resolves with a non-empty path, store it under the right key.
	// Flagged as auto-detected: this write is the component's own doing, not a hand
	// edit, and ConfigureSourceStep must not treat it as one — see its
	// handleSourceConfigChange. Consumers that do not care may ignore the argument.
	useEffect( () => {
		if ( detect.detected && detect.detected !== lastDetectedRef.current ) {
			lastDetectedRef.current = detect.detected;
			updateSourceConfig(
				{ [ pathKeyFor( fileType ) ]: detect.detected },
				{ autoDetected: true }
			);
		}
	}, [ detect.detected, fileType, updateSourceConfig ] );

	const handleFileChange = ( e ) => {
		const file = e.target.files?.[ 0 ];
		if ( file ) {
			upload.upload( file );
		}
	};

	const handleRemove = async () => {
		if ( fileId ) {
			try {
				await restClient.delete( `files/${ fileId }` );
			} catch ( err ) {
				// non-fatal — backend may have already lost the row.
			}
		}
		upload.reset();
		lastResultIdRef.current = null;
		lastDetectedRef.current = '';
		updateSourceConfig( {
			file_id: undefined,
			file_type: undefined,
			data_path: undefined,
			element_path: undefined,
			delimiter: undefined,
			enclosure: undefined,
			has_header: undefined,
		} );
	};

	const handlePreview = () => {
		preview.run( {
			type: 'file',
			config: sourceConfig,
			limit: 3,
		} );
	};

	const hasFile = !! fileId;
	const isCsv = fileType === 'csv';
	// The defaults CsvSource falls back to when the key is absent.
	const delimiter = sourceConfig.delimiter ?? ',';
	const enclosure = sourceConfig.enclosure ?? '"';
	const hasHeader = sourceConfig.has_header ?? true;

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure file source', 'flux-importer' ) }
			</h2>

			{ ! hasFile && (
				<div className="mt-4 rounded border-2 border-dashed border-gray-300 p-6 text-center">
					<label
						htmlFor={ inputId }
						className="mb-2 block text-sm font-medium text-gray-700"
					>
						{ __( 'Upload file', 'flux-importer' ) }
					</label>
					<p className="mb-2 text-sm text-gray-600">
						{ __(
							'Drag a file here or click to select.',
							'flux-importer'
						) }
					</p>
					<input
						id={ inputId }
						type="file"
						accept=".json,.xml,.csv"
						onChange={ handleFileChange }
						disabled={ upload.isUploading }
						className="block w-full text-sm"
					/>
					{ upload.isUploading && (
						<p className="mt-2 text-sm text-gray-600">
							{ __( 'Uploading…', 'flux-importer' ) }
						</p>
					) }
				</div>
			) }

			{ upload.error && (
				<div
					role="alert"
					className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ upload.error.message ||
						__( 'Upload failed.', 'flux-importer' ) }
				</div>
			) }

			{ hasFile && upload.result && (
				<div className="mt-4 rounded border border-gray-200 bg-gray-50 p-3">
					<p className="font-medium">{ upload.result.name }</p>
					<p className="text-sm text-gray-600">
						{ sprintf(
							// translators: 1: file size in bytes, 2: file MIME type.
							__( '%1$d bytes · %2$s', 'flux-importer' ),
							upload.result.size,
							upload.result.type
						) }
					</p>
					<button
						type="button"
						onClick={ handleRemove }
						className="mt-2 rounded border border-red-300 px-3 py-1 text-sm text-red-700 hover:bg-red-50"
					>
						{ __( 'Remove', 'flux-importer' ) }
					</button>
				</div>
			) }

			{ hasFile && isCsv && (
				<fieldset className="mt-4 rounded border border-gray-200 p-3">
					<legend className="px-1 text-sm font-medium text-gray-700">
						{ __( 'CSV options', 'flux-importer' ) }
					</legend>
					<div className="flex flex-wrap gap-4">
						<div>
							<label
								htmlFor={ `${ csvId }-delimiter` }
								className="mb-1 block text-sm font-medium text-gray-700"
							>
								{ __( 'Delimiter', 'flux-importer' ) }
							</label>
							<input
								id={ `${ csvId }-delimiter` }
								type="text"
								maxLength={ 1 }
								value={ delimiter }
								onChange={ ( e ) =>
									updateSourceConfig( {
										delimiter: e.target.value,
									} )
								}
								className="w-16 rounded border border-gray-300 px-2 py-1 text-sm"
							/>
						</div>
						<div>
							<label
								htmlFor={ `${ csvId }-enclosure` }
								className="mb-1 block text-sm font-medium text-gray-700"
							>
								{ __( 'Enclosure', 'flux-importer' ) }
							</label>
							<input
								id={ `${ csvId }-enclosure` }
								type="text"
								maxLength={ 1 }
								value={ enclosure }
								onChange={ ( e ) =>
									updateSourceConfig( {
										enclosure: e.target.value,
									} )
								}
								className="w-16 rounded border border-gray-300 px-2 py-1 text-sm"
							/>
						</div>
						<div className="flex items-end">
							<input
								id={ `${ csvId }-header` }
								type="checkbox"
								checked={ hasHeader }
								onChange={ ( e ) =>
									updateSourceConfig( {
										has_header: e.target.checked,
									} )
								}
								className="mr-2 h-4 w-4"
							/>
							<label
								htmlFor={ `${ csvId }-header` }
								className="text-sm text-gray-700"
							>
								{ __(
									'First row is a header row',
									'flux-importer'
								) }
							</label>
						</div>
					</div>
					<p className="mt-2 text-sm text-gray-600">
						{ __(
							'Without a header row, fields are named by their column number.',
							'flux-importer'
						) }
					</p>
				</fieldset>
			) }

			{ hasFile && (
				<div className="mt-4">
					<button
						type="button"
						onClick={ handlePreview }
						disabled={ preview.isLoading }
						className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700 disabled:opacity-50"
					>
						{ __( 'Preview', 'flux-importer' ) }
					</button>
				</div>
			) }

			<RecordPreview
				records={ preview.records }
				isLoading={ preview.isLoading }
				error={ preview.error }
				hasRun={
					preview.records.length > 0 ||
					preview.isLoading ||
					!! preview.error
				}
			/>
		</div>
	);
}

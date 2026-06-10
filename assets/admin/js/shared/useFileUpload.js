import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useFileUpload() {
	const [ result, setResult ] = useState( null );
	const [ isUploading, setIsUploading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const upload = useCallback( async ( file ) => {
		setIsUploading( true );
		setError( null );
		try {
			const formData = new FormData();
			formData.append( 'file', file );
			const response = await restClient.postMultipart(
				'files',
				formData
			);
			if ( cancelledRef.current ) {
				return;
			}
			setResult( response );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setResult( null );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsUploading( false );
			}
		}
	}, [] );

	const reset = useCallback( () => {
		setResult( null );
		setError( null );
	}, [] );

	return { result, isUploading, error, upload, reset };
}

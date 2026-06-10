import { useCallback, useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useImporters() {
	const [ importers, setImporters ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	const refetch = useCallback( async () => {
		setIsLoading( true );
		setError( null );
		try {
			const data = await restClient.get( 'importers' );
			setImporters( Array.isArray( data ) ? data : [] );
		} catch ( err ) {
			setError( err );
			setImporters( [] );
		} finally {
			setIsLoading( false );
		}
	}, [] );

	useEffect( () => {
		refetch();
	}, [ refetch ] );

	const deleteImporter = useCallback(
		async ( id ) => {
			const previous = importers;
			setImporters( importers.filter( ( row ) => row.id !== id ) );
			try {
				await restClient.delete( `importers/${ id }` );
			} catch ( err ) {
				setImporters( previous );
				throw err;
			}
		},
		[ importers ]
	);

	return { importers, isLoading, error, refetch, deleteImporter };
}

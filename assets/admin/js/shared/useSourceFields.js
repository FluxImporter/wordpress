import { useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

function isRunnable( sourceConfig ) {
	const type = sourceConfig?.type ?? '';
	if ( type === 'api' ) {
		return !! sourceConfig.url;
	}
	if ( type === 'file' ) {
		return !! sourceConfig.file_id;
	}
	return false;
}

function collectPaths( node, prefix, out ) {
	if ( node === null || node === undefined ) {
		out.add( prefix || '' );
		return;
	}
	if ( Array.isArray( node ) ) {
		if ( node.length === 0 ) {
			out.add( prefix );
			return;
		}
		const anyObject = node.some(
			( item ) =>
				item !== null &&
				typeof item === 'object' &&
				! Array.isArray( item )
		);
		if ( anyObject ) {
			node.forEach( ( item ) => {
				collectPaths( item, `${ prefix }[]`, out );
			} );
			return;
		}
		out.add( prefix );
		return;
	}
	if ( typeof node === 'object' ) {
		const keys = Object.keys( node );
		if ( keys.length === 0 ) {
			out.add( prefix );
			return;
		}
		keys.forEach( ( key ) => {
			const next = prefix ? `${ prefix }.${ key }` : key;
			collectPaths( node[ key ], next, out );
		} );
		return;
	}
	out.add( prefix );
}

export function useSourceFields( sourceConfig, filters, filterLogic ) {
	const [ fields, setFields ] = useState( [] );
	const [ records, setRecords ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const filtersKey = JSON.stringify( filters );

	useEffect( () => {
		if ( ! isRunnable( sourceConfig ) ) {
			return;
		}
		setIsLoading( true );
		setError( null );
		( async () => {
			try {
				const response = await restClient.post( 'preview-records', {
					type: sourceConfig.type,
					config: sourceConfig,
					limit: 25,
					filters,
					filter_logic: filterLogic,
				} );
				if ( cancelledRef.current ) {
					return;
				}
				let sampleRecords = [];
				if ( Array.isArray( response ) ) {
					sampleRecords = response;
				} else if ( Array.isArray( response?.records ) ) {
					sampleRecords = response.records;
				}
				setRecords( sampleRecords );
				const set = new Set();
				sampleRecords.forEach( ( record ) =>
					collectPaths( record, '', set )
				);
				const sorted = Array.from( set )
					.filter( ( path ) => path !== '' )
					.sort();
				setFields( sorted );
			} catch ( err ) {
				if ( cancelledRef.current ) {
					return;
				}
				setError( err );
				setFields( [] );
				setRecords( [] );
			} finally {
				if ( ! cancelledRef.current ) {
					setIsLoading( false );
				}
			}
		} )();
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		sourceConfig?.type,
		sourceConfig?.url,
		sourceConfig?.file_id,
		filtersKey,
		filterLogic,
	] );

	return { fields, records, isLoading, error };
}

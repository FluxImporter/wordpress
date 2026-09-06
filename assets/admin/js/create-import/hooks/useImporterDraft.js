import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

export const DRAFT_PHASES = {
	LOADING: 'loading',
	READY: 'ready',
	NOT_FOUND: 'not_found',
	ERROR: 'error',
};

/**
 * Turns a stored importer row into wizard state.
 *
 * Two things the row does not store the way the wizard holds them: the source type
 * lives in its own column rather than inside source_config, and the filters live
 * inside field_mapping. Both have to be moved back or Step 2 falls through to its
 * unsupported-type branch and Step 3 comes up empty.
 *
 * @param {Object} row Importer row from the REST API.
 * @return {Object} Seed for useCreateImport.
 */
export function seedFromRow( row ) {
	const sourceConfig = {
		...( row.source_config && 'object' === typeof row.source_config
			? row.source_config
			: {} ),
		type: row.source_type || '',
	};

	const stored =
		row.field_mapping && 'object' === typeof row.field_mapping
			? row.field_mapping
			: {};
	const { filters, filter_logic: filterLogic, ...mapping } = stored;

	const settings =
		row.settings && 'object' === typeof row.settings ? row.settings : {};

	return {
		name: row.name || '',
		description: row.description || '',
		status: row.status || 'draft',
		sourceConfig,
		filters: Array.isArray( filters ) ? filters : [],
		filterLogic: filterLogic || 'AND',
		mapping,
		destinationType: row.entity_type || 'post',
		postType: row.post_type || '',
		taxonomy: settings.taxonomy || '',
	};
}

/**
 * Loads one stored importer and hands back wizard-shaped state for it.
 *
 * Phases run loading → ready | not_found | error. An empty id is not an error:
 * the wizard is then creating rather than editing, so no request is made at all.
 *
 * @param {string} importerId Importer UUID, or an empty string when creating.
 * @return {Object} `{ phase, seed, error, reload }`.
 */
export function useImporterDraft( importerId ) {
	const [ phase, setPhase ] = useState(
		importerId ? DRAFT_PHASES.LOADING : DRAFT_PHASES.NOT_FOUND
	);
	const [ seed, setSeed ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );
	// Blocks every setState once the caller is gone: the fetch is already in flight
	// and resolving into an unmounted hook would warn and leak.
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	useEffect( () => {
		if ( ! importerId ) {
			setPhase( DRAFT_PHASES.NOT_FOUND );
			return;
		}
		setPhase( DRAFT_PHASES.LOADING );
		setError( null );

		restClient
			.get( `importers/${ importerId }` )
			.then( ( row ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setSeed( seedFromRow( row || {} ) );
				setPhase( DRAFT_PHASES.READY );
			} )
			.catch( ( err ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setError( err );
				setPhase(
					404 === err?.status || 'not_found' === err?.code
						? DRAFT_PHASES.NOT_FOUND
						: DRAFT_PHASES.ERROR
				);
			} );
	}, [ importerId, attempt ] );

	const reload = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	return { phase, seed, error, reload };
}

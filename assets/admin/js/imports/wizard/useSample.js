import { useEffect, useRef, useState } from '@wordpress/element';
import { readSample } from './api.js';

/**
 * Reads the sample whenever the data or how it is read changed (`state.sample` is null): `POST
 * sample` with the draft's `source` block. Only the answer to the last request counts. XML waits
 * for its records path, which the reader needs. `sampleAsk` is part of the request, so a template
 * loaded with the same `source` block as before reads the sample again, while other draft changes
 * leave a read under way alone.
 *
 * @param {Object}   state    The wizard's state.
 * @param {Function} dispatch The wizard's dispatch.
 * @return {{reading: boolean, error: ?Object, waiting: boolean, retry: Function}} Whether a read
 *     is in flight, its failure, whether XML waits for a records path, and a way to ask again.
 */
export function useSample( state, dispatch ) {
	const [ failed, setFailed ] = useState( { request: '', error: null } );
	const [ attempt, setAttempt ] = useState( 0 );
	const asked = useRef( '' );
	const { source, sample, delimiter, sampleAsk } = state;
	const block = state.template.source;
	const waiting =
		null !== source && 'xml' === block.format && ! block.records;
	const request =
		null === source || waiting
			? ''
			: JSON.stringify( {
					source,
					block,
					delimiter,
					attempt,
					sampleAsk,
			  } );

	useEffect( () => {
		if ( '' === request || null !== sample || asked.current === request ) {
			return;
		}
		asked.current = request;
		readSample( { source, sourceBlock: block, delimiter } ).then(
			( answer ) => {
				if ( asked.current !== request ) {
					return;
				}
				dispatch( {
					type: 'sampleRead',
					sample: {
						columns: answer?.columns ?? [],
						records: answer?.records ?? [],
						more: true === answer?.more,
					},
				} );
			},
			( error ) => {
				if ( asked.current === request ) {
					setFailed( { request, error } );
				}
			}
		);
		// `request` stands for source, block, delimiter, attempt and sampleAsk.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ request, sample ] );

	const error =
		'' !== request && failed.request === request ? failed.error : null;
	return {
		reading: '' !== request && null === sample && null === error,
		error,
		waiting,
		retry: () => setAttempt( ( n ) => n + 1 ),
	};
}

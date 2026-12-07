import { Button, SelectControl, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { failure } from '../source/tabs.jsx';
import { listLayouts } from '../api.js';

/**
 * One warning list of a layout: each block name with the placeholders it holds.
 *
 * @param {Object} props
 * @param {string} props.title  What the blocks have in common.
 * @param {Object} props.blocks Placeholders by block name.
 * @return {?JSX.Element} The list, or nothing when there is none.
 */
function Warning( { title, blocks } ) {
	const names = Object.keys( blocks ?? {} );
	if ( 0 === names.length ) {
		return null;
	}
	return (
		<li>
			{ title }
			<ul>
				{ names.map( ( name ) => (
					<li key={ name }>
						{ sprintf(
							/* translators: 1: a block's name, such as core/html, 2: placeholders. */
							__( '%1$s (%2$s)', 'flux-importer' ),
							name,
							( blocks[ name ] ?? [] ).join( ', ' )
						) }
					</li>
				) ) }
			</ul>
		</li>
	);
}

/**
 * The Content row's block layout (spec §4.2, carry from slice 10): a select of the site's synced
 * and registered patterns (`GET layouts`, a page of 100 at a time, Load more while there are
 * more), the chosen layout's placeholders, and what the import can't fill in it.
 *
 * @param {Object}   props
 * @param {string}   props.pattern  The chosen pattern, or ''.
 * @param {Function} props.onChange Called with the pattern chosen.
 * @return {JSX.Element} The picker.
 */
export function LayoutPicker( { pattern, onChange } ) {
	const [ list, setList ] = useState( {
		items: [],
		hasMore: false,
		cursor: null,
	} );
	const [ loading, setLoading ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const live = useRef( true );

	useEffect( () => {
		live.current = true;
		return () => {
			live.current = false;
		};
	}, [] );

	const read = useCallback( async ( cursor ) => {
		setLoading( true );
		setProblem( null );
		try {
			const page = await listLayouts( cursor );
			if ( ! live.current ) {
				return;
			}
			setList( ( prev ) => ( {
				items: [
					...( cursor ? prev.items : [] ),
					...( page.items ?? [] ),
				],
				hasMore: true === page.hasMore,
				cursor: page.cursor ?? null,
			} ) );
		} catch ( e ) {
			if ( live.current ) {
				setProblem( failure( e ) );
			}
		} finally {
			if ( live.current ) {
				setLoading( false );
			}
		}
	}, [] );

	useEffect( () => {
		read( null );
	}, [ read ] );

	const chosen = list.items.find( ( l ) => l.pattern === pattern );
	const options = [
		{ value: '', label: __( '— Choose a layout —', 'flux-importer' ) },
		...list.items.map( ( l ) => ( {
			value: l.pattern,
			label:
				'synced' === l.kind
					? sprintf(
							/* translators: %s: a synced pattern's title. */
							__( '%s (synced pattern)', 'flux-importer' ),
							l.title || l.pattern
					  )
					: l.title || l.pattern,
		} ) ),
	];
	if ( pattern && ! chosen ) {
		options.push( { value: pattern, label: pattern } );
	}

	return (
		<div className="flux-wizard-layout">
			<div className="flux-wizard-layout__pick">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Block layout', 'flux-importer' ) }
					value={ pattern }
					options={ options }
					onChange={ onChange }
				/>
				{ loading ? <Spinner /> : null }
				{ list.hasMore && ! loading ? (
					<Button
						variant="secondary"
						onClick={ () => read( list.cursor ) }
					>
						{ __( 'Load more layouts', 'flux-importer' ) }
					</Button>
				) : null }
			</div>
			{ ! loading && 0 === list.items.length && ! problem ? (
				<p className="description">
					{ __(
						'This site has no patterns yet. Create one under Appearance, Editor, Patterns.',
						'flux-importer'
					) }
				</p>
			) : null }
			{ problem ? (
				<div
					role="alert"
					className="notice notice-error inline flux-imports-notice"
				>
					<p>{ problem }</p>
				</div>
			) : null }
			{ chosen ? (
				<div className="flux-wizard-layout__about">
					<p>
						{ 0 === ( chosen.placeholders ?? [] ).length
							? __(
									'Placeholders: none. Every post gets the layout as it is.',
									'flux-importer'
							  )
							: sprintf(
									/* translators: %s: placeholder names, such as "name, sku". */
									__( 'Placeholders: %s', 'flux-importer' ),
									chosen.placeholders.join( ', ' )
							  ) }
					</p>
					<ul className="flux-wizard-layout__warnings">
						<Warning
							title={ __(
								'Placeholders in blocks the import can’t fill, left as they are:',
								'flux-importer'
							) }
							blocks={ chosen.unsupported }
						/>
						<Warning
							title={ __(
								'Links filled only in part (the text, not the address):',
								'flux-importer'
							) }
							blocks={ chosen.partialLinks }
						/>
						<Warning
							title={ __(
								'Images filled only in part:',
								'flux-importer'
							) }
							blocks={ chosen.partialImages }
						/>
						<Warning
							title={ __(
								'Nested patterns, copied without their placeholders filled:',
								'flux-importer'
							) }
							blocks={ chosen.nested }
						/>
					</ul>
				</div>
			) : null }
		</div>
	);
}

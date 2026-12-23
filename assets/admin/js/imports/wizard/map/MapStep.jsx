import { Button, SelectControl, Spinner } from '@wordpress/components';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { StepHeader } from '../StepHeader.jsx';
import { applyPreset, detectSetup, pageData, suggestMappings } from '../api.js';
import { useWizard } from '../context.js';
import { CORE, coreLabel, lookupNote } from '../fields.js';
import { mapBlocker, presetPending, presetResets, rowOf } from '../state.js';
import { xmlRecordsPath } from '../source/formats.js';
import { failure, presetFailure, Problem } from '../source/tabs.jsx';
import { ChildRecords } from './ChildRecords.jsx';
import { childBlocker } from './children.js';
import { Fields } from './Fields.jsx';
import { Options } from './Options.jsx';
import { saveChoice, saveRefusal } from './save.js';
import { aiNotes, aiRequest, byName, fromAi, rowsOf } from './suggest.js';

/**
 * The Import as select's value for a target: `post:<type>`, `user`, `term:<taxonomy>`.
 *
 * @param {?Object} target The target.
 * @return {string} The value.
 */
function targetValue( target ) {
	if ( 'user' === target?.entity ) {
		return 'user';
	}
	if ( 'term' === target?.entity ) {
		return `term:${ target.taxonomy }`;
	}
	return target?.postType ? `post:${ target.postType }` : '';
}

/**
 * The target of an Import as value.
 *
 * @param {string} value The value.
 * @return {Object} The target.
 */
function targetOf( value ) {
	if ( 'user' === value ) {
		return { entity: 'user' };
	}
	const [ entity, name ] = [
		value.slice( 0, value.indexOf( ':' ) ),
		value.slice( value.indexOf( ':' ) + 1 ),
	];
	return 'term' === entity
		? { entity: 'term', taxonomy: name }
		: { entity: 'post', postType: name };
}

/**
 * Fields to re-map (spec §4.4, Ruling 23): Import as first when the other platform's target means
 * nothing here, then each field of the template, with a select of this target's WordPress fields,
 * a custom field of the same name, or Leave it out.
 *
 * @param {Object}   props
 * @param {Object[]} props.targets  The Import as options.
 * @param {Function} props.onTarget Called with the chosen Import as value.
 * @return {JSX.Element} The group.
 */
function Remap( { targets, onTarget } ) {
	const { state, dispatch, destinations } = useWizard();
	const { remap, template } = state;
	const entity = template.target?.entity ?? 'post';
	const answered = new Set( Object.values( remap.answers ) );
	const taxonomyAnswers = remap.taxonomyAnswers ?? {};
	const takenTaxonomies = new Set( Object.values( taxonomyAnswers ) );
	const siteTaxonomies = destinations.taxonomies.filter( ( t ) =>
		( t.post_types ?? [] ).includes( template.target?.postType )
	);
	return (
		<fieldset className="flux-wizard-remap">
			<legend className="flux-wizard-section__title">
				{ __( 'Fields to re-map', 'flux-importer' ) }
			</legend>
			<p className="description flux-wizard-remap__lead">
				{ __(
					'This template was made on another platform. Choose what each record becomes, then the WordPress field each of its fields writes. Next saves the template with your answers.',
					'flux-importer'
				) }
			</p>
			{ false === remap.targetAnswered ? (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Import as', 'flux-importer' ) }
					value=""
					options={ [
						{
							value: '',
							label: __( '— Choose —', 'flux-importer' ),
						},
						...targets,
					] }
					onChange={ ( choice ) => choice && onTarget( choice ) }
				/>
			) : null }
			{ false === remap.targetAnswered
				? null
				: remap.fields.map( ( field ) => {
						const current = remap.answers[ field.key ];
						let value = '';
						if ( undefined !== current ) {
							value = '' === current ? '__leave' : current;
						}
						const fieldTargets = [
							...( CORE[ entity ] ?? [] ),
							`meta:${ field.key }`,
						].filter(
							( name ) =>
								name === current ||
								( ! answered.has( name ) &&
									! template.fields?.[ name ] )
						);
						return (
							<SelectControl
								key={ field.key }
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ sprintf(
									/* translators: 1: a field name from another platform's template, 2: its mapping type. */
									__( '%1$s (%2$s)', 'flux-importer' ),
									field.key,
									field.type
								) }
								help={
									'reference' === field.type
										? __(
												'On WordPress it links posts of this template’s own post type, not the collection it linked before.',
												'flux-importer'
										  )
										: undefined
								}
								value={ value }
								options={ [
									{
										value: '',
										label: __(
											'— Choose —',
											'flux-importer'
										),
									},
									...fieldTargets.map( ( name ) => ( {
										value: name,
										label: name.startsWith( 'meta:' )
											? sprintf(
													/* translators: %s: a custom field's key. */
													__(
														'Custom field %s',
														'flux-importer'
													),
													name.slice( 5 )
											  )
											: coreLabel( entity, name ),
									} ) ),
									{
										value: '__leave',
										label: __(
											'Leave it out',
											'flux-importer'
										),
									},
								] }
								onChange={ ( choice ) => {
									if ( '' === choice ) {
										return;
									}
									dispatch( {
										type: 'remapAnswered',
										key: field.key,
										target:
											'__leave' === choice ? '' : choice,
									} );
								} }
							/>
						);
				  } ) }
			{ 'post' === entity && false !== remap.targetAnswered
				? ( remap.taxonomies ?? [] ).map( ( taxonomy ) => {
						const current = taxonomyAnswers[ taxonomy.name ];
						let value = '';
						if ( undefined !== current ) {
							value = '' === current ? '__leave' : current;
						}
						return (
							<SelectControl
								key={ `taxonomy:${ taxonomy.name }` }
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ sprintf(
									/* translators: %s: a taxonomy name from another platform's template. */
									__( '%s (taxonomy)', 'flux-importer' ),
									taxonomy.name
								) }
								value={ value }
								options={ [
									{
										value: '',
										label: __(
											'— Choose —',
											'flux-importer'
										),
									},
									...siteTaxonomies
										.filter(
											( t ) =>
												t.slug === current ||
												( ! takenTaxonomies.has(
													t.slug
												) &&
													! template.taxonomies?.[
														t.slug
													] )
										)
										.map( ( t ) => ( {
											value: t.slug,
											label: t.label,
										} ) ),
									{
										value: '__leave',
										label: __(
											'Leave it out',
											'flux-importer'
										),
									},
								] }
								onChange={ ( choice ) => {
									if ( '' === choice ) {
										return;
									}
									dispatch( {
										type: 'remapTaxonomyAnswered',
										name: taxonomy.name,
										target:
											'__leave' === choice ? '' : choice,
									} );
								} }
							/>
						);
				  } )
				: null }
			{ 'post' !== entity &&
			false !== remap.targetAnswered &&
			state.base?.template?.publishedAt ? (
				<p className="description">
					{ __(
						'The template’s published date applies only to posts, so it is left out for this target.',
						'flux-importer'
					) }
				</p>
			) : null }
		</fieldset>
	);
}

/**
 * Name matching, then the AI provider when one is set up (spec §4.3), each time Map opens with its
 * suggestions not yet made for the target. `replace` lays them over the rows mapped by hand. The
 * AI is asked only about the fields name matching left unsettled, and its answer is merged over
 * name matching as EmDash merges it (parity slice 13).
 *
 * @param {Object} extra The custom field rows added on the step, by ref.
 * @return {Function} Asks again.
 */
function useSuggestions( extra ) {
	const { state, dispatch, destinations } = useWizard();
	const latest = useRef( state );
	latest.current = state;
	const asking = useRef( 0 );
	// The AI request under way, so leaving Map can end it as name matching.
	const pending = useRef( 0 );

	const ask = async ( replace ) => {
		const now = latest.current;
		const keys = ( now.sample?.columns ?? [] ).map( ( c ) => c.key );
		const mine = ++asking.current;
		const base = replace
			? {
					...now.template,
					key: undefined,
					slug: undefined,
					publishedAt: undefined,
					fields: {},
					taxonomies: undefined,
			  }
			: now.template;
		// The saved source's provider can name the import key (`connectors.md` §2.8).
		const hints = now.source?.suggest ?? {};
		const named = byName( base, keys, destinations.taxonomies, hints );
		dispatch( { type: 'rowsSuggested', rows: named, replace, by: 'name' } );
		if ( ! pageData().aiConfigured || 0 === keys.length ) {
			return;
		}
		dispatch( { type: 'suggestionStarted' } );
		pending.current = mine;
		try {
			const rows = [
				...rowsOf( base, destinations.taxonomies ),
				...extra.current,
			];
			const answer = await suggestMappings(
				aiRequest(
					base,
					named,
					rows,
					now.sample,
					now.template.source?.format ?? 'csv',
					hints
				)
			);
			if ( mine !== asking.current ) {
				return;
			}
			const warnings = ( answer?.warnings ?? [] ).filter( ( w ) =>
				String( w?.code ?? '' ).startsWith( 'ai_' )
			);
			let by = 'name';
			if ( 'ai' === answer?.method ) {
				by = 'ai';
			} else if ( false === answer?.ai?.available ) {
				by = 'name-no-ai';
			}
			dispatch( {
				type: 'rowsSuggested',
				rows: fromAi(
					answer,
					latest.current.template,
					latest.current.meta,
					keys,
					destinations.taxonomies,
					hints
				),
				replace,
				by,
				warnings,
			} );
		} catch {
			if ( mine === asking.current ) {
				dispatch( { type: 'suggestionFinished', by: 'name-no-ai' } );
			}
		} finally {
			if ( mine === pending.current ) {
				pending.current = 0;
			}
		}
	};

	const ready = ( state.sample?.records?.length ?? 0 ) > 0;
	// A preset Map is about to apply suggests the mapping instead (design appendix §2.5).
	const waiting = presetPending( state );
	useEffect( () => {
		if (
			'idle' === state.suggestion.status &&
			ready &&
			destinations.ready &&
			! waiting
		) {
			ask( false );
		}
		// Asked once per target and sample: `ask` reads the state it needs when it runs.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ state.suggestion.status, ready, destinations.ready, waiting ] );

	// Leaving Map drops the AI's answer; the suggestions by name stand, and Ask again asks anew.
	useEffect(
		() => () => {
			if ( pending.current && pending.current === asking.current ) {
				dispatch( { type: 'suggestionFinished', by: 'name' } );
			}
			pending.current = 0;
			asking.current += 1;
		},
		[ dispatch ]
	);

	return ask;
}

/**
 * Applies the chosen preset when Map opens with nothing mapped (design appendix §2.5): `presets/apply`
 * with the post type, whose template becomes the draft, unsaved. Asked once; a refusal leaves Map
 * to its suggestions and says why.
 */
function usePresetMapping() {
	const { state, dispatch } = useWizard();
	const pending = presetPending( state );
	const postType = state.template.target?.postType;
	useEffect( () => {
		if ( ! pending ) {
			return undefined;
		}
		// A post type changed while this is asked drops the answer (`live`, and `presetApplied`
		// refuses one for another post type) and asks again for the new one.
		let live = true;
		applyPreset( {
			preset: state.preset.id,
			source: state.source,
			postType,
		} ).then(
			( found ) =>
				live &&
				dispatch( {
					type: 'presetApplied',
					template: found.template,
					unmatched: ( found.unmatched ?? [] ).map( ( role ) => ( {
						role,
						label: found.roles?.[ role ]?.label ?? role,
						mapping: found.roles?.[ role ]?.mapping ?? {},
					} ) ),
				} ),
			( e ) =>
				live &&
				dispatch( {
					type: 'presetRefused',
					problem: presetFailure( e ),
				} )
		);
		return () => {
			live = false;
		};
		// Asked once per post type while it is pending: the request reads the rest when it starts.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ pending, postType ] );
}

/**
 * The roles the preset could not place on this post type (design appendix §2.4), each with the
 * value it reads, so a custom field can be added for it and mapped by hand.
 *
 * @param {Object}   props
 * @param {Object[]} props.roles `{ role, label, mapping }` each.
 * @return {JSX.Element} The list.
 */
function Unmatched( { roles } ) {
	return (
		<div
			role="group"
			className="flux-wizard-unmatched"
			aria-labelledby="flux-wizard-unmatched-title"
		>
			<h3
				id="flux-wizard-unmatched-title"
				className="flux-wizard-section__title"
			>
				{ __( 'Not mapped by the preset', 'flux-importer' ) }
			</h3>
			<p className="description">
				{ __(
					'This post type has no field for these. To import one, add a custom field, or map a taxonomy the post type has, and give it the value shown.',
					'flux-importer'
				) }
			</p>
			<ul>
				{ roles.map( ( r ) => {
					const path =
						'string' === typeof r.mapping?.from
							? r.mapping.from
							: null;
					const expr =
						'string' === typeof r.mapping?.expr
							? r.mapping.expr
							: null;
					let kind = null;
					if ( null !== path ) {
						kind = __( 'Path:', 'flux-importer' );
					} else if ( null !== expr ) {
						kind = __( 'Expression:', 'flux-importer' );
					}
					return (
						<li key={ r.role }>
							<strong>{ r.label }</strong>
							{ kind ? ` ${ kind } ` : ' ' }
							<code>{ path ?? expr ?? '' }</code>
						</li>
					);
				} ) }
			</ul>
		</div>
	);
}

/**
 * The status line: who made the suggestions, and how many fields are mapped.
 *
 * @param {Object}   props
 * @param {string[]} props.rows The rows listed.
 * @return {JSX.Element} The line.
 */
function Status( { rows } ) {
	const { state } = useWizard();
	const { suggestion, template, base } = state;
	const mapped = rows.filter( ( r ) => null !== rowOf( template, r ) ).length;
	let by = '';
	if ( 'loading' === suggestion.status ) {
		by = __( 'Asking the AI provider for suggestions…', 'flux-importer' );
	} else if ( 'name' === suggestion.by ) {
		by = __( 'Suggestions by name matching.', 'flux-importer' );
	} else if ( 'ai' === suggestion.by ) {
		by = __( 'Suggestions by AI and name matching.', 'flux-importer' );
	} else if ( 'name-no-ai' === suggestion.by ) {
		by = __(
			'Suggestions by name matching · AI unavailable.',
			'flux-importer'
		);
	} else if ( 'template' === suggestion.by && base ) {
		by = sprintf(
			/* translators: %s: the template's name. */
			__( 'Mapping from the template %s.', 'flux-importer' ),
			base.name
		);
	} else if ( 'preset' === suggestion.by && state.preset ) {
		by = sprintf(
			/* translators: %s: a preset's name, such as RSS or Atom feed. */
			__( 'Mapping from the preset %s.', 'flux-importer' ),
			state.preset.label
		);
	} else if ( 'detect' === suggestion.by ) {
		by = __( 'Target and key detected by AI.', 'flux-importer' );
	}
	// Only who suggested is announced: the count changes with every select.
	return (
		<p className="flux-wizard-status">
			<span role="status">{ by }</span>{ ' ' }
			{ sprintf(
				/* translators: 1: fields mapped, 2: fields listed. */
				_n(
					'%1$s of %2$s field mapped.',
					'%1$s of %2$s fields mapped.',
					rows.length,
					'flux-importer'
				),
				formatNumber( mapped ),
				formatNumber( rows.length )
			) }
		</p>
	);
}

/**
 * Map (spec §4): what each record becomes (Import as), the fields table and Details, the fields to
 * re-map of a template from another platform, and Options. Next saves the template when asked to,
 * then opens Preview.
 *
 * @return {JSX.Element} The step.
 */
export function MapStep() {
	const { state, dispatch, destinations, sampling } = useWizard();
	const { template, sample } = state;
	const [ extra, setExtra ] = useState( [] );
	const [ saving, setSaving ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const [ detecting, setDetecting ] = useState( false );
	const [ asking, setAsking ] = useState( false );
	const extraRef = useRef( extra );
	extraRef.current = extra;
	const ask = useSuggestions( extraRef );
	usePresetMapping();
	const ai = pageData().aiConfigured;

	const names = useMemo(
		() =>
			Object.fromEntries(
				destinations.taxonomies.map( ( t ) => [ t.slug, t.label ] )
			),
		[ destinations.taxonomies ]
	);
	const postTypesOf = useMemo(
		() =>
			Object.fromEntries(
				destinations.taxonomies.map( ( t ) => [
					t.slug,
					t.post_types ?? [],
				] )
			),
		[ destinations.taxonomies ]
	);

	const rows = [
		...rowsOf( template, destinations.taxonomies ),
		...extra.filter(
			( r ) => ! rowsOf( template, destinations.taxonomies ).includes( r )
		),
	];

	const targets = [
		...destinations.postTypes.map( ( t ) => ( {
			value: `post:${ t.slug }`,
			label: t.label,
		} ) ),
		{ value: 'user', label: __( 'Users', 'flux-importer' ) },
		...destinations.taxonomies.map( ( t ) => ( {
			value: `term:${ t.slug }`,
			label: sprintf(
				/* translators: %s: a taxonomy's name, such as Categories. */
				__( 'Terms: %s', 'flux-importer' ),
				t.label
			),
		} ) ),
	];
	const current = targetValue( template.target );
	if ( current && ! targets.some( ( t ) => t.value === current ) ) {
		targets.unshift( {
			value: current,
			label: current.replace( /^\w+:/, '' ),
		} );
	}

	const changeTarget = ( value ) =>
		dispatch( {
			type: 'targetChanged',
			target: targetOf( value ),
			postTypesOf,
		} );

	const detect = async () => {
		setDetecting( true );
		setProblem( null );
		try {
			const found = await detectSetup(
				sample.records,
				Boolean( template.source?.records )
			);
			let target = `post:${ found.post_type || 'post' }`;
			if ( 'user' === found.entity_type ) {
				target = 'user';
			} else if ( 'term' === found.entity_type ) {
				target = `term:${ found.taxonomy }`;
			}
			// A preset applied again for the new post type brings its own key.
			const next = targetOf( target );
			const reapplies =
				presetResets( state, next ) && 'post' === next.entity;
			changeTarget( target );
			const key = found.unique_fields?.[ 0 ];
			if ( key && ! reapplies ) {
				dispatch( {
					type: 'rowSet',
					row: 'key',
					mapping: { from: key },
					origin: 'ai',
				} );
			}
			// XML keeps the path as the records path field does: without its leading slash.
			const records =
				'xml' === template.source?.format
					? xmlRecordsPath( found.record_path ?? '' )
					: found.record_path;
			if (
				records &&
				[ 'json', 'xml' ].includes( template.source?.format )
			) {
				dispatch( {
					type: 'sourceBlockChanged',
					sourceBlock: { ...template.source, records },
				} );
			}
			dispatch( { type: 'suggestionFinished', by: 'detect' } );
		} catch ( e ) {
			setProblem( failure( e ) );
		} finally {
			setDetecting( false );
		}
	};

	const askAgain = async ( replace ) => {
		setAsking( false );
		await ask( replace );
	};
	const byHand = Object.values( state.meta ).some(
		( m ) => 'user' === m.origin
	);

	const next = async () => {
		setSaving( true );
		setProblem( null );
		try {
			const base = await saveChoice( state );
			if ( base?.needsRemap ) {
				setProblem(
					__(
						'The template still has fields without a WordPress field. Answer each one, or leave it out.',
						'flux-importer'
					)
				);
				setSaving( false );
				return;
			}
			if ( base ) {
				dispatch( { type: 'templateSaved', base } );
			}
			dispatch( { type: 'advanced', step: 'preview' } );
		} catch ( e ) {
			setProblem( saveRefusal( e ) );
			setSaving( false );
			if ( 'name_taken' === e?.code ) {
				dispatch( {
					type: 'saveChanged',
					save: { ...state.save, taken: true },
				} );
			}
		}
	};

	// The data is read again after a template loads or Detect with AI: Map waits for it.
	let sampleBlock = null;
	if ( sampling.error ) {
		sampleBlock = __( 'The sample could not be read', 'flux-importer' );
	} else if ( sampling.waiting ) {
		sampleBlock = __( 'Enter the records path on Source', 'flux-importer' );
	} else if ( sampling.reading ) {
		sampleBlock = __( 'Wait for the sample', 'flux-importer' );
	}
	const blocked =
		mapBlocker( state, names ) ?? childBlocker( template ) ?? sampleBlock;

	return (
		<div className="flux-wizard-step">
			<StepHeader
				step="map"
				summary={ __(
					'Choose what each record becomes and where each field’s value comes from.',
					'flux-importer'
				) }
				back="source"
				next={ __( 'Next: Preview', 'flux-importer' ) }
				blocked={ blocked }
				busy={ saving }
				onNext={ next }
			/>
			{ problem ? <Problem text={ problem } /> : null }
			{ state.preset?.problem ? (
				<Problem text={ state.preset.problem } />
			) : null }
			{ false === state.remap?.targetAnswered ? null : (
				<div className="flux-wizard-target">
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Import as', 'flux-importer' ) }
						value={ current }
						options={ targets }
						onChange={ changeTarget }
					/>
					{ ai ? (
						<Button
							variant="secondary"
							isBusy={ detecting }
							disabled={ detecting || ! sample?.records?.length }
							onClick={ detect }
						>
							{ __( 'Detect with AI', 'flux-importer' ) }
						</Button>
					) : null }
				</div>
			) }
			{ state.remap ? (
				<Remap targets={ targets } onTarget={ changeTarget } />
			) : null }
			{ sampling.reading ? (
				<p role="status" className="flux-wizard-busy">
					<Spinner />
					{ __( 'Reading the sample', 'flux-importer' ) }
				</p>
			) : null }
			{ sampling.error ? (
				<div className="flux-wizard-sample-problem">
					<Problem text={ failure( sampling.error ) } />
					<Button variant="secondary" onClick={ sampling.retry }>
						{ __( 'Read it again', 'flux-importer' ) }
					</Button>
				</div>
			) : null }
			<div className="flux-wizard-status-line">
				<Status rows={ rows } />
				{ 'loading' !== state.suggestion.status &&
				( sample?.columns?.length ?? 0 ) > 0 ? (
					<Button
						variant="link"
						onClick={ () =>
							byHand ? setAsking( true ) : askAgain( false )
						}
					>
						{ __( 'Ask again', 'flux-importer' ) }
					</Button>
				) : null }
				{ asking ? (
					<span className="flux-wizard-ask">
						{ __(
							'Some fields were mapped by hand.',
							'flux-importer'
						) }{ ' ' }
						<Button
							variant="secondary"
							onClick={ () => askAgain( false ) }
						>
							{ __( 'Keep my choices', 'flux-importer' ) }
						</Button>{ ' ' }
						<Button
							variant="secondary"
							onClick={ () => askAgain( true ) }
						>
							{ __( 'Replace them', 'flux-importer' ) }
						</Button>
					</span>
				) : null }
			</div>
			{ 'done' === state.suggestion.status &&
			aiNotes( state.suggestion.warnings ).length > 0 ? (
				<p className="description">
					{ aiNotes( state.suggestion.warnings ).join( ' ' ) }
				</p>
			) : null }
			{ lookupNote( template.target?.entity, state.source?.suggest ) ? (
				<p className="description">
					{ lookupNote(
						template.target?.entity,
						state.source?.suggest
					) }
				</p>
			) : null }
			<Fields
				rows={ rows }
				names={ names }
				onAdd={ ( row ) =>
					setExtra( ( list ) =>
						list.includes( row ) ? list : [ ...list, row ]
					)
				}
			/>
			{ state.preset?.unmatched?.length > 0 ? (
				<Unmatched roles={ state.preset.unmatched } />
			) : null }
			<ChildRecords />
			<Options />
		</div>
	);
}

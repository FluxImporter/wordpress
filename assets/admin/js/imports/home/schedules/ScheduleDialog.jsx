import {
	Button,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	carries,
	guarded,
	guardKeyOf,
	guardOf,
	publishes,
} from '../../publishWarning.js';
import { formatNumber } from '../../ui/format.js';
import {
	createSchedule,
	createTriggerToken,
	getSchedule,
	revokeTriggerToken,
	updateSchedule,
} from './api.js';
import { clock, dayNames, fromCron, runsLabel, toCron } from './cron.js';

/** `schedules/create`'s longest name. */
const NAME_MAX = 100;

/** The largest `minRecords` (the runner's `MinRecords::MAX`, EmDash's `MIN_RECORDS_MAX`). */
const MIN_RECORDS_MAX = 1000000;

/** `rules.missing.maxPercent` when a template leaves it out (the runner's `Rules::MAX_PERCENT_DEFAULT`). */
const MISSING_MAX_PERCENT_DEFAULT = 25;

const TIME = /^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/;

/** The most addresses a schedule emails (`Notifier::MAX_RECIPIENTS`, EmDash `NOTIFY_MAX_RECIPIENTS`). */
const MAX_RECIPIENTS = 10;

/**
 * What the form takes as an email address (EmDash `EMAIL_ADDRESS`, at most 254 characters). The
 * server checks each with `is_email()` too.
 */
const EMAIL_ADDRESS =
	/^[^\s@<>()[\]\\,;:"]{1,64}@[^\s@<>()[\]\\,;:"]+\.[^\s@<>()[\]\\,;:".]{2,}$/;

/** The errors a change to each form key clears: editing a field drops its own error. */
const CLEARS = {
	name: [ 'name' ],
	templateId: [ 'template', 'percent', 'missing' ],
	sourceId: [ 'source' ],
	minute: [ 'minute' ],
	time: [ 'time' ],
	cron: [ 'cron' ],
	kind: [ 'minute', 'time', 'cron' ],
	missing: [ 'percent', 'missing' ],
	maxPercent: [ 'percent' ],
	minRecords: [ 'minRecords' ],
	recipients: [ 'recipients' ],
};

/**
 * A field's props for its error: the message as its help (and so its description), and
 * `aria-invalid`.
 *
 * @param {string|undefined} error The field's error.
 * @param {string|undefined} help  What the help says without an error.
 * @return {Object} The props.
 */
function invalid( error, help = undefined ) {
	return error
		? { help: error, className: 'has-error', 'aria-invalid': true }
		: { help };
}

/**
 * The form for a schedule, or a new one's defaults: daily at 06:00 UTC, publishing, as the
 * server's defaults are.
 *
 * @param {Object|null} s The schedule to edit; null for a new one.
 * @return {Object} The form.
 */
function initialForm( s ) {
	const base = {
		name: '',
		templateId: '',
		sourceId: '',
		kind: 'daily',
		minute: '0',
		time: '06:00',
		day: '1',
		cron: '',
		publish: true,
		missing: 'template',
		maxPercent: '',
		minRecords: '',
		recipients: '',
		summary: 'problems',
	};
	if ( null === s ) {
		return base;
	}
	const missing = s.missing ?? 'template';
	const t = fromCron( s.cron );
	return {
		...base,
		name: s.name,
		templateId: s.templateId,
		sourceId: s.sourceId,
		kind: t.kind,
		...( 'custom' === t.kind
			? { cron: t.cron }
			: {
					minute: String( t.minute ),
					...( 'hourly' === t.kind
						? {}
						: { time: clock( t.hour, t.minute ) } ),
			  } ),
		...( 'weekly' === t.kind ? { day: String( t.day ) } : {} ),
		publish: s.publish,
		missing: missingChoice( missing ),
		maxPercent:
			'object' === typeof missing ? String( missing.maxPercent ) : '',
		minRecords:
			undefined === s.minRecords || null === s.minRecords
				? ''
				: String( s.minRecords ),
		recipients: s.notify?.recipients.join( ', ' ) ?? '',
		summary: s.notify?.summary ?? 'problems',
	};
}

/**
 * The typed addresses as a list, or what is wrong with them (EmDash `recipientsOf`): more than
 * the server takes, one that is not an address, or one listed twice (in any case).
 *
 * @param {string} text The field's text: addresses separated by commas, semicolons or spaces.
 * @return {{list: string[]}|{problem: string}} The list, or the problem in words.
 */
function recipientsOf( text ) {
	const list = text.split( /[\s,;]+/ ).filter( ( r ) => '' !== r );
	if ( list.length > MAX_RECIPIENTS ) {
		return {
			problem: sprintf(
				/* translators: %d: the most addresses a schedule emails. */
				__( 'Enter at most %d addresses.', 'flux-importer' ),
				MAX_RECIPIENTS
			),
		};
	}
	const bad = list.find(
		( r ) => r.length > 254 || ! EMAIL_ADDRESS.test( r )
	);
	if ( undefined !== bad ) {
		return {
			problem: sprintf(
				/* translators: %s: what was typed as an email address. */
				__( '%s is not an email address.', 'flux-importer' ),
				bad
			),
		};
	}
	const seen = new Set();
	for ( const r of list ) {
		if ( seen.has( r.toLowerCase() ) ) {
			return {
				problem: sprintf(
					/* translators: %s: an email address. */
					__( '%s is listed twice.', 'flux-importer' ),
					r
				),
			};
		}
		seen.add( r.toLowerCase() );
	}
	return { list };
}

/**
 * The dialog's choice for a stored `missing` setting.
 *
 * @param {*} missing False, "template" or `{ maxPercent }`.
 * @return {string} `off`, `lower` or `template`.
 */
function missingChoice( missing ) {
	if ( false === missing ) {
		return 'off';
	}
	return 'object' === typeof missing ? 'lower' : 'template';
}

/**
 * What the select says when the server asks for a missing setting (`missing_required`). A paused
 * schedule stays paused after the save (switching it on was what the server refused), so the
 * sentence says to switch it on then.
 *
 * @param {boolean} paused Whether the schedule is paused.
 * @return {string} The sentence.
 */
function chooseMissing( paused ) {
	return paused
		? __(
				'This template removes entries missing from the feed, so choose what this schedule does about them, then save and switch the schedule on.',
				'flux-importer'
		  )
		: __(
				'This template removes entries missing from the feed, so choose what this schedule does about them, then save.',
				'flux-importer'
		  );
}

/**
 * Whether two `missing` settings run the same (EmDash `sameMissing`): none stored is the
 * template's own. `strict` tells them apart, for a move to another template, which the server
 * checks against the stored value as it is.
 *
 * @param {*}       a      One setting: false, "template", `{ maxPercent }` or undefined.
 * @param {*}       b      The other.
 * @param {boolean} strict Whether none and "template" differ.
 * @return {boolean} Whether they are the same.
 */
function sameMissing( a, b, strict ) {
	const read = ( m ) => ( strict ? m : m ?? 'template' );
	return JSON.stringify( read( a ) ) === JSON.stringify( read( b ) );
}

/**
 * The form's timing, or null with what is wrong put in `errors`.
 *
 * @param {Object} form   The form.
 * @param {Object} errors Field errors, by field.
 * @return {Object|null} The timing.
 */
function timingOf( form, errors ) {
	if ( 'custom' === form.kind ) {
		const cron = form.cron.trim();
		if ( '' === cron ) {
			errors.cron = __( 'Enter a cron expression.', 'flux-importer' );
			return null;
		}
		return { kind: 'custom', cron };
	}
	if ( 'hourly' === form.kind ) {
		const text = form.minute.trim();
		const minute = /^\d+$/.test( text ) ? Number( text ) : -1;
		if ( minute < 0 || minute > 59 ) {
			errors.minute = __(
				'Enter a minute from 0 to 59.',
				'flux-importer'
			);
			return null;
		}
		return { kind: 'hourly', minute };
	}
	const match = TIME.exec( form.time.trim() );
	if ( ! match ) {
		errors.time = __( 'Enter a time such as 06:00.', 'flux-importer' );
		return null;
	}
	const hour = Number( match[ 1 ] );
	const minute = Number( match[ 2 ] );
	return 'daily' === form.kind
		? { kind: 'daily', hour, minute }
		: { kind: 'weekly', day: Number( form.day ), hour, minute };
}

/**
 * No template or no source: what to create first, with the tab that makes it.
 *
 * @param {Object}   props
 * @param {Function} props.onClose Closes the dialog.
 * @param {Function} props.goTo    Opens a tab.
 * @return {JSX.Element} The body.
 */
function NothingToSchedule( { onClose, goTo } ) {
	return (
		<div className="flux-imports-dialog__form">
			<p>
				{ __(
					'Save a template and add a source first.',
					'flux-importer'
				) }
			</p>
			<div className="flux-imports-dialog__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'flux-importer' ) }
				</Button>
				<Button
					variant="secondary"
					onClick={ () => {
						onClose();
						goTo( 'templates' );
					} }
				>
					{ __( 'Go to Templates', 'flux-importer' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ () => {
						onClose();
						goTo( 'sources' );
					} }
				>
					{ __( 'Go to Sources', 'flux-importer' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * The form. Create sends every field; edit sends only what changed, with the revision read, and
 * `templateRevision` whenever the template changes (EmDash `ScheduleForm`).
 *
 * @param {Object}      props
 * @param {Object|null} props.initial         The schedule to edit; null creates one.
 * @param {Object[]}    props.templates       The saved templates.
 * @param {Object[]}    props.sources         The saved sources.
 * @param {boolean}     props.required        Opened because the server asks for a missing setting.
 * @param {Function}    props.onStale         Reads the templates again.
 * @param {Function}    props.onClose         Closes the dialog.
 * @param {Function}    props.onSaved         Called with the saved schedule and whether it is new.
 * @param {Function}    props.onTriggerChange Called when the trigger's token is made or revoked.
 * @return {JSX.Element} The form.
 */
function ScheduleForm( {
	initial,
	templates,
	sources,
	required = false,
	onStale = () => {},
	onClose,
	onSaved,
	onTriggerChange = () => {},
} ) {
	const [ base, setBase ] = useState( initial );
	const [ form, setForm ] = useState( () => initialForm( initial ) );
	const paused = false === initial?.enabled;
	const [ errors, setErrors ] = useState( () =>
		required ? { missing: chooseMissing( paused ) } : {}
	);
	const [ failure, setFailure ] = useState( null );
	const [ changed, setChanged ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ reloading, setReloading ] = useState( false );
	// Bumped when a submit finds errors: focus then goes to the first invalid field. Opened to
	// ask for the missing setting, it starts there.
	const [ refused, setRefused ] = useState( required ? 1 : 0 );
	const formRef = useRef( null );
	// Set at once, unlike `busy`: two submits in one tick both see `busy` still false.
	const sending = useRef( false );
	const set = ( patch ) => {
		setForm( ( f ) => ( { ...f, ...patch } ) );
		const cleared = Object.keys( patch ).flatMap(
			( k ) => CLEARS[ k ] ?? []
		);
		if ( cleared.length > 0 ) {
			setErrors( ( e ) => {
				const kept = { ...e };
				cleared.forEach( ( k ) => delete kept[ k ] );
				return kept;
			} );
		}
	};

	useEffect( () => {
		if ( refused > 0 ) {
			formRef.current?.querySelector( '[aria-invalid="true"]' )?.focus();
		}
	}, [ refused ] );

	const templateOptions = templates.map( ( t ) => ( {
		value: t.id,
		label: t.name,
	} ) );
	if (
		null !== base &&
		! templates.some( ( t ) => t.id === base.templateId )
	) {
		templateOptions.push( {
			value: base.templateId,
			label: __( 'Deleted template', 'flux-importer' ),
		} );
	}
	const sourceOptions = sources.map( ( s ) => ( {
		value: s.id,
		label: s.name,
	} ) );
	if ( null !== base && ! sources.some( ( s ) => s.id === base.sourceId ) ) {
		sourceOptions.push( {
			value: base.sourceId,
			label: __( 'Deleted source', 'flux-importer' ),
		} );
	}

	// What the chosen template asks of `missing` (its `rules.missing`, from the list).
	const listed = templates.find( ( t ) => t.id === form.templateId );
	const rule = listed?.missing ?? null;
	// connectors.md §2.18.5 (D43, D50, D72): the publish warning in the words of the chosen source's
	// resource or draft mode, as the server adds it to each run.
	const chosenSource = sources.find( ( s ) => s.id === form.sourceId );
	const guard = chosenSource
		? guardOf(
				chosenSource.kind,
				guardKeyOf( chosenSource.kind, chosenSource.config )
		  )
		: null;
	const publishWarned =
		undefined !== listed &&
		null !== guard &&
		publishes( {
			entity: listed.target?.entity,
			status: listed.postStatus ?? null,
			publish: form.publish,
			publishAt: true === listed.publishAt,
		} ) &&
		! guarded( {
			filterInserted:
				true === listed.publishWarning?.filterInserted &&
				carries( listed.filter ?? null, guard.filter ),
			missingAction: rule?.action ?? null,
			runsMissing: null !== rule && 'off' !== form.missing,
		} ) &&
		true !== listed.publishWarning?.dismissed;
	const templateMax = rule?.maxPercent ?? MISSING_MAX_PERCENT_DEFAULT;

	const reload = async () => {
		setReloading( true );
		try {
			const { schedule } = await getSchedule( base.id );
			setBase( schedule );
			setForm( initialForm( schedule ) );
			setFailure( null );
			setChanged( false );
			setErrors( {} );
		} catch ( e ) {
			setFailure( e );
		} finally {
			setReloading( false );
		}
	};

	const submit = async ( event ) => {
		event.preventDefault();
		if ( sending.current ) {
			return;
		}
		const found = {};
		const name = form.name.trim();
		if ( '' === name ) {
			found.name = __( 'Enter a name.', 'flux-importer' );
		} else if ( name.length > NAME_MAX ) {
			found.name = sprintf(
				/* translators: %d: the most characters a name may have. */
				__( 'Use at most %d characters.', 'flux-importer' ),
				NAME_MAX
			);
		}
		if ( '' === form.templateId ) {
			found.template = __( 'Choose a template.', 'flux-importer' );
		}
		if ( '' === form.sourceId ) {
			found.source = __( 'Choose a source.', 'flux-importer' );
		}
		const timing = timingOf( form, found );
		let missing;
		if ( null !== rule ) {
			if ( 'template' === form.missing ) {
				missing = 'template';
			} else if ( 'off' === form.missing ) {
				missing = false;
			} else {
				const text = form.maxPercent.trim();
				const n = /^\d+$/.test( text ) ? Number( text ) : -1;
				if ( n < 0 || n > templateMax ) {
					found.percent = sprintf(
						/* translators: %d: the template's own threshold, the highest a schedule may set. */
						__(
							'Enter a whole number from 0 to %d.',
							'flux-importer'
						),
						templateMax
					);
				} else {
					missing = { maxPercent: n };
				}
			}
		}
		let minRecords;
		const minText = form.minRecords.trim();
		if ( '' !== minText ) {
			const n = /^\d+$/.test( minText ) ? Number( minText ) : 0;
			if ( n < 1 || n > MIN_RECORDS_MAX ) {
				found.minRecords = sprintf(
					/* translators: 1: the smallest number allowed, 2: the largest. */
					__(
						'Enter a whole number from %1$s to %2$s.',
						'flux-importer'
					),
					formatNumber( 1 ),
					formatNumber( MIN_RECORDS_MAX )
				);
			} else {
				minRecords = n;
			}
		}
		let notify;
		const told = recipientsOf( form.recipients );
		if ( 'problem' in told ) {
			found.recipients = told.problem;
		} else if ( told.list.length > 0 ) {
			notify = { recipients: told.list, summary: form.summary };
		}
		setErrors( found );
		setFailure( null );
		setChanged( false );
		if ( Object.keys( found ).length > 0 || null === timing ) {
			setRefused( ( n ) => n + 1 );
			return;
		}
		const cron = toCron( timing );
		let send;
		if ( null === base ) {
			send = () =>
				createSchedule( {
					name,
					templateId: form.templateId,
					templateRevision: listed.revision,
					sourceId: form.sourceId,
					cron,
					publish: form.publish,
					...( undefined === missing ? {} : { missing } ),
					...( undefined === minRecords ? {} : { minRecords } ),
					...( undefined === notify ? {} : { notify } ),
				} );
		} else {
			const patch = {};
			if ( name !== base.name ) {
				patch.name = name;
			}
			// A new template, or the same one at a newer version than the schedule runs.
			if (
				listed &&
				( form.templateId !== base.templateId ||
					listed.revision !== base.templateRevision )
			) {
				patch.templateId = form.templateId;
				patch.templateRevision = listed.revision;
			}
			if ( form.sourceId !== base.sourceId ) {
				patch.sourceId = form.sourceId;
			}
			if ( cron !== base.cron ) {
				patch.cron = cron;
			}
			if ( form.publish !== base.publish ) {
				patch.publish = form.publish;
			}
			// Only when the template is listed: else what it asks of `missing` is unknown. A rename
			// sends none, so it never moves the schedule or arms it again.
			if (
				listed &&
				! sameMissing(
					missing,
					base.missing,
					required || undefined !== patch.templateId
				)
			) {
				patch.missing = missing ?? null;
			}
			// Not a move: a new minimum never arms the schedule again; null removes it.
			if ( minRecords !== ( base.minRecords ?? undefined ) ) {
				patch.minRecords = minRecords ?? null;
			}
			// No addresses left removes it; the summary choice alone changes nothing without any.
			if (
				JSON.stringify( notify ?? null ) !==
				JSON.stringify( base.notify ?? null )
			) {
				patch.notify = notify ?? null;
			}
			if ( 0 === Object.keys( patch ).length ) {
				onClose();
				return;
			}
			send = () =>
				updateSchedule( base.id, {
					revision: base.revision,
					...patch,
				} );
		}
		sending.current = true;
		setBusy( true );
		try {
			const { schedule } = await send();
			onSaved( schedule, null === base );
		} catch ( e ) {
			const code = e?.code;
			if ( 'schedule_changed' === code && null !== base ) {
				setChanged( true );
			} else if ( 'invalid_cron' === code && 'custom' === form.kind ) {
				setErrors( { cron: e.message } );
				setRefused( ( n ) => n + 1 );
			} else if ( 'missing_required' === code ) {
				// The template took up `rules.missing` since the list was read: read it again.
				onStale();
				setErrors( { missing: chooseMissing( paused ) } );
				setRefused( ( n ) => n + 1 );
			} else if (
				'invalid_options' === code &&
				null !== rule &&
				'lower' === form.missing
			) {
				// The template's threshold went down since the list was read.
				onStale();
				setErrors( {
					percent: __(
						"The template's threshold changed since this form opened. Enter a lower number.",
						'flux-importer'
					),
				} );
				setRefused( ( n ) => n + 1 );
			} else if (
				'invalid_options' === code &&
				undefined !== notify &&
				/email address|listed twice|recipients/.test( e?.message ?? '' )
			) {
				// `is_email()` refused an address the form took.
				setErrors( { recipients: e.message } );
				setRefused( ( n ) => n + 1 );
			} else if ( 'name_taken' === code ) {
				setErrors( {
					name: __(
						'A schedule with this name already exists.',
						'flux-importer'
					),
				} );
				setRefused( ( n ) => n + 1 );
			} else {
				setFailure( e );
			}
		} finally {
			sending.current = false;
			setBusy( false );
		}
	};

	const problems = failure?.data?.problems;
	const days = dayNames();
	const errorCount = Object.keys( errors ).length;
	const runs = ( () => {
		const timing = timingOf( form, {} );
		return null === timing ? undefined : runsLabel( timing ) ?? undefined;
	} )();

	return (
		<form
			ref={ formRef }
			onSubmit={ submit }
			className="flux-imports-dialog__form"
			noValidate
		>
			{ refused > 0 && errorCount > 0 ? (
				<p role="alert" className="screen-reader-text">
					{ sprintf(
						/* translators: %d: how many fields have an error. */
						_n(
							'%d field needs attention.',
							'%d fields need attention.',
							errorCount,
							'flux-importer'
						),
						errorCount
					) }
				</p>
			) : null }
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Name', 'flux-importer' ) }
				value={ form.name }
				maxLength={ NAME_MAX }
				disabled={ busy }
				{ ...invalid( errors.name ) }
				onChange={ ( name ) => set( { name } ) }
			/>
			<div className="flux-imports-dialog__pair">
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Template', 'flux-importer' ) }
					value={ form.templateId }
					disabled={ busy }
					{ ...invalid( errors.template ) }
					onChange={ ( templateId ) => set( { templateId } ) }
					options={ [
						{
							value: '',
							label: __( 'Choose a template', 'flux-importer' ),
							disabled: true,
						},
						...templateOptions,
					] }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Source', 'flux-importer' ) }
					value={ form.sourceId }
					disabled={ busy }
					{ ...invalid( errors.source ) }
					onChange={ ( sourceId ) => set( { sourceId } ) }
					options={ [
						{
							value: '',
							label: __( 'Choose a source', 'flux-importer' ),
							disabled: true,
						},
						...sourceOptions,
					] }
				/>
			</div>
			<RadioControl
				label={ __( 'When it runs', 'flux-importer' ) }
				help={ __(
					'Times are in UTC, as WordPress runs schedules.',
					'flux-importer'
				) }
				className="flux-imports-dialog__choices"
				selected={ form.kind }
				disabled={ busy }
				onChange={ ( kind ) => set( { kind } ) }
				options={ [
					{ value: 'hourly', label: __( 'Hourly', 'flux-importer' ) },
					{ value: 'daily', label: __( 'Daily', 'flux-importer' ) },
					{ value: 'weekly', label: __( 'Weekly', 'flux-importer' ) },
					{ value: 'custom', label: __( 'Custom', 'flux-importer' ) },
				] }
			/>
			{ 'hourly' === form.kind ? (
				<TextControl
					__nextHasNoMarginBottom
					type="number"
					inputMode="numeric"
					min={ 0 }
					max={ 59 }
					label={ __( 'Minute past the hour', 'flux-importer' ) }
					value={ form.minute }
					disabled={ busy }
					{ ...invalid( errors.minute, runs ) }
					onChange={ ( minute ) => set( { minute } ) }
				/>
			) : null }
			{ 'daily' === form.kind || 'weekly' === form.kind ? (
				<div className="flux-imports-dialog__pair">
					{ 'weekly' === form.kind ? (
						<SelectControl
							__nextHasNoMarginBottom
							label={ __( 'Day', 'flux-importer' ) }
							value={ form.day }
							disabled={ busy }
							onChange={ ( day ) => set( { day } ) }
							options={ days.map( ( label, d ) => ( {
								value: String( d ),
								label,
							} ) ) }
						/>
					) : null }
					<TextControl
						__nextHasNoMarginBottom
						type="time"
						label={ __( 'Time (UTC)', 'flux-importer' ) }
						value={ form.time }
						disabled={ busy }
						{ ...invalid( errors.time, runs ) }
						onChange={ ( time ) => set( { time } ) }
					/>
				</div>
			) : null }
			{ 'custom' === form.kind ? (
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Cron expression (UTC)', 'flux-importer' ) }
					value={ form.cron }
					spellCheck={ false }
					autoComplete="off"
					disabled={ busy }
					{ ...invalid(
						errors.cron,
						__(
							'Five fields: minute, hour, day of month, month and day of week; or @hourly, @daily, @weekly, @monthly or @yearly.',
							'flux-importer'
						)
					) }
					onChange={ ( c ) => set( { cron: c } ) }
				/>
			) : null }
			<RadioControl
				label={ __( 'Imported entries', 'flux-importer' ) }
				className="flux-imports-dialog__choices"
				selected={ form.publish ? 'publish' : 'draft' }
				disabled={ busy }
				onChange={ ( v ) => set( { publish: 'publish' === v } ) }
				options={ [
					{
						value: 'publish',
						label: __( 'Publish them', 'flux-importer' ),
					},
					{
						value: 'draft',
						label: __( 'Save them as drafts', 'flux-importer' ),
					},
				] }
			/>
			{ publishWarned ? (
				<div className="notice notice-warning inline flux-imports-notice">
					<p>{ guard.warning }</p>
				</div>
			) : null }
			<TextControl
				__nextHasNoMarginBottom
				type="number"
				inputMode="numeric"
				min={ 1 }
				max={ MIN_RECORDS_MAX }
				label={ __(
					'Fail the run when the source has fewer than this many records',
					'flux-importer'
				) }
				value={ form.minRecords }
				readOnly={ busy }
				aria-disabled={ busy || undefined }
				{ ...invalid(
					errors.minRecords,
					sprintf(
						/* translators: %s: the largest number allowed. */
						__(
							'Optional, from 1 to %s. Below it the run imports and removes nothing.',
							'flux-importer'
						),
						formatNumber( MIN_RECORDS_MAX )
					)
				) }
				onChange={ ( minRecords ) => set( { minRecords } ) }
			/>
			{ null === rule ? null : (
				<>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __(
							'Entries missing from the feed',
							'flux-importer'
						) }
						value={ form.missing }
						aria-disabled={ busy || undefined }
						{ ...invalid( errors.missing ) }
						onChange={ ( m ) => busy || set( { missing: m } ) }
						options={ [
							{
								value: 'template',
								label: __(
									'As the template sets',
									'flux-importer'
								),
							},
							{
								value: 'off',
								label: __( 'Off', 'flux-importer' ),
							},
							{
								value: 'lower',
								label: __(
									'A lower threshold',
									'flux-importer'
								),
							},
						] }
					/>
					{ 'lower' === form.missing ? (
						<TextControl
							__nextHasNoMarginBottom
							type="number"
							inputMode="numeric"
							min={ 0 }
							max={ templateMax }
							label={ __(
								'Stop when more than this percent is missing',
								'flux-importer'
							) }
							value={ form.maxPercent }
							readOnly={ busy }
							aria-disabled={ busy || undefined }
							{ ...invalid(
								errors.percent,
								sprintf(
									/* translators: %d: the template's own threshold. */
									__(
										"At most %d, the template's own threshold.",
										'flux-importer'
									),
									templateMax
								)
							) }
							onChange={ ( maxPercent ) => set( { maxPercent } ) }
						/>
					) : null }
				</>
			) }
			<fieldset className="flux-imports-dialog__group">
				<legend>{ __( 'Notifications', 'flux-importer' ) }</legend>
				<TextControl
					__nextHasNoMarginBottom
					type="text"
					inputMode="email"
					autoComplete="off"
					spellCheck={ false }
					label={ __( 'Email these addresses', 'flux-importer' ) }
					value={ form.recipients }
					readOnly={ busy }
					aria-disabled={ busy || undefined }
					{ ...invalid(
						errors.recipients,
						sprintf(
							/* translators: %d: the most addresses a schedule emails. */
							__(
								"Optional, up to %d, separated by commas. Each gets an alert when the feed can't be fetched or read, has too few records, or the schedule pauses itself.",
								'flux-importer'
							),
							MAX_RECIPIENTS
						)
					) }
					onChange={ ( recipients ) => set( { recipients } ) }
				/>
				<RadioControl
					label={ __( 'Run summary', 'flux-importer' ) }
					className="flux-imports-dialog__choices"
					selected={ form.summary }
					disabled={ busy }
					onChange={ ( summary ) => set( { summary } ) }
					options={ [
						{
							value: 'always',
							label: __( 'After every run', 'flux-importer' ),
						},
						{
							value: 'problems',
							label: __(
								'Only when something went wrong',
								'flux-importer'
							),
						},
						{ value: 'off', label: __( 'Never', 'flux-importer' ) },
					] }
				/>
			</fieldset>
			{ null === base ? null : (
				<TriggerSection
					schedule={ base }
					importsUsers={
						'user' ===
						templates.find( ( t ) => t.id === base.templateId )
							?.target?.entity
					}
					disabled={ busy }
					onChange={ onTriggerChange }
				/>
			) }
			{ changed ? (
				<div
					className="notice notice-error inline flux-imports-notice"
					role="alert"
				>
					<p>
						{ __(
							'This schedule changed elsewhere.',
							'flux-importer'
						) }{ ' ' }
						<Button
							variant="secondary"
							isBusy={ reloading }
							disabled={ reloading }
							onClick={ reload }
						>
							{ __( 'Reload', 'flux-importer' ) }
						</Button>
					</p>
				</div>
			) : null }
			{ null === failure ? null : (
				<Notice status="error" isDismissible={ false }>
					{ failure?.message ||
						__(
							'The schedule could not be saved.',
							'flux-importer'
						) }
					{ Array.isArray( problems ) && problems.length > 0 ? (
						<ul className="flux-imports-problems">
							{ problems.map( ( p ) => (
								<li key={ p }>{ p }</li>
							) ) }
						</ul>
					) : null }
				</Notice>
			) }
			<div className="flux-imports-dialog__actions">
				<Button
					variant="tertiary"
					disabled={ busy }
					onClick={ onClose }
				>
					{ __( 'Cancel', 'flux-importer' ) }
				</Button>
				<Button variant="primary" type="submit" isBusy={ busy }>
					{ null === base
						? __( 'Create schedule', 'flux-importer' )
						: __( 'Save changes', 'flux-importer' ) }
				</Button>
			</div>
		</form>
	);
}

/**
 * A read-only value with a Copy button beside it; the help goes below both.
 *
 * @param {Object}   props
 * @param {string}   props.label     The field's label.
 * @param {string}   props.value     The value.
 * @param {string}   props.copyLabel The Copy button's accessible name.
 * @param {string}   props.help      What the field's help says.
 * @param {Object}   props.fieldRef  A ref to the field's wrapper, to focus its input.
 * @param {Function} props.onCopy    Copies the value.
 * @return {JSX.Element} The field.
 */
function CopyField( { label, value, copyLabel, help, fieldRef, onCopy } ) {
	const helpId = useId();
	return (
		<div className="flux-imports-copy" ref={ fieldRef }>
			<div className="flux-imports-copy__row">
				<div className="flux-imports-copy__field">
					<TextControl
						__nextHasNoMarginBottom
						label={ label }
						value={ value }
						readOnly
						spellCheck={ false }
						autoComplete="off"
						aria-describedby={ helpId }
						onChange={ () => {} }
						onFocus={ ( e ) => e.target.select() }
					/>
				</div>
				<Button
					variant="secondary"
					aria-label={ copyLabel }
					onClick={ onCopy }
				>
					{ __( 'Copy', 'flux-importer' ) }
				</Button>
			</div>
			<p id={ helpId } className="flux-imports-dialog__note">
				{ help }
			</p>
		</div>
	);
}

/**
 * The push trigger of a saved schedule (WordPress Task 29; EmDash `TriggerSection`): its URL, and
 * a token shown once, when it is made or rotated, each with a Copy button. The token calls change
 * no field the form edits, so they apply at once, without Save, and leave the schedule's revision
 * as it is. Focus follows the change: to the new token, or to Create after a revoke, which asks
 * first. A schedule whose template imports users gets no token (WordPress.org review, round 2): the
 * section says why, and offers only to revoke a token it already has, which the server refuses.
 *
 * @param {Object}   props
 * @param {Object}   props.schedule     The saved schedule.
 * @param {boolean}  props.importsUsers Whether its saved template imports users.
 * @param {boolean}  props.disabled     While the form is saving.
 * @param {Function} props.onChange     Called after the token is made or revoked.
 * @return {JSX.Element} The section.
 */
function TriggerSection( { schedule, importsUsers, disabled, onChange } ) {
	const id = schedule.id;
	const [ set, setSet ] = useState( true === schedule.trigger );
	const [ url, setUrl ] = useState( schedule.triggerUrl ?? '' );
	const [ token, setToken ] = useState( null );
	const [ working, setWorking ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ copied, setCopied ] = useState( '' );
	const [ failure, setFailure ] = useState( null );
	const [ focus, setFocus ] = useState( null );
	const tokenRef = useRef( null );
	const createRef = useRef( null );
	useEffect( () => {
		if ( 'token' === focus ) {
			tokenRef.current?.querySelector( 'input' )?.focus();
		}
		if ( 'create' === focus ) {
			createRef.current?.focus();
		}
	}, [ focus ] );

	const act = async ( action ) => {
		setWorking( action );
		setFailure( null );
		setCopied( '' );
		setFocus( null );
		try {
			if ( 'create' === action ) {
				const reply = await createTriggerToken( id );
				setToken( reply.token );
				setUrl( reply.url );
				setSet( true );
				setFocus( 'token' );
			} else {
				await revokeTriggerToken( id );
				setToken( null );
				setSet( false );
				setFocus( 'create' );
			}
			setConfirming( false );
			onChange();
		} catch ( e ) {
			setFailure( e );
		} finally {
			setWorking( null );
		}
	};
	const copy = async ( text, done ) => {
		try {
			await window.navigator.clipboard.writeText( text );
			setCopied( done );
		} catch {
			setCopied(
				__(
					"Couldn't copy. Select the text and copy it yourself.",
					'flux-importer'
				)
			);
		}
	};
	const off = disabled || null !== working;
	const confirmRevoke = (
		<div className="flux-imports-confirm">
			<p>
				{ __(
					'Revoke the token? The service that uses it gets 401 from now on.',
					'flux-importer'
				) }
			</p>
			<div className="flux-imports-dialog__buttons">
				<Button
					variant="primary"
					isDestructive
					isBusy={ 'revoke' === working }
					disabled={ off }
					onClick={ () => act( 'revoke' ) }
				>
					{ __( 'Yes, revoke it', 'flux-importer' ) }
				</Button>
				<Button
					variant="secondary"
					disabled={ off }
					onClick={ () => setConfirming( false ) }
				>
					{ __( 'Keep the token', 'flux-importer' ) }
				</Button>
			</div>
		</div>
	);

	if ( importsUsers ) {
		return (
			<fieldset className="flux-imports-dialog__group">
				<legend>{ __( 'Webhook trigger', 'flux-importer' ) }</legend>
				<p className="flux-imports-dialog__note">
					{ __(
						"A webhook can't start a schedule that imports users. Use Run now instead.",
						'flux-importer'
					) }
				</p>
				{ set && confirming ? confirmRevoke : null }
				{ set && ! confirming ? (
					<div>
						<Button
							variant="secondary"
							isDestructive
							disabled={ off }
							onClick={ () => setConfirming( true ) }
						>
							{ __( 'Revoke the token', 'flux-importer' ) }
						</Button>
					</div>
				) : null }
				{ null === failure ? null : (
					<Notice status="error" isDismissible={ false }>
						{ failure?.message ||
							__(
								'The trigger token could not be changed.',
								'flux-importer'
							) }
					</Notice>
				) }
			</fieldset>
		);
	}

	return (
		<fieldset className="flux-imports-dialog__group">
			<legend>{ __( 'Webhook trigger', 'flux-importer' ) }</legend>
			{ set ? (
				<>
					<p className="flux-imports-dialog__note">
						{ __(
							'Give this URL and token to a service that can call a webhook. Keep the token secret; it can start this schedule.',
							'flux-importer'
						) }
					</p>
					<CopyField
						label={ __( 'Trigger URL', 'flux-importer' ) }
						value={ url }
						copyLabel={ __( 'Copy the URL', 'flux-importer' ) }
						help={ `${ __(
							"Send a POST with the token in the X-Flux-Trigger-Token header; any body is ignored. The schedule starts shortly after, at most once a minute. If it's already running, the answer is 409: try again once the run has ended.",
							'flux-importer'
						) } ${ __(
							'If a security plugin or firewall limits the REST API, let this URL through, or the webhook gets its refusal.',
							'flux-importer'
						) }` }
						onCopy={ () =>
							copy( url, __( 'URL copied.', 'flux-importer' ) )
						}
					/>
					{ null === token ? (
						<p className="flux-imports-dialog__note">
							{ __(
								'A token is set. It was shown once, when it was made; rotate it to get a new one.',
								'flux-importer'
							) }
						</p>
					) : (
						<CopyField
							label={ __( 'Trigger token', 'flux-importer' ) }
							value={ token }
							copyLabel={ __(
								'Copy the token',
								'flux-importer'
							) }
							help={ __(
								"Copy it now: it's shown only once.",
								'flux-importer'
							) }
							fieldRef={ tokenRef }
							onCopy={ () =>
								copy(
									token,
									__( 'Token copied.', 'flux-importer' )
								)
							}
						/>
					) }
					<p role="status" className="flux-imports-dialog__note">
						{ copied }
					</p>
					{ confirming ? (
						confirmRevoke
					) : (
						<div className="flux-imports-dialog__buttons">
							<Button
								variant="secondary"
								isBusy={ 'create' === working }
								disabled={ off }
								onClick={ () => act( 'create' ) }
							>
								{ __( 'Rotate the token', 'flux-importer' ) }
							</Button>
							<Button
								variant="secondary"
								isDestructive
								disabled={ off }
								onClick={ () => setConfirming( true ) }
							>
								{ __( 'Revoke the token', 'flux-importer' ) }
							</Button>
						</div>
					) }
				</>
			) : (
				<>
					<p className="flux-imports-dialog__note">
						{ __(
							'No webhook can start this schedule yet.',
							'flux-importer'
						) }
					</p>
					<div>
						<Button
							ref={ createRef }
							variant="secondary"
							isBusy={ 'create' === working }
							disabled={ off }
							onClick={ () => act( 'create' ) }
						>
							{ __( 'Create a trigger token', 'flux-importer' ) }
						</Button>
					</div>
				</>
			) }
			{ null === failure ? null : (
				<Notice status="error" isDismissible={ false }>
					{ failure?.message ||
						__(
							'The trigger token could not be changed.',
							'flux-importer'
						) }
				</Notice>
			) }
		</fieldset>
	);
}

/**
 * Create or edit a schedule (EmDash `home/schedules/ScheduleDialog.tsx`, without the fields
 * later slices add). Without a template or a source, it says what to create first.
 *
 * @param {Object}      props
 * @param {Object|null} props.schedule        The schedule to edit; null creates one.
 * @param {Object}      props.templates       The templates, from `useList`.
 * @param {Object}      props.sources         The URL sources, from `useList`.
 * @param {Function}    props.goTo            Opens a tab.
 * @param {boolean}     props.required        Opened because the server asks for a missing setting:
 *                                            the select starts with that error, focused.
 * @param {Function}    props.onClose         Closes the dialog.
 * @param {Function}    props.onSaved         Called with the saved schedule and whether it is new.
 * @param {Function}    props.onTriggerChange Called when the trigger's token is made or revoked,
 *                                            which applies at once, without Save.
 * @return {JSX.Element} The dialog.
 */
export function ScheduleDialog( {
	schedule,
	templates,
	sources,
	goTo,
	required = false,
	onClose,
	onSaved,
	onTriggerChange,
} ) {
	let body;
	if ( 'ready' !== templates.status || 'ready' !== sources.status ) {
		const failed = [ templates, sources ].find(
			( l ) => 'loading' !== l.status && 'ready' !== l.status
		);
		body = failed ? (
			<Notice status="error" isDismissible={ false }>
				{ failed.error?.message ||
					__(
						'The templates and sources could not be loaded.',
						'flux-importer'
					) }
			</Notice>
		) : (
			<p className="flux-imports-notice is-waiting">
				<Spinner />
				{ __( 'Loading templates and sources', 'flux-importer' ) }
			</p>
		);
	} else if (
		null === schedule &&
		( 0 === templates.items.length || 0 === sources.items.length )
	) {
		body = <NothingToSchedule onClose={ onClose } goTo={ goTo } />;
	} else {
		body = (
			<ScheduleForm
				initial={ schedule }
				templates={ templates.items }
				sources={ sources.items }
				required={ required }
				onStale={ templates.refresh ?? templates.retry }
				onClose={ onClose }
				onSaved={ onSaved }
				onTriggerChange={ onTriggerChange }
			/>
		);
	}
	return (
		<Modal
			title={
				null === schedule
					? __( 'New schedule', 'flux-importer' )
					: sprintf(
							/* translators: %s: the schedule's name. */
							__( 'Edit %s', 'flux-importer' ),
							schedule.name
					  )
			}
			onRequestClose={ onClose }
			// The form focuses the select itself when it asks for the missing setting.
			focusOnMount={ required ? false : 'firstElement' }
			className="flux-admin flux-imports-dialog flux-imports-dialog--wide"
		>
			<p className="flux-imports-dialog__sentence">
				{ __(
					'A schedule fetches a saved source and imports it with a saved template.',
					'flux-importer'
				) }
			</p>
			{ body }
		</Modal>
	);
}

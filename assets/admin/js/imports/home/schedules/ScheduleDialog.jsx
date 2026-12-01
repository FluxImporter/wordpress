import {
	Button,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { createSchedule, getSchedule, updateSchedule } from './api.js';
import { clock, dayNames, fromCron, runsLabel, toCron } from './cron.js';

/** `schedules/create`'s longest name. */
const NAME_MAX = 100;

const TIME = /^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/;

/** The errors a change to each form key clears: editing a field drops its own error. */
const CLEARS = {
	name: [ 'name' ],
	templateId: [ 'template' ],
	sourceId: [ 'source' ],
	minute: [ 'minute' ],
	time: [ 'time' ],
	cron: [ 'cron' ],
	kind: [ 'minute', 'time', 'cron' ],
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
	};
	if ( null === s ) {
		return base;
	}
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
	};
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
 * @param {Object|null} props.initial   The schedule to edit; null creates one.
 * @param {Object[]}    props.templates The saved templates.
 * @param {Object[]}    props.sources   The saved sources.
 * @param {Function}    props.onClose   Closes the dialog.
 * @param {Function}    props.onSaved   Called with the saved schedule and whether it is new.
 * @return {JSX.Element} The form.
 */
function ScheduleForm( { initial, templates, sources, onClose, onSaved } ) {
	const [ base, setBase ] = useState( initial );
	const [ form, setForm ] = useState( () => initialForm( initial ) );
	const [ errors, setErrors ] = useState( {} );
	const [ failure, setFailure ] = useState( null );
	const [ changed, setChanged ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ reloading, setReloading ] = useState( false );
	// Bumped when a submit finds errors: focus then goes to the first invalid field.
	const [ refused, setRefused ] = useState( 0 );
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
		setErrors( found );
		setFailure( null );
		setChanged( false );
		if ( Object.keys( found ).length > 0 || null === timing ) {
			setRefused( ( n ) => n + 1 );
			return;
		}
		const listed = templates.find( ( t ) => t.id === form.templateId );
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
 * Create or edit a schedule (EmDash `home/schedules/ScheduleDialog.tsx`, without the fields
 * later slices add). Without a template or a source, it says what to create first.
 *
 * @param {Object}      props
 * @param {Object|null} props.schedule  The schedule to edit; null creates one.
 * @param {Object}      props.templates The templates, from `useList`.
 * @param {Object}      props.sources   The URL sources, from `useList`.
 * @param {Function}    props.goTo      Opens a tab.
 * @param {Function}    props.onClose   Closes the dialog.
 * @param {Function}    props.onSaved   Called with the saved schedule and whether it is new.
 * @return {JSX.Element} The dialog.
 */
export function ScheduleDialog( {
	schedule,
	templates,
	sources,
	goTo,
	onClose,
	onSaved,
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
				onClose={ onClose }
				onSaved={ onSaved }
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
			className="flux-imports-dialog flux-imports-dialog--wide"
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

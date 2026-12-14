import { Button, Notice, Spinner, TabPanel } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { buildPatch } from './buildPatch.js';
import { AdvancedTab } from './components/AdvancedTab.jsx';
import { AiTab } from './components/AiTab.jsx';
import { GeneralTab } from './components/GeneralTab.jsx';
import { ResetDialog } from './components/ResetDialog.jsx';
import { SETTINGS_PHASES, useSettings } from './hooks/useSettings.js';

const TABS = [
	{ name: 'general', title: __( 'General', 'flux-importer' ) },
	{ name: 'ai', title: __( 'AI', 'flux-importer' ) },
	{ name: 'advanced', title: __( 'Advanced', 'flux-importer' ) },
];

/**
 * Picks the tab component for a `TabPanel` tab.
 *
 * A function rather than a nested ternary: a third tab would otherwise force
 * either a chain of ternaries or an early-return component split in two.
 *
 * @param {Object} tab      The active tab, from `TABS`.
 * @param {Object} tabProps Props to forward to whichever tab renders.
 *
 * @return {JSX.Element} The tab's content.
 */
function renderTab( tab, tabProps ) {
	if ( 'ai' === tab.name ) {
		return <AiTab { ...tabProps } />;
	}
	if ( 'advanced' === tab.name ) {
		return <AdvancedTab { ...tabProps } />;
	}
	return <GeneralTab { ...tabProps } />;
}

/**
 * The form, mounted only once the envelope has arrived.
 *
 * That is the whole reason it is a component of its own: `useState( values )` seeds
 * the draft with real data, so the first frame already shows what is stored. A draft
 * held one level up would have to seed from the empty envelope the hook starts with
 * and catch up on the next render, showing one frame of blank fields.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.values  Effective values from the server, nested by section.
 * @param {string[]} props.locked  Dotted keys defined by wp-config constants.
 * @param {Object}   props.secrets Dotted secret key => whether a value is saved.
 * @param {Object}   [props.agent] The agent access view, or null.
 * @param {Function} props.onSave  `( patch )`; resolves with the new envelope.
 * @param {Function} props.onReset `()`; resolves with the defaults envelope.
 */
function SettingsForm( { values, locked, secrets, agent, onSave, onReset } ) {
	const [ draft, setDraft ] = useState( values );
	const [ busy, setBusy ] = useState( false );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ notice, setNotice ] = useState( null );
	const [ confirmingReset, setConfirmingReset ] = useState( false );

	// The hook adopts the server's envelope after every save or reset; the draft
	// follows it so the form shows what is stored and Save goes quiet again.
	useEffect( () => {
		setDraft( values );
	}, [ values ] );

	const patch = buildPatch( values, draft, locked );
	const dirty = Object.keys( patch ).length > 0;

	const setField = ( section, name, value ) => {
		setDraft( ( current ) => ( {
			...current,
			[ section ]: { ...( current?.[ section ] || {} ), [ name ]: value },
		} ) );
		// The server's complaint was about the old value, so editing retires it.
		const key = `${ section }.${ name }`;
		setFieldErrors( ( current ) => {
			if ( undefined === current[ key ] ) {
				return current;
			}
			const next = { ...current };
			delete next[ key ];
			return next;
		} );
	};

	// A 422 carries a dotted-key map, but only a populated object can be shown under
	// the fields; an empty map, a list or a missing one leaves nothing to point at,
	// so the server's own message goes to the page notice instead.
	const fieldMapFrom = ( err ) => {
		const errors = err?.data?.errors;
		if ( 422 !== err?.status || ! errors || 'object' !== typeof errors ) {
			return null;
		}
		if ( Array.isArray( errors ) || 0 === Object.keys( errors ).length ) {
			return null;
		}
		return errors;
	};

	const tabProps = {
		draft,
		// The post types a list can show the Last import column for (WordPress Task 31).
		postTypes: window.fluxImporterMain?.postTypes ?? [],
		// Whether WordPress's AI Client can be used, and why not (WordPress.org review, round 1).
		ai: window.fluxImporterMain?.ai ?? null,
		connectorsUrl: window.fluxImporterMain?.connectorsUrl ?? '',
		locked,
		secrets,
		agent,
		fieldErrors,
		onChange: setField,
		onResetRequest: () => setConfirmingReset( true ),
		resetDisabled: busy,
	};

	const handleSave = async () => {
		setBusy( true );
		setFieldErrors( {} );
		setNotice( null );
		try {
			await onSave( patch );
			setNotice( {
				status: 'success',
				message: __( 'Settings saved.', 'flux-importer' ),
			} );
		} catch ( err ) {
			const fieldMap = fieldMapFrom( err );
			if ( fieldMap ) {
				setFieldErrors( fieldMap );
			} else {
				setNotice( {
					status: 'error',
					message:
						err?.message ||
						__( 'Could not save settings.', 'flux-importer' ),
				} );
			}
		} finally {
			setBusy( false );
		}
	};

	const handleReset = async () => {
		setConfirmingReset( false );
		setBusy( true );
		setFieldErrors( {} );
		setNotice( null );
		try {
			await onReset();
			setNotice( {
				status: 'success',
				message: __( 'Settings reset to defaults.', 'flux-importer' ),
			} );
		} catch ( err ) {
			setNotice( {
				status: 'error',
				message:
					err?.message ||
					__( 'Could not reset settings.', 'flux-importer' ),
			} );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="flux-importer-settings">
			{ notice && (
				<Notice
					status={ notice.status }
					onDismiss={ () => setNotice( null ) }
				>
					{ notice.message }
				</Notice>
			) }
			<TabPanel tabs={ TABS }>
				{ ( tab ) => renderTab( tab, tabProps ) }
			</TabPanel>
			<div className="flux-importer-settings__actions">
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ ! dirty || busy }
					onClick={ handleSave }
				>
					{ __( 'Save settings', 'flux-importer' ) }
				</Button>
			</div>
			{ confirmingReset && (
				<ResetDialog
					onConfirm={ handleReset }
					onCancel={ () => setConfirmingReset( false ) }
				/>
			) }
		</div>
	);
}

/**
 * Settings page: loads the envelope, then shows the form, a loading state, or a
 * failed load with a retry.
 *
 * It holds no draft of its own — everything the form edits lives in the form, which
 * only exists once there is something to edit.
 */
export function SettingsPage() {
	const {
		phase,
		values,
		locked,
		secrets,
		agent,
		error,
		save,
		reset,
		reload,
	} = useSettings();

	if ( SETTINGS_PHASES.LOADING === phase ) {
		return (
			<div className="flux-importer-settings__loading" aria-busy="true">
				<Spinner />
				<span>{ __( 'Loading settings…', 'flux-importer' ) }</span>
			</div>
		);
	}

	if ( SETTINGS_PHASES.ERROR === phase ) {
		return (
			<div className="flux-importer-settings">
				<Notice status="error" isDismissible={ false }>
					{ error?.message ||
						__( 'Could not load settings.', 'flux-importer' ) }
				</Notice>
				<div className="flux-importer-settings__actions">
					<Button variant="secondary" onClick={ reload }>
						{ __( 'Retry', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		);
	}

	return (
		<SettingsForm
			values={ values }
			locked={ locked }
			secrets={ secrets }
			agent={ agent }
			onSave={ save }
			onReset={ reset }
		/>
	);
}

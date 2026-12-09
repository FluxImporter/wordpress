import apiFetch from '@wordpress/api-fetch';
import { Notice, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { NAMESPACE } from '../../api.js';
import { listTemplates } from '../api.js';
import { useWizard } from '../context.js';
import { isEdited, OWNER_PATTERN, ownerOf } from '../state.js';

/**
 * Options → Advanced → Owner (EmDash `OptionsStep` "Advanced", `owner.ts`). The owner is stamped on
 * the entries an import creates, so a later run can tell which are missing (`rules.owner`).
 */

/**
 * Whether two targets write the same entries: the same entity, post type or taxonomy (EmDash
 * compares the collection and locale).
 *
 * @param {?Object} a A target.
 * @param {?Object} b Another.
 * @return {boolean} Whether they do.
 */
export const sameTarget = ( a, b ) =>
	Boolean( a && b ) &&
	a.entity === b.entity &&
	( a.postType ?? '' ) === ( b.postType ?? '' ) &&
	( a.taxonomy ?? '' ) === ( b.taxonomy ?? '' );

/**
 * Another saved template whose imports would share `owner` on the same target (EmDash
 * `ownerClash`, Ruling 15): the two imports then behave as one. `selfId` is the template this
 * import runs or saves to, which is no clash with itself.
 *
 * @param {string}   owner     The owner.
 * @param {Object}   target    The draft's target.
 * @param {Object[]} templates The saved templates (`GET templates`: `id`, `name`, `owner`, `target`).
 * @param {?string}  selfId    The template saved to, or null.
 * @return {?Object} The template that clashes.
 */
export function ownerClash( owner, target, templates, selfId ) {
	return (
		templates.find(
			( t ) =>
				t.id !== selfId &&
				t.owner === owner &&
				sameTarget( t.target, target )
		) ?? null
	);
}

/**
 * Whether an owner already owns entries of a target (`GET owners/entries`); null when unknown.
 *
 * @param {?string} owner  The owner, or null to ask nothing.
 * @param {?Object} target The target.
 * @return {?boolean} Whether it does.
 */
function useOwned( owner, target ) {
	const [ owned, setOwned ] = useState( {} );
	const key =
		owner && target?.entity
			? new URLSearchParams( {
					owner,
					entity: target.entity,
					...( target.postType ? { postType: target.postType } : {} ),
					...( target.taxonomy ? { taxonomy: target.taxonomy } : {} ),
			  } ).toString()
			: null;
	useEffect( () => {
		if ( null === key || key in owned ) {
			return undefined;
		}
		let live = true;
		// Asked once typing pauses, not on every key.
		const timer = setTimeout( () => {
			apiFetch( { path: `${ NAMESPACE }/owners/entries?${ key }` } ).then(
				( answer ) =>
					live &&
					setOwned( ( was ) => ( {
						...was,
						[ key ]: true === answer?.owned,
					} ) ),
				() => {}
			);
		}, 300 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ key, owned ] );
	return null === key ? null : owned[ key ] ?? null;
}

/**
 * The Owner field, its clash with another template, and what a new owner means for the entries
 * the old one already owns.
 *
 * @return {JSX.Element} The field.
 */
export function OwnerField() {
	const { state, dispatch } = useWizard();
	const { base, save, template, remap } = state;
	const [ templates, setTemplates ] = useState( [] );
	useEffect( () => {
		let live = true;
		listTemplates().then(
			( list ) => live && setTemplates( list.items ?? [] ),
			() => {}
		);
		return () => {
			live = false;
		};
	}, [] );

	const baseOwner = base?.template?.rules?.owner;
	// An unedited saved template with no owner runs as saved, so the import stamps none.
	const ownerNone = null !== base && ! isEdited( state ) && ! baseOwner;
	const owner = state.ownerText ?? ( ownerNone ? '' : ownerOf( state ) );
	const valid =
		( ownerNone && null === state.ownerText ) ||
		OWNER_PATTERN.test( owner );
	const change = ( text ) => {
		// On a template that sets no owner, an empty field is no owner again, not an invalid one.
		dispatch( {
			type: 'ownerTyped',
			text: '' === text && null !== base && ! baseOwner ? null : text,
		} );
	};

	// The template this import saves to; one saved as new is no clash with its base.
	const savesTo = 'new' === save.kind ? null : base?.id ?? null;
	const clash =
		valid && ! ownerNone
			? ownerClash( owner, template.target, templates, savesTo )
			: null;
	// Saving the base under another owner leaves its entries with the old one.
	const updating =
		null !== base && ( 'update' === save.kind || null !== remap );
	const moved =
		updating && valid && Boolean( baseOwner ) && owner !== baseOwner;
	const oldOwned = useOwned( moved ? baseOwner : null, template.target );
	// EmDash warns when a template is saved with an owner that already owns entries (`siteCheck`).
	const saving = 'new' === save.kind || updating;
	const newOwned = useOwned(
		saving && valid && ! ownerNone && owner !== baseOwner ? owner : null,
		template.target
	);

	return (
		<fieldset className="flux-imports-dialog__group">
			<legend>{ __( 'Advanced', 'flux-importer' ) }</legend>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Owner', 'flux-importer' ) }
				value={ owner }
				maxLength={ 100 }
				spellCheck={ false }
				autoComplete="off"
				aria-invalid={ valid ? undefined : true }
				className={ valid ? undefined : 'has-error' }
				help={
					// eslint-disable-next-line no-nested-ternary
					! valid
						? __(
								'Use 1 to 100 letters, digits, dots, underscores, colons or hyphens.',
								'flux-importer'
						  )
						: ownerNone
						? __(
								'The saved template sets no owner, so this import stamps none. Type one to set it: the import then runs with your changes.',
								'flux-importer'
						  )
						: __(
								'Stamped on the entries this import creates, so a later run can tell which are missing.',
								'flux-importer'
						  )
				}
				onChange={ change }
			/>
			<div>
				{ clash ? (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: a template's name. */
							__(
								'The template %s has the same owner and imports into the same place: the two imports behave as one, and each one’s missing entries can include the other’s.',
								'flux-importer'
							),
							clash.name
						) }
					</Notice>
				) : null }
				{ moved && true === oldOwned ? (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: 1: a template's name, 2: its owner until now. */
							__(
								'The entries earlier imports of %1$s created keep the owner %2$s. Under a new owner this template no longer treats them as its own, so its missing entries leave them alone.',
								'flux-importer'
							),
							base.name,
							baseOwner
						) }
					</Notice>
				) : null }
				{ true === newOwned ? (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: an owner. */
							__(
								'Owner %s already owns entries here: this template will treat them as its own (and with Missing from the feed set, may trash or unpublish the ones its feed lacks).',
								'flux-importer'
							),
							owner
						) }
					</Notice>
				) : null }
			</div>
		</fieldset>
	);
}

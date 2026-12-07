import {
	CheckboxControl,
	RadioControl,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { useWizard } from '../context.js';
import { formatNumber } from '../../ui/format.js';
import { isEdited, MIN_RECORDS_MAX, minRecordsProblem } from '../state.js';

/** `rules.missing.maxPercent` when the template doesn't set it (`Rules::MAX_PERCENT_DEFAULT`). */
const MAX_PERCENT = 25;

/**
 * Whether the run will be of a saved template: one being saved now, or the base unchanged.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it will.
 */
export function runsSaved( state ) {
	if ( 'new' === state.save.kind ) {
		return true;
	}
	if ( null === state.base ) {
		return false;
	}
	return (
		null !== state.remap ||
		'update' === state.save.kind ||
		! isEdited( state )
	);
}

/**
 * Save as template, or what to do with changes to the template the draft started from.
 *
 * @return {JSX.Element} The controls.
 */
function SaveChoice() {
	const { state, dispatch } = useWizard();
	const { base, save, remap } = state;
	const set = ( next ) => dispatch( { type: 'saveChanged', save: next } );
	const nameField =
		'new' === save.kind ? (
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Template name', 'flux-importer' ) }
				value={ save.name }
				aria-invalid={ save.taken ? true : undefined }
				help={
					save.taken
						? __(
								'A template with this name exists.',
								'flux-importer'
						  )
						: undefined
				}
				onChange={ ( name ) => set( { kind: 'new', name } ) }
			/>
		) : null;

	if ( null === base ) {
		return (
			<>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Save as template', 'flux-importer' ) }
					help={ __(
						'A saved template can run again, on a schedule, and find entries missing from the feed.',
						'flux-importer'
					) }
					checked={ 'new' === save.kind }
					onChange={ ( on ) =>
						set(
							on
								? { kind: 'new', name: save.name }
								: { kind: 'none', name: save.name }
						)
					}
				/>
				{ nameField }
			</>
		);
	}
	if ( remap ) {
		return (
			<p className="description">
				{ sprintf(
					/* translators: %s: the template's name. */
					__(
						'Next saves the re-mapped template %s, then runs it.',
						'flux-importer'
					),
					base.name
				) }
			</p>
		);
	}
	if ( ! isEdited( state ) && 'new' !== save.kind ) {
		return (
			<p className="description">
				{ sprintf(
					/* translators: %s: the template's name. */
					__( 'Runs the saved template %s.', 'flux-importer' ),
					base.name
				) }
			</p>
		);
	}
	return (
		<>
			<RadioControl
				label={ __( 'Changes to the template', 'flux-importer' ) }
				selected={ save.kind }
				options={ [
					{
						value: 'none',
						label: __(
							'Run with these changes without saving them',
							'flux-importer'
						),
					},
					{
						value: 'update',
						label: sprintf(
							/* translators: %s: the template's name. */
							__( 'Save the changes to %s', 'flux-importer' ),
							base.name
						),
					},
					{
						value: 'new',
						label: __( 'Save as a new template', 'flux-importer' ),
					},
				] }
				onChange={ ( kind ) => set( { kind, name: save.name } ) }
			/>
			{ nameField }
		</>
	);
}

/**
 * Options, below the fields table (spec §4.5): how records are written, whether posts go live,
 * what happens to entries missing from the feed, the fewest records a run needs (the job option
 * `minRecords`, EmDash Task 30), and saving the template.
 *
 * @return {JSX.Element} The options.
 */
export function Options() {
	const { state, dispatch } = useWizard();
	const { template, publish } = state;
	const rules = template.rules ?? {};
	const entity = template.target?.entity;
	const mode = rules.mode ?? 'upsert';
	const saved = runsSaved( state );
	const missing = rules.missing?.action ?? '';
	const change = ( patch ) => dispatch( { type: 'rulesChanged', patch } );
	const problem = minRecordsProblem( state.minRecords ?? '' );

	return (
		<fieldset className="flux-wizard-options">
			<legend className="flux-wizard-section__title">
				{ __( 'Options', 'flux-importer' ) }
			</legend>
			<div className="flux-wizard-options__grid">
				<div>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Records', 'flux-importer' ) }
						value={ mode }
						options={ [
							{
								value: 'upsert',
								label: __(
									'Create and update',
									'flux-importer'
								),
							},
							{
								value: 'create',
								label: __( 'Create only', 'flux-importer' ),
							},
							{
								value: 'update',
								label: __( 'Update only', 'flux-importer' ),
							},
						] }
						onChange={ ( next ) =>
							change( {
								mode: 'upsert' === next ? undefined : next,
								...( 'create' === next
									? {
											protectEdited: undefined,
											updateFields: undefined,
									  }
									: {} ),
							} )
						}
					/>
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'Never overwrite fields edited in the admin',
							'flux-importer'
						) }
						checked={ true === rules.protectEdited }
						disabled={ 'create' === mode }
						onChange={ ( on ) => change( { protectEdited: on } ) }
					/>
				</div>
				{ 'post' === entity ? (
					<div>
						{ template.publishAt ? (
							<p>
								<strong>
									{ __( 'Status', 'flux-importer' ) }
								</strong>
								<br />
								{ __(
									'As the saved template sets it (Publish at).',
									'flux-importer'
								) }
							</p>
						) : (
							<RadioControl
								label={ __( 'Status', 'flux-importer' ) }
								selected={ publish ? 'publish' : 'draft' }
								options={ [
									{
										value: 'publish',
										label: __( 'Publish', 'flux-importer' ),
									},
									{
										value: 'draft',
										label: __( 'Draft', 'flux-importer' ),
									},
								] }
								onChange={ ( v ) =>
									dispatch( {
										type: 'publishChanged',
										publish: 'publish' === v,
									} )
								}
							/>
						) }
					</div>
				) : null }
				{ 'post' === entity ? (
					<div>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Missing from the feed',
								'flux-importer'
							) }
							value={ saved ? missing : '' }
							disabled={ ! saved }
							help={
								saved
									? undefined
									: __(
											'Saved templates only: a one-off run has nothing to find missing.',
											'flux-importer'
									  )
							}
							options={ [
								{
									value: '',
									label: __( 'Leave them', 'flux-importer' ),
								},
								{
									value: 'unpublish',
									label: __(
										'Unpublish them',
										'flux-importer'
									),
								},
								{
									value: 'trash',
									label: __(
										'Move them to the trash',
										'flux-importer'
									),
								},
							] }
							onChange={ ( action ) =>
								change( {
									missing: action
										? {
												action,
												maxPercent:
													rules.missing?.maxPercent ??
													MAX_PERCENT,
										  }
										: undefined,
								} )
							}
						/>
						{ saved && missing ? (
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								type="number"
								min={ 0 }
								max={ 100 }
								label={ __(
									'Stop the run if more than this share is missing (%)',
									'flux-importer'
								) }
								value={ String(
									rules.missing?.maxPercent ?? MAX_PERCENT
								) }
								onChange={ ( v ) => {
									const n = Math.max(
										0,
										Math.min( 100, parseInt( v, 10 ) || 0 )
									);
									change( {
										missing: {
											action: missing,
											maxPercent: n,
										},
									} );
								} }
							/>
						) : null }
					</div>
				) : null }
				<div>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						inputMode="numeric"
						min={ 1 }
						max={ MIN_RECORDS_MAX }
						label={ __(
							'Fail the run when the source has fewer than this many records',
							'flux-importer'
						) }
						value={ state.minRecords }
						aria-invalid={ problem ? true : undefined }
						className={ problem ? 'has-error' : undefined }
						help={
							problem ??
							sprintf(
								/* translators: %s: the largest number allowed. */
								__(
									'Optional, from 1 to %s. Below it the run imports and removes nothing.',
									'flux-importer'
								),
								formatNumber( MIN_RECORDS_MAX )
							)
						}
						onChange={ ( minRecords ) =>
							dispatch( {
								type: 'minRecordsChanged',
								minRecords,
							} )
						}
					/>
				</div>
				<div>
					<SaveChoice />
				</div>
			</div>
		</fieldset>
	);
}

import { Button, PanelRow, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * A password input that never shows what is stored.
 *
 * The field starts empty whatever the server holds; the caption says whether a
 * value is saved. Typing sends the new value, "Clear saved password" sends an
 * empty string, and an untouched field (value undefined) sends nothing.
 *
 * @param {Object}   props            Props.
 * @param {string}   props.label      Field label.
 * @param {string}   props.value      Draft value: undefined until touched.
 * @param {boolean}  props.isSet      Whether the server holds a non-empty value.
 * @param {boolean}  props.disabled   Whether the field is locked by a constant.
 * @param {string}   props.lockedHelp Help text shown instead of the caption when locked.
 * @param {Function} props.onChange   Receives the new draft value.
 */
export function SecretField( {
	label,
	value,
	isSet,
	disabled = false,
	lockedHelp = '',
	onChange,
} ) {
	const pendingClear = isSet && '' === value;
	let caption = __( 'No password saved.', 'flux-importer' );
	if ( pendingClear ) {
		caption = __(
			'The saved password will be removed when you save.',
			'flux-importer'
		);
	} else if ( isSet ) {
		caption = __( 'A password is saved.', 'flux-importer' );
	}

	return (
		<>
			<PanelRow>
				<TextControl
					label={ label }
					type="password"
					autoComplete="new-password"
					value={ value ?? '' }
					disabled={ disabled }
					help={ disabled ? lockedHelp : caption }
					placeholder={
						isSet && ! disabled
							? __(
									'Enter a new password to replace the saved one',
									'flux-importer'
							  )
							: undefined
					}
					onChange={ onChange }
				/>
			</PanelRow>
			{ isSet && ! disabled && ! pendingClear && (
				<PanelRow>
					<Button
						variant="link"
						isDestructive
						onClick={ () => onChange( '' ) }
					>
						{ __( 'Clear saved password', 'flux-importer' ) }
					</Button>
				</PanelRow>
			) }
		</>
	);
}

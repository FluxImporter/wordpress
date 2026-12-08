import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Confirmation before every setting is put back to its default.
 *
 * Uses the stable Modal: the components package's ConfirmDialog is still
 * exported as __experimentalConfirmDialog and is off limits.
 *
 * @param {Object}   props           Props.
 * @param {Function} props.onConfirm Invoked when the user confirms.
 * @param {Function} props.onCancel  Invoked when the dialog is dismissed.
 */
export function ResetDialog( { onConfirm, onCancel } ) {
	return (
		<Modal
			title={ __( 'Reset settings?', 'flux-importer' ) }
			onRequestClose={ onCancel }
			className="flux-admin"
		>
			<p>
				{ __(
					'Every setting goes back to its default and a saved AI API key is removed. Imports, templates and logs are not affected.',
					'flux-importer'
				) }
			</p>
			<div className="flux-importer-settings__dialog-actions">
				<Button variant="secondary" onClick={ onCancel }>
					{ __( 'Cancel', 'flux-importer' ) }
				</Button>
				<Button variant="primary" isDestructive onClick={ onConfirm }>
					{ __( 'Reset to defaults', 'flux-importer' ) }
				</Button>
			</div>
		</Modal>
	);
}

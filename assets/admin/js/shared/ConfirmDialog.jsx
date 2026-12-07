import { __ } from '@wordpress/i18n';

/**
 * Modal confirmation for the settings page: a title, one line, and a destructive action beside Cancel.
 *
 * @param {Object}   props               Props.
 * @param {string}   props.title         Dialog heading.
 * @param {string}   props.body          Explanatory copy.
 * @param {string}   props.confirmLabel  Label for the destructive action.
 * @param {string}   [props.cancelLabel] Label for the dismiss action; defaults to "Cancel".
 * @param {Function} props.onConfirm     Invoked when confirmed.
 * @param {Function} props.onCancel      Invoked when dismissed.
 */
export function ConfirmDialog( {
	title,
	body,
	confirmLabel,
	cancelLabel = __( 'Cancel', 'flux-importer' ),
	onConfirm,
	onCancel,
} ) {
	return (
		<div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50">
			<div
				role="dialog"
				aria-modal="true"
				aria-label={ title }
				className="w-full max-w-md rounded-lg bg-white p-6 shadow-sm"
			>
				<h2 className="text-lg font-semibold">{ title }</h2>
				<p className="mt-2 text-sm text-gray-600">{ body }</p>
				<div className="mt-6 flex justify-end gap-2">
					<button
						type="button"
						onClick={ onCancel }
						className="rounded border border-gray-300 px-4 py-2"
					>
						{ cancelLabel }
					</button>
					<button
						type="button"
						onClick={ onConfirm }
						className="rounded bg-red-600 px-4 py-2 text-white"
					>
						{ confirmLabel }
					</button>
				</div>
			</div>
		</div>
	);
}

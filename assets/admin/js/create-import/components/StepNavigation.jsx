import { __ } from '@wordpress/i18n';

export function StepNavigation( { currentStep, lastStep, onPrev, onNext } ) {
	const isFirst = currentStep <= 0;
	const isLast = currentStep >= lastStep;
	return (
		<div className="mt-6 flex items-center justify-between border-t border-gray-200 pt-4">
			<button
				type="button"
				onClick={ onPrev }
				disabled={ isFirst }
				className="rounded border border-gray-300 px-4 py-2 text-sm disabled:opacity-50"
			>
				{ __( 'Previous', 'flux-importer' ) }
			</button>
			<button
				type="button"
				onClick={ onNext }
				disabled={ isLast }
				className="rounded bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50"
			>
				{ __( 'Next', 'flux-importer' ) }
			</button>
		</div>
	);
}

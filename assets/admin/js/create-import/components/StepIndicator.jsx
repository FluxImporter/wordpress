export function StepIndicator( { steps, currentStep, onGoToStep } ) {
	return (
		<nav aria-label="Wizard steps" className="flex flex-col gap-2">
			{ steps.map( ( step, index ) => {
				const state = stepState( index, currentStep );
				return (
					<button
						key={ step.id }
						type="button"
						onClick={ () => onGoToStep( index ) }
						aria-current={
							state === 'current' ? 'step' : undefined
						}
						data-state={ state }
						className={ buttonClasses( state ) }
					>
						<span className="mr-2 text-xs text-gray-500">
							{ index + 1 }.
						</span>
						<span>{ step.label }</span>
					</button>
				);
			} ) }
		</nav>
	);
}

function stepState( index, currentStep ) {
	if ( index === currentStep ) {
		return 'current';
	}
	if ( index < currentStep ) {
		return 'completed';
	}
	return 'upcoming';
}

function buttonClasses( state ) {
	const base = 'flex items-center rounded px-3 py-2 text-left text-sm';
	if ( state === 'current' ) {
		return `${ base } bg-blue-50 font-semibold text-blue-700`;
	}
	if ( state === 'completed' ) {
		return `${ base } text-gray-700 hover:bg-gray-100`;
	}
	return `${ base } text-gray-500 hover:bg-gray-50`;
}

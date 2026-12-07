import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { stepLabel, useWizard } from './context.js';

/**
 * A step's header (Wizard.dc.html): its `h2` (focused when the step changes), its summary, and
 * Back and Next. Next names where it goes ("Next: Map") or what it does ("Run import"); when
 * something blocks it, it is disabled and the reason is said beside it.
 *
 * @param {Object}    props
 * @param {string}    props.step      The step.
 * @param {string}    props.summary   One line under the title.
 * @param {?string}   props.back      The step Back returns to, or null for none.
 * @param {string}    props.backLabel Back's words, when not "Back".
 * @param {?string}   props.next      Next's words, or null for no Next.
 * @param {?string}   props.blocked   Why Next is disabled, or null.
 * @param {boolean}   props.busy      Whether Next's work is in flight.
 * @param {Function}  props.onNext    Next.
 * @param {?Function} props.onBack    Back, when it does more than change the step.
 * @return {JSX.Element} The header.
 */
export function StepHeader( {
	step,
	summary,
	back = null,
	backLabel = '',
	next = null,
	blocked = null,
	busy = false,
	onNext = () => {},
	onBack = null,
} ) {
	const { dispatch, heading } = useWizard();
	const id = `flux-wizard-blocked-${ step }`;
	return (
		<div className="flux-wizard-header">
			<div className="flux-wizard-header__text">
				<h2
					className="flux-wizard-header__title"
					ref={ heading }
					tabIndex={ -1 }
				>
					{ stepLabel( step ) }
				</h2>
				{ summary ? (
					<p className="flux-wizard-header__summary">{ summary }</p>
				) : null }
			</div>
			<div className="flux-wizard-header__actions">
				{ blocked ? (
					<p
						id={ id }
						className="description flux-wizard-header__blocked"
					>
						{ blocked }
					</p>
				) : null }
				{ back ? (
					<Button
						variant="secondary"
						onClick={ () =>
							onBack
								? onBack()
								: dispatch( {
										type: 'stepChanged',
										step: back,
								  } )
						}
					>
						{ backLabel || __( 'Back', 'flux-importer' ) }
					</Button>
				) : null }
				{ next ? (
					<Button
						variant="primary"
						disabled={ null !== blocked || busy }
						isBusy={ busy }
						aria-describedby={ blocked ? id : undefined }
						onClick={ onNext }
					>
						{ next }
					</Button>
				) : null }
			</div>
		</div>
	);
}

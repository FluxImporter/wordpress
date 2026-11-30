/**
 * The few icons the Imports home draws, inline and in `currentColor` so they follow the
 * admin colour scheme. All are decorative: the text beside them says what they mean.
 */

const svg = ( size, children, extra = {} ) => (
	<svg
		aria-hidden="true"
		focusable="false"
		width={ size }
		height={ size }
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeLinecap="round"
		strokeLinejoin="round"
		{ ...extra }
	>
		{ children }
	</svg>
);

/** The Flux Importer mark, the site logo drawn in `currentColor`. */
export const MarkIcon = () =>
	svg(
		24,
		<>
			<rect
				x="1"
				y="1"
				width="22"
				height="22"
				rx="5.5"
				strokeWidth="1.8"
			/>
			<g fill="currentColor" stroke="none">
				<rect x="5" y="6.6" width="5" height="2.2" rx="1.1" />
				<rect x="5" y="10.9" width="7.3" height="2.2" rx="1.1" />
				<rect x="5" y="15.2" width="5" height="2.2" rx="1.1" />
				<rect x="13.8" y="5.6" width="5" height="12.8" rx="1.4" />
			</g>
		</>,
		{ className: 'flux-imports-mark' }
	);

/** Jobs' empty state: a list of lines beside a file. */
export const ListIcon = () =>
	svg( 28, <path d="M4 7h7M4 12h9M4 17h7M15 5h5v14h-5z" />, {
		strokeWidth: 1.6,
	} );

/** Templates' empty state: a bookmark. */
export const BookmarkIcon = () =>
	svg( 28, <path d="M6 3h12v18l-6-4-6 4z" />, { strokeWidth: 1.6 } );

/** Sources' empty state: a link. */
export const LinkIcon = () =>
	svg(
		28,
		<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1" />,
		{ strokeWidth: 1.6 }
	);

/** Schedules' empty state: a clock. */
export const ClockIcon = () =>
	svg( 28, <path d="M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM12 7v5l3 2" />, {
		strokeWidth: 1.6,
	} );

/** The 403 state: a padlock. */
export const LockIcon = () =>
	svg( 28, <path d="M6 11h12v10H6zM8.5 11V7.5a3.5 3.5 0 0 1 7 0V11" />, {
		strokeWidth: 1.6,
	} );

/** A done item in a checklist. */
export const CheckIcon = () =>
	svg( 16, <path d="M5 12.5l4.5 4.5L19 7.5" />, { strokeWidth: 2.6 } );

/** An item still to do in a checklist. */
export const CircleIcon = () =>
	svg( 16, <path d="M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18z" />, {
		strokeWidth: 2,
	} );

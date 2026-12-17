import { __, sprintf } from '@wordpress/i18n';

/**
 * When a schedule runs, as the dialog builds it (EmDash `home/schedules/cron.ts`). Every time is
 * UTC, as the plugin evaluates cron; nothing is converted. `day` is cron's: 0 is Sunday.
 *
 * @typedef {{kind: 'hourly', minute: number}
 *   | {kind: 'daily', hour: number, minute: number}
 *   | {kind: 'weekly', day: number, hour: number, minute: number}
 *   | {kind: 'custom', cron: string}} Timing
 */

/**
 * The cron expression for a timing.
 *
 * @param {Timing} t The timing.
 * @return {string} The expression.
 */
export function toCron( t ) {
	switch ( t.kind ) {
		case 'hourly':
			return `${ t.minute } * * * *`;
		case 'daily':
			return `${ t.minute } ${ t.hour } * * *`;
		case 'weekly':
			return `${ t.minute } ${ t.hour } * * ${ t.day }`;
		default:
			return t.cron;
	}
}

/** A number with no leading zero. */
const N = '(0|[1-9][0-9]?)';
const HOURLY = new RegExp( `^${ N } \\* \\* \\* \\*$` );
const DAILY = new RegExp( `^${ N } ${ N } \\* \\* \\*$` );
const WEEKLY = new RegExp( `^${ N } ${ N } \\* \\* ([0-6])$` );

const inRange = ( minute, hour = 0 ) => minute <= 59 && hour <= 23;

/**
 * The builder's timing for `cron` when it is exactly one of the patterns `toCron` writes; anything
 * else is custom.
 *
 * @param {string} cron The expression.
 * @return {Timing} The timing.
 */
export function fromCron( cron ) {
	const hourly = HOURLY.exec( cron );
	if ( hourly && inRange( Number( hourly[ 1 ] ) ) ) {
		return { kind: 'hourly', minute: Number( hourly[ 1 ] ) };
	}
	const daily = DAILY.exec( cron );
	if ( daily && inRange( Number( daily[ 1 ] ), Number( daily[ 2 ] ) ) ) {
		return {
			kind: 'daily',
			hour: Number( daily[ 2 ] ),
			minute: Number( daily[ 1 ] ),
		};
	}
	const weekly = WEEKLY.exec( cron );
	if ( weekly && inRange( Number( weekly[ 1 ] ), Number( weekly[ 2 ] ) ) ) {
		return {
			kind: 'weekly',
			day: Number( weekly[ 3 ] ),
			hour: Number( weekly[ 2 ] ),
			minute: Number( weekly[ 1 ] ),
		};
	}
	return { kind: 'custom', cron };
}

const two = ( n ) => String( n ).padStart( 2, '0' );

/**
 * `HH:MM`, the clock every UTC time in the tab is written with.
 *
 * @param {number} hour   The hour.
 * @param {number} minute The minute.
 * @return {string} The time.
 */
export const clock = ( hour, minute ) => `${ two( hour ) }:${ two( minute ) }`;

/**
 * The days of the week, cron's numbers, Sunday first.
 *
 * @return {string[]} Their names.
 */
export function dayNames() {
	return [
		__( 'Sunday', 'flux-importer' ),
		__( 'Monday', 'flux-importer' ),
		__( 'Tuesday', 'flux-importer' ),
		__( 'Wednesday', 'flux-importer' ),
		__( 'Thursday', 'flux-importer' ),
		__( 'Friday', 'flux-importer' ),
		__( 'Saturday', 'flux-importer' ),
	];
}

/**
 * When it runs, in words, with "UTC" wherever an hour is named.
 *
 * @param {Timing} t The timing.
 * @return {string} The words.
 */
export function describeTiming( t ) {
	switch ( t.kind ) {
		case 'hourly':
			return sprintf(
				/* translators: %d: a minute past the hour, 0 to 59. */
				__( 'Every hour at minute %d', 'flux-importer' ),
				t.minute
			);
		case 'daily':
			return sprintf(
				/* translators: %s: a time such as "06:00". */
				__( 'Every day at %s UTC', 'flux-importer' ),
				clock( t.hour, t.minute )
			);
		case 'weekly':
			return sprintf(
				/* translators: 1: a day of the week, 2: a time such as "06:00". */
				__( 'Every %1$s at %2$s UTC', 'flux-importer' ),
				dayNames()[ t.day ],
				clock( t.hour, t.minute )
			);
		default:
			return sprintf(
				/* translators: %s: a cron expression. */
				__( 'Custom: %s (UTC)', 'flux-importer' ),
				t.cron
			);
	}
}

/**
 * The line under the dialog's time field: when the builder's timing runs, in a sentence. Null for
 * a custom expression, whose field says how to write one.
 *
 * @param {Timing} t The timing.
 * @return {string|null} The sentence.
 */
export function runsLabel( t ) {
	switch ( t.kind ) {
		case 'hourly':
			return sprintf(
				/* translators: %d: a minute past the hour, 0 to 59. */
				__( 'Runs every hour at minute %d.', 'flux-importer' ),
				t.minute
			);
		case 'daily':
			return sprintf(
				/* translators: %s: a time such as "06:00". */
				__( 'Runs every day at %s UTC.', 'flux-importer' ),
				clock( t.hour, t.minute )
			);
		case 'weekly':
			return sprintf(
				/* translators: 1: a day of the week, 2: a time such as "06:00". */
				__( 'Runs every %1$s at %2$s UTC.', 'flux-importer' ),
				dayNames()[ t.day ],
				clock( t.hour, t.minute )
			);
		default:
			return null;
	}
}

/**
 * What a failed launch's code means (EmDash `ERROR_MESSAGES`, for the codes a launch gives).
 *
 * @param {string|undefined} code The launch's error code.
 * @return {string} The sentence.
 */
export function launchError( code ) {
	const known = {
		SOURCE_NOT_FOUND: __(
			'This saved source no longer exists.',
			'flux-importer'
		),
		CREDENTIAL_MISSING: __(
			'The credential this source uses no longer exists.',
			'flux-importer'
		),
		URL_BLOCKED: __(
			'This address cannot be fetched from the site.',
			'flux-importer'
		),
		FETCH_FAILED: __(
			'The address could not be reached.',
			'flux-importer'
		),
		HTTP_ERROR: __(
			'The address answered with an error.',
			'flux-importer'
		),
		TOO_LARGE: __(
			'The file or text is larger than the site accepts.',
			'flux-importer'
		),
		TOO_MANY_PAGES: __(
			'The feed has more pages than the template allows. Raise Most pages, or narrow the feed.',
			'flux-importer'
		),
		PAGING_OTHER_HOST: __(
			"The feed's next page is on another site, so it was not fetched. Pages must come from the source's own address.",
			'flux-importer'
		),
		INVALID_SOURCE: __(
			'The data could not be read. Check its format and settings.',
			'flux-importer'
		),
		PARTIAL_FEED: __(
			'This file is only part of a paged feed, so the entries on its other pages would count as missing. Run the preview again to fetch every page.',
			'flux-importer'
		),
		TEMPLATE_NOT_FOUND: __(
			'This template no longer exists.',
			'flux-importer'
		),
		TEMPLATE_CHANGED: __(
			'The template changed after it was scheduled.',
			'flux-importer'
		),
		SOURCE_CHANGED: __(
			'The source changed after it was scheduled.',
			'flux-importer'
		),
		CREATOR_GONE: __(
			'The person who turned it on can no longer manage the site.',
			'flux-importer'
		),
		INVALID_TEMPLATE: __(
			'The template no longer fits the site.',
			'flux-importer'
		),
		TRIGGER_USERS_REFUSED: __(
			"A webhook queued this run, and the schedule now imports users. A webhook can't start a user import: use Run now.",
			'flux-importer'
		),
	};
	return Object.hasOwn( known, code ?? '' )
		? known[ code ]
		: __( 'Something went wrong.', 'flux-importer' );
}

/**
 * The last launch, in words (EmDash `launchMessage`).
 *
 * @param {Object} launch The schedule's `lastLaunch`.
 * @return {string} The sentence.
 */
export function launchMessage( launch ) {
	switch ( launch.outcome ) {
		case 'started':
			return __( 'Started an import.', 'flux-importer' );
		case 'unchanged':
			return __(
				'The feed had not changed, so nothing was imported.',
				'flux-importer'
			);
		case 'busy':
			return __(
				'Skipped: an import from this source was still running.',
				'flux-importer'
			);
		default:
			return sprintf(
				/* translators: %s: why the launch failed. */
				__( "Couldn't start: %s", 'flux-importer' ),
				launchError( launch.errorCode )
			);
	}
}

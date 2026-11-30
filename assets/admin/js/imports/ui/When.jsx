import { __, sprintf } from '@wordpress/i18n';
import { adminLocale } from './format.js';

/** One clock for every label, in UTC, so a column of times never mixes zones or 12 and 24 hours. */
const CLOCK = {
	hour: '2-digit',
	minute: '2-digit',
	hourCycle: 'h23',
	timeZone: 'UTC',
};

const dayOf = ( d ) =>
	Date.UTC( d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate() );

function dated( date, time ) {
	return sprintf(
		/* translators: 1: a date such as "24 Nov", 2: a time such as "18:38". */
		__( '%1$s %2$s UTC', 'flux-importer' ),
		date,
		time
	);
}

/**
 * A time as people say it, always in UTC as schedules are: "Today 18:38 UTC",
 * "Yesterday 18:38 UTC", or the day and month ("24 Nov 18:38 UTC"), with the year
 * when it is not this year. Text that is not a time stays as it is.
 *
 * @param {string}           iso    An ISO 8601 time, as every REST answer gives it.
 * @param {number}           now    The current time, in milliseconds.
 * @param {string|undefined} locale The admin's language.
 * @return {string} The label.
 */
export function whenLabel( iso, now, locale ) {
	const at = new Date( iso );
	if ( Number.isNaN( at.getTime() ) ) {
		return iso;
	}
	const time = new Intl.DateTimeFormat( locale, CLOCK ).format( at );
	const today = new Date( now );
	const days = Math.round( ( dayOf( today ) - dayOf( at ) ) / 86400000 );
	if ( 0 === days ) {
		/* translators: %s: a time such as "18:38". */
		return sprintf( __( 'Today %s UTC', 'flux-importer' ), time );
	}
	if ( 1 === days ) {
		/* translators: %s: a time such as "18:38". */
		return sprintf( __( 'Yesterday %s UTC', 'flux-importer' ), time );
	}
	const date = new Intl.DateTimeFormat( locale, {
		day: 'numeric',
		month: 'short',
		...( at.getUTCFullYear() === today.getUTCFullYear()
			? {}
			: { year: 'numeric' } ),
		timeZone: 'UTC',
	} ).format( at );
	return dated( date, time );
}

/**
 * A time with its exact value as the tooltip and as text for screen readers.
 *
 * @param {Object} props
 * @param {string} props.iso An ISO 8601 time.
 * @return {JSX.Element} A `<time>` element.
 */
export function When( { iso } ) {
	const locale = adminLocale();
	const at = new Date( iso );
	const exact = Number.isNaN( at.getTime() )
		? iso
		: // The label's own 24-hour clock, so the tooltip never reads 2:05 PM beside 14:05.
		  dated(
				new Intl.DateTimeFormat( locale, {
					dateStyle: 'medium',
					timeZone: 'UTC',
				} ).format( at ),
				new Intl.DateTimeFormat( locale, {
					timeStyle: 'medium',
					hourCycle: 'h23',
					timeZone: 'UTC',
				} ).format( at )
		  );
	return (
		<time dateTime={ iso } title={ exact }>
			{ whenLabel( iso, Date.now(), locale ) }
			<span className="screen-reader-text"> { exact }</span>
		</time>
	);
}

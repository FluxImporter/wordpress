/**
 * Builds the partial document `PATCH settings` expects.
 *
 * Only keys whose draft value differs from the loaded value are sent, and locked
 * keys are never sent, so a draft that merely round-trips the server's own values
 * produces an empty patch. Secrets never come back from the server, so any string
 * the draft holds for one is a change: a value replaces, an empty string clears,
 * and a draft that never touched it (undefined) sends nothing.
 *
 * @param {Object}        values Effective values from GET settings, nested by section.
 * @param {Object}        draft  Edited values in the same nested shape.
 * @param {string[]|null} locked Dotted keys defined by wp-config constants; tolerates null or undefined.
 * @return {Object} Nested partial document; `{}` when nothing changed.
 */
export function buildPatch( values, draft, locked = [] ) {
	const lockedKeys = Array.isArray( locked ) ? locked : [];
	const patch = {};
	Object.entries( draft || {} ).forEach( ( [ section, fields ] ) => {
		Object.entries( fields || {} ).forEach( ( [ name, value ] ) => {
			const key = `${ section }.${ name }`;
			if ( undefined === value || lockedKeys.includes( key ) ) {
				return;
			}
			const current = values?.[ section ]?.[ name ];
			// A list is the same list when its items are.
			const same =
				Array.isArray( current ) && Array.isArray( value )
					? JSON.stringify( current ) === JSON.stringify( value )
					: current === value;
			if ( same ) {
				return;
			}
			patch[ section ] = patch[ section ] || {};
			patch[ section ][ name ] = value;
		} );
	} );
	return patch;
}

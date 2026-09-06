/**
 * Normalises the validation payload the REST API returns on a 422.
 *
 * ImporterValidator::validateForPublish() returns a field-keyed map, so `errors`
 * arrives as a JSON object, not a list. Arrays are still accepted because other
 * endpoints send plain reason lists.
 *
 * @param {Object|Array|null} errors Raw `data.errors` from the response.
 * @return {string[]} One human-readable line per problem.
 */
export function toValidationList( errors ) {
	if ( Array.isArray( errors ) ) {
		return errors.map( ( reason ) => String( reason ) );
	}
	if ( errors && 'object' === typeof errors ) {
		return Object.entries( errors ).map(
			( [ field, reason ] ) => `${ field }: ${ reason }`
		);
	}
	return [];
}

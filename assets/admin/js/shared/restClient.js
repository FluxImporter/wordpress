import apiFetch from '@wordpress/api-fetch';

let initialized = false;

function initialize() {
	if ( initialized ) {
		return;
	}
	const config = window.fluxImporterMain || {};
	if ( config.restNonce ) {
		apiFetch.use( apiFetch.createNonceMiddleware( config.restNonce ) );
	}
	if ( config.restUrl ) {
		// restUrl already includes the plugin namespace; trim it down to the wp-json root
		// so per-call paths (which include the namespace) resolve correctly.
		const root = config.restUrl.replace( /wp\/v2\/fluximporter\/$/, '' );
		apiFetch.use( apiFetch.createRootURLMiddleware( root ) );
	}
	initialized = true;
}

function normalizeError( error ) {
	if ( error && typeof error === 'object' && error.code ) {
		return {
			code: String( error.code ),
			message: String( error.message || 'Request failed' ),
			status: Number( error.data?.status || 0 ),
			// Carried through so 422 responses keep their data.errors[] detail.
			data: error.data ?? null,
		};
	}
	return {
		code: 'network_error',
		message:
			error && error.message ? String( error.message ) : 'Network error',
		status: 0,
		data: null,
	};
}

async function execute( options ) {
	try {
		const response = await apiFetch( options );
		if (
			response &&
			typeof response === 'object' &&
			response.success === true &&
			'data' in response
		) {
			return response.data;
		}
		return response;
	} catch ( error ) {
		throw normalizeError( error );
	}
}

function buildPath( path ) {
	return `/wp/v2/fluximporter/${ path }`.replace( /\/{2,}/g, '/' );
}

function request( path, method, body ) {
	initialize();
	const options = {
		path: buildPath( path ),
		method,
	};
	if ( body !== undefined ) {
		options.data = body;
	}
	return execute( options );
}

function requestMultipart( path, formData ) {
	initialize();
	const options = {
		path: buildPath( path ),
		method: 'POST',
		body: formData,
	};
	return execute( options );
}

export const restClient = {
	get: ( path ) => request( path, 'GET' ),
	post: ( path, body ) => request( path, 'POST', body ),
	put: ( path, body ) => request( path, 'PUT', body ),
	patch: ( path, body ) => request( path, 'PATCH', body ),
	delete: ( path ) => request( path, 'DELETE' ),
	postMultipart: ( path, formData ) => requestMultipart( path, formData ),
};

export function __resetForTests() {
	initialized = false;
}

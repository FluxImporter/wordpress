import { __, sprintf } from '@wordpress/i18n';

/** The OAuth credential kinds (`connectors.md` §10.1). */
export const OAUTH_KINDS = [ 'oauth2-client', 'oauth2-code' ];

/** A Shopify shop's domain (`CredentialStore::SHOP`). */
export const SHOP = /^[a-z0-9][a-z0-9-]*\.myshopify\.com$/;

/**
 * Whether a credential is an OAuth one.
 *
 * @param {Object} c A credential from the list.
 * @return {boolean} Whether its kind is OAuth.
 */
export const isOAuth = ( c ) => OAUTH_KINDS.includes( c?.kind );

/**
 * A credential's profile: an OAuth credential's, else none.
 *
 * @param {Object} c A credential from the list.
 * @return {string|null} `generic`, `google`, `shopify`, or null.
 */
export const profileOf = ( c ) =>
	isOAuth( c ) ? c.fields?.profile ?? 'generic' : null;

/**
 * A profile's name, for people.
 *
 * @param {string} profile The profile.
 * @return {string} Its name.
 */
export function profileLabel( profile ) {
	switch ( profile ) {
		case 'google':
			return __( 'Google', 'flux-importer' );
		case 'shopify':
			return __( 'Shopify', 'flux-importer' );
		default:
			return __( 'Generic', 'flux-importer' );
	}
}

/**
 * How an OAuth credential signs in, for its row: "OAuth sign-in (Google)".
 *
 * @param {Object} c The credential.
 * @return {string} The words.
 */
export const oauthUse = ( c ) =>
	'oauth2-code' === c.kind
		? sprintf(
				/* translators: %s: an OAuth profile, such as Google. */
				__( 'OAuth sign-in (%s)', 'flux-importer' ),
				profileLabel( profileOf( c ) )
		  )
		: sprintf(
				/* translators: %s: an OAuth profile, such as Google. */
				__( 'OAuth client credentials (%s)', 'flux-importer' ),
				profileLabel( profileOf( c ) )
		  );

/**
 * The fields an OAuth credential of `kind` and `profile` asks for, in order (`connectors.md`
 * §10.2). `clientAuth` is a choice; the rest are text. The client secret is asked for apart.
 *
 * @param {string} kind    `oauth2-client` or `oauth2-code`.
 * @param {string} profile `generic`, `google` or `shopify`.
 * @return {Object[]} `[{name, label, required, help?}]`.
 */
export function oauthFields( kind, profile ) {
	const clientId = {
		name: 'clientId',
		label: __( 'Client ID', 'flux-importer' ),
		required: true,
	};
	const shop = {
		name: 'shop',
		label: __( 'Shop domain', 'flux-importer' ),
		required: true,
		help: __( 'Such as example.myshopify.com.', 'flux-importer' ),
	};
	if ( 'shopify' === profile ) {
		return [ shop, clientId ];
	}
	if ( 'google' === profile ) {
		return [ clientId ];
	}
	const tokenUrl = {
		name: 'tokenUrl',
		label: __( 'Token URL', 'flux-importer' ),
		required: true,
	};
	const scope = {
		name: 'scope',
		label: __( 'Scope', 'flux-importer' ),
		required: false,
		help: __(
			'Space-separated, as the provider names them.',
			'flux-importer'
		),
	};
	if ( 'oauth2-client' === kind ) {
		return [
			tokenUrl,
			clientId,
			scope,
			{
				name: 'audience',
				label: __( 'Audience', 'flux-importer' ),
				required: false,
			},
		];
	}
	return [
		{
			name: 'authorizeUrl',
			label: __( 'Authorisation URL', 'flux-importer' ),
			required: true,
		},
		tokenUrl,
		clientId,
		scope,
	];
}

/**
 * Whether a credential of `kind` and `profile` needs a client secret: all but a generic sign-in,
 * which may be a public client that signs in with PKCE alone.
 *
 * @param {string} kind    The kind.
 * @param {string} profile The profile.
 * @return {boolean} Whether the secret is required.
 */
export const needsSecret = ( kind, profile ) =>
	! ( 'oauth2-code' === kind && 'generic' === profile );

/**
 * A sign-in's result in words (`connectors.md` §10.8). Only these fixed sentences reach the page:
 * never the provider's own text.
 *
 * @param {string} result    The result.
 * @param {string} [message] The server's own message, for `error`.
 * @return {string|null} The sentence, or null for an unknown result.
 */
export function resultWords( result, message = '' ) {
	switch ( result ) {
		case 'connected':
			return __(
				'Connected. Sources that use this credential can fetch now.',
				'flux-importer'
			);
		case 'expired':
			return __(
				'The sign-in expired, was already used, or the credential changed. Connect again.',
				'flux-importer'
			);
		case 'denied':
			return __(
				'The sign-in was refused at the provider.',
				'flux-importer'
			);
		case 'mixup':
			return __(
				"The answer didn't come from the expected provider. Connect again.",
				'flux-importer'
			);
		case 'bad_signature':
			return __(
				"The provider's answer couldn't be verified. Connect again.",
				'flux-importer'
			);
		case 'shop_mismatch':
			return __(
				'The answer came from another Shopify store. Connect again.',
				'flux-importer'
			);
		case 'other_user':
			return __(
				'This sign-in was started by another user.',
				'flux-importer'
			);
		case 'invalid_grant':
			return __(
				'The provider refused the sign-in. Connect again.',
				'flux-importer'
			);
		case 'pro_required':
			return __(
				'OAuth credentials need Flux Importer Pro.',
				'flux-importer'
			);
		case 'error':
			return message
				? sprintf(
						/* translators: %s: why the sign-in failed. */
						__( 'The sign-in failed: %s', 'flux-importer' ),
						message
				  )
				: __( 'The sign-in failed.', 'flux-importer' );
		default:
			return null;
	}
}

/**
 * Whether deleting a credential, or changing its identity, revokes a grant first: a connected
 * sign-in whose profile has revocation (Google; `OAuthRevoke::revocable()`).
 *
 * @param {?Object} c A credential from the list.
 * @return {boolean} Whether it does.
 */
export const revocable = ( c ) =>
	'oauth2-code' === c?.kind && 'google' === profileOf( c ) && !! c.connected;

/**
 * Whether a connected sign-in's grant outlives its deletion: its profile has no revoke endpoint
 * (generic or Shopify), so the admin must remove its access at the provider.
 *
 * @param {?Object} c A credential from the list.
 * @return {boolean} Whether it does.
 */
export const outlivesDelete = ( c ) =>
	'oauth2-code' === c?.kind && !! c.connected && ! revocable( c );

/**
 * Where an admin removes a sign-in's access: uninstalling the app for Shopify, else the account
 * at the provider (named by its authorisation URL's host for a generic sign-in).
 *
 * @param {Object} c The credential.
 * @return {string} The sentence.
 */
export function removeAccess( c ) {
	const profile = profileOf( c );
	if ( 'shopify' === profile ) {
		return __(
			'Uninstall the app from your Shopify store.',
			'flux-importer'
		);
	}
	let provider = profileLabel( profile );
	if ( 'generic' === profile ) {
		try {
			provider = new URL( c.fields?.authorizeUrl ?? '' ).host;
		} catch {
			provider = __( 'provider', 'flux-importer' );
		}
	}
	return sprintf(
		/* translators: %s: the provider, such as Google or auth.example.com. */
		__( 'Remove its access in your %s account.', 'flux-importer' ),
		provider
	);
}

/**
 * What the delete confirmation warns about a sign-in that won't be revoked, or an empty string:
 * a Google sign-in without Pro, or a profile with no revoke endpoint.
 *
 * @param {?Object} c   The credential as listed.
 * @param {boolean} pro Whether the OAuth protocol is registered.
 * @return {string} The words.
 */
export function unrevokedWarning( c, pro ) {
	if ( revocable( c ) && ! pro ) {
		return sentences(
			__(
				"Flux Importer can't revoke this sign-in without Pro.",
				'flux-importer'
			),
			removeAccess( c )
		);
	}
	if ( outlivesDelete( c ) ) {
		return sentences(
			__( "Flux Importer can't revoke this sign-in.", 'flux-importer' ),
			removeAccess( c )
		);
	}
	return '';
}

/**
 * What a save or a delete adds when the server dropped a sign-in's grant without revoking it (its
 * `revoke` answer): the revoke failed, couldn't be asked, or the profile has no revoke endpoint.
 * An empty string when it was revoked or there was no grant. A same-identity edit drops nothing,
 * so only the server can tell.
 *
 * @param {?string} revoke `revoked`, `failed`, `unavailable`, `unsupported`, or none.
 * @param {Object}  c      The credential as it was.
 * @return {string} The words.
 */
export function revokeWords( revoke, c ) {
	if ( 'failed' === revoke ) {
		return sentences(
			sprintf(
				/* translators: %s: the provider, such as Google. */
				__(
					"%s didn't confirm it revoked the sign-in.",
					'flux-importer'
				),
				profileLabel( profileOf( c ) )
			),
			removeAccess( c )
		);
	}
	if ( 'unavailable' === revoke || 'unsupported' === revoke ) {
		return sentences(
			__( "Flux Importer couldn't revoke the sign-in.", 'flux-importer' ),
			removeAccess( c )
		);
	}
	return '';
}

/**
 * Joins a notice's sentences, leaving out empty ones.
 *
 * @param {...string} parts The sentences.
 * @return {string} The notice.
 */
export const sentences = ( ...parts ) => parts.filter( Boolean ).join( ' ' );

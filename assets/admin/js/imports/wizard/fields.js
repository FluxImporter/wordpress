import { __, sprintf } from '@wordpress/i18n';

/**
 * What a template can write on WordPress (template-format.md §2-§3), as the Map step lists it: the
 * rows of each entity, their labels, which are required, the mapping types each one takes, and the
 * names a source key is matched to.
 */

/** The core fields of each entity, in the order the Map step lists them (`FieldTarget::CORE`). */
export const CORE = {
	post: [
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_date',
		'post_author',
		'post_parent',
		'menu_order',
		'post_thumbnail',
	],
	user: [
		'user_login',
		'user_email',
		'user_pass',
		'display_name',
		'first_name',
		'last_name',
		'description',
		'user_url',
		'role',
	],
	term: [ 'name', 'description', 'parent' ],
};

/** The fields each entity needs a value for, besides the Key. */
export const REQUIRED = {
	post: [ 'post_title' ],
	user: [ 'user_login', 'user_email' ],
	term: [ 'name' ],
};

/**
 * A core field's label, as WordPress's own screens name it.
 *
 * @param {string} entity `post`, `user` or `term`.
 * @param {string} name   The field.
 * @return {string} The label.
 */
export function coreLabel( entity, name ) {
	const labels = {
		post_title: __( 'Title', 'flux-importer' ),
		post_content: __( 'Content', 'flux-importer' ),
		post_excerpt: __( 'Excerpt', 'flux-importer' ),
		post_status: __( 'Status', 'flux-importer' ),
		post_date: __( 'Date', 'flux-importer' ),
		post_author: __( 'Author', 'flux-importer' ),
		post_parent: __( 'Parent', 'flux-importer' ),
		menu_order: __( 'Order', 'flux-importer' ),
		post_thumbnail: __( 'Featured image', 'flux-importer' ),
		user_login: __( 'Username', 'flux-importer' ),
		user_email: __( 'Email', 'flux-importer' ),
		user_pass: __( 'Password', 'flux-importer' ),
		display_name: __( 'Display name', 'flux-importer' ),
		first_name: __( 'First name', 'flux-importer' ),
		last_name: __( 'Last name', 'flux-importer' ),
		user_url: __( 'Website', 'flux-importer' ),
		role: __( 'Role', 'flux-importer' ),
		name: __( 'Name', 'flux-importer' ),
		parent: __( 'Parent', 'flux-importer' ),
	};
	if ( 'description' === name ) {
		return 'user' === entity
			? __( 'Biographical info', 'flux-importer' )
			: __( 'Description', 'flux-importer' );
	}
	return labels[ name ] ?? name;
}

/**
 * The row of the top-level `publishedAt` (template-format.md §11): a post's original published date,
 * which never schedules and carries over to EmDash. New templates map it in place of `post_date`.
 */
export const PUBLISHED_AT = 'publishedAt';

/**
 * The label of any row: the Key, the Slug, the Published date, a core field, a taxonomy, or a
 * custom field.
 *
 * @param {string} entity     The target's entity.
 * @param {string} row        The row id (`key`, `slug`, `publishedAt`, `field:<name>`,
 *                            `taxonomy:<name>`).
 * @param {Object} taxonomies Labels by taxonomy name.
 * @return {string} The label.
 */
export function rowLabel( entity, row, taxonomies = {} ) {
	if ( 'key' === row ) {
		return __( 'Key', 'flux-importer' );
	}
	if ( 'slug' === row ) {
		return __( 'Slug', 'flux-importer' );
	}
	if ( PUBLISHED_AT === row ) {
		return __( 'Published date', 'flux-importer' );
	}
	if ( row.startsWith( 'taxonomy:' ) ) {
		const name = row.slice( 9 );
		return taxonomies[ name ] ?? name;
	}
	const name = row.slice( 6 );
	if ( ( CORE[ entity ] ?? [] ).includes( name ) ) {
		return coreLabel( entity, name );
	}
	if ( name.startsWith( 'meta:' ) ) {
		return sprintf(
			/* translators: %s: a custom field's key. */
			__( 'Custom field %s', 'flux-importer' ),
			name.slice( 5 )
		);
	}
	if ( name.startsWith( 'acf:' ) ) {
		return sprintf(
			/* translators: %s: an Advanced Custom Fields field name. */
			__( 'ACF field %s', 'flux-importer' ),
			name.slice( 4 )
		);
	}
	return name;
}

/** The mapping types a field can take, in the order the type select lists them. */
const GENERAL = [ 'text', 'number', 'date', 'boolean', 'json', 'slug' ];
const CUSTOM = [
	'text',
	'number',
	'date',
	'boolean',
	'json',
	'multiSelect',
	'portableText',
	'image',
	'file',
];

/**
 * The mapping types a field accepts: the featured image takes only `image`; the content can be
 * text, Portable Text (sanitised HTML, plan P8) or a block layout; core fields hold no attachment.
 * A post's parent and custom fields can also link posts of the same type (`reference`, parity
 * slice 11).
 *
 * @param {string} entity The target's entity.
 * @param {string} name   The field (`post_title`, `meta:price`).
 * @return {string[]} The types.
 */
export function typesFor( entity, name ) {
	if ( 'post' === entity && 'post_thumbnail' === name ) {
		return [ 'image' ];
	}
	if ( 'post' === entity && 'post_content' === name ) {
		return [ 'text', 'portableText', 'blocks' ];
	}
	if ( 'post_date' === name ) {
		return [ 'date', 'text' ];
	}
	if ( 'post' === entity && 'post_parent' === name ) {
		return [ ...GENERAL, 'reference' ];
	}
	if ( ( CORE[ entity ] ?? [] ).includes( name ) ) {
		return GENERAL;
	}
	return 'post' === entity ? [ ...CUSTOM, 'reference' ] : CUSTOM;
}

/**
 * A mapping type's name in words.
 *
 * @param {string} type The type.
 * @return {string} The words.
 */
export function typeLabel( type ) {
	const labels = {
		text: __( 'Text', 'flux-importer' ),
		number: __( 'Number', 'flux-importer' ),
		date: __( 'Date', 'flux-importer' ),
		boolean: __( 'Yes or no', 'flux-importer' ),
		json: __( 'JSON', 'flux-importer' ),
		slug: __( 'Slug', 'flux-importer' ),
		multiSelect: __( 'Options', 'flux-importer' ),
		portableText: __( 'Rich text (HTML)', 'flux-importer' ),
		image: __( 'Image', 'flux-importer' ),
		file: __( 'File', 'flux-importer' ),
		blocks: __( 'Block layout', 'flux-importer' ),
		reference: __( 'Linked posts', 'flux-importer' ),
	};
	return labels[ type ] ?? type;
}

/**
 * The type a new mapping of a field starts with.
 *
 * @param {string} entity The target's entity.
 * @param {string} name   The field.
 * @return {string} The type.
 */
export function defaultType( entity, name ) {
	return typesFor( entity, name )[ 0 ];
}

/**
 * The fields name matching never fills (Ruling 58, as EmDash's suggester leaves reference fields out
 * with `reference_not_suggested`): each looks up an existing user, post or role, which a source
 * column of that name seldom holds, so a suggestion would fail every record.
 */
export const LOOKUPS = {
	post: [ 'post_author', 'post_parent' ],
	user: [ 'role' ],
};

/**
 * The lookups that link posts of the template's own post type with a `reference` mapping
 * (template-format.md §3). Name matching suggests them, as EmDash suggests a reference field, when
 * the source's provider says how its references match (`connectors.md` §2.8, `suggest.referenceMatch`).
 */
export const REFERENCES = { post: [ 'post_parent' ] };

/**
 * How the provider's references match: its `referenceMatch` when it is one, else null.
 *
 * @param {Object} [hints] The provider form's `suggest`.
 * @return {?string} `id`, `slug` or `key`.
 */
export function referenceMatchOf( hints ) {
	const match = hints?.referenceMatch;
	return [ 'id', 'slug', 'key' ].includes( match ) ? match : null;
}

/**
 * Whether name matching suggests a field as a reference with the provider's `referenceMatch`.
 *
 * @param {string} name    The field.
 * @param {Object} [hints] The provider form's `suggest`.
 * @return {boolean} Whether it does.
 */
export function isHintedReference( name, hints ) {
	return (
		null !== referenceMatchOf( hints ) &&
		Object.values( REFERENCES ).flat().includes( name )
	);
}

/**
 * Whether name matching or the AI may fill a field. The AI is never asked about a reference.
 *
 * @param {string} entity The target's entity.
 * @param {string} name   The field.
 * @return {boolean} Whether it may.
 */
export function suggestable( entity, name ) {
	return ! ( LOOKUPS[ entity ] ?? [] ).includes( name );
}

/**
 * The Map step's note on the fields that aren't suggested, or null when the entity has none.
 *
 * @param {string} entity  The target's entity.
 * @param {Object} [hints] The provider form's `suggest`: with a `referenceMatch`, a post's Parent is
 *                         suggested.
 * @return {?string} The note.
 */
export function lookupNote( entity, hints = {} ) {
	if ( 'post' === entity && null !== referenceMatchOf( hints ) ) {
		return __(
			'Author looks up existing users, so it isn’t suggested.',
			'flux-importer'
		);
	}
	if ( 'post' === entity ) {
		return __(
			'Author and Parent look up existing users and posts, so they aren’t suggested.',
			'flux-importer'
		);
	}
	if ( 'user' === entity ) {
		return __(
			'Role looks up an existing role, so it isn’t suggested.',
			'flux-importer'
		);
	}
	return null;
}

/** Names a source key is matched to, by row, after `normalise`. */
const NAMES = {
	key: [ 'id', 'sku', 'uuid', 'key', 'guid', 'code', 'externalid' ],
	slug: [ 'slug', 'handle', 'permalink' ],
	post_title: [ 'title', 'name', 'posttitle', 'heading', 'headline' ],
	post_content: [ 'content', 'body', 'html', 'text', 'postcontent' ],
	post_excerpt: [ 'excerpt', 'summary', 'postexcerpt' ],
	post_status: [ 'status', 'poststatus' ],
	// A bare `date` or `post_date` is a local time (D17): only UTC names lead to the Published date.
	post_date: [],
	// Only with the provider's `referenceMatch` (`isHintedReference`).
	post_parent: [ 'postparent', 'parent' ],
	publishedAt: [ 'dategmt', 'postdategmt', 'pubdate', 'publishedat' ],
	menu_order: [ 'order', 'menuorder', 'position' ],
	post_thumbnail: [
		'image',
		'thumbnail',
		'featuredimage',
		'photo',
		'picture',
	],
	user_login: [ 'username', 'login', 'userlogin', 'user' ],
	user_email: [ 'email', 'mail', 'emailaddress', 'useremail' ],
	user_pass: [ 'password', 'pass', 'userpass' ],
	display_name: [ 'displayname', 'name', 'fullname' ],
	first_name: [ 'firstname', 'givenname' ],
	last_name: [ 'lastname', 'surname', 'familyname' ],
	description: [ 'description', 'bio', 'biography' ],
	user_url: [ 'url', 'website', 'homepage', 'userurl' ],
	name: [ 'name', 'title', 'term', 'label' ],
	parent: [ 'parent' ],
};

/**
 * A name as matching reads it: lower case, letters and digits only.
 *
 * @param {string} name The name.
 * @return {string} The normalised name.
 */
export const normalise = ( name ) =>
	String( name )
		.toLowerCase()
		.replace( /[^a-z0-9]/g, '' );

/**
 * The names a row's source key may have: none for a lookup, unless the provider's hints make it a
 * reference (`isHintedReference`).
 *
 * @param {string} row      The row id.
 * @param {Object} taxonomy The taxonomy's `{slug, label}` for a taxonomy row.
 * @param {Object} [hints]  The provider form's `suggest`.
 * @return {string[]} Normalised names.
 */
export function namesFor( row, taxonomy = null, hints = {} ) {
	if ( row.startsWith( 'taxonomy:' ) ) {
		const slug = row.slice( 9 );
		const names = [ normalise( slug ), normalise( taxonomy?.label ?? '' ) ];
		if ( 'post_tag' === slug ) {
			names.push( 'tags', 'tag' );
		}
		if ( 'category' === slug ) {
			names.push( 'categories', 'category' );
		}
		return names.filter( Boolean );
	}
	const name = row.startsWith( 'field:' ) ? row.slice( 6 ) : row;
	if (
		Object.values( LOOKUPS ).flat().includes( name ) &&
		! isHintedReference( name, hints )
	) {
		return [];
	}
	return NAMES[ name ] ?? [ normalise( name ) ];
}

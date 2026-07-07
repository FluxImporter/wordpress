import { useId, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useTaxonomies } from '../../shared/useTaxonomies.js';

const ENTITY_CORE_FIELDS = {
	post: [
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_date',
		'post_author',
		'post_name',
	],
	user: [
		'user_login',
		'user_email',
		'user_pass',
		'user_url',
		'user_registered',
		'display_name',
	],
	term: [ 'term_name', 'term_slug', 'term_description' ],
};

const CORE_PREFIX = { post: 'post_', user: 'user_', term: 'term_' };
const META_PREFIX = 'meta_';
const TAX_PREFIX = 'tax_';

function parseValue( value, entityType ) {
	const corePrefix = CORE_PREFIX[ entityType ] ?? 'post_';
	if ( typeof value !== 'string' || value === '' ) {
		return { kind: 'core', core: '', metaKey: '', tax: '' };
	}
	if ( value.startsWith( TAX_PREFIX ) ) {
		return {
			kind: 'tax',
			core: '',
			metaKey: '',
			tax: value.slice( TAX_PREFIX.length ),
		};
	}
	if ( value.startsWith( META_PREFIX ) ) {
		return {
			kind: 'meta',
			core: '',
			metaKey: value.slice( META_PREFIX.length ),
			tax: '',
		};
	}
	if ( value.startsWith( corePrefix ) ) {
		return { kind: 'core', core: value, metaKey: '', tax: '' };
	}
	return { kind: 'core', core: '', metaKey: '', tax: '' };
}

export function DestinationFieldPicker( {
	value,
	onChange,
	entityType,
	// Part of the public interface (Task 10 passes it); useTaxonomies()
	// currently ignores post type and returns all public taxonomies
	// unfiltered.
	// eslint-disable-next-line no-unused-vars
	postType,
	id,
} ) {
	const kindId = useId();
	const coreId = useId();
	const metaId = useId();
	const taxId = useId();

	const parsed = useMemo(
		() => parseValue( value, entityType ),
		[ value, entityType ]
	);
	const [ kind, setKind ] = useState( parsed.kind );
	const [ metaKey, setMetaKey ] = useState( parsed.metaKey );

	const currentKind = kind ?? parsed.kind;
	const currentMetaKey =
		currentKind === 'meta' ? metaKey || parsed.metaKey : '';

	const coreFields = ENTITY_CORE_FIELDS[ entityType ] ?? [];
	const { taxonomies } = useTaxonomies();

	const emitCore = ( next ) => onChange( next );
	const emitMeta = ( next ) => onChange( next ? META_PREFIX + next : '' );
	const emitTax = ( next ) => onChange( next ? TAX_PREFIX + next : '' );

	return (
		<div className="flex flex-col gap-2 sm:flex-row">
			<div className="sm:w-40">
				<label
					htmlFor={ id ?? kindId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Kind', 'flux-importer' ) }
				</label>
				<select
					id={ id ?? kindId }
					value={ currentKind }
					onChange={ ( e ) => setKind( e.target.value ) }
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					<option value="core">
						{ __( 'Core', 'flux-importer' ) }
					</option>
					<option value="meta">
						{ __( 'Custom meta', 'flux-importer' ) }
					</option>
					{ entityType === 'post' && (
						<option value="tax">
							{ __( 'Taxonomy', 'flux-importer' ) }
						</option>
					) }
				</select>
			</div>

			{ currentKind === 'core' && (
				<div className="flex-1">
					<label
						htmlFor={ coreId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Core field', 'flux-importer' ) }
					</label>
					<select
						id={ coreId }
						value={ parsed.core }
						onChange={ ( e ) => emitCore( e.target.value ) }
						className="block w-full rounded border border-gray-300 px-3 py-2"
					>
						<option value="">
							{ __( '— select a core field —', 'flux-importer' ) }
						</option>
						{ coreFields.map( ( field ) => (
							<option key={ field } value={ field }>
								{ field }
							</option>
						) ) }
					</select>
				</div>
			) }

			{ currentKind === 'meta' && (
				<div className="flex-1">
					<label
						htmlFor={ metaId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Meta key', 'flux-importer' ) }
					</label>
					<input
						id={ metaId }
						type="text"
						value={ currentMetaKey }
						onChange={ ( e ) => {
							setMetaKey( e.target.value );
							emitMeta( e.target.value );
						} }
						placeholder={ __( 'e.g. sku', 'flux-importer' ) }
						className="block w-full rounded border border-gray-300 px-3 py-2"
					/>
				</div>
			) }

			{ currentKind === 'tax' && entityType === 'post' && (
				<div className="flex-1">
					<label
						htmlFor={ taxId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Taxonomy', 'flux-importer' ) }
					</label>
					<select
						id={ taxId }
						value={ parsed.tax }
						onChange={ ( e ) => emitTax( e.target.value ) }
						className="block w-full rounded border border-gray-300 px-3 py-2"
					>
						<option value="">
							{ __( '— select a taxonomy —', 'flux-importer' ) }
						</option>
						{ ( taxonomies ?? [] ).map( ( tax ) => (
							<option key={ tax.slug } value={ tax.slug }>
								{ tax.label }
							</option>
						) ) }
					</select>
				</div>
			) }
		</div>
	);
}

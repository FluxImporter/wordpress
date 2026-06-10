import { __ } from '@wordpress/i18n';
import { SelectableCard } from '../components/SelectableCard.jsx';
import { PostTypeSelector } from '../components/PostTypeSelector.jsx';
import { TaxonomySelector } from '../components/TaxonomySelector.jsx';

const DESTINATION_TYPES = [
	{
		id: 'post',
		title: __( 'Post', 'flux-importer' ),
		description: __(
			'Create or update posts (blog posts, pages, or any custom post type).',
			'flux-importer'
		),
	},
	{
		id: 'user',
		title: __( 'User', 'flux-importer' ),
		description: __( 'Create or update user accounts.', 'flux-importer' ),
	},
	{
		id: 'term',
		title: __( 'Term', 'flux-importer' ),
		description: __(
			'Create or update taxonomy terms (categories, tags, custom taxonomies).',
			'flux-importer'
		),
	},
];

export function DestinationStep( {
	destinationType,
	postType,
	taxonomy,
	onDestinationTypeChange,
	onPostTypeChange,
	onTaxonomyChange,
} ) {
	return (
		<div>
			<h2 className="mb-4 text-lg font-semibold">
				{ __( 'Set destination', 'flux-importer' ) }
			</h2>
			<div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
				{ DESTINATION_TYPES.map( ( type ) => (
					<SelectableCard
						key={ type.id }
						title={ type.title }
						description={ type.description }
						isSelected={ destinationType === type.id }
						onClick={ () => onDestinationTypeChange( type.id ) }
					/>
				) ) }
			</div>
			{ destinationType === 'post' && (
				<PostTypeSelector
					value={ postType }
					onChange={ onPostTypeChange }
				/>
			) }
			{ destinationType === 'term' && (
				<TaxonomySelector
					value={ taxonomy }
					onChange={ onTaxonomyChange }
				/>
			) }
		</div>
	);
}

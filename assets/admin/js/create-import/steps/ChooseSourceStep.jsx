import { __ } from '@wordpress/i18n';
import { SelectableCard } from '../components/SelectableCard.jsx';

const SOURCE_TYPES = [
	{
		id: 'api',
		title: __( 'API', 'flux-importer' ),
		description: __(
			'Pull records from an HTTP endpoint (REST or GraphQL).',
			'flux-importer'
		),
	},
	{
		id: 'file',
		title: __( 'File', 'flux-importer' ),
		description: __(
			'Upload a JSON, CSV, or XML file from your computer.',
			'flux-importer'
		),
	},
	{
		id: 'xml',
		title: __( 'XML', 'flux-importer' ),
		description: __(
			'Point at an XML feed and pick an XPath for records.',
			'flux-importer'
		),
	},
	{
		id: 'csv',
		title: __( 'CSV', 'flux-importer' ),
		description: __(
			'Point at a CSV file and choose its delimiter and header row.',
			'flux-importer'
		),
	},
];

export function ChooseSourceStep( { sourceConfig, onSelect } ) {
	return (
		<div>
			<h2 className="mb-4 text-lg font-semibold">
				{ __( 'Choose data source', 'flux-importer' ) }
			</h2>
			<div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
				{ SOURCE_TYPES.map( ( source ) => (
					<SelectableCard
						key={ source.id }
						title={ source.title }
						description={ source.description }
						isSelected={ sourceConfig.type === source.id }
						onClick={ () => onSelect( source.id ) }
					/>
				) ) }
			</div>
		</div>
	);
}

import { __ } from '@wordpress/i18n';

const ENTITY_LABELS = {
	post: () => __( 'Post', 'flux-importer' ),
	user: () => __( 'User', 'flux-importer' ),
	term: () => __( 'Term', 'flux-importer' ),
};

const SOURCE_LABELS = {
	api: () => __( 'API', 'flux-importer' ),
	file: () => __( 'File', 'flux-importer' ),
	xml: () => __( 'XML', 'flux-importer' ),
	csv: () => __( 'CSV', 'flux-importer' ),
};

const STATUS_CLASSES = {
	draft: 'bg-yellow-50 text-yellow-600',
	published: 'bg-green-50 text-green-600',
	archived: 'bg-blue-50 text-blue-600',
	error: 'bg-red-50 text-red-600',
};

export function formatEntityType( type ) {
	const label = ENTITY_LABELS[ type ];
	return label ? label() : type;
}

export function formatSourceType( type ) {
	const label = SOURCE_LABELS[ type ];
	return label ? label() : type;
}

export function getStatusChipClasses( status ) {
	return STATUS_CLASSES[ status ] || 'bg-gray-50 text-gray-600';
}

import { createRoot } from '@wordpress/element';
import { CreateImportPage } from './CreateImportPage.jsx';
import { readImporterId } from '../shared/readImporterId.js';
import '../../css/create-import.css';

// One bundle, two screens: the edit page serves this same script, so the mount
// point is what decides whether the wizard starts empty or loads a stored row.
const createRootEl = document.getElementById( 'flux-importer-create' );
if ( createRootEl ) {
	createRoot( createRootEl ).render( <CreateImportPage /> );
}

const editRootEl = document.getElementById( 'flux-importer-edit' );
if ( editRootEl ) {
	createRoot( editRootEl ).render(
		<CreateImportPage mode="edit" importerId={ readImporterId() } />
	);
}

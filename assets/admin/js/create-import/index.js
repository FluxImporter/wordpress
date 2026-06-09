import { createRoot } from '@wordpress/element';
import { CreateImportPage } from './CreateImportPage.jsx';
import '../../css/create-import.css';

const root = document.getElementById( 'flux-importer-create' );
if ( root ) {
	createRoot( root ).render( <CreateImportPage /> );
}

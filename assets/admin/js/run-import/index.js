import { createRoot } from '@wordpress/element';
import { RunImportPage } from './RunImportPage.jsx';
import '../../css/run-import.css';

const root = document.getElementById( 'flux-importer-run' );
if ( root ) {
	createRoot( root ).render( <RunImportPage /> );
}

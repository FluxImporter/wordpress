import { createRoot } from '@wordpress/element';
import { Home } from './home/Home.jsx';
import '../../css/imports.css';

// The Imports home. The New import wizard (`?view=new`) is its own bundle, `wizard.js`: AssetEnqueuer loads the one
// the page shows, so neither carries the other's code.
const root = document.getElementById( 'flux-importer-imports' );
if ( root ) {
	createRoot( root ).render( <Home /> );
}

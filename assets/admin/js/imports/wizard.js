import { createRoot } from '@wordpress/element';
import { Wizard } from './wizard/Wizard.jsx';
import '../../css/imports.css';

// The New import wizard, `admin.php?page=flux-importer&view=new` (ImportsPageController marks it). The Imports home
// is its own bundle, `home.js`.
const root = document.getElementById( 'flux-importer-imports' );
if ( root ) {
	createRoot( root ).render( <Wizard /> );
}

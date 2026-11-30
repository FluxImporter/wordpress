import { createRoot } from '@wordpress/element';
import { Home } from './home/Home.jsx';
import '../../css/imports.css';

const root = document.getElementById( 'flux-importer-imports' );
if ( root ) {
	createRoot( root ).render( <Home /> );
}

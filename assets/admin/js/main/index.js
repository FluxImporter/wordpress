import { createRoot } from '@wordpress/element';
import { MainPage } from './MainPage.jsx';
import '../../css/main.css';

const root = document.getElementById( 'flux-importer-main' );
if ( root ) {
	createRoot( root ).render( <MainPage /> );
}

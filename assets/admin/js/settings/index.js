import { createRoot } from '@wordpress/element';
import { SettingsPage } from './SettingsPage.jsx';
import '../../css/settings.css';

const root = document.getElementById( 'flux-importer-settings' );
if ( root ) {
	createRoot( root ).render( <SettingsPage /> );
}

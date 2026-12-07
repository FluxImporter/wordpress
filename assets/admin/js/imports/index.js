import { createRoot } from '@wordpress/element';
import { Home } from './home/Home.jsx';
import { Wizard } from './wizard/Wizard.jsx';
import '../../css/imports.css';

// One screen, two views: `?view=new` is the New import wizard (ImportsPageController marks it).
const root = document.getElementById( 'flux-importer-imports' );
if ( root ) {
	createRoot( root ).render(
		'new' === root.dataset.view ? <Wizard /> : <Home />
	);
}

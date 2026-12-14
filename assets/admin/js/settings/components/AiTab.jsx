import {
	ExternalLink,
	Notice,
	Panel,
	PanelBody,
	PanelRow,
	TextareaControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';

/**
 * AI tab. The AI features (mapping suggestions and Detect with AI) use WordPress's AI Client, with the provider the
 * site connects under Settings → Connectors (WordPress 7.0 and later); the plugin keeps no key of its own. Below
 * WordPress 7.0 the features are off and the tab says so.
 *
 * @param {Object}   props                 Props.
 * @param {Object}   props.draft           Draft values nested by section.
 * @param {Object}   [props.ai]            `{ available, reason, message }` from the server.
 * @param {string}   [props.connectorsUrl] The Settings → Connectors screen.
 * @param {Object}   props.fieldErrors     Dotted key => server error code.
 * @param {Function} props.onChange        `( section, name, value )`.
 */
export function AiTab( { draft, ai, connectorsUrl, fieldErrors, onChange } ) {
	const values = draft?.ai || {};
	const status = ai || {
		available: false,
		reason: 'unsupported',
		message: null,
	};
	const unsupported = 'unsupported' === status.reason;

	let notice;
	if ( status.available ) {
		notice = (
			<Notice status="success" isDismissible={ false }>
				{ __(
					'An AI provider is connected to WordPress. AI suggestions use it.',
					'flux-importer'
				) }
			</Notice>
		);
	} else {
		notice = (
			<Notice
				status={ unsupported ? 'info' : 'warning' }
				isDismissible={ false }
			>
				{ status.message ||
					__(
						'AI suggestions need WordPress 7.0 or later.',
						'flux-importer'
					) }
				{ 'no_provider' === status.reason && connectorsUrl && (
					<>
						{ ' ' }
						<ExternalLink href={ connectorsUrl }>
							{ __( 'Open Connectors', 'flux-importer' ) }
						</ExternalLink>
					</>
				) }
			</Notice>
		);
	}

	return (
		<Panel>
			<PanelBody title={ __( 'AI', 'flux-importer' ) } initialOpen>
				<p className="description">
					{ __(
						'Mapping suggestions and Detect with AI use the AI provider connected to WordPress under Settings → Connectors. When you use them, sample records from your source are sent to that provider.',
						'flux-importer'
					) }
				</p>
				{ notice }
			</PanelBody>
			{ ! unsupported && (
				<PanelBody
					title={ __( 'Instructions', 'flux-importer' ) }
					initialOpen
				>
					<PanelRow>
						<TextareaControl
							label={ __( 'Instructions', 'flux-importer' ) }
							value={ values.instructions || '' }
							rows={ 4 }
							help={ __(
								'Used by Detect with AI only — for example which fields identify a record. Mapping suggestions don’t use them. Detect waits up to 90 seconds for an answer.',
								'flux-importer'
							) }
							onChange={ ( value ) =>
								onChange( 'ai', 'instructions', value )
							}
						/>
					</PanelRow>
					<FieldError code={ fieldErrors[ 'ai.instructions' ] } />
				</PanelBody>
			) }
		</Panel>
	);
}

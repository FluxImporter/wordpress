import {
	Button,
	Notice,
	Panel,
	PanelBody,
	PanelRow,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useAiProviders } from '../../shared/useAiProviders.js';
import { useTestAiConnection } from '../../shared/useTestAiConnection.js';
import { FieldError } from './FieldError.jsx';
import { SecretField } from './SecretField.jsx';

const FALLBACK_PROVIDERS = [
	{ id: 'openai', label: 'OpenAI', default_model: 'gpt-4o-mini', models: [] },
	{
		id: 'anthropic',
		label: 'Anthropic',
		default_model: 'claude-opus-5-5',
		models: [],
	},
];

/**
 * AI tab: provider, key, model, instructions, and a connection test.
 *
 * The key never shows what is stored; "Test connection" sends the draft's provider
 * and model and the key only if the user typed one, so the server falls back to
 * the stored key otherwise.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {string[]} props.locked      Dotted keys defined by wp-config constants.
 * @param {Object}   props.secrets     Dotted secret key => whether a value is saved.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function AiTab( { draft, locked, secrets, fieldErrors, onChange } ) {
	const ai = draft?.ai || {};
	const { providers } = useAiProviders();
	const connection = useTestAiConnection();
	const datalistId = useId();

	const list = providers.length > 0 ? providers : FALLBACK_PROVIDERS;
	const selected = list.find( ( p ) => p.id === ai.provider ) || null;
	const keyLocked = locked.includes( 'ai.api_key' );
	const options = [
		{ label: __( 'None (AI off)', 'flux-importer' ), value: '' },
		...list.map( ( p ) => ( { label: p.label, value: p.id } ) ),
	];

	let modelHelp = __( 'Choose a provider first.', 'flux-importer' );
	if ( selected ) {
		modelHelp = sprintf(
			/* translators: %s: the provider's default model id. */
			__( 'Leave empty to use %s.', 'flux-importer' ),
			selected.default_model
		);
	}

	const runTest = () => {
		const payload = { provider: ai.provider || '', model: ai.model || '' };
		if ( 'string' === typeof ai.api_key && '' !== ai.api_key ) {
			payload.api_key = ai.api_key;
		}
		connection.test( payload );
	};

	return (
		<Panel>
			<PanelBody title={ __( 'Provider', 'flux-importer' ) } initialOpen>
				<p className="description">
					{ __(
						'When you use AI features, sample records from your source are sent to the provider you choose.',
						'flux-importer'
					) }
				</p>
				<PanelRow>
					<SelectControl
						label={ __( 'Provider', 'flux-importer' ) }
						value={ ai.provider || '' }
						options={ options }
						onChange={ ( value ) => {
							onChange( 'ai', 'provider', value );
							if ( value !== ( ai.provider || '' ) ) {
								onChange( 'ai', 'model', '' );
							}
						} }
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'ai.provider' ] } />
				<SecretField
					label={ __( 'API key', 'flux-importer' ) }
					value={ ai.api_key }
					isSet={ Boolean( secrets[ 'ai.api_key' ] ) }
					disabled={ keyLocked }
					lockedHelp={ __(
						'Defined in wp-config.php.',
						'flux-importer'
					) }
					savedText={ __( 'An API key is saved.', 'flux-importer' ) }
					noneText={ __( 'No API key saved.', 'flux-importer' ) }
					pendingClearText={ __(
						'The saved API key will be removed when you save.',
						'flux-importer'
					) }
					clearLabel={ __( 'Clear saved API key', 'flux-importer' ) }
					placeholder={ __(
						'Enter a new key to replace the saved one',
						'flux-importer'
					) }
					onChange={ ( value ) => onChange( 'ai', 'api_key', value ) }
				/>
				<FieldError code={ fieldErrors[ 'ai.api_key' ] } />
				<PanelRow>
					<TextControl
						label={ __( 'Model', 'flux-importer' ) }
						value={ ai.model || '' }
						list={ datalistId }
						help={ modelHelp }
						onChange={ ( value ) =>
							onChange( 'ai', 'model', value )
						}
					/>
					<datalist id={ datalistId }>
						{ ( selected?.models || [] ).map( ( id ) => (
							<option key={ id } value={ id } />
						) ) }
					</datalist>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'ai.model' ] } />
				<PanelRow>
					<Button
						variant="secondary"
						isBusy={ connection.isTesting }
						disabled={ ! ai.provider || connection.isTesting }
						onClick={ runTest }
					>
						{ __( 'Test connection', 'flux-importer' ) }
					</Button>
				</PanelRow>
				{ connection.result && (
					<Notice
						status={
							connection.result.model_listed
								? 'success'
								: 'warning'
						}
						onDismiss={ connection.reset }
					>
						{ sprintf(
							/* translators: %d: number of models the provider reports. */
							__(
								'Connected. %d models available.',
								'flux-importer'
							),
							connection.result.models_count
						) }
						{ ! connection.result.model_listed &&
							' ' +
								sprintf(
									/* translators: %s: model id. */
									__(
										'The model "%s" is not in the provider\'s list.',
										'flux-importer'
									),
									connection.result.model
								) }
					</Notice>
				) }
				{ connection.error && (
					<Notice status="error" onDismiss={ connection.reset }>
						{ connection.error.message ||
							__(
								'Could not reach the provider.',
								'flux-importer'
							) }
					</Notice>
				) }
			</PanelBody>
			<PanelBody
				title={ __( 'Instructions', 'flux-importer' ) }
				initialOpen
			>
				<PanelRow>
					<TextareaControl
						label={ __( 'Instructions', 'flux-importer' ) }
						value={ ai.instructions || '' }
						rows={ 4 }
						help={ __(
							'Used by Detect with AI only — for example which fields identify a record. Mapping suggestions don’t use them. Detect waits up to 90 seconds for an answer; on a host that stops requests sooner, choose a faster model.',
							'flux-importer'
						) }
						onChange={ ( value ) =>
							onChange( 'ai', 'instructions', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'ai.instructions' ] } />
			</PanelBody>
		</Panel>
	);
}

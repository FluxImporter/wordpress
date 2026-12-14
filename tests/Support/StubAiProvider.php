<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Providers\AbstractProvider;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * A provider for WordPress 7.0's AI Client that answers on this machine: the WordPress suite and the browser walk
 * register it in the AI Client's registry, so a prompt goes through core's real builder and model choice without a
 * network call. It has one text model, `flux-stub-model`.
 *
 * `$configured` says whether it counts as connected (off by default). `$answer` writes the reply from the prompt's
 * messages and the model's config; it returns the text, or `[text, finish reason]`. `$requests` keeps what each call
 * was given.
 */
final class StubAiProvider extends AbstractProvider
{
    public const ID = 'flux-stub';
    public const MODEL = 'flux-stub-model';

    public static bool $configured = false;

    /** @var (Closure(list<Message>, ModelConfig): (string|array{0: string, 1: string}))|null */
    public static ?Closure $answer = null;

    /** @var list<array{system: ?string, user: string, schema: ?array<string, mixed>, mime: ?string, maxTokens: ?int}> */
    public static array $requests = [];

    /**
     * Registers the provider with the AI Client, once. Only on WordPress 7.0 or later.
     */
    public static function register(): void
    {
        $registry = AiClient::defaultRegistry();
        if (! $registry->hasProvider(self::class)) {
            $registry->registerProvider(self::class);
        }
    }

    public static function reset(): void
    {
        self::$configured = false;
        self::$answer = null;
        self::$requests = [];
    }

    protected static function createProviderMetadata(): ProviderMetadata
    {
        return new ProviderMetadata(self::ID, 'Flux stub', ProviderTypeEnum::server());
    }

    protected static function createProviderAvailability(): ProviderAvailabilityInterface
    {
        return new class implements ProviderAvailabilityInterface {
            public function isConfigured(): bool
            {
                return StubAiProvider::$configured;
            }
        };
    }

    protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface
    {
        return new class implements ModelMetadataDirectoryInterface {
            public function listModelMetadata(): array
            {
                return [StubAiProvider::modelMetadata()];
            }

            public function hasModelMetadata(string $modelId): bool
            {
                return StubAiProvider::MODEL === $modelId;
            }

            public function getModelMetadata(string $modelId): ModelMetadata
            {
                return StubAiProvider::modelMetadata();
            }
        };
    }

    public static function modelMetadata(): ModelMetadata
    {
        $options = array_map(
            static fn (OptionEnum $option): SupportedOption => new SupportedOption($option),
            OptionEnum::cases(),
        );

        return new ModelMetadata(self::MODEL, 'Flux stub model', [CapabilityEnum::textGeneration()], $options);
    }

    protected static function createModel(ModelMetadata $modelMetadata, ProviderMetadata $providerMetadata): ModelInterface
    {
        return new class ($modelMetadata, $providerMetadata) implements ModelInterface, TextGenerationModelInterface {
            private ModelConfig $config;

            public function __construct(private ModelMetadata $model, private ProviderMetadata $provider)
            {
                $this->config = new ModelConfig();
            }

            public function metadata(): ModelMetadata
            {
                return $this->model;
            }

            public function providerMetadata(): ProviderMetadata
            {
                return $this->provider;
            }

            public function setConfig(ModelConfig $config): void
            {
                $this->config = $config;
            }

            public function getConfig(): ModelConfig
            {
                return $this->config;
            }

            public function generateTextResult(array $prompt): GenerativeAiResult
            {
                $user = '';
                foreach ($prompt as $message) {
                    foreach ($message->getParts() as $part) {
                        $user .= (string) $part->getText();
                    }
                }
                StubAiProvider::$requests[] = [
                    'system'    => $this->config->getSystemInstruction(),
                    'user'      => $user,
                    'schema'    => $this->config->getOutputSchema(),
                    'mime'      => $this->config->getOutputMimeType(),
                    'maxTokens' => $this->config->getMaxTokens(),
                ];
                $answer = null === StubAiProvider::$answer ? '{}' : (StubAiProvider::$answer)($prompt, $this->config);
                [$text, $finish] = is_array($answer) ? $answer : [$answer, FinishReasonEnum::STOP];

                return new GenerativeAiResult(
                    'stub-' . count(StubAiProvider::$requests),
                    [new Candidate(new ModelMessage([new MessagePart($text)]), FinishReasonEnum::from($finish))],
                    new TokenUsage(500, 120, 620),
                    $this->provider,
                    $this->model,
                );
            }
        };
    }
}

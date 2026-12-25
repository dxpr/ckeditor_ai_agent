<?php

namespace Drupal\ckeditor_ai_agent\Controller;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Exception\AiQuotaException;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\StreamedChatMessageIteratorInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proxies CKEditor AI Agent requests through the Drupal ai module.
 *
 * @phpstan-consistent-constructor
 */
class AiChatController extends ControllerBase {

  /**
   * Backend response keys forwarded to the browser, streamed or not.
   */
  private const FORWARDED_METADATA_KEYS = ['id', 'object', 'created', 'model', 'original_model', 'usage'];

  private const ALLOWED_ROLES = ['system', 'user', 'assistant'];

  private const DXPR_MODELS = ['kavya-m1', 'kavya-m1-eu', 'kavya-m1-fast'];

  /**
   * A rejected key, no credit, a limit, a refusal and an outage.
   */
  private const FORWARDED_STATUSES = [401, 402, 429, 451, 503];

  /**
   * The logger service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * The AI provider manager.
   *
   * @var \Drupal\ai\AiProviderPluginManager
   */
  protected AiProviderPluginManager $aiProviderManager;

  /**
   * Constructs the controller.
   *
   * @param \Drupal\ai\AiProviderPluginManager $ai_provider_manager
   *   AI Provider manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   Logger factory.
   * @param object|null $ownKeys
   *   The service ai_provider_dxpr.own_keys, which plans, researches and
   *   writes with the provider of the site. NULL without that module.
   */
  public function __construct(
    AiProviderPluginManager $ai_provider_manager,
    LoggerChannelFactoryInterface $logger_factory,
    protected ?object $ownKeys = NULL,
  ) {
    $this->aiProviderManager = $ai_provider_manager;
    $this->logger = $logger_factory->get('ckeditor_ai_agent');
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ai.provider'),
      $container->get('logger.factory'),
      $container->get('ai_provider_dxpr.own_keys', ContainerInterface::NULL_ON_INVALID_REFERENCE),
    );
  }

  /**
   * Handles AI chat requests from CKEditor AI Agent frontend.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\StreamedResponse|\Symfony\Component\HttpFoundation\Response
   *   The AI response, streamed as SSE or as a regular response.
   */
  public function chat(Request $request): StreamedResponse|Response {
    $data = json_decode($request->getContent());

    if (!$data || empty($data->messages) || !is_array($data->messages)) {
      return new Response('Invalid request: messages required', Response::HTTP_BAD_REQUEST);
    }

    $chat_messages = $this->readMessages($data->messages);
    if (!$chat_messages) {
      return new Response('Invalid request: invalid message format', Response::HTTP_BAD_REQUEST);
    }
    $input = new ChatInput($chat_messages);
    $is_streamed = !isset($data->stream) || !empty($data->stream);
    $input->setStreamedOutput($is_streamed);

    try {
      $output = $this->ownKeys?->target('chat')
        ? $this->ownKeys->chat($input, $this->readOptions($data), ['ckeditor_ai_agent'])
        : $this->askProvider($input, $data);
      if (!$output) {
        $this->logger->error('No default AI chat provider configured.');
        return new Response(
          json_encode(['error' => ['message' => 'No AI provider configured. Visit /admin/config/ai/settings to set a default chat provider.']]),
          Response::HTTP_SERVICE_UNAVAILABLE,
          ['Content-Type' => 'application/json']
        );
      }
      $response = $output->getNormalized();

      if ($is_streamed && $response instanceof StreamedChatMessageIteratorInterface) {
        return $this->stream($response);
      }
      else {
        $content = $response->getText();
        $body = [
          'choices' => [
            [
              'message' => [
                'role' => 'assistant',
                'content' => $content,
              ],
            ],
          ],
        ];
        $body = $this->forwardMetadata($body, $output->getRawOutput());
        return new Response(json_encode($body), 200, ['Content-Type' => 'application/json']);
      }
    }
    catch (\Exception $e) {
      $this->logger->error('AI chat request failed: @message', ['@message' => $e->getMessage()]);
      $error = $this->describeError($e);
      return new Response(json_encode(['error' => $error]), $error['status'], ['Content-Type' => 'application/json']);
    }
  }

  /**
   * Asks the DXPR cloud, or the default provider as it is.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput|null
   *   The answer, or NULL when no provider is set up.
   */
  private function askProvider(ChatInput $input, object $data): ?ChatOutput {
    $default = $this->aiProviderManager->getDefaultProviderForOperationType('chat');
    $provider_id = $default['provider_id'] ?? '';
    $model = $default['model_id'] ?? '';
    if ($this->ownKeys && $provider_id !== 'dxpr') {
      // The DXPR provider is set to overrule the default, or there is none.
      $provider_id = 'dxpr';
      $model = '';
    }
    if (!$provider_id || !$this->aiProviderManager->hasDefinition($provider_id)) {
      return NULL;
    }
    $provider = $this->aiProviderManager->createInstance($provider_id);
    if (!$provider->isUsable('chat')) {
      return NULL;
    }
    if ($provider_id === 'dxpr') {
      $model = $this->chooseDxprModel($data, $model);
      $provider->setConfiguration($this->readOptions($data));
    }
    return $provider->chat($input, $model, ['ckeditor_ai_agent']);
  }

  /**
   * The DXPR model: the one the editor asks for, unless it is not allowed.
   */
  private function chooseDxprModel(object $data, string $default): string {
    $settings = $this->config('ai_provider_dxpr.settings');
    $default = $default ?: (string) $settings->get('ai_model');
    if (!isset($data->model) || !is_string($data->model) || !preg_match('~^[a-zA-Z0-9._:/-]+$~', $data->model)) {
      return $default;
    }
    $allowed = $settings->get('allowed_models') ?: self::DXPR_MODELS;
    $is_restricted = in_array($data->model, self::DXPR_MODELS, TRUE) && !in_array($data->model, $allowed, TRUE);
    return $is_restricted && $default ? $default : $data->model;
  }

  /**
   * Tells the browser what went wrong, without the details of the service.
   *
   * @return array{status: int, message: string}
   *   The HTTP status and a message.
   */
  private function describeError(\Throwable $e): array {
    $status = match (TRUE) {
      $e instanceof AiQuotaException => Response::HTTP_PAYMENT_REQUIRED,
      $e instanceof AiRateLimitException => Response::HTTP_TOO_MANY_REQUESTS,
      in_array($e->getCode(), self::FORWARDED_STATUSES, TRUE) => $e->getCode(),
      default => Response::HTTP_INTERNAL_SERVER_ERROR,
    };
    return ['status' => $status, 'message' => 'The request could not be completed.'];
  }

  /**
   * Reads the messages of the conversation.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatMessage[]
   *   The messages, or an empty array when one of them is not valid.
   */
  private function readMessages(array $messages): array {
    $chat_messages = [];
    foreach ($messages as $message) {
      if (!isset($message->role, $message->content)
        || !is_string($message->role)
        || !is_string($message->content)
        || !in_array($message->role, self::ALLOWED_ROLES, TRUE)) {
        return [];
      }
      $chat_messages[] = new ChatMessage($message->role, $message->content);
    }
    return $chat_messages;
  }

  /**
   * Reads the options that the DXPR cloud understands.
   */
  private function readOptions(object $data): array {
    $config = [];
    $config['jsonrpc'] = FALSE;

    if (isset($data->prediction) && is_object($data->prediction)) {
      $config['prediction'] = (array) $data->prediction;
    }
    if (isset($data->providers) && is_array($data->providers)) {
      $config['providers'] = array_filter($data->providers, 'is_string');
    }
    $string_fields = [
      'allowed_html_tags',
      'allowed_html_classes',
      'allowed_html_styles',
      'allowed_html_attributes',
    ];
    foreach ($string_fields as $field) {
      if (isset($data->$field) && is_string($data->$field)) {
        $config[$field] = $data->$field;
      }
    }
    $bool_fields = [
      'allows_all_html_classes',
      'allows_all_html_styles',
      'allows_all_html_attributes',
    ];
    foreach ($bool_fields as $field) {
      if (isset($data->$field) && $data->$field === TRUE) {
        $config[$field] = TRUE;
      }
    }
    if (isset($data->web_search) && $data->web_search === FALSE) {
      $config['web_search'] = FALSE;
    }
    if (isset($data->response_format) && is_object($data->response_format)) {
      $config['response_format'] = (array) $data->response_format;
    }

    return $config;
  }

  /**
   * Sends the answer to the browser as server-sent events.
   */
  private function stream(StreamedChatMessageIteratorInterface $response): StreamedResponse {
    return new StreamedResponse(function () use ($response) {
      // The AI module buffers text, so a short reply arrives in a final
      // flush with no raw data. Fall back to the last raw data seen.
      $last_raw = NULL;
      try {
        foreach ($response as $message) {
          $raw = $message->getRaw();
          if (isset($raw['method'])) {
            // A status, a notice or a sign of life.
            $this->send($raw);
            continue;
          }
          if (is_array($raw)) {
            $last_raw = $raw;
          }
          $text = $message->getText();
          if ($text !== '') {
            $this->send($this->forwardMetadata(['choices' => [['delta' => ['content' => $text]]]], $last_raw));
          }
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('AI chat request broke off: @message', ['@message' => $e->getMessage()]);
        $this->send(['error' => $this->describeError($e)]);
      }
      $this->send('[DONE]');
    }, 200, [
      'Cache-Control' => 'no-cache, must-revalidate',
      'Content-Type' => 'text/event-stream',
      'X-Accel-Buffering' => 'no',
    ]);
  }

  /**
   * Sends one server-sent event.
   */
  private function send(array|string $data): void {
    echo 'data: ' . (is_string($data) ? $data : json_encode($data)) . "\n\n";
    if (ob_get_level() > 0) {
      ob_flush();
    }
    flush();
  }

  /**
   * Adds the forwarded metadata keys from the raw backend data to a body.
   *
   * @param array $body
   *   The response body or stream chunk.
   * @param mixed $raw
   *   The raw backend data.
   *
   * @return array
   *   The body with the metadata added.
   */
  protected function forwardMetadata(array $body, mixed $raw): array {
    if (is_array($raw)) {
      foreach (self::FORWARDED_METADATA_KEYS as $key) {
        if (isset($raw[$key])) {
          $body[$key] = $raw[$key];
        }
      }
    }
    return $body;
  }

}

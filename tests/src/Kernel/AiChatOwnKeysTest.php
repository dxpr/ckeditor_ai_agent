<?php

namespace Drupal\Tests\ckeditor_ai_agent\Kernel;

use Drupal\ai\Exception\AiQuotaException;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\StreamedChatMessage;
use Drupal\ai\OperationType\Chat\StreamedChatMessageIterator;
use Drupal\ckeditor_ai_agent\Controller\AiChatController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the chat proxy with another provider than DXPR.
 *
 * @group ckeditor_ai_agent
 */
#[RunTestsInSeparateProcesses]
class AiChatOwnKeysTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'key', 'system', 'user'];

  /**
   * The editor gets the text, what is not text, and why it stopped.
   */
  public function testStream(): void {
    $status = ['method' => 'agent/status', 'params' => ['status' => 'Planning']];
    $response = $this->ask(function () use ($status) {
      yield new StreamedChatMessage('assistant', '', [], NULL, $status);
      yield new StreamedChatMessage('assistant', 'Hello ', [], NULL, ['model' => 'm']);
      throw new AiQuotaException('Account 123 has no credit', 402);
    });

    $sent = '';
    ob_start(function (string $output) use (&$sent) {
      $sent .= $output;
      return '';
    }, 1);
    $response->sendContent();
    ob_end_clean();

    $events = array_map(
      fn (string $event) => json_decode(substr($event, 6), TRUE),
      explode("\n\n", trim($sent)),
    );
    $this->assertSame($status, $events[0]);
    $this->assertSame('Hello ', $events[1]['choices'][0]['delta']['content']);
    $this->assertSame('m', $events[1]['model']);
    $this->assertSame(402, $events[2]['error']['status']);
    $this->assertStringNotContainsString('123', $sent);
    $this->assertStringEndsWith("data: [DONE]\n\n", $sent);
  }

  /**
   * A failure before the first word has its own HTTP status.
   */
  public function testStatus(): void {
    $failures = [
      401 => new AiResponseErrorException('Wrong key', 401),
      402 => new AiQuotaException('No credit'),
      451 => new AiResponseErrorException('Declined', 451),
      429 => new AiRateLimitException('Too fast'),
      503 => new AiResponseErrorException('Outage', 503),
      500 => new AiResponseErrorException('Something else', 404),
    ];
    foreach ($failures as $status => $failure) {
      $this->assertSame($status, $this->ask($failure)->getStatusCode());
    }
  }

  /**
   * Without a provider, the editor hears where to set one.
   */
  public function testNoProvider(): void {
    $response = $this->ask(NULL);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertStringContainsString('/admin/config/ai/settings', json_decode($response->getContent())->error->message);
  }

  /**
   * Asks the proxy for a text.
   *
   * @param \Closure|\Exception|null $answer
   *   The messages of the provider, its failure, or NULL without a provider.
   */
  private function ask(\Closure|\Exception|null $answer): Response {
    $own_keys = new class($answer) {

      public function __construct(private readonly \Closure|\Exception|null $answer) {}

      /**
       * The provider of the site.
       */
      public function target(): ?array {
        return $this->answer ? ['provider_id' => 'other'] : NULL;
      }

      /**
       * The answer of the provider.
       */
      public function chat(): ChatOutput {
        if ($this->answer instanceof \Exception) {
          throw $this->answer;
        }
        $messages = new class(($this->answer)()) extends StreamedChatMessageIterator {

          /**
           * {@inheritdoc}
           */
          public function getIterator(): \Generator {
            yield from $this->iterator;
          }

          /**
           * {@inheritdoc}
           */
          public function doIterate(): \Generator {
            yield from $this->iterator;
          }

        };
        return new ChatOutput($messages, [], []);
      }

    };
    $controller = new AiChatController(
      $this->container->get('ai.provider'),
      $this->container->get('logger.factory'),
      $own_keys,
    );
    return $controller->chat(Request::create('/chat', 'POST', content: json_encode([
      'messages' => [['role' => 'user', 'content' => 'Hi']],
    ])));
  }

}

<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters;

use Carbon\Carbon;
use Flarum\Forum\Branding\Branding;
use Flarum\Foundation\Config;
use Flarum\Foundation\ErrorHandling\LogReporter;
use Flarum\Foundation\ErrorHandling\Reporter;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Webhooks\Listener\TriggerListener;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use Psr\Http\Message\ResponseInterface;
use Throwable;

abstract class Adapter
{
    /**
     * Adapter name.
     *
     * @var string|null
     */
    public const NAME = null;

    /**
     * @var Client Guzzle HTTP client.
     */
    protected Client $client;

    /**
     * Exception class to use on request errors.
     */
    protected ?string $exception = null;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        // On the client, for adapters that use it without request().
        $this->client = new Client($this->timeouts() + resolve(Client::class)->getConfig());
    }

    /**
     * Sends the message, and stores the error if that fails.
     *
     * @throws DeliveryException when it may succeed later
     */
    public function handle(Webhook $webhook, Response $response): void
    {
        try {
            $this->send($webhook->url, $response);
        } catch (Throwable $e) {
            $this->handleFailure($webhook, $response, $e);

            return;
        }

        TriggerListener::debug(get_class($response->event).": webhook $webhook->id --> sent");

        if (isset($webhook->error)) {
            $this->storeError($webhook, null);
        }
    }

    /**
     * @throws DeliveryException
     */
    protected function handleFailure(Webhook $webhook, Response $response, Throwable $e): void
    {
        $answer = $e instanceof RequestException ? $e->getResponse() : null;
        $status = $answer?->getStatusCode();
        // Without an answer, it's the connection that failed or timed out.
        $retry = $answer ? $status === 429 || $status >= 500 : $e instanceof TransferException;

        if ($answer) {
            // Guzzle's own message has part of the answer, which may end halfway through the URL.
            $e = $this->exception
                ? new $this->exception($answer, $webhook->url)
                : new DeliveryException("HTTP $status – {$answer->getReasonPhrase()}");
        }

        $handled = $this->exception && $e instanceof $this->exception;
        $error = $webhook->hideUrl($handled ? (string) $e : $e->getMessage());

        resolve('log')->error(sprintf(
            '[fof/webhooks] %s: %s > webhook %s, delivery %s: %s%s',
            static::NAME,
            get_class($response->event),
            $webhook->id,
            $response->deliveryId,
            $error,
            $answer || $handled || $e instanceof TransferException ? '' : "\n".$webhook->hideUrl($e->getTraceAsString())
        ));

        $this->storeError($webhook, $error);

        $failure = DeliveryException::hidingUrl($e, $webhook, $this->retryAfter($answer?->getHeaderLine('Retry-After') ?? ''));

        // A job that fails for good is reported by core.
        if (!$handled && !$retry) {
            $this->report($failure);
        }

        if ($retry) {
            throw $failure;
        }
    }

    /**
     * @param string $header A number of seconds, or a date
     */
    protected function retryAfter(string $header): int
    {
        return max(0, ctype_digit($header) ? (int) $header : (int) strtotime($header) - Carbon::now()->getTimestamp());
    }

    /**
     * Not being able to store it mustn't look like a failed delivery, which would be repeated.
     */
    protected function storeError(Webhook $webhook, ?string $error): void
    {
        try {
            $webhook->error = $error;
            $webhook->save();
        } catch (Throwable $e) {
            resolve('log')->error("[fof/webhooks] webhook $webhook->id: ".$webhook->hideUrl($e->getMessage()));
        }
    }

    /**
     * Sends a message through the webhook.
     *
     * @param string   $url
     * @param Response $response
     *
     * @throws RequestException
     */
    abstract public function send(string $url, Response $response): void;

    /**
     * @param Response $response
     *
     * @return array
     */
    abstract public function toArray(Response $response): array;

    /**
     * @param string $url
     *
     * @return bool
     */
    abstract public static function isValidURL(string $url): bool;

    /**
     * Whether a valid URL is one the service gives out. Messages are sent to others too, but the admin panel has a warning.
     */
    public static function isExpectedURL(string $url): bool
    {
        return true;
    }

    protected static function hasSchemeAndHost(string $url, string ...$schemes): bool
    {
        $parts = parse_url($url) ?: [];

        return in_array(strtolower($parts['scheme'] ?? ''), $schemes, true) && ($parts['host'] ?? '') !== '';
    }

    /**
     * @param string $url
     * @param array  $json
     *
     * @throws GuzzleException
     *
     * @return ResponseInterface
     */
    protected function request(string $url, array $json): ResponseInterface
    {
        return $this->post($url, $this->encode($json));
    }

    /**
     * Sends JSON that is already encoded, byte for byte.
     *
     * @param array<string, string> $headers
     *
     * @throws GuzzleException
     */
    protected function post(string $url, string $body, array $headers = []): ResponseInterface
    {
        $response = $this->client->request('POST', $url, [
            'body'            => $body,
            'headers'         => ['Content-Type' => 'application/json'] + $headers,
            'allow_redirects' => false,
        ]);

        // Guzzle throws for 4xx and 5xx itself.
        if (intdiv($response->getStatusCode(), 100) !== 2) {
            throw new RequestException('Unexpected status '.$response->getStatusCode(), new Request('POST', $url), $response);
        }

        return $response;
    }

    protected function encode(array $json): string
    {
        // Broken characters, from another extension for example, mustn't stop the message.
        return json_encode($json, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{connect_timeout: float, timeout: float} In seconds
     */
    protected function timeouts(): array
    {
        // Members wait for the answer on the sync queue.
        [$connect, $total] = resolve(Queue::class) instanceof SyncQueue ? [2, 5] : [5, 15];
        $config = resolve(Config::class)['webhooks'] ?? [];
        // Queue workers stop a job after 60 seconds by default.
        $limit = fn (string $name, int $default) => is_numeric($config[$name] ?? null) && $config[$name] > 0 ? min((float) $config[$name], 45) : $default;

        return ['connect_timeout' => $limit('connect_timeout', $connect), 'timeout' => $limit('timeout', $total)];
    }

    /**
     * @return null|string
     */
    protected function getAvatarUrl(): ?string
    {
        $branding = resolve(Branding::class);

        return $branding->faviconUrl() ?? $branding->logoUrl();
    }

    protected function label(string $name): string
    {
        return resolve('translator')->trans("fof-webhooks.adapters.labels.$name");
    }

    /**
     * Get the title of the webhook, used for e.g. Discord webhook username.
     * Defaults to the forum title. Can be modified by the webhook.
     *
     * @param Response $response
     *
     * @return string
     */
    protected function getTitle(Response $response): string
    {
        $webhookTitle = trim($response->getWebhookName() ?? '');

        return $webhookTitle ?: $this->settings->get('forum_title');
    }

    /**
     * To error trackers such as Sentry, for what isn't the receiver's answer. The log has it already.
     */
    protected function report(DeliveryException $e): void
    {
        /** @var Reporter[] $reporters */
        $reporters = Container::getInstance()->tagged(Reporter::class);

        foreach ($reporters as $reporter) {
            if (!$reporter instanceof LogReporter) {
                $reporter->report($e);
            }
        }
    }
}

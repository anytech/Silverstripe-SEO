<?php

namespace Anytech\SEO\AIOptimize\Providers;

use RuntimeException;
use SilverStripe\Core\Environment;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Base for AI providers. Concrete providers implement chat() (optionally with a
 * JSON schema for structured output) and searchAndGround() (web-grounded search
 * for competitor analysis). Behaviour comes from SiteConfig; the API key comes
 * from the environment variable each provider names via envKeyName().
 */
abstract class AbstractAIProvider {
    protected string $model;
    protected string $apiKey;
    protected float $temperature;
    protected int $maxTokens;
    protected int $rateLimitDelay;
    protected int $requestTimeout;
    protected int $retryAttempts;
    protected int $retryBaseDelay;
    protected int $maxSearchUses;

    public function __construct(SiteConfig $config) {
        $this->model = (string)$config->AIModel;
        $this->temperature = (float)$config->AITemperature;
        $this->maxTokens = (int)$config->AIMaxTokens ?: 8192;
        $this->rateLimitDelay = (int)$config->AIRateLimitDelay;
        $this->requestTimeout = (int)$config->AIRequestTimeout ?: 60;
        $this->retryAttempts = (int)$config->AIRetryAttempts ?: 4;
        $this->retryBaseDelay = (int)$config->AIRetryBaseDelay ?: 300;
        $this->maxSearchUses = (int)$config->AIMaxSearchUses ?: 3;

        $envKey = $this->envKeyName();
        $this->apiKey = (string)Environment::getEnv($envKey);
        if (!$this->apiKey) {
            throw new RuntimeException("AI API key is not set in the {$envKey} environment variable.");
        }
    }

    /**
     * Name of the environment variable holding this provider's API key.
     */
    abstract protected function envKeyName(): string;

    /**
     * The provider selected in SiteConfig, configured and ready.
     */
    public static function current(): self {
        $config = SiteConfig::current_site_config();
        $provider = (string)$config->AIProvider ?: 'gemini';

        return match ($provider) {
            'openai' => new OpenAIProvider($config),
            'anthropic' => new AnthropicProvider($config),
            default => new GeminiProvider($config),
        };
    }

    /**
     * Provider key plus model, e.g. "gemini / gemini-2.0-flash", for task logs.
     */
    public function describe(): string {
        $short = substr(static::class, strrpos(static::class, '\\') + 1);
        return strtolower(preg_replace('/Provider$/', '', $short)) . ' / ' . $this->model;
    }

    /**
     * Send a prompt. With a JSON schema, returns the decoded structured object;
     * otherwise returns the text response.
     *
     * @return array<string,mixed>|string
     */
    abstract public function chat(string $systemPrompt, string $userPrompt, ?array $jsonSchema = null): array|string;

    /**
     * Run a web-grounded search and return a summary, the top source pages, and
     * the actual search queries the model issued. When $country is set, results
     * are focused on that market.
     *
     * @return array{summary:string,sources:array<int,array{url:string,title:string}>,queries:array<int,string>}
     */
    abstract public function searchAndGround(string $query, int $maxResults = 3, ?string $country = null, ?string $instructions = null): array;

    /**
     * Send a raw prompt with web search enabled and return the model's answer,
     * any source pages, and the search queries it ran. Unlike searchAndGround(),
     * the prompt is sent verbatim.
     *
     * @return array{content:string,sources:array<int,array{url:string,title:string}>,queries:array<int,string>}
     */
    abstract public function groundedChat(string $prompt): array;

    /**
     * POST JSON with bounded exponential-backoff retries on transient failures.
     *
     * @param array<int,string> $headers
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    protected function postJson(string $url, array $headers, array $payload): array {
        $maxAttempts = max(1, $this->retryAttempts);
        $baseDelayMs = $this->retryBaseDelay;
        $response = null;
        $httpCode = 0;
        $curlErr = null;
        $retryAfter = 0;

        // Product names/descriptions from Lightspeed carry stray non-UTF-8 bytes; without
        // substitution json_encode returns false, curl sends an empty body, and the API
        // reads that as a request with no contents (HTTP 400).
        $body = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($body === false) {
            throw new RuntimeException('AI request could not be encoded: ' . json_last_error_msg());
        }

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            // Pace every call; a record fires several (web search + content request).
            $this->rateLimit();

            $retryAfter = 0;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->requestTimeout,
                CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter) {
                    if (stripos($line, 'retry-after:') === 0) {
                        $retryAfter = (int)trim(substr($line, strlen('retry-after:')));
                    }
                    return strlen($line);
                },
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_errno($ch) ? curl_error($ch) : null;

            if ($httpCode === 200 && !$curlErr) {
                break;
            }

            $retryable = $curlErr || $httpCode === 429 || ($httpCode >= 500 && $httpCode < 600);
            if (!$retryable || $attempt === $maxAttempts) {
                break;
            }

            // Honour server Retry-After on 429/503 (capped); the window can outlast our backoff.
            if ($retryAfter > 0) {
                sleep(min($retryAfter, $this->requestTimeout));
            } else {
                usleep((int)round(($baseDelayMs * (2 ** ($attempt - 1))) + 100) * 1000);
            }
        }

        if ($httpCode !== 200) {
            $decoded = json_decode((string)$response, true);
            $message = $decoded['error']['message'] ?? $curlErr ?? substr((string)$response, 0, 300);
            throw new RuntimeException("AI request failed (HTTP {$httpCode}): {$message}");
        }

        $decoded = json_decode((string)$response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('AI returned invalid JSON.');
        }
        return $decoded;
    }

    /**
     * Honour the configured pause between successive API calls.
     */
    public function rateLimit(): void {
        if ($this->rateLimitDelay > 0) {
            sleep($this->rateLimitDelay);
        }
    }
}

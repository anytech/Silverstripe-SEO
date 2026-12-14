<?php

namespace Anytech\SEO\AIOptimize\Providers;

use RuntimeException;

/**
 * Google Gemini. chat() uses generateContent (function-calling for structured
 * output); searchAndGround() uses Grounding with Google Search (Agent Search)
 * to retrieve the top organic sources for a query.
 */
class GeminiProvider extends AbstractAIProvider {
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';

    protected function envKeyName(): string {
        return 'GEMINI_KEY';
    }

    public function chat(string $systemPrompt, string $userPrompt, ?array $jsonSchema = null): array|string {
        $payload = [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => trim($systemPrompt . "\n\n" . $userPrompt)]],
            ]],
            'generationConfig' => [
                'temperature' => $this->temperature,
                'maxOutputTokens' => $this->maxTokens,
            ],
        ];

        if ($jsonSchema) {
            $payload['tools'] = [['functionDeclarations' => [$this->toGeminiFunction($jsonSchema)]]];
            $payload['toolConfig'] = [
                'functionCallingConfig' => [
                    'mode' => 'ANY',
                    'allowedFunctionNames' => [$jsonSchema['name']],
                ],
            ];
        }

        $decoded = $this->postJson($this->url('generateContent'), [], $payload);
        $parts = $decoded['candidates'][0]['content']['parts'] ?? [];

        if ($jsonSchema) {
            foreach ($parts as $part) {
                if (isset($part['functionCall']['args'])) {
                    return $part['functionCall']['args'];
                }
            }
            throw new RuntimeException('Gemini did not return structured output.');
        }

        foreach ($parts as $part) {
            if (isset($part['text'])) {
                return $part['text'];
            }
        }
        return '';
    }

    public function searchAndGround(string $query, int $maxResults = 3, ?string $country = null, ?string $instructions = null): array {
        $scope = $country ? " in {$country}" : '';
        $focus = ($instructions !== null && trim($instructions) !== '')
            ? trim($instructions)
            : 'their main topics, subtopics, heading structure, and approximate depth. Note common themes and any gaps.';
        $prompt = "Search Google for \"{$query}\"{$scope} and summarise what the top ranking pages cover: "
            . $focus . ' '
            . ($country ? "Focus on pages and competitors relevant to customers in {$country}. " : '')
            . 'Introduce each competitor with its name as a bold heading, and put its full page URL '
            . 'on its own line directly under the heading.';

        $result = $this->groundedChat($prompt);

        return [
            'summary' => $result['content'],
            'sources' => array_slice($result['sources'], 0, $maxResults),
            'queries' => $result['queries'],
        ];
    }

    public function groundedChat(string $prompt): array {
        $payload = [
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'tools' => [['googleSearch' => (object)[]]],
            'generationConfig' => [
                'temperature' => $this->temperature,
                'maxOutputTokens' => $this->maxTokens,
            ],
        ];

        $decoded = $this->postJson($this->url('generateContent'), [], $payload);
        $candidate = $decoded['candidates'][0] ?? [];

        $content = '';
        foreach ($candidate['content']['parts'] ?? [] as $part) {
            $content .= $part['text'] ?? '';
        }

        $sources = [];
        foreach ($candidate['groundingMetadata']['groundingChunks'] ?? [] as $chunk) {
            if (!isset($chunk['web']['uri'])) {
                continue;
            }
            $sources[] = [
                'url' => $this->resolveSourceUrl($chunk['web']['uri']),
                'title' => $chunk['web']['title'] ?? '',
            ];
        }

        $queries = $candidate['groundingMetadata']['webSearchQueries'] ?? [];

        return ['content' => trim($content), 'sources' => $sources, 'queries' => $queries];
    }

    /**
     * Gemini grounding returns a vertexaisearch.cloud.google.com redirect for each
     * source rather than the page itself - an opaque, expiring URL that reads as
     * broken. Follow it once to recover the real destination; return '' when it
     * can't be resolved so the caller can fall back to the source title.
     */
    private function resolveSourceUrl(string $url): string {
        if (!str_contains($url, 'grounding-api-redirect')) {
            return $url;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_USERAGENT => 'Mozilla/5.0',
        ]);
        curl_exec($ch);
        $resolved = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);

        return str_contains($resolved, 'grounding-api-redirect') ? '' : $resolved;
    }

    private function url(string $method): string {
        return self::ENDPOINT . rawurlencode($this->model) . ':' . $method . '?key=' . urlencode($this->apiKey);
    }

    /**
     * Convert a generic JSON schema to a Gemini functionDeclaration (uppercased types).
     *
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    private function toGeminiFunction(array $schema): array {
        $params = $schema['parameters'] ?? ['type' => 'object', 'properties' => []];
        return [
            'name' => $schema['name'] ?? 'result',
            'description' => $schema['description'] ?? '',
            'parameters' => $this->toGeminiSchema($params),
        ];
    }

    /**
     * Recursively convert a JSON-schema node to Gemini's shape: uppercased types,
     * with nested object properties and array items preserved. Gemini rejects an
     * ARRAY whose items are missing or an OBJECT with no properties, so a flat
     * type+description copy breaks any schema deeper than one level.
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private function toGeminiSchema(array $node): array {
        $type = strtoupper($node['type'] ?? 'STRING');
        $out = ['type' => $type];

        if (isset($node['description'])) {
            $out['description'] = $node['description'];
        }
        if (isset($node['enum'])) {
            $out['enum'] = $node['enum'];
        }

        if ($type === 'OBJECT') {
            $out['properties'] = [];
            foreach ($node['properties'] ?? [] as $name => $prop) {
                $out['properties'][$name] = $this->toGeminiSchema($prop);
            }
            if (!empty($node['required'])) {
                $out['required'] = $node['required'];
            }
        }

        if ($type === 'ARRAY') {
            $out['items'] = $this->toGeminiSchema($node['items'] ?? ['type' => 'string']);
        }

        return $out;
    }
}

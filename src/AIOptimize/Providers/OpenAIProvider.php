<?php

namespace Anytech\SEO\AIOptimize\Providers;

use RuntimeException;

/**
 * OpenAI. chat() uses Chat Completions (json_schema structured output);
 * searchAndGround() uses the Responses API web_search tool.
 */
class OpenAIProvider extends AbstractAIProvider {
    private const CHAT_ENDPOINT = 'https://api.openai.com/v1/chat/completions';
    private const RESPONSES_ENDPOINT = 'https://api.openai.com/v1/responses';

    protected function envKeyName(): string {
        return 'OPENAI_KEY';
    }

    public function chat(string $systemPrompt, string $userPrompt, ?array $jsonSchema = null): array|string {
        $payload = [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'temperature' => $this->temperature,
            'max_tokens' => $this->maxTokens,
        ];

        if ($jsonSchema) {
            $params = $jsonSchema['parameters'] ?? ['type' => 'object', 'properties' => []];
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => $jsonSchema['name'] ?? 'result',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => $params['properties'] ?? [],
                        'required' => $params['required'] ?? array_keys($params['properties'] ?? []),
                        'additionalProperties' => false,
                    ],
                ],
            ];
        }

        $decoded = $this->postJson(self::CHAT_ENDPOINT, $this->authHeader(), $payload);
        $content = $decoded['choices'][0]['message']['content'] ?? '';

        if ($jsonSchema) {
            $parsed = json_decode((string)$content, true);
            if (!is_array($parsed)) {
                throw new RuntimeException('OpenAI did not return valid structured output.');
            }
            return $parsed;
        }
        return (string)$content;
    }

    public function searchAndGround(string $query, int $maxResults = 3, ?string $country = null, ?string $instructions = null): array {
        $scope = $country ? " in {$country}" : '';
        $focus = ($instructions !== null && trim($instructions) !== '')
            ? trim($instructions)
            : 'main topics, subtopics, heading structure, depth, and any gaps.';
        $result = $this->groundedChat(
            "Search the web for \"{$query}\"{$scope} and summarise what the top ranking pages cover: "
                . $focus
                . ($country ? " Focus on pages and competitors relevant to customers in {$country}." : '')
                . ' Introduce each competitor with its name as a bold heading, and put its full page URL '
                . 'on its own line directly under the heading.'
        );

        return [
            'summary' => $result['content'],
            'sources' => array_slice($result['sources'], 0, $maxResults),
            'queries' => $result['queries'],
        ];
    }

    public function groundedChat(string $prompt): array {
        $payload = [
            'model' => $this->model,
            'tools' => [['type' => 'web_search']],
            'input' => $prompt,
        ];

        $decoded = $this->postJson(self::RESPONSES_ENDPOINT, $this->authHeader(), $payload);

        $content = '';
        $sources = [];
        $queries = [];
        foreach ($decoded['output'] ?? [] as $item) {
            if (($item['type'] ?? '') === 'web_search_call' && isset($item['action']['query'])) {
                $queries[$item['action']['query']] = $item['action']['query'];
            }
            foreach ($item['content'] ?? [] as $part) {
                $content .= $part['text'] ?? '';
                foreach ($part['annotations'] ?? [] as $annotation) {
                    if (($annotation['type'] ?? '') === 'url_citation' && isset($annotation['url'])) {
                        $sources[$annotation['url']] = [
                            'url' => $annotation['url'],
                            'title' => $annotation['title'] ?? '',
                        ];
                    }
                }
            }
        }

        return ['content' => trim($content), 'sources' => array_values($sources), 'queries' => array_values($queries)];
    }

    /**
     * @return array<int,string>
     */
    private function authHeader(): array {
        return ['Authorization: Bearer ' . $this->apiKey];
    }
}

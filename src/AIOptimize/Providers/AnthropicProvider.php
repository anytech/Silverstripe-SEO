<?php

namespace Anytech\SEO\AIOptimize\Providers;

use RuntimeException;

/**
 * Anthropic Claude. chat() uses the Messages API (forced tool use for
 * structured output); searchAndGround() uses the web_search tool.
 */
class AnthropicProvider extends AbstractAIProvider {
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    protected function envKeyName(): string {
        return 'ANTHROPIC_KEY';
    }

    public function chat(string $systemPrompt, string $userPrompt, ?array $jsonSchema = null): array|string {
        $payload = [
            'model' => $this->model,
            'max_tokens' => $this->maxTokens,
            'temperature' => $this->temperature,
            'system' => $systemPrompt,
            'messages' => [['role' => 'user', 'content' => $userPrompt]],
        ];

        if ($jsonSchema) {
            $params = $jsonSchema['parameters'] ?? ['type' => 'object', 'properties' => []];
            $payload['tools'] = [[
                'name' => $jsonSchema['name'] ?? 'result',
                'description' => $jsonSchema['description'] ?? 'Return the structured result.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => $params['properties'] ?? [],
                    'required' => $params['required'] ?? array_keys($params['properties'] ?? []),
                ],
            ]];
            $payload['tool_choice'] = ['type' => 'tool', 'name' => $jsonSchema['name'] ?? 'result'];
        }

        $decoded = $this->postJson(self::ENDPOINT, $this->authHeaders(), $payload);

        if ($jsonSchema) {
            foreach ($decoded['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'tool_use' && isset($block['input'])) {
                    return $block['input'];
                }
            }
            throw new RuntimeException('Anthropic did not return structured output.');
        }

        $text = '';
        foreach ($decoded['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        return $text;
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
            'max_tokens' => $this->maxTokens,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'tools' => [[
                'type' => 'web_search_20250305',
                'name' => 'web_search',
                'max_uses' => $this->maxSearchUses,
            ]],
        ];

        $decoded = $this->postJson(self::ENDPOINT, $this->authHeaders(), $payload);

        $content = '';
        $sources = [];
        $queries = [];
        foreach ($decoded['content'] ?? [] as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'text') {
                $content .= $block['text'];
            }
            if ($type === 'server_tool_use' && ($block['name'] ?? '') === 'web_search' && isset($block['input']['query'])) {
                $queries[$block['input']['query']] = $block['input']['query'];
            }
            if ($type === 'web_search_tool_result') {
                foreach ($block['content'] ?? [] as $result) {
                    if (isset($result['url'])) {
                        $sources[$result['url']] = [
                            'url' => $result['url'],
                            'title' => $result['title'] ?? '',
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
    private function authHeaders(): array {
        return [
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: 2023-06-01',
        ];
    }
}

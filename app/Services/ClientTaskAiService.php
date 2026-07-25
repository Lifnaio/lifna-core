<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ClientTaskAiService
{
    public function configured(): bool
    {
        return filled(config('lifna.ai.openai_api_key'));
    }

    public function buildPrompt(Agency $agency): string
    {
        /** @var Collection<int, Site> $sites */
        $sites = $agency->sites()
            ->with('environments:id,site_id,name,slug,type,branch,url,status')
            ->get();

        $clientSiteLines = $sites
            ->sortBy('name')
            ->map(function (Site $site): string {
                /** @var Collection<int, Environment> $siteEnvironments */
                $siteEnvironments = $site->environments()
                    ->orderBy('name')
                    ->get(['id', 'site_id', 'name', 'type', 'status', 'url']);
                $environmentLines = [];

                foreach ($siteEnvironments as $environment) {
                    if ($environment instanceof Environment) {
                        $environmentLines[] = sprintf(
                            '%s %s (%s): %s',
                            $environment->name,
                            $environment->type,
                            $environment->status,
                            $environment->url,
                        );
                    }
                }

                $environments = implode('; ', $environmentLines);

                return sprintf(
                    '- %s: %s, billing %s, live URL %s%s',
                    $site->name,
                    $site->status,
                    str_replace('_', ' ', $site->billing_status),
                    $site->main_url,
                    $environments !== '' && $environments !== '0' ? ", environments: {$environments}" : '',
                );
            })
            ->implode("\n");

        return implode("\n", [
            "You are helping {$agency->name} turn client Drupal website work into clear tasks.",
            '',
            'Create a practical client task list from the site context below. Group tasks by Urgent, This week, and Later.',
            'For each task include: title, owner (Agency or Client), client-friendly description, acceptance criteria, and any questions to ask before starting.',
            '',
            'Keep the language plain and useful for non-technical clients.',
            'Highlight maintenance, security updates, content checks, domain/DNS follow-up, billing/admin housekeeping, launch readiness, and anything that would reduce risk.',
            '',
            'Client sites:',
            $clientSiteLines !== ''
                ? $clientSiteLines
                : '- No client sites have been added yet. Ask me for the client name, site URL, current goal, deadline, and known issues before creating tasks.',
            '',
            'Return the result as a Markdown table followed by a short client email summary.',
        ]);
    }

    public function generateTasks(Agency $agency): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('OpenAI is not configured.');
        }

        try {
            $apiKey = config('lifna.ai.openai_api_key');
            $baseUrl = config('lifna.ai.openai_base_url');
            $model = config('lifna.ai.client_task_model');

            $response = Http::timeout(45)
                ->acceptJson()
                ->withToken(is_string($apiKey) ? $apiKey : '')
                ->post(rtrim(is_string($baseUrl) ? $baseUrl : 'https://api.openai.com/v1', '/') . '/responses', [
                    'model' => is_string($model) ? $model : 'gpt-5.6-terra',
                    'reasoning' => ['effort' => 'low'],
                    'max_output_tokens' => 1800,
                    'input' => [
                        [
                            'role' => 'system',
                            'content' => [
                                [
                                    'type' => 'input_text',
                                    'text' => 'You create concise, client-ready task lists for agencies managing Drupal websites.',
                                ],
                            ],
                        ],
                        [
                            'role' => 'user',
                            'content' => [
                                [
                                    'type' => 'input_text',
                                    'text' => $this->buildPrompt($agency),
                                ],
                            ],
                        ],
                    ],
                ])
                ->throw()
                ->json();
        } catch (ConnectionException|RequestException $e) {
            throw new RuntimeException('The AI task generator is unavailable right now.', $e->getCode(), previous: $e);
        }

        if (! is_array($response)) {
            throw new RuntimeException('The AI task generator returned an invalid response.');
        }

        /** @var array<string, mixed> $response */
        $text = $this->extractOutputText($response);

        if ($text === '') {
            throw new RuntimeException('The AI task generator returned an empty response.');
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function extractOutputText(array $response): string
    {
        if (is_string($response['output_text'] ?? null)) {
            return trim($response['output_text']);
        }

        $parts = [];
        $output = $response['output'] ?? [];
        if (! is_iterable($output)) {
            return '';
        }

        foreach ($output as $item) {
            if (! is_array($item)) {
                continue;
            }

            $contentItems = $item['content'] ?? [];
            if (! is_iterable($contentItems)) {
                continue;
            }

            foreach ($contentItems as $content) {
                if (! is_array($content)) {
                    continue;
                }

                if (is_string($content['text'] ?? null)) {
                    $parts[] = $content['text'];
                } elseif (is_string($content['output_text'] ?? null)) {
                    $parts[] = $content['output_text'];
                }
            }
        }

        return trim(implode("\n", $parts));
    }
}

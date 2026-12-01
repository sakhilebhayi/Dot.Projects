<?php

namespace App\Services;

use App\Models\AiPlanLog;
use App\Models\Project;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiProjectPlannerService
{
    private string $apiKey;

    private string $model;

    public function __construct()
    {
        $this->apiKey = config('services.anthropic.api_key', '');
        $this->model = config('services.anthropic.model', 'claude-sonnet-5-5');
    }

    public function isConfigured(): bool
    {
        return ! empty($this->apiKey);
    }

    /**
     * Generate a project plan (milestones + tasks) from a description.
     * Returns ['milestones' => [['title', 'description', 'tasks' => [['title', 'priority']]]]]
     * or null on failure.
     *
     * @return array<string, mixed>|null
     */
    public function generatePlan(Project $project, int $userId): ?array
    {
        // No key, no AI plan. The example plan is offered to the user as an example (see
        // examplePlan()); it is never returned here as if the AI had proposed it.
        if (! $this->isConfigured()) {
            return null;
        }

        $prompt = $this->buildPrompt($project);

        // The Messages API authenticates with x-api-key and needs anthropic-version; a Bearer token is refused (EA-4, F-02).
        // A network failure or timeout is an unanswered request, never a 500 after the project was saved.
        try {
            $response = Http::withHeaders(['x-api-key' => $this->apiKey, 'anthropic-version' => '2023-06-01'])
                ->acceptJson()
                ->timeout(30)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $this->model,
                    'max_tokens' => 1500,
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                ]);
        } catch (\Throwable $e) {
            Log::error('AiProjectPlanner request failed', ['error' => $e::class]);

            return null;
        }

        if (! $response->successful()) {
            Log::error('AiProjectPlanner API error', ['status' => $response->status()]);

            return null;
        }

        $text = $response->json('content.0.text', '');
        $plan = $this->parsePlan($text);

        AiPlanLog::create([
            'project_id' => $project->id,
            'user_id' => $userId,
            'prompt' => $prompt,
            'response' => $text,
            'tokens_used' => $response->json('usage.output_tokens'),
        ]);

        return $plan;
    }

    private function buildPrompt(Project $project): string
    {
        return <<<PROMPT
You are a project planning assistant. Generate a structured project plan for the following project.

Project: {$project->name}
Description: {$project->description}

Return a JSON object with this exact structure:
{
  "milestones": [
    {
      "title": "Milestone title",
      "description": "Brief description",
      "tasks": [
        {"title": "Task title", "priority": "medium"}
      ]
    }
  ]
}

Create 3-5 milestones with 3-6 tasks each. Priority must be one of: low, medium, high, urgent.
Return only the JSON object, no other text.
PROMPT;
    }

    /** @return array<string, mixed>|null */
    private function parsePlan(string $text): ?array
    {
        $json = trim($text);
        // Strip markdown code block if present
        if (str_starts_with($json, '```')) {
            $json = preg_replace('/^```[a-z]*\n?/', '', $json);
            $json = preg_replace('/\n?```$/', '', $json);
        }

        $data = json_decode(trim($json ?? ''), true);
        if (! is_array($data) || ! isset($data['milestones']) || ! is_array($data['milestones'])) {
            return null;
        }

        return self::normalise($data);
    }

    /**
     * Keeps only what can be saved: milestones and tasks with a title, titles cut to the column length, at most 12
     * milestones of at most 30 tasks (EA-4, F-02). A model's answer is never trusted to fit the schema.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public static function normalise(array $data): ?array
    {
        $text = fn ($v, int $max) => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        $milestones = [];
        foreach (array_slice($data['milestones'] ?? [], 0, 12) as $ms) {
            if (! is_array($ms) || ($title = $text($ms['title'] ?? null, 255)) === null) {
                continue;
            }
            $tasks = [];
            foreach (array_slice(is_array($ms['tasks'] ?? null) ? $ms['tasks'] : [], 0, 30) as $t) {
                if (is_array($t) && ($taskTitle = $text($t['title'] ?? null, 255)) !== null) {
                    $tasks[] = ['title' => $taskTitle, 'priority' => is_string($t['priority'] ?? null) ? $t['priority'] : 'medium'];
                }
            }
            $milestones[] = ['title' => $title, 'description' => $text($ms['description'] ?? null, 2000), 'tasks' => $tasks];
        }

        return $milestones === [] ? null : ['milestones' => $milestones];
    }

    /**
     * A generic example plan, for businesses where AI planning is not set up. The caller must
     * present it as an example: every milestone description says so.
     *
     * @return array<string, mixed>
     */
    public function examplePlan(Project $project): array
    {
        return [
            'milestones' => [
                [
                    'title' => 'Discovery & Planning',
                    'description' => 'Example plan, not tailored to this project: define scope, requirements and architecture.',
                    'tasks' => [
                        ['title' => 'Gather requirements', 'priority' => 'high'],
                        ['title' => 'Define technical architecture', 'priority' => 'high'],
                        ['title' => 'Create project timeline', 'priority' => 'medium'],
                    ],
                ],
                [
                    'title' => 'Core Development',
                    'description' => 'Example plan, not tailored to this project: build the main features of '.$project->name.'.',
                    'tasks' => [
                        ['title' => 'Set up development environment', 'priority' => 'high'],
                        ['title' => 'Implement core functionality', 'priority' => 'high'],
                        ['title' => 'Write unit tests', 'priority' => 'medium'],
                    ],
                ],
                [
                    'title' => 'Testing & Launch',
                    'description' => 'Example plan, not tailored to this project: testing, fixes and go-live.',
                    'tasks' => [
                        ['title' => 'Conduct QA testing', 'priority' => 'high'],
                        ['title' => 'Fix identified bugs', 'priority' => 'urgent'],
                        ['title' => 'Deploy to production', 'priority' => 'high'],
                    ],
                ],
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The tools offered for one conversation (visitors get only the guest-safe ones) and their
 * execution. A tool error never reaches the model as a stack trace: it becomes
 * `{error: "unavailable"}` and is logged with the tool name only.
 */
final readonly class ToolRegistry
{
    /**
     * @var list<class-string<AssistantTool>>
     */
    public const array TOOLS = [
        GetMyAccountTool::class,
        GetDashboardSummaryTool::class,
        ListMyCompetitionsTool::class,
        ListMyParticipationsTool::class,
        ListMyNotificationsTool::class,
        GetPlansTool::class,
    ];

    public function __construct(private Container $container) {}

    /**
     * @return array<string, AssistantTool>
     */
    public function available(AssistantContext $context): array
    {
        $tools = [];

        foreach (self::TOOLS as $class) {
            /** @var AssistantTool $tool */
            $tool = $this->container->make($class);

            if ($context->signedIn() || $tool->forGuests()) {
                $tools[$tool->name()] = $tool;
            }
        }

        return $tools;
    }

    /**
     * Chat-completions `tools` definitions.
     *
     * @param  array<string, AssistantTool>  $tools
     * @return list<array<string, mixed>>
     */
    public static function definitions(array $tools): array
    {
        return array_values(array_map(static fn (AssistantTool $tool): array => [
            'type' => 'function',
            'function' => [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'parameters' => $tool->parameters(),
            ],
        ], $tools));
    }

    /**
     * @param  array<string, AssistantTool>  $tools
     * @return array<string, mixed>
     */
    public function run(array $tools, string $name, string $arguments, AssistantContext $context): array
    {
        $tool = $tools[$name] ?? null;

        if ($tool === null) {
            return ['error' => 'unknown_tool'];
        }

        $decoded = json_decode($arguments === '' ? '{}' : $arguments, true);

        try {
            return $tool->run(is_array($decoded) ? $decoded : [], $context);
        } catch (Throwable $e) {
            Log::warning('assistant.tool_failed', ['tool' => $name, 'exception' => $e::class]);

            return ['error' => 'unavailable'];
        }
    }
}

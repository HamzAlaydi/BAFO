<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Assistant module configuration: config('bafo.assistant.*')
|--------------------------------------------------------------------------
|
| «مساعد بافو», the in-product help assistant (customers and visitors). It is separate from the
| enterprise request-a-quote assistant (bafo.ai.*, Billing module).
|
| driver: mantle (an open model on Amazon Bedrock Mantle, OpenAI-compatible chat completions,
| signed with the default AWS credential chain: the ECS task role), fake (tests), or disabled.
|
*/

return [
    'driver' => (string) env('BAFO_ASSISTANT_DRIVER', 'disabled'),

    'mantle' => [
        'region' => (string) env('BAFO_ASSISTANT_REGION', env('BAFO_AI_BEDROCK_REGION', 'eu-central-1')),
        'model' => (string) env('BAFO_ASSISTANT_MODEL', 'qwen.qwen3-235b-a22b-2507'),
        'timeout_seconds' => (float) env('BAFO_ASSISTANT_TIMEOUT', 40),
        'connect_timeout_seconds' => 5,
    ],

    // One answer: at most this many model calls (tool rounds included), tools per round, output
    // tokens per call, and seconds in all (CloudFront answers 504 after 60 s).
    'max_rounds' => 5,
    'max_tool_calls' => 4,
    'max_tokens' => 1200,
    'deadline_seconds' => (float) env('BAFO_ASSISTANT_DEADLINE', 45),

    // Answers in progress across the API (each holds a php-fpm worker while the model thinks):
    // beyond this the endpoint answers 503 at once, so the assistant never starves the rest of the
    // API (live bidding included).
    'max_in_flight' => (int) env('BAFO_ASSISTANT_MAX_IN_FLIGHT', 4),
    'temperature' => 0.3,

    // What the browser may send: its own message and the visible transcript (text only).
    'max_message_length' => 1500,
    'max_history' => 12,
    'max_history_message_length' => 3000,

    // Each message may cost several model calls: per user (signed in) or per IP (visitor).
    'per_minute' => (int) env('BAFO_ASSISTANT_PER_MINUTE', 8),
    'per_day' => (int) env('BAFO_ASSISTANT_PER_DAY', 100),
    // All visitors together (spend cap; signed-in customers are not affected).
    'visitors_per_minute' => (int) env('BAFO_ASSISTANT_VISITORS_PER_MINUTE', 60),
    'visitors_per_day' => (int) env('BAFO_ASSISTANT_VISITORS_PER_DAY', 2000),
];

<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| AI features: config('bafo.ai.*')
|--------------------------------------------------------------------------
|
| «مساعد بافو» on /enterprise (the enterprise request-a-quote assistant, Billing). Drivers:
|
|   anthropic  the Claude API through the official PHP SDK (anthropic-ai/sdk)
|   bedrock    Claude on Amazon Bedrock through the same SDK (Bedrock Mantle client), signed with
|              SigV4 by the default AWS credential chain: the ECS task role, no key in the env
|   fake       deterministic scripted replies (tests, local, demo; no key, no network)
|   disabled   no assistant: GET /app-config says features.enterprise_assistant = false, the
|              endpoints answer 503 assistant_unavailable and the web shows the form only
|
| BAFO_AI_DRIVER defaults to `anthropic` when ANTHROPIC_API_KEY is set, else `disabled`. The key is
| read here only, never logged, never sent to a client. No real key ever goes in the repo.
|
*/

$anthropicKey = (string) env('ANTHROPIC_API_KEY', '');
$driver = (string) env('BAFO_AI_DRIVER', '');

return [

    'driver' => $driver !== '' ? $driver : ($anthropicKey !== '' ? 'anthropic' : 'disabled'),

    'anthropic_key' => $anthropicKey,

    // The anthropic driver's model: Claude Opus 5.5 (the default). Thinking is always on for this
    // model (adaptive): the request never sends `thinking`; depth is `output_config.effort`.
    'model' => (string) env('BAFO_AI_MODEL', 'claude-opus-5-5'),

    'effort' => (string) env('BAFO_AI_EFFORT', 'low'),

    // Per reply. A reply is a short JSON object (reply text + fields); thinking at `low` effort is
    // brief, and `max_tokens` truncation is handled as a fallback reply.
    'max_tokens' => (int) env('BAFO_AI_MAX_TOKENS', 4000),

    // Seconds per HTTP attempt (enforced by the Guzzle transport, not by the SDK) and SDK retries
    // (429, 5xx, connection errors). Wall clock is at most timeout × (retries + 1).
    'timeout_seconds' => (float) env('BAFO_AI_TIMEOUT', 25),
    'connect_timeout_seconds' => 5.0,
    'max_retries' => (int) env('BAFO_AI_MAX_RETRIES', 1),

    // Server-side refusal fallbacks (beta `server-side-fallback-2026-07-01`, `fallbacks: "default"`):
    // a policy decline is retried on Anthropic's recommended model instead of failing the turn.
    // Claude API only (the anthropic driver); the bedrock driver never sends it.
    'fallbacks' => (bool) env('BAFO_AI_FALLBACKS', true),

    // The bedrock driver: Claude through https://bedrock-mantle.{region}.api.aws/anthropic.
    // Bedrock is not offered in me-central-1 (the runtime region), so it is called in another
    // region; the task role needs `bedrock-mantle:CreateInference` there and, for Anthropic
    // (third-party) models, `aws-marketplace:Subscribe` + `aws-marketplace:ViewSubscriptions` on `*`
    // under the condition `aws:CalledViaLast = bedrock-mantle.amazonaws.com` (as the AWS managed
    // policy AmazonBedrockMantleInferenceAccess grants). Until the account has access to the model
    // every message answers 503 and is logged at WARNING (a 403 is expected, it does not page).
    // `model` is the Bedrock id (provider prefix `anthropic.`) and replaces `model` above. `effort`,
    // `max_tokens`, the timeouts and the retries above apply to both drivers.
    'bedrock' => [
        'region' => (string) env('BAFO_AI_BEDROCK_REGION', 'eu-central-1'),
        'model' => (string) env('BAFO_AI_BEDROCK_MODEL', 'anthropic.claude-opus-5-5'),
    ],

    'enterprise_assistant' => [
        // Visitor messages per conversation (the confirmation included).
        'max_turns' => 30,
        // Characters per visitor message.
        'max_message_length' => 2000,
        // A conversation not touched for this long cannot be resumed or continued.
        'ttl_hours' => 24,
        // Abandoned conversations (no lead) are pruned after this many days (`model:prune`).
        'prune_after_days' => 30,
        // Guest limits per IP (`enterprise-assistant` limiter).
        'per_minute' => 10,
        'per_day' => 60,
    ],

];

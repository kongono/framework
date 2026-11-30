<?php

declare(strict_types=1);

namespace Kongono\Cli\Companions;

use Kongono\Ai\AiClient;
use Kongono\Core\Diagnostics\SecretScrubber;

/**
 * Shared plain-English privacy & optionality disclaimers and `--dry-run-payload` formatting
 * for Kongono's optional AI companions (Oshie, Chie, and Hantei).
 */
final readonly class CompanionPrivacyNotice
{
    public const string THREAT_MODEL_DOC = 'docs/ai-threat-model.md';

    /**
     * Build a structured privacy/transport status summary for CLI disclaimers and `--dry-run-payload` JSON.
     *
     * @return array{
     *     optional: bool,
     *     mode: 'disabled'|'offline'|'local'|'cloud',
     *     provider: ?string,
     *     model: ?string,
     *     local_only_lock: bool,
     *     disabled_lock: bool,
     *     strict_redaction: bool,
     *     blocked_paths: list<string>,
     *     database_boundary: string,
     *     telemetry: string,
     *     threat_model_doc: string,
     *     disclaimer: string
     * }
     */
    public static function modeSummary(?AiClient $ai = null, ?bool $strictRedaction = null): array
    {
        $disabled = AiClient::isDisabledByEnv();
        $localOnly = AiClient::isLocalOnlyByEnv();
        $strict = $strictRedaction ?? SecretScrubber::isStrictAiRedactionEnabled();

        $provider = $ai?->providerName();
        $model = $ai?->defaultModel();

        if ($disabled) {
            $mode = 'disabled';
            $disclaimer = 'AI companions are disabled by KONGONO_AI_DISABLED=1. Zero data leaves your machine. Core Kongono and offline Oshie lessons/exercises run 100% locally.';
        } elseif (null === $ai) {
            $mode = 'offline';
            $disclaimer = $localOnly
                ? 'Optional AI companions are locked to local-only mode (KONGONO_AI_LOCAL_ONLY=1) with no Ollama instance configured. Zero data leaves your machine. Set OLLAMA_HOST=http://127.0.0.1:11434 to run locally.'
                : 'Optional AI companions have no provider configured — zero data leaves your machine. Core Kongono & Oshie lessons/exercises work 100% offline. For private local AI, set OLLAMA_HOST=http://127.0.0.1:11434 and KONGONO_AI_LOCAL_ONLY=1.';
        } elseif (AiClient::isLocalProvider($ai->providerName())) {
            $mode = 'local';
            $disclaimer = sprintf(
                'Optional AI companion running 100%% locally via Ollama (%s) — zero data leaves your machine. Secret files (.env, keys, DB files) are blocked, secrets are redacted, and DB inspection is schema-only (never row data).',
                $ai->defaultModel(),
            );
        } else {
            $mode = 'cloud';
            $redactionLabel = $strict
                ? 'strict redaction active (secrets + PII + internal URLs/private IPs)'
                : 'default secret redaction active (enable KONGONO_AI_REDACT_STRICT=1 or --strict-redact to also mask free-text PII and internal URLs/private IPs)';
            $disclaimer = sprintf(
                'Optional AI companion using cloud provider "%s" (%s). Sends scrubbed project code, DB schema metadata (never row data), and error context under your provider\'s API terms; .env/keys/secrets are automatically blocked & redacted (%s). Use --dry-run-payload to inspect before sending, or KONGONO_AI_PROVIDER=ollama + KONGONO_AI_LOCAL_ONLY=1 to stay 100%% local.',
                $ai->providerName(),
                $ai->defaultModel(),
                $redactionLabel,
            );
        }

        return [
            'optional' => true,
            'mode' => $mode,
            'provider' => $provider,
            'model' => $model,
            'local_only_lock' => $localOnly,
            'disabled_lock' => $disabled,
            'strict_redaction' => $strict,
            'blocked_paths' => [
                '.env / .env.* (except .env.example)',
                '*.pem, *.key, *.p12, *.pfx, *.jks, *.kdbx, *.ppk, *.pk8',
                '*.db, *.sqlite, *.sqlite3',
                '.git/, .ssh/, .aws/, .docker/config.json, var/, storage/, vendor/',
                'id_rsa, id_ed25519, credentials.json, secrets.json, service-account.json, .pgpass, .netrc, auth.json',
            ],
            'database_boundary' => 'Schema metadata only (table/column names, types, nullability, defaults, indexes). Zero row data is ever queried or transmitted.',
            'telemetry' => 'None — Kongono has no hosted server and sends zero background telemetry.',
            'threat_model_doc' => self::THREAT_MODEL_DOC,
            'disclaimer' => $disclaimer,
        ];
    }

    /** Single-line human-readable privacy notice for CLI output and interactive REPL banners. */
    public static function banner(?AiClient $ai = null, ?bool $strictRedaction = null): string
    {
        $summary = self::modeSummary($ai, $strictRedaction);

        return sprintf('[AI Privacy] %s (See %s)', $summary['disclaimer'], self::THREAT_MODEL_DOC);
    }

    /** Human-readable guidance when an AI companion is invoked without an active provider (or blocked by env lock). */
    public static function missingProviderMessage(string $companion): string
    {
        if (AiClient::isDisabledByEnv()) {
            return sprintf(
                "%s is disabled by KONGONO_AI_DISABLED=1 (optional feature; zero data leaves your machine).\n"
                . "Unset KONGONO_AI_DISABLED or set KONGONO_AI_DISABLED=0 to enable, or use --dry-run-payload to inspect scrubbed context offline.\n",
                $companion,
            );
        }

        if (AiClient::isLocalOnlyByEnv()) {
            return sprintf(
                "%s is in local-only mode (KONGONO_AI_LOCAL_ONLY=1 blocks all cloud LLMs).\n"
                . "Set OLLAMA_HOST=http://127.0.0.1:11434 to run 100%% locally with Ollama, or pass --dry-run-payload to inspect scrubbed context offline.\n",
                $companion,
            );
        }

        return sprintf(
            "%s requires an AI provider. (100%% optional feature — zero data leaves your machine without one.)\n"
            . "  - 100%% Local / Offline (recommended for sensitive codebases): set OLLAMA_HOST=http://127.0.0.1:11434 and KONGONO_AI_LOCAL_ONLY=1\n"
            . "  - Cloud API (governed by your provider's API terms): set OPENAI_API_KEY, ANTHROPIC_API_KEY, GEMINI_API_KEY, or GROQ_API_KEY\n"
            . "  - Inspect exact scrubbed payload before sending: re-run with --dry-run-payload [--strict-redact] (see %s)\n",
            $companion,
            self::THREAT_MODEL_DOC,
        );
    }

    /**
     * Format a `--dry-run-payload` preview payload as pretty-printed JSON with a clear zero-network banner.
     *
     * @param array<string, mixed> $payload
     */
    public static function formatDryRunPayload(array $payload): string
    {
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return "=== DRY-RUN PAYLOAD PREVIEW — ZERO BYTES SENT TO ANY AI PROVIDER ===\n"
            . $json . "\n";
    }
}

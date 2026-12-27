<?php

namespace wedevstudios\quickforms\ai;

use Craft;
use craft\helpers\App;
use craft\helpers\Json;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickforms\errors\AiException;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\integrations\Refused;
use wedevstudios\quickforms\models\Settings;
use wedevstudios\quickforms\Plugin;

/**
 * Asks an AI service directly, with the site's own key. Craft 5 has no AI services of its own.
 *
 * Which models there are changes all the time, so the plugin has no list of them: the admin names one.
 */
final class HttpGenerator implements Generator
{
    public const OPENAI = 'openai';
    public const GEMINI = 'gemini';
    public const MISTRAL = 'mistral';
    /** Any other service that understands OpenAI's chat API, at an address of the site's choice. */
    public const COMPATIBLE = 'compatible';
    public const PROVIDERS = [self::OPENAI, self::GEMINI, self::MISTRAL, self::COMPATIBLE];

    private const ADDRESSES = [
        self::OPENAI => 'https://api.openai.com/v1',
        self::GEMINI => 'https://generativelanguage.googleapis.com/v1beta',
        self::MISTRAL => 'https://api.mistral.ai/v1',
    ];

    /** The services that read PDFs sent with a question. */
    private const READ_PDFS = [self::OPENAI, self::GEMINI];

    /** Bytes of an answer that are read. */
    private const MAX_BYTES = 2_000_000;

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function names(): array
    {
        return [
            self::OPENAI => 'OpenAI',
            self::GEMINI => 'Google Gemini',
            self::MISTRAL => 'Mistral',
            self::COMPATIBLE => Craft::t('quick-forms', 'Another service with an OpenAI-compatible API'),
        ];
    }

    public function name(string $task): string
    {
        $provider = $this->settings->aiProvider;

        return $provider === self::COMPATIBLE ? (string)parse_url($this->settings->aiUrl, PHP_URL_HOST) : (self::names()[$provider] ?? '');
    }

    public function problem(string $task): ?string
    {
        $isComplete = in_array($this->settings->aiProvider, self::PROVIDERS, true)
            && $this->settings->aiModel !== ''
            && $this->key() !== ''
            && ($this->settings->aiProvider !== self::COMPATIBLE || $this->settings->aiUrl !== '');

        return $isComplete ? null : AiException::SETUP;
    }

    public function reads(string $task, string $mimeType): bool
    {
        return in_array($mimeType, self::IMAGE_TYPES, true)
            || ($mimeType === self::PDF && in_array($this->settings->aiProvider, self::READ_PDFS, true));
    }

    public function ask(string $task, string $instructions, string $material, array $schema, array $files = [], int $timeout = self::TIMEOUT): Answer
    {
        foreach ($files as $file) {
            if (!$this->reads($task, $file['type']) || strlen($file['data']) > self::MAX_FILE_BYTES) {
                throw new AiException(AiException::FILE);
            }
        }
        $model = $this->settings->aiModel;

        return match ($this->settings->aiProvider) {
            self::OPENAI => $this->askOpenAi($model, $instructions, $material, $schema, $files, $timeout),
            self::GEMINI => $this->askGemini($model, $instructions, $material, $schema, $files, $timeout),
            self::MISTRAL, self::COMPATIBLE => $this->askChat($model, $instructions, $material, $schema, $files, $timeout),
            default => throw new AiException(AiException::SETUP),
        };
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<array{type: string, data: string}> $files
     */
    private function askOpenAi(string $model, string $instructions, string $material, array $schema, array $files, int $timeout): Answer
    {
        $input = $material;
        if ($files !== []) {
            $content = array_map(static fn(array $file): array => $file['type'] === self::PDF
                ? ['type' => 'input_file', 'filename' => 'form.pdf', 'file_data' => self::dataUrl($file)]
                : ['type' => 'input_image', 'image_url' => self::dataUrl($file)], $files);
            $content[] = ['type' => 'input_text', 'text' => $material];
            $input = [['role' => 'user', 'content' => $content]];
        }
        $data = $this->request('POST', 'responses', [
            'model' => $model,
            'instructions' => $instructions,
            'input' => $input,
            'max_output_tokens' => self::MAX_TOKENS,
            // The service doesn't keep the text.
            'store' => false,
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'answer', 'schema' => $schema, 'strict' => true]],
        ], $timeout);
        $text = '';
        foreach ((array)($data['output'] ?? []) as $item) {
            foreach (($item['type'] ?? '') === 'message' ? (array)($item['content'] ?? []) : [] as $part) {
                if (($part['type'] ?? '') === 'refusal') {
                    throw new AiException(AiException::REFUSED);
                }
                $text .= ($part['type'] ?? '') === 'output_text' ? (string)($part['text'] ?? '') : '';
            }
        }

        return self::answer($text, ($data['status'] ?? '') === 'completed', $data['usage'] ?? null, 'input_tokens', 'output_tokens');
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<array{type: string, data: string}> $files
     */
    private function askGemini(string $model, string $instructions, string $material, array $schema, array $files, int $timeout): Answer
    {
        $input = $material;
        if ($files !== []) {
            $input = array_map(static fn(array $file): array => [
                'type' => $file['type'] === self::PDF ? 'document' : 'image',
                'data' => base64_encode($file['data']),
                'mime_type' => $file['type'],
            ], $files);
            $input[] = ['type' => 'text', 'text' => $material];
        }
        $data = $this->request('POST', 'interactions', [
            'model' => $model,
            'system_instruction' => $instructions,
            'input' => $input,
            'store' => false,
            'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $schema],
            'generation_config' => ['max_output_tokens' => self::MAX_TOKENS],
        ], $timeout);
        $text = '';
        foreach ((array)($data['steps'] ?? []) as $step) {
            foreach (($step['type'] ?? '') === 'model_output' ? (array)($step['content'] ?? []) : [] as $part) {
                $text .= (string)($part['text'] ?? '');
            }
        }

        return self::answer($text, ($data['status'] ?? '') === 'completed', $data['usage'] ?? null, 'total_input_tokens', 'total_output_tokens');
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<array{type: string, data: string}> $files
     */
    private function askChat(string $model, string $instructions, string $material, array $schema, array $files, int $timeout): Answer
    {
        $content = $material;
        if ($files !== []) {
            $content = [['type' => 'text', 'text' => $material]];
            foreach ($files as $file) {
                $content[] = ['type' => 'image_url', 'image_url' => ['url' => self::dataUrl($file)]];
            }
        }
        $data = $this->request('POST', 'chat/completions', [
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => $instructions], ['role' => 'user', 'content' => $content]],
            'max_tokens' => self::MAX_TOKENS,
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'answer', 'schema' => $schema, 'strict' => true]],
        ], $timeout);
        $choice = $data['choices'][0] ?? [];
        if (!empty($choice['message']['refusal']) || ($choice['finish_reason'] ?? '') === 'content_filter') {
            throw new AiException(AiException::REFUSED);
        }
        $text = $choice['message']['content'] ?? '';
        if (is_array($text)) {
            $text = implode('', array_map(static fn(mixed $part): string => is_array($part) && ($part['type'] ?? '') === 'text' ? (string)($part['text'] ?? '') : '', $text));
        }

        return self::answer((string)$text, ($choice['finish_reason'] ?? 'stop') === 'stop', $data['usage'] ?? null, 'prompt_tokens', 'completion_tokens');
    }

    /**
     * @param array{type: string, data: string} $file
     */
    private static function dataUrl(array $file): string
    {
        return "data:{$file['type']};base64," . base64_encode($file['data']);
    }

    private static function answer(string $text, bool $isComplete, mixed $usage, string $input, string $output): Answer
    {
        // Some services put code marks around JSON.
        $json = (string)preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $text);
        $data = $isComplete ? json_decode($json, true) : null;
        $usage = is_array($usage) ? $usage : [];
        if (!is_array($data)) {
            Craft::warning('The AI service’s answer wasn’t complete JSON.', 'quick-forms');
            throw new AiException(AiException::UNUSABLE);
        }

        return new Answer($data, max(0, (int)($usage[$input] ?? 0)), max(0, (int)($usage[$output] ?? 0)));
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     * @throws AiException
     */
    private function request(string $method, string $path, ?array $json, int $timeout): array
    {
        $key = $this->key();
        $provider = $this->settings->aiProvider;
        $base = self::ADDRESSES[$provider] ?? rtrim($this->settings->aiUrl, '/');
        if ($key === '' || $base === '') {
            throw new AiException(AiException::SETUP);
        }
        $options = [];
        if ($provider === self::COMPATIBLE) {
            // Somebody typed this one, so it could lead into the server's own network.
            try {
                $pin = Plugin::getInstance()->getDeliveries()->guard($base);
            } catch (Refused $e) {
                throw new AiException(AiException::SETUP, $e->getMessage(), $e);
            }
            if ($pin !== null && defined('CURLOPT_RESOLVE') && Compat::$httpHandler === null) {
                $options['curl'] = [CURLOPT_RESOLVE => [$pin]];
            }
        }
        try {
            $response = Compat::httpClient($options)->request($method, "$base/$path", array_filter([
                RequestOptions::HEADERS => ($provider === self::GEMINI ? ['x-goog-api-key' => $key] : ['Authorization' => "Bearer $key"])
                    + ['Accept' => 'application/json'],
                RequestOptions::JSON => $json,
                RequestOptions::TIMEOUT => $timeout,
                RequestOptions::CONNECT_TIMEOUT => 5,
            ]) + [RequestOptions::HTTP_ERRORS => false, RequestOptions::ALLOW_REDIRECTS => false]);
        } catch (GuzzleException $e) {
            // The message can have the address and headers, so only its kind is kept.
            Craft::warning('The AI service couldn’t be reached: ' . $e::class, 'quick-forms');
            throw new AiException(AiException::BUSY, previous: $e);
        }

        return self::read($response);
    }

    /**
     * @return array<string, mixed>
     * @throws AiException
     */
    private static function read(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $data = Json::decodeIfJson(substr((string)$response->getBody(), 0, self::MAX_BYTES));
        $data = is_array($data) ? $data : [];
        if ($status >= 200 && $status < 300) {
            return $data;
        }
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        $code = implode(' ', array_filter([$error['type'] ?? null, $error['code'] ?? null, $error['status'] ?? null], is_scalar(...)));
        // What services say can have parts of the key or the question in it, so only their codes are logged.
        Craft::warning("The AI service answered with status $status ($code).", 'quick-forms');
        throw new AiException(match (true) {
            str_contains($code, 'insufficient_quota'), str_contains($code, 'billing'), $status === 402 => AiException::QUOTA,
            in_array($status, [401, 403], true), str_contains($code, 'API_KEY') => AiException::KEY,
            $status === 404, $status === 400, $status === 422 => AiException::MODEL,
            $status === 408, $status === 429, $status >= 500 => AiException::BUSY,
            default => AiException::OTHER,
        });
    }

    private function key(): string
    {
        $name = $this->settings->aiKey;
        if (!preg_match('/^\$\w+$/', $name)) {
            return '';
        }
        $key = App::parseEnv($name);

        // An environment variable that isn't there comes back as its name.
        return is_string($key) && $key !== $name ? trim($key) : '';
    }
}

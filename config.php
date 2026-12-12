<?php
declare(strict_types=1);

$composerAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

/**
 * DocuMind configuration.
 *
 * Local XAMPP:
 *   OLLAMA_HOST=http://localhost:11434
 *
 * Render + Ollama Cloud:
 *   OLLAMA_HOST=https://ollama.com
 *   OLLAMA_API_KEY=<secret stored in Render environment>
 *
 * Render persistent disk:
 *   APP_STORAGE_DIR=/var/data
 */

function envValue(string $name, string $default = ''): string
{
    $value = getenv($name);
    return ($value === false || trim($value) === '') ? $default : trim($value);
}

function getOllamaHost(): string
{
    return rtrim(envValue('OLLAMA_HOST', 'http://localhost:11434'), '/');
}

function getOllamaApiKey(): string
{
    return envValue('OLLAMA_API_KEY');
}

function getEmbedModel(): string
{
    return envValue('OLLAMA_EMBED_MODEL', 'nomic-embed-text');
}

function getChatModel(): string
{
    return envValue('OLLAMA_CHAT_MODEL', 'llama3.2');
}

function getStorageDir(): string
{
    $dir = envValue('APP_STORAGE_DIR', __DIR__);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create application storage directory: ' . $dir);
    }
    if (!is_writable($dir)) {
        throw new RuntimeException('Application storage directory is not writable: ' . $dir);
    }
    return rtrim($dir, DIRECTORY_SEPARATOR);
}

function getDocsDir(): string
{
    $dir = getStorageDir() . DIRECTORY_SEPARATOR . 'docs';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create documents directory.');
    }
    return $dir;
}

function getVectorsPath(): string
{
    return getStorageDir() . DIRECTORY_SEPARATOR . 'vectors.json';
}

function getOllamaApiUrl(string $endpoint): string
{
    $host = getOllamaHost();
    $path = '/api/' . ltrim($endpoint, '/');

    // Accept either https://ollama.com or https://ollama.com/api as OLLAMA_HOST.
    if (str_ends_with($host, '/api')) {
        return $host . substr($path, 4);
    }
    return $host . $path;
}

function getOllamaConfigError(): ?string
{
    $host = strtolower((string) parse_url(getOllamaHost(), PHP_URL_HOST));
    if ($host === 'ollama.com' && getOllamaApiKey() === '') {
        return 'OLLAMA_API_KEY is missing. Add it as a secret environment variable in Render, then redeploy.';
    }
    return null;
}

function getOllamaHeaders(): array
{
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    $key = getOllamaApiKey();
    if ($key !== '') {
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    return $headers;
}

/**
 * Send one non-streaming Ollama API request and normalize common errors.
 */
function ollamaPostJson(string $endpoint, array $payload, int $timeout = 90): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL extension is not installed on this server.'];
    }

    $configError = getOllamaConfigError();
    if ($configError !== null) {
        return ['ok' => false, 'error' => $configError];
    }

    $url = getOllamaApiUrl($endpoint);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => getOllamaHeaders(),
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]);

    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'error' => 'Could not connect to Ollama: ' . ($curlError ?: 'connection failed')];
    }

    $data = json_decode((string) $raw, true);
    if ($status < 200 || $status >= 300) {
        $apiMessage = is_array($data) && !empty($data['error'])
            ? (string) $data['error']
            : trim((string) $raw);
        if ($status === 401 || $status === 403) {
            $apiMessage = 'Ollama rejected authentication (HTTP ' . $status . '). Check that Render has the correct OLLAMA_API_KEY and that it has not been revoked. ' . $apiMessage;
        } elseif ($status === 404) {
            $apiMessage = 'Ollama endpoint or model not found (HTTP 404). Check OLLAMA_HOST and the configured model name. ' . $apiMessage;
        }
        return ['ok' => false, 'error' => $apiMessage, 'status' => $status];
    }

    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Ollama returned a response that was not valid JSON.'];
    }

    return ['ok' => true, 'data' => $data, 'status' => $status];
}

function getEmbedding(string $text): array
{
    $result = ollamaPostJson('embed', [
        'model' => getEmbedModel(),
        'input' => $text,
    ]);

    if (!$result['ok']) {
        return ['ok' => false, 'error' => $result['error'], 'vector' => []];
    }

    $data = $result['data'];
    $vector = $data['embeddings'][0] ?? ($data['embedding'] ?? []);
    if (!is_array($vector) || $vector === []) {
        return [
            'ok' => false,
            'error' => 'Ollama returned no embedding. Confirm that OLLAMA_EMBED_MODEL is an embedding model supported by the selected Ollama endpoint.',
            'vector' => [],
        ];
    }

    return ['ok' => true, 'error' => '', 'vector' => $vector];
}

function extractDocumentText(string $filePath, string $extension): string
{
    if ($extension === 'txt') {
        return trim((string) file_get_contents($filePath));
    }

    if ($extension === 'pdf') {
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new RuntimeException('PDF support is unavailable. Run composer install to install smalot/pdfparser.');
        }
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($filePath);
        return trim((string) preg_replace('/\s+/', ' ', (string) $pdf->getText()));
    }

    return '';
}

function splitIntoChunks(string $text, int $chunkSize = 500, int $overlap = 100): array
{
    $text = trim((string) preg_replace('/\s+/', ' ', $text));
    if ($text === '') {
        return [];
    }

    $chunks = [];
    $step = max(1, $chunkSize - $overlap);
    $length = strlen($text);

    for ($offset = 0; $offset < $length; $offset += $step) {
        $chunk = trim(substr($text, $offset, $chunkSize));
        if ($chunk !== '' && strlen($chunk) >= 20) {
            $chunks[] = $chunk;
        }
    }
    return $chunks;
}

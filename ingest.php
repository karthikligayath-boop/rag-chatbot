<?php
ob_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';

$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

use Smalot\PdfParser\Parser;

function respondIngestJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    if (ob_get_length() !== false) {
        ob_clean();
    }
    echo json_encode($payload);
    exit;
}

function buildIngestEmbedUrl(): string {
    $host = rtrim(getOllamaHost(), '/');
    if (str_ends_with($host, '/api')) {
        return $host . '/embed';
    }
    return $host . '/api/embed';
}

function getIngestEmbedding(string $text): array {
    $url = buildIngestEmbedUrl();
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => getOllamaHeaders(),
        CURLOPT_POSTFIELDS => json_encode([
            'model' => getEmbedModel(),
            'input' => $text
        ])
    ]);
    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $curlErr !== '') {
        return ['ok' => false, 'error' => 'cURL error: ' . $curlErr, 'vector' => []];
    }

    $response = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $apiErr = $response['error'] ?? ("HTTP {$httpCode} from Ollama embed endpoint");
        return ['ok' => false, 'error' => $apiErr, 'vector' => []];
    }

    $vec = $response['embeddings'][0] ?? ($response['embedding'] ?? []);
    if (!is_array($vec) || empty($vec)) {
        return ['ok' => false, 'error' => 'Empty embedding returned by model', 'vector' => []];
    }

    return ['ok' => true, 'error' => '', 'vector' => $vec];
}

function extractDocumentText(string $filePath, string $ext): string {
    if ($ext === 'txt') {
        return trim((string)file_get_contents($filePath));
    }
    if ($ext === 'pdf' && class_exists(Parser::class)) {
        $parser = new Parser();
        $pdf = $parser->parseFile($filePath);
        return trim((string)preg_replace('/\s+/', ' ', (string)$pdf->getText()));
    }
    return '';
}

$docsDir = __DIR__ . '/docs';
if (!is_dir($docsDir) && !mkdir($docsDir, 0775, true) && !is_dir($docsDir)) {
    respondIngestJson(['error' => 'Failed to create docs/ directory.'], 500);
}

$files = glob($docsDir . '/*.{txt,pdf}', GLOB_BRACE) ?: [];
$vectorStore = [];
$skippedFiles = [];
$lastError = '';

foreach ($files as $file) {
    $filename = basename($file);
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $content = extractDocumentText($file, $ext);

    if ($content === '') {
        $skippedFiles[] = $filename;
        continue;
    }

    $chunkSize = 500;
    $overlap = 100;
    $step = max(1, $chunkSize - $overlap);
    $len = strlen($content);

    for ($i = 0; $i < $len; $i += $step) {
        $chunk = trim(substr($content, $i, $chunkSize));
        if (strlen($chunk) < 20) {
            continue;
        }

        $res = getIngestEmbedding($chunk);
        if ($res['ok'] && !empty($res['vector'])) {
            $vectorStore[] = [
                'source' => $filename,
                'text' => $chunk,
                'vector' => $res['vector']
            ];
        } else {
            $lastError = $res['error'];
        }
    }
}

if (count($files) > 0 && count($vectorStore) === 0 && $lastError !== '') {
    respondIngestJson(['error' => 'Re-index failed: ' . $lastError], 500);
}

if (file_put_contents(__DIR__ . '/vectors.json', json_encode($vectorStore)) === false) {
    respondIngestJson(['error' => 'Failed to write vectors.json.'], 500);
}

$msg = 'Indexed ' . count($vectorStore) . ' chunks successfully!';
if (!empty($skippedFiles)) {
    $msg .= ' (Skipped empty/unreadable: ' . implode(', ', $skippedFiles) . ')';
}
respondIngestJson(['message' => $msg]);
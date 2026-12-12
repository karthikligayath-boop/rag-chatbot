<?php
ob_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/vendor/autoload.php';

use Smalot\PdfParser\Parser;

function respondJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    if (ob_get_length() !== false) {
        ob_clean();
    }
    echo json_encode($payload);
    exit;
}

function buildEmbedUrl(): string {
    $host = rtrim((string)getOllamaHost(), '/');
    if (str_ends_with($host, '/api')) {
        return $host . '/embed';
    }
    return $host . '/api/embed';
}

function getEmbedding(string $text): array {
    $url = buildEmbedUrl();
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

$docsDir = __DIR__ . '/docs';
$vectorsFile = __DIR__ . '/vectors.json';

if (!is_dir($docsDir) && !mkdir($docsDir, 0775, true) && !is_dir($docsDir)) {
    respondJson(['error' => 'Failed to create docs/ directory.'], 500);
}

if (!isset($_FILES['doc']) || !is_array($_FILES['doc']) || ($_FILES['doc']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    respondJson(['error' => 'Please choose a valid .txt or .pdf file.'], 400);
}

$originalName = basename((string)$_FILES['doc']['name']);
$safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName);
$ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));

if (!in_array($ext, ['txt', 'pdf'], true)) {
    respondJson(['error' => 'Only .txt and .pdf files are allowed.'], 400);
}

$targetPath = $docsDir . '/' . $safeName;
if (!move_uploaded_file($_FILES['doc']['tmp_name'], $targetPath)) {
    respondJson(['error' => 'Failed to save uploaded file into docs/.'], 500);
}

if ($ext === 'txt') {
    $rawText = (string)file_get_contents($targetPath);
    $content = trim((string)preg_replace('/\s+/', ' ', $rawText));
} else {
    try {
        $parser = new Parser();
        $pdf = $parser->parseFile($targetPath);
        $content = trim((string)preg_replace('/\s+/', ' ', (string)$pdf->getText()));
    } catch (\Throwable $e) {
        respondJson(['error' => 'PDF parse failed: ' . $e->getMessage()], 500);
    }
}

if ($content === '') {
    respondJson(['error' => "No extractable text found in {$safeName}."], 400);
}

$vectorStore = [];
if (file_exists($vectorsFile)) {
    $decoded = json_decode((string)file_get_contents($vectorsFile), true);
    if (is_array($decoded)) {
        $vectorStore = array_values(array_filter(
            $decoded,
            static fn($entry) => ($entry['source'] ?? '') !== $safeName
        ));
    }
}

$chunkSize = 500;
$overlap = 100;
$step = max(1, $chunkSize - $overlap);
$len = strlen($content);
$added = 0;
$lastEmbedError = '';

for ($i = 0; $i < $len; $i += $step) {
    $chunk = trim(substr($content, $i, $chunkSize));
    if ($chunk === '') {
        continue;
    }

    $res = getEmbedding($chunk);
    if ($res['ok'] && !empty($res['vector'])) {
        $vectorStore[] = [
            'source' => $safeName,
            'text' => $chunk,
            'vector' => $res['vector']
        ];
        $added++;
    } else {
        $lastEmbedError = $res['error'];
    }
}

if ($added === 0) {
    $msg = $lastEmbedError !== ''
        ? "Uploaded {$safeName}, but indexed 0 chunks ({$lastEmbedError})."
        : "Uploaded {$safeName}, but indexed 0 chunks.";
    respondJson(['error' => $msg], 500);
}

if (file_put_contents($vectorsFile, json_encode($vectorStore)) === false) {
    respondJson(['error' => 'Failed to write vectors.json.'], 500);
}

respondJson([
    'message' => "Uploaded {$safeName} and indexed {$added} chunks.",
    'chunks' => $added
]);
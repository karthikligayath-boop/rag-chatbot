<?php
header('Content-Type: application/json');

require_once __DIR__ . '/config.php';

$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

use Smalot\PdfParser\Parser;

function getEmbedding($text) {
    $url = getOllamaHost() . '/api/embed';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => getOllamaHeaders(),
        CURLOPT_POSTFIELDS => json_encode([
            'model' => getEmbedModel(),
            'input' => $text
        ])
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    if ($raw === false) {
        return [];
    }
    $response = json_decode($raw, true);
    return $response['embeddings'][0] ?? [];
}

function extractDocumentText($filePath, $ext) {
    if ($ext === 'txt') {
        return trim((string)file_get_contents($filePath));
    }
    if ($ext === 'pdf' && class_exists(Parser::class)) {
        $parser = new Parser();
        $pdf = $parser->parseFile($filePath);
        return trim(preg_replace('/\s+/', ' ', (string)$pdf->getText()));
    }
    return '';
}

$docsDir = __DIR__ . '/docs';
if (!is_dir($docsDir)) {
    mkdir($docsDir, 0777, true);
}

$files = glob($docsDir . '/*.{txt,pdf}', GLOB_BRACE) ?: [];
$vectorStore = [];
$skippedFiles = [];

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
        $chunk = substr($content, $i, $chunkSize);
        if (strlen(trim($chunk)) < 20) {
            continue;
        }

        $embedding = getEmbedding($chunk);
        if (!empty($embedding)) {
            $vectorStore[] = [
                'source' => $filename,
                'text' => $chunk,
                'vector' => $embedding
            ];
        }
    }
}

file_put_contents(__DIR__ . '/vectors.json', json_encode($vectorStore));

$msg = 'Indexed ' . count($vectorStore) . ' chunks successfully!';
if (!empty($skippedFiles)) {
    $msg .= ' (Skipped empty/unreadable: ' . implode(', ', $skippedFiles) . ')';
}
echo json_encode(['message' => $msg]);

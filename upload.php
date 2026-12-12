<?php
header('Content-Type: application/json');

require_once __DIR__ . '/vendor/autoload.php';

use Smalot\PdfParser\Parser;

function getEmbedding($text) {
    $ch = curl_init('http://localhost:11434/api/embed');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => 'nomic-embed-text',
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

$docsDir = __DIR__ . '/docs';
$vectorsFile = __DIR__ . '/vectors.json';

if (!is_dir($docsDir)) {
    mkdir($docsDir, 0777, true);
}

if (!isset($_FILES['doc']) || $_FILES['doc']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['error' => 'Please choose a valid .txt or .pdf file.']);
    exit;
}

$originalName = basename($_FILES['doc']['name']);
$safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName);
$ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));

if (!in_array($ext, ['txt', 'pdf'], true)) {
    echo json_encode(['error' => 'Only .txt and .pdf files are allowed.']);
    exit;
}

$targetPath = $docsDir . '/' . $safeName;
if (!move_uploaded_file($_FILES['doc']['tmp_name'], $targetPath)) {
    echo json_encode(['error' => 'Failed to save uploaded file into docs/.']);
    exit;
}

if ($ext === 'txt') {
    $content = trim((string)file_get_contents($targetPath));
} else {
    $parser = new Parser();
    $pdf = $parser->parseFile($targetPath);
    $content = trim(preg_replace('/\s+/', ' ', (string)$pdf->getText()));
}

if ($content === '') {
    echo json_encode(['error' => "No extractable text found in {$safeName}."]);
    exit;
}

$vectorStore = [];
if (file_exists($vectorsFile)) {
    $decoded = json_decode(file_get_contents($vectorsFile), true);
    if (is_array($decoded)) {
        // Remove previous chunks from the same file so re-uploading replaces them cleanly
        $vectorStore = array_values(array_filter(
            $decoded,
            fn($entry) => ($entry['source'] ?? '') !== $safeName
        ));
    }
}

$chunkSize = 500;
$overlap = 100;
$step = max(1, $chunkSize - $overlap);
$len = strlen($content);
$added = 0;

for ($i = 0; $i < $len; $i += $step) {
    $chunk = substr($content, $i, $chunkSize);
    if (strlen(trim($chunk)) < 20) {
        continue;
    }

    $embedding = getEmbedding($chunk);
    if (!empty($embedding)) {
        $vectorStore[] = [
            'source' => $safeName,
            'text' => $chunk,
            'vector' => $embedding
        ];
        $added++;
    }
}

file_put_contents($vectorsFile, json_encode($vectorStore));
echo json_encode(['message' => "Uploaded {$safeName} and indexed {$added} chunks."]);